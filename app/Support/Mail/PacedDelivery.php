<?php

declare(strict_types=1);

namespace App\Support\Mail;

use App\Exceptions\DailySendQuotaReached;
use App\Services\Mail\WarmupRateLimiter;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How a BULK batch puts messages on the wire — the way a campaign platform such
 * as Brevo does, and the way warmup already did:
 *
 *  1. THROTTLED PER ACCOUNT. Every attempt first takes a slot in its sending
 *     account's rolling window: at most WARMUP_EMAILS_PER_MINUTE in any 60
 *     seconds, evenly spaced, counted across every worker
 *     ({@see WarmupRateLimiter}). A skipped address takes no slot.
 *  2. SOFT FAILURES RETRIED ONCE. A 4xx reply or a dropped connection
 *     reconnects the transport and tries again after a fresh slot — a soft
 *     bounce. A 5xx, or a second failure, is final and goes back to the caller.
 *  3. A TIME BUDGET, NOT A KILLED JOB. Throttled, a batch takes minutes, longer
 *     than its job may run. {@see budgetSpent()} says when to stop, and the
 *     caller hands the addresses it did not reach to a new job of the same
 *     batch. Every invocation attempts at least one send, so a batch always
 *     advances.
 *  4. A DAY'S CEILING, DEFERRED NOT FAILED. When the account has spent its
 *     daily allowance, {@see send()} throws {@see DailySendQuotaReached}
 *     WITHOUT attempting anything, and {@see resumeAt()} says when the rest
 *     should be tried. The caller re-queues with that delay.
 *
 * THE BUDGET'S RESERVE IS SIZED AGAINST THE WORST CASE, not a guess. After the
 * last `budgetSpent()` check returns false, one call to send() can still cost a
 * full window waiting for its slot, a whole SMTP timeout on the attempt, a
 * second window waiting for the retry's slot and a second SMTP timeout — and if
 * the reserve does not cover all four, the job is killed by its own timeout
 * mid-send and retried, which re-sends everything it had already delivered on
 * every path without a database-level duplicate guard. That is the one failure
 * this class exists to prevent, so the reserve is computed from the window and
 * the transport's own timeout rather than being a constant that silently stops
 * covering them. See reserveSeconds().
 *
 * One instance per batch invocation. Transactional mail (verify, forum,
 * tests) never comes through here: it must arrive while someone is waiting, so
 * it only COUNTS against the limits ({@see WarmupRateLimiter::record()}).
 */
final class PacedDelivery
{
    /** Held back on top of the measured worst case: the last flush and the re-queue. */
    private const int BUDGET_MARGIN_SECONDS = 20;

    /** Assumed transport timeout when the mailer does not state one. PHP's own socket default. */
    private const int ASSUMED_SMTP_TIMEOUT_SECONDS = 60;

    private readonly float $budgetSeconds;

    private readonly int $startedAtMs;

    private int $attempts = 0;

    /** Set once the day's allowance is gone, so the caller can ask without a second cache read. */
    private bool $dayExhausted = false;

    /**
     * @param  string  $label  Prefix for the log lines, e.g. "[Schedule]".
     */
    public function __construct(
        private readonly WarmupRateLimiter $limiter,
        int $jobTimeoutSeconds,
        private readonly string $label,
    ) {
        $reserve = $this->reserveSeconds();
        // At least one second, so a nonsensically small timeout still sends the
        // one address every invocation is guaranteed to attempt.
        $this->budgetSeconds = max((float) $jobTimeoutSeconds - $reserve, 1.0);
        // The limiter's clock, so faking time in a test moves both together.
        $this->startedAtMs = (int) Carbon::now()->getPreciseTimestamp(3);
    }

    /** A pacer on the account's own window. */
    public static function forAccount(string $account, int $jobTimeoutSeconds, string $label): self
    {
        return new self(app(WarmupRateLimiter::class)->forAccount($account), $jobTimeoutSeconds, $label);
    }

    /**
     * Seconds held back from the job timeout for the tail of one send.
     *
     * Two windows and two transport timeouts, because send() may wait for a
     * slot, attempt, wait for a second slot and attempt again — plus a margin
     * for the final history flush and the re-queue. Derived, not configured:
     * lowering the send rate lengthens the waits, and a constant written when
     * the rate was 8 a minute would quietly stop covering them at 4.
     */
    private function reserveSeconds(): int
    {
        $smtpTimeout = (int) (config('mail.mailers.smtp.timeout') ?: self::ASSUMED_SMTP_TIMEOUT_SECONDS);

        return (2 * $this->limiter->windowSeconds())
            + (2 * max($smtpTimeout, 1))
            + self::BUDGET_MARGIN_SECONDS;
    }

    /**
     * Whether this invocation should stop and re-queue the rest. Never true
     * before the first attempt, so a batch can never hand itself back forever.
     */
    public function budgetSpent(): bool
    {
        if ($this->attempts === 0) {
            return false;
        }

        $elapsed = ((int) Carbon::now()->getPreciseTimestamp(3) - $this->startedAtMs) / 1000;

        return $elapsed >= $this->budgetSeconds;
    }

    /**
     * Has the day's allowance run out? True only after a refusal, so it costs
     * nothing on the common path.
     */
    public function dayExhausted(): bool
    {
        return $this->dayExhausted;
    }

    /**
     * True while the account may still send today — the pre-check a send loop
     * makes before it claims anything for an address.
     *
     * REMEMBERS A NO. The flag it sets is what tells the caller to re-queue the
     * remainder for TOMORROW rather than at once; without it a batch stopped by
     * this check would hand itself straight back to the queue, be picked up
     * immediately, find the day just as full and hand itself back again — a hot
     * loop against Redis until midnight.
     */
    public function dayHasRoom(): bool
    {
        if ($this->dayExhausted) {
            return false;
        }

        if ($this->limiter->dayExhausted()) {
            $this->dayExhausted = true;

            Log::info($this->label . ' Daily send quota reached; the rest is deferred to tomorrow.', [
                'daily'       => $this->limiter->usedToday() . '/' . $this->limiter->maxPerDay(),
                'account_key' => $this->limiter->key(),
                'resume_at'   => $this->resumeAt()->toDateTimeString(),
            ]);

            return false;
        }

        return true;
    }

    /** When deferred addresses should be tried again, after the day's ceiling. */
    public function resumeAt(): Carbon
    {
        return $this->limiter->resumesAt();
    }

    /**
     * Send one message under the account's rate, retrying once if the failure
     * is temporary. Throws the final failure for the caller to record.
     *
     * Throws {@see DailySendQuotaReached} BEFORE attempting anything when the
     * day is spent — the caller re-queues, it does not record a failure.
     */
    public function send(Mailer $mailer, string $email, Mailable $mailable): void
    {
        $this->acquire();
        $this->attempts++;

        try {
            $mailer->to($email)->send($mailable);

            return;
        } catch (Throwable $e) {
            if (! self::isTemporaryFailure($e)) {
                throw $e;
            }

            Log::info($this->label . ' Temporary send failure; retrying once.', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }

        self::resetTransport($mailer);
        $this->acquire();
        $mailer->to($email)->send($mailable);
    }

    /** Messages attempted by this invocation. */
    public function attempts(): int
    {
        return $this->attempts;
    }

    /** "8 per 60s", for the batch summary line. */
    public function rate(): string
    {
        return $this->limiter->max() . ' per ' . $this->limiter->windowSeconds() . 's';
    }

    private function acquire(): void
    {
        $decision = $this->limiter->acquire(function ($refused, float $wait): void {
            // Debug: at the configured rate a run waits every few seconds, and
            // the per-batch summary is what an operator reads.
            Log::debug($this->label . ' Rate limit reached. Waiting ' . round($wait, 1) . ' seconds.', [
                'rate_window' => $refused->occupancy(),
                'account_key' => $this->limiter->key(),
            ]);
        });

        // acquire() only ever returns unallowed for the DAY — a minute's
        // refusal it waits out itself.
        if (! $decision->allowed) {
            $this->dayExhausted = true;

            Log::info($this->label . ' Daily send quota reached; the rest is deferred to tomorrow.', [
                'daily'       => $decision->dailyOccupancy(),
                'account_key' => $this->limiter->key(),
                'resume_at'   => $this->resumeAt()->toDateTimeString(),
            ]);

            throw DailySendQuotaReached::at($decision->usedToday, $decision->dailyLimit, $this->resumeAt());
        }
    }

    /**
     * Whether a send failure is worth one retry: a 4xx SMTP reply or a
     * connection-level error. 5xx replies are permanent and never retried.
     */
    public static function isTemporaryFailure(Throwable $e): bool
    {
        $message = $e->getMessage();
        $code = $e->getCode();

        if (is_int($code) && $code >= 400 && $code < 500) {
            return true;
        }

        if (preg_match('/\b4[0-9]{2}[ -]|code "4[0-9]{2}"/', $message) === 1 && preg_match('/\b5[0-9]{2}[ -]|code "5[0-9]{2}"/', $message) !== 1) {
            return true;
        }

        return preg_match('/connection (could not be established|reset|refused|timed out)|timed out|broken pipe|unable to (connect|write)/i', $message) === 1;
    }

    /** Drop the transport session so the retry opens a fresh one. Best effort. */
    public static function resetTransport(Mailer $mailer): void
    {
        try {
            if (method_exists($mailer, 'getSymfonyTransport')) {
                $transport = $mailer->getSymfonyTransport();

                if (method_exists($transport, 'stop')) {
                    $transport->stop();
                }
            }
        } catch (Throwable) {
            // A transport that cannot be stopped is already disconnected.
        }
    }
}
