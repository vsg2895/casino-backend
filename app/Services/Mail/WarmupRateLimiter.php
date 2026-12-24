<?php

declare(strict_types=1);

namespace App\Services\Mail;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * A ROLLING send-rate window, shared by every worker — warmup's, and since the
 * bulk streams adopted it, one per SENDING ACCOUNT.
 *
 * ONE WINDOW PER ACCOUNT. {@see forAccount()} returns a limiter on that
 * account's own window: the .env SMTP mailbox, one SendGrid key, one Mailgun
 * credential, one stored SMTP server ({@see \App\Support\Mail\SendingAccount}).
 * Two campaigns through the same key share its quota; two keys do not slow each
 * other — how a provider like Brevo throttles a sending account. The warmup
 * mailer's account maps onto {@see WINDOW_KEY} itself, so a schedule sending
 * through the same mailbox as warmup is counted in warmup's window, not beside it.
 * The rate is the same for every account: `warmup.rate_limit.*`
 * (WARMUP_EMAILS_PER_MINUTE), clamped to {@see MAX_EMAILS_CEILING}.
 *
 * WHY NOT A FIXED DELAY. `sleep(6)` between messages is not this. A fixed delay
 * spaces sends out evenly but enforces no ceiling: two workers each sleeping six
 * seconds send twenty messages a minute between them, and after a stall the
 * backlog goes out with no pause at all. The rule warmup needs is an upper bound
 * over any sixty-second stretch, which is a property of the WINDOW, not of the
 * gap between two sends.
 *
 * WHY NOT Laravel's RateLimiter or Redis::throttle. Both are FIXED windows: a
 * counter with a decay. Ten sends at 12:00:59 and ten more at 12:01:01 satisfy
 * "10 per minute" on a fixed window and put twenty messages into a two-second
 * stretch — precisely the burst a warming mailbox must not produce.
 *
 * HOW. A sliding window LOG: the timestamps of the last `max` sends, pruned to
 * the window on every read. A slot exists while fewer than `max` timestamps
 * remain inside it; otherwise the wait is exactly how long until the OLDEST of
 * them falls out. That is the definition the requirement states.
 *
 * WHERE THE LOG LIVES. In the cache store, under ONE key, because warmup fans
 * out into independent queue jobs ({@see \App\Jobs\SendWarmupBatchJob}) and any
 * number of workers may hold one at the same time. A per-process limiter would
 * therefore enforce `max` PER WORKER — four workers, forty messages a minute.
 * With `CACHE_STORE=redis` (this project's local and production setting) the log
 * and the lock that guards it are both in Redis, so the ceiling is global. With
 * a process-local store — `array`, as under test — the limiter degrades to a
 * per-process window, which is only correct when one process sends. See
 * isCentralised().
 *
 * READ-MODIFY-WRITE, GUARDED. Pruning, counting and appending must be one
 * indivisible step, or two workers both read nine and both append. Every store
 * this project can be configured with (redis, database, file, memcached, array)
 * implements {@see LockProvider}, so the sequence runs under an atomic lock
 * rather than needing a store-specific script. At ten sends a minute the lock is
 * held for microseconds and contention is theoretical.
 *
 * CLOCK. `Carbon::now()`, never `microtime()` — so `Carbon::setTestNow()` and
 * `Sleep::fake(syncWithCarbon: true)` drive the window deterministically in
 * tests, and a test that would otherwise wait a real minute finishes instantly.
 *
 * PACING ON TOP OF THE WINDOW. The window is the ceiling; it is not a shape. On
 * its own it lets a whole window's quota go out back to back and then idles —
 * eight messages in a second, then nothing for a minute — and a burst is what a
 * receiving host scores as bulk. So a slot is also refused until
 * `minIntervalSeconds()` have passed since the newest recorded send, read from
 * the same shared log under the same lock. That is a gap between ANY two sends
 * across every worker, not a per-process sleep, so it cannot be multiplied by
 * adding workers the way a `sleep(6)` can. Default: window / max (7.5 s at 8 per
 * minute), which spreads a minute's quota evenly across it — the smoothing
 * SendGrid and Brevo apply to a warming IP.
 *
 * NOT A DELIVERY GUARANTEE. The limiter decides WHEN a send may be attempted; it
 * records nothing about the outcome. Whether the message left is the sender's
 * business, and a failed send still consumed its slot — which is correct, because
 * the remote host saw the connection either way.
 *
 * WHOSE LIMITS, THOUGH. The configured rate and the daily total describe the
 * .ENV SMTP MAILBOX — what one hosting provider permits one cPanel/mailcow
 * account. They are not facts about email. An account whose transport is that
 * mailer gets them ({@see sendsThroughEnvSmtp()}); every other sending account
 * — the .env SendGrid key behind the Bonus Templates and the post-verification
 * offer, a stored SendGrid key, a Mailgun credential, an SMTP server on another
 * host — gets `warmup.rate_limit.other_accounts`, which is paced but has no
 * daily ceiling by default. Before that split, lowering the SMTP mailbox to 4 a
 * minute quietly halved SendGrid's campaigns too.
 *
 * A DAILY CEILING SITS ON TOP OF THE WINDOW. The provider bounds the day as well
 * as the minute, and the window cannot see a day: at 4 a minute it would happily
 * pass 5,760 messages. {@see maxPerDay()} is checked and incremented inside the
 * SAME locked read-modify-write, so the two limits are one atomic decision and
 * two workers cannot both take the last message of the day.
 *
 * The day's counter is a plain integer under `<window key>:daily:<Y-m-d>`, not a
 * log of timestamps: nothing needs to know WHEN today's messages went, only how
 * many, and 5,000 timestamps in a Redis value for every account would be paid on
 * every send. It expires on its own shortly after midnight, so yesterday's
 * counter never has to be cleaned up.
 *
 * MIDNIGHT IS UTC — config('app.timezone'). The date string comes from
 * `Carbon::now()`, the same clock as the window, so `Carbon::setTestNow()` moves
 * the day boundary in tests exactly as it moves the window.
 *
 * A DAY REFUSAL IS NOT A WAIT. {@see acquire()} blocks for a full window if it
 * must — seconds — but RETURNS a refused decision when the day is spent, because
 * the wait there is hours: a worker sleeping on it would hold a slot in the pool
 * and be killed by its job timeout long before midnight. The caller re-queues for
 * tomorrow instead; see {@see \App\Support\Mail\PacedDelivery}.
 */
final class WarmupRateLimiter
{
    /** The ONE key every warmup sender shares. */
    public const string WINDOW_KEY = 'warmup:rate-window';

    /** Prefix of every other account's window. */
    public const string ACCOUNT_KEY_PREFIX = 'send-rate:';

    /** Suffix of the day counter that sits beside a window. */
    public const string DAILY_KEY_SUFFIX = ':daily:';

    /** Held only for the read-modify-write; long enough that a GC pause cannot orphan it. */
    private const int LOCK_SECONDS = 10;

    /** How long a worker queues for the lock before proceeding unguarded. */
    private const int LOCK_WAIT_SECONDS = 5;

    /**
     * Fallbacks, used when config is unavailable or nonsensical.
     *
     * A zero or negative configured limit falls back to these rather than
     * meaning "unlimited". This limiter exists to protect a mailbox's
     * reputation, and a typo in `.env` must not be able to switch that
     * protection off silently.
     */
    private const int MAX_EMAILS = 8;

    /**
     * The most messages a window may ever hold, whatever the config says.
     *
     * The operator's rule is "7–8 a minute, never more", and an `.env` written
     * before that rule still says WARMUP_EMAILS_PER_MINUTE=10. Configuration
     * may lower the rate below this, never raise it above.
     */
    public const int MAX_EMAILS_CEILING = 8;

    /**
     * Fallback daily ceiling, used when config is unavailable or nonsensical.
     *
     * The provider's own daily limit for this mailbox. As with the per-minute
     * rate, zero or a negative configured value falls back here rather than
     * meaning "unlimited" — a typo in `.env` must not be able to spend a day's
     * reputation in an afternoon.
     */
    private const int MAX_PER_DAY = 5000;

    /** Kept past midnight so a counter read at 23:59:59.9 is still the right one. */
    private const int DAILY_TTL_SLACK_SECONDS = 600;

    private const int WINDOW_SECONDS = 60;

    /** Never spin: a wait rounded down to zero still yields to the clock. */
    private const float MIN_SLEEP_SECONDS = 0.05;

    /** Guards the "proceeded without the lock" warning so it is logged once per process. */
    private static bool $lockWarningLogged = false;

    /** This instance's window; warmup's unless {@see forAccount()} chose another. */
    private string $key = self::WINDOW_KEY;

    /**
     * The account name behind {@see $key}, which the KEY alone cannot give back
     * — two accounts can share a window, and `warmup:rate-window` names no
     * transport at all. It is what decides WHICH limits apply.
     */
    private ?string $account = null;

    public function __construct(private readonly Repository $cache) {}

    /**
     * A limiter on one sending account's window — same rules, its own log, and
     * the limits that belong to that account's transport. The warmup mailer's
     * account IS the warmup window.
     */
    public function forAccount(string $account): self
    {
        $limiter = clone $this;
        $limiter->key = self::keyForAccount($account);
        $limiter->account = $account;

        return $limiter;
    }

    /** The account this instance paces — warmup's mailer unless told otherwise. */
    public function account(): string
    {
        return $this->account ?? self::warmupAccount();
    }

    /**
     * Does this account send through the .env SMTP mailbox?
     *
     * Accounts are named `mailer:<name>` when they are a mailer from
     * config/mail.php, so the question is whether that mailer's transport is
     * `smtp` — true for `mailer:smtp` however many names point at it, false for
     * `sendgrid-env`, `sendgrid:3`, `mailgun:2`, and false for
     * `smtp-credential:7`, which is a DIFFERENT server with its own allowance
     * (one on the same host is folded onto this account by
     * {@see \App\Support\Mail\SendingAccount::forReceiverCredential()}).
     */
    public function sendsThroughEnvSmtp(): bool
    {
        $account = $this->account();

        if (! str_starts_with($account, 'mailer:')) {
            return false;
        }

        $mailer = substr($account, strlen('mailer:'));

        return config("mail.mailers.{$mailer}.transport") === 'smtp';
    }

    /** The cache key an account's window lives under. */
    public static function keyForAccount(string $account): string
    {
        return $account === self::warmupAccount() ? self::WINDOW_KEY : self::ACCOUNT_KEY_PREFIX . $account;
    }

    /** The account warmup sends through: the mailer it is pinned to. */
    public static function warmupAccount(): string
    {
        return 'mailer:' . (string) config('warmup.mailer', 'smtp');
    }

    /** The window key this instance reads and writes. */
    public function key(): string
    {
        return $this->key;
    }

    /**
     * Messages permitted per window, clamped to MAX_EMAILS_CEILING.
     *
     * The .env SMTP mailbox's configured rate, or the rate for every other
     * sending account — see the class docblock.
     */
    public function max(): int
    {
        $value = $this->sendsThroughEnvSmtp()
            ? (int) config('warmup.rate_limit.max_emails', self::MAX_EMAILS)
            : (int) config('warmup.rate_limit.other_accounts.max_emails', self::MAX_EMAILS);

        return min($value > 0 ? $value : self::MAX_EMAILS, self::MAX_EMAILS_CEILING);
    }

    /**
     * The gap every send keeps from the previous one, in seconds.
     *
     * Null in config derives it from the window, so the two cannot be set into
     * a combination where the spacing alone would undercut the ceiling or the
     * ceiling would never be reached. 0 switches the spacing off (the window
     * still applies); a negative value is a typo and derives as for null.
     */
    public function minIntervalSeconds(): float
    {
        $configured = config('warmup.rate_limit.min_interval_seconds');

        if (is_numeric($configured) && (float) $configured >= 0) {
            return (float) $configured;
        }

        return $this->windowSeconds() / $this->max();
    }

    /**
     * Messages permitted per calendar day (UTC) for this account, or 0 when the
     * account has no daily ceiling.
     *
     * The .env SMTP mailbox always has one — a missing ceiling there is a
     * mailbox getting itself blocked, so 0 falls back to the default. Other
     * accounts default to NO ceiling: those providers police and bill their own
     * quotas, and a second ceiling invented here would stop a campaign the
     * operator has already paid for.
     */
    public function maxPerDay(): int
    {
        if (! $this->sendsThroughEnvSmtp()) {
            return max(0, (int) config('warmup.rate_limit.other_accounts.max_per_day', 0));
        }

        $value = (int) config('warmup.rate_limit.max_per_day', self::MAX_PER_DAY);

        return $value > 0 ? $value : self::MAX_PER_DAY;
    }

    /** Whether a day's total can refuse a send on this account at all. */
    public function hasDailyCeiling(): bool
    {
        return $this->maxPerDay() > 0;
    }

    /** How many of today's allowance this account has already spent. */
    public function usedToday(): int
    {
        try {
            return max(0, (int) $this->cache->get($this->dailyKey(), 0));
        } catch (Throwable $e) {
            // Fail OPEN, exactly as the window does: a cache that cannot be read
            // must not stop the mail. Logged, not silent.
            $this->warnOnceAboutLock($e->getMessage());

            return 0;
        }
    }

    /** Whether the day's allowance is gone. Diagnostics and pre-checks. */
    public function dayExhausted(): bool
    {
        return $this->hasDailyCeiling() && $this->usedToday() >= $this->maxPerDay();
    }

    /**
     * When sending may resume after the day's ceiling — just past midnight UTC.
     *
     * Half a minute into the new day rather than exactly on it, so a clock a
     * second behind the one that wrote the counter cannot wake a batch into the
     * same exhausted day and have it bounce straight back.
     */
    public function resumesAt(): Carbon
    {
        return Carbon::now()->addDay()->startOfDay()->addSeconds(30);
    }

    /** The key today's counter lives under. */
    public function dailyKey(): string
    {
        return $this->key . self::DAILY_KEY_SUFFIX . Carbon::now()->toDateString();
    }

    /** Length of the rolling window, in seconds. */
    public function windowSeconds(): int
    {
        $value = (int) config('warmup.rate_limit.window_seconds', self::WINDOW_SECONDS);

        return $value > 0 ? $value : self::WINDOW_SECONDS;
    }

    /**
     * Is the ceiling global, or only this process's?
     *
     * False means the configured cache store keeps its data inside this PHP
     * process (`array`), so a second worker would get its own window. Callers
     * that can run concurrently should say so in their logs rather than imply a
     * guarantee that does not hold.
     */
    public function isCentralised(): bool
    {
        return ! $this->cache->getStore() instanceof ArrayStore;
    }

    /**
     * Block until a slot is free, then take it.
     *
     * Returns the decision that granted the slot, so the caller can log the
     * window occupancy without asking a second question.
     *
     * `$onWait` is invoked before each wait with the refusing decision and the
     * seconds about to be slept — the caller owns the log line, because only it
     * knows which run and batch this is.
     *
     * @param  (callable(RateLimitDecision, float): void)|null  $onWait
     */
    public function acquire(?callable $onWait = null): RateLimitDecision
    {
        while (true) {
            $decision = $this->attempt();

            if ($decision->allowed) {
                return $decision;
            }

            // The DAY is what refused, and midnight is not a wait — it is a
            // re-queue. Handed back unallowed for the caller to act on; every
            // caller checks `allowed` before sending.
            if ($decision->dayExhausted) {
                return $decision;
            }

            // A refusal can never need longer than the window itself: the oldest
            // timestamp in it is at most `window` seconds old. Clamping means a
            // corrupt or clock-skewed entry delays one message rather than
            // parking a worker indefinitely.
            $wait = min($decision->waitSeconds, (float) $this->windowSeconds());
            $wait = max($wait, self::MIN_SLEEP_SECONDS);

            if ($onWait !== null) {
                $onWait($decision, $wait);
            }

            // Through the Sleep facade, not sleep()/usleep(), so tests fake it.
            Sleep::usleep((int) ceil($wait * 1_000_000));
        }
    }

    /**
     * Take a slot if the window and the day have room. Never blocks.
     *
     * An allowed decision has already recorded the send.
     *
     * `$force` records the send WITHOUT asking — see {@see record()}.
     */
    public function attempt(bool $force = false): RateLimitDecision
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            // No store this project supports lands here. If one ever does, a
            // slightly loose window beats refusing to send at all.
            return $this->decide($force);
        }

        $lock = $store->lock($this->key . ':lock', self::LOCK_SECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException) {
            $this->warnOnceAboutLock();

            return $this->decide($force);
        } catch (Throwable $e) {
            // An unreachable cache store must not stop a warmup run; the window
            // read below will fail open for the same reason.
            $this->warnOnceAboutLock($e->getMessage());

            return $this->decide($force);
        }

        try {
            return $this->decide($force);
        } finally {
            $this->release($lock);
        }
    }

    /**
     * Count a message that is being sent REGARDLESS of this limiter.
     *
     * Transactional mail — the admin "Send test" buttons, a password reset —
     * goes out through the same mailbox and is just as visible to the provider,
     * so it has to be in the totals or the ceiling is a ceiling on bulk only.
     * But it is sent while a person waits for the page to come back, so it can
     * neither queue behind a campaign nor be refused: one reset email that
     * never arrives costs more than one message of overshoot.
     *
     * So it RECORDS without asking. The effect on bulk is immediate and
     * self-correcting — the window and the day are that much fuller when the
     * next batch asks, and the batch is what waits.
     */
    public function record(): RateLimitDecision
    {
        return $this->attempt(force: true);
    }

    /**
     * Current occupancy, without taking a slot. Diagnostics only.
     */
    public function used(): int
    {
        return count($this->window((int) Carbon::now()->getPreciseTimestamp(3)));
    }

    /**
     * Drop the window. For tests and for an operator starting a run from clean.
     *
     * Deliberately does NOT clear the day's counter: the window is a pacing
     * device an operator may legitimately want to start fresh, while the day is
     * the provider's limit and clearing it would hand back an allowance that
     * was genuinely spent. {@see resetDay()} exists for tests, and says so.
     */
    public function reset(): void
    {
        try {
            $this->cache->forget($this->key);
        } catch (Throwable $e) {
            Log::warning('[Warmup] Could not reset the rate-limit window', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Drop today's counter. FOR TESTS, and for an operator who has genuinely
     * moved the mailbox to another provider mid-day.
     */
    public function resetDay(): void
    {
        try {
            $this->cache->forget($this->dailyKey());
        } catch (Throwable $e) {
            Log::warning('[Warmup] Could not reset the daily send counter', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Prune, count, and append if there is room.
     *
     * Must run under the lock — see the class docblock.
     */
    private function decide(bool $force = false): RateLimitDecision
    {
        $max = $this->max();
        $windowMs = $this->windowSeconds() * 1000;
        $nowMs = (int) Carbon::now()->getPreciseTimestamp(3);

        $timestamps = $this->window($nowMs);

        /*
         * THE DAY, FIRST — it is the hardest of the three limits and the only
         * one no amount of waiting inside this job can clear. Checked before
         * the spacing so a batch at the ceiling is told to come back tomorrow
         * rather than being asked to wait 15 seconds for a slot it then cannot
         * have either.
         *
         * `$force` skips every refusal: see record().
         */
        $dailyMax = $this->maxPerDay();
        $usedToday = $this->usedToday();

        // Still COUNTED when there is no ceiling — "how much has this account
        // sent today" is worth being able to answer for every provider — but
        // only the account that has one can be refused by it.
        if (! $force && $dailyMax > 0 && $usedToday >= $dailyMax) {
            return RateLimitDecision::dayExhausted(
                $usedToday,
                $dailyMax,
                (float) Carbon::now()->diffInSeconds($this->resumesAt(), absolute: true),
            );
        }

        if ($force) {
            $timestamps[] = $nowMs;
            $this->store($timestamps);
            $usedToday = $this->countDay();

            return RateLimitDecision::allowed(count($timestamps), $max, $usedToday, $dailyMax);
        }

        // The spacing rule: too soon after the newest send, whatever the window
        // holds. Checked first, because when it refuses the window may well have
        // room — the point is to spread the quota, not to spend it.
        $intervalMs = (int) round($this->minIntervalSeconds() * 1000);
        $newest = $timestamps === [] ? null : $timestamps[count($timestamps) - 1];

        if ($intervalMs > 0 && $newest !== null && $nowMs - $newest < $intervalMs) {
            return RateLimitDecision::refused(count($timestamps), $max, ($newest + $intervalMs - $nowMs) / 1000);
        }

        if (count($timestamps) < $max) {
            $timestamps[] = $nowMs;
            $this->store($timestamps);
            // Both counters move together, under this one lock. A send that is
            // in the window but not in the day would let a restart of the
            // worker spend the day twice over.
            $usedToday = $this->countDay();

            return RateLimitDecision::allowed(count($timestamps), $max, $usedToday, $dailyMax);
        }

        // Refused. The earliest free moment is when the oldest recorded send
        // leaves the window — the sliding-window rule, stated directly.
        $oldest = $timestamps[0];
        $waitMs = ($oldest + $windowMs) - $nowMs;

        return RateLimitDecision::refused(count($timestamps), $max, $waitMs / 1000);
    }

    /**
     * The send timestamps still inside the window, oldest first.
     *
     * @return list<int>  Milliseconds.
     */
    private function window(int $nowMs): array
    {
        $cutoff = $nowMs - ($this->windowSeconds() * 1000);

        try {
            $stored = $this->cache->get($this->key, []);
        } catch (Throwable $e) {
            // Fail OPEN deliberately. A warmup run that cannot read its window is
            // a warmup run that cannot send, and a stalled reputation build is a
            // worse outcome than one unthrottled minute. Logged, not silent.
            $this->warnOnceAboutLock($e->getMessage());

            return [];
        }

        if (! is_array($stored)) {
            return [];
        }

        $timestamps = [];

        foreach ($stored as $value) {
            if (! is_int($value) && ! is_float($value)) {
                continue;
            }

            $ms = (int) $value;

            // Also drops anything dated in the future, which a clock correction
            // on one app server could otherwise leave wedged in the window.
            if ($ms > $cutoff && $ms <= $nowMs) {
                $timestamps[] = $ms;
            }
        }

        sort($timestamps);

        return $timestamps;
    }

    /**
     * Add one to today's counter and return the new total.
     *
     * `add()` then `increment()` rather than a bare increment: on most stores
     * incrementing a key that does not exist yet creates it with NO expiry, and
     * a dateless counter would sit in Redis for good. add() seeds it with the
     * TTL and only wins when the key is absent, so exactly one caller sets the
     * lifetime and every other one increments.
     */
    private function countDay(): int
    {
        $ttl = $this->dailyTtlSeconds();

        try {
            if ($this->cache->add($this->dailyKey(), 1, $ttl)) {
                return 1;
            }

            return max(1, (int) $this->cache->increment($this->dailyKey()));
        } catch (Throwable $e) {
            // Same fail-open trade as the window: the day under-counts by one
            // and sending continues.
            $this->warnOnceAboutLock($e->getMessage());

            return 0;
        }
    }

    /** Seconds from now until the counter may be discarded. */
    private function dailyTtlSeconds(): int
    {
        $toMidnight = (int) Carbon::now()->diffInSeconds(Carbon::now()->endOfDay(), absolute: true);

        return $toMidnight + self::DAILY_TTL_SLACK_SECONDS;
    }

    /** @param list<int> $timestamps */
    private function store(array $timestamps): void
    {
        // One window past the newest entry: every timestamp is expired by then, so
        // an abandoned key disappears on its own rather than having to be cleaned
        // up. Never no-expiry — that would leave a dead window in Redis for good.
        $ttl = $this->windowSeconds() + 60;

        try {
            $this->cache->put($this->key, $timestamps, $ttl);
        } catch (Throwable $e) {
            // The slot is not recorded, so the window under-counts by one. Same
            // fail-open trade as window(): sending continues.
            $this->warnOnceAboutLock($e->getMessage());
        }
    }

    private function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            // The lock's own TTL frees it in at most LOCK_SECONDS.
            Log::warning('[Warmup] Could not release the rate-limit lock', ['error' => $e->getMessage()]);
        }
    }

    /**
     * One warning per process, not one per message.
     *
     * At ten messages a minute an unreachable cache would otherwise write a log
     * line every six seconds for the length of the run.
     */
    private function warnOnceAboutLock(?string $error = null): void
    {
        if (self::$lockWarningLogged) {
            return;
        }

        self::$lockWarningLogged = true;

        Log::warning('[Warmup] Rate-limit window is degraded; sending continues without a guaranteed ceiling', [
            'error' => $error,
        ]);
    }
}
