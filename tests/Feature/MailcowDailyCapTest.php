<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendWarmupBatchJob;
use App\Models\Site;
use App\Models\WarmupEmail;
use App\Models\WarmupSend;
use App\Models\WarmupSendRecipient;
use App\Models\EmailSchedule;
use App\Models\VerificationPromotionEmail;
use App\Services\Mail\EmailTemplateCatalog;
use App\Services\Mail\WarmupMailResolver;
use App\Services\Mail\WarmupRateLimiter;
use App\Support\Mail\SendingAccount;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The mailcow limits: 4 messages a minute AND 5,000 a day, in total.
 *
 * The rolling window ({@see WarmupRateLimitTest}) answers the minute. This file
 * is about the day, and about the three things the day's ceiling must not do:
 * fail a job, drop an address, or re-send one.
 *
 * NO REAL EMAIL LEAVES THIS FILE — Mail::fake() throughout.
 *
 * TIME IS FAKE AND EXACT. `Sleep::fake(syncWithCarbon: true)` advances
 * `Carbon::now()` by each wait instead of sleeping, and both the window and the
 * day counter read that same clock — so "the next day" is a real rollover of
 * the production code path, not a stubbed one.
 *
 * THE RATE IS 4 HERE, not the ceiling of 8: this is the configured production
 * value, and testing at it is what proves the derived spacing (15 s) and the
 * daily arithmetic hold at the number the operator actually set.
 */
class MailcowDailyCapTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    /** WARMUP_EMAILS_PER_MINUTE in production. */
    private const int PER_MINUTE = 4;

    private const int WINDOW = 60;

    /** Small enough to reach inside one test; the arithmetic is the same at 5,000. */
    private const int PER_DAY = 10;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 09:00:00');
        Sleep::fake(syncWithCarbon: true);

        config()->set('warmup.rate_limit.max_emails', self::PER_MINUTE);
        config()->set('warmup.rate_limit.window_seconds', self::WINDOW);
        config()->set('warmup.rate_limit.max_per_day', self::PER_DAY);

        // The time budget is NOT what these tests are about: left at its
        // production value a batch would stop for the clock long before the
        // day's ceiling, and the assertions would be measuring the wrong limit.
        config()->set('warmup.send_timeout', 86_400);


        /*
         * THE .ENV SMTP MAILBOX IS WHAT THIS FILE IS ABOUT, SO SAY SO.
         *
         * Tests\TestCase rewrites EVERY configured transport to `array` so a
         * test can never hand mail to a live relay, and its own comment says a
         * test needing a specific transport registers one after setUp(). This
         * file is that case, and it is not cosmetic:
         * WarmupRateLimiter::sendsThroughEnvSmtp() decides which pair of limits
         * applies by reading `mail.mailers.<x>.transport`, so with the rewrite
         * in place every assertion here was silently measuring the
         * OTHER-ACCOUNTS limits (OTHER_ACCOUNTS_PER_MINUTE, default 8) instead
         * of the warmup mailbox's own — which is why a file configured for 4 a
         * minute reported 8.
         *
         * Nothing can be delivered by naming the transport: TestCase has
         * already pointed it at 127.0.0.1:1025 with no credentials, and every
         * test here runs under Mail::fake().
         */
        config()->set('mail.mailers.' . config('warmup.mailer', 'smtp') . '.transport', 'smtp');

        Cache::flush();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function seedAddresses(int $count): array
    {
        $rows = [];
        $emails = [];
        $now = Carbon::now();

        for ($i = 1; $i <= $count; $i++) {
            $email = "seed{$i}@example.com";
            $emails[] = $email;
            $rows[] = ['email' => $email, 'created_at' => $now, 'updated_at' => $now];
        }

        WarmupEmail::insert($rows);

        return $emails;
    }

    private function warmupRun(Site $site): WarmupSend
    {
        return WarmupSend::create([
            'site_id'         => $site->id,
            'user_id'         => null,
            'template'        => EmailTemplateCatalog::TYPE_PROMOTION,
            'requested_count' => null,
            'cooldown_days'   => null,
        ]);
    }

    /**
     * Run one batch through the real job, as a worker would.
     *
     * `$attempt` drives what the job sees from the queue: 2 is a RETRY of a
     * payload a dead worker left part-finished, which is the only state the
     * idempotency guard looks at.
     *
     * @param  list<string>  $emails
     */
    private function batch(array $emails, Site $site, WarmupSend $send, int $attempt = 1): SendWarmupBatchJob
    {
        $job = new SendWarmupBatchJob($emails, $site->id, EmailTemplateCatalog::TYPE_PROMOTION, $send->id);

        if ($attempt > 1) {
            $queueJob = Mockery::mock(QueueJobContract::class)->shouldIgnoreMissing();
            $queueJob->shouldReceive('attempts')->andReturn($attempt);
            $job->setJob($queueJob);
        }

        $job->handle(app(WarmupMailResolver::class), app(WarmupRateLimiter::class));

        return $job;
    }

    private function limiter(): WarmupRateLimiter
    {
        return app(WarmupRateLimiter::class);
    }

    // ── 1. The per-minute limit, at the configured 4 ─────────────────────────

    public function test_four_a_minute_is_the_ceiling_in_any_rolling_window(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(self::PER_DAY);
        $send = $this->warmupRun($site);

        $this->batch($emails, $site, $send);

        $times = WarmupSendRecipient::query()
            ->orderBy('sent_at')->orderBy('id')
            ->pluck('sent_at')
            ->map(static fn (Carbon $at): int => $at->getTimestamp())
            ->all();

        $this->assertCount(self::PER_DAY, $times, 'every address was attempted');

        // Slide a 60s window over every attempt: no position may hold a fifth.
        foreach ($times as $start) {
            $inWindow = count(array_filter($times, static fn (int $at): bool => $at >= $start && $at < $start + self::WINDOW));

            $this->assertLessThanOrEqual(
                self::PER_MINUTE,
                $inWindow,
                'a 60s window starting at ' . Carbon::createFromTimestamp($start)->toTimeString() . " holds {$inWindow} sends",
            );
        }
    }

    public function test_the_spacing_at_four_a_minute_is_fifteen_seconds(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $send = $this->warmupRun($site);

        /*
         * SPACING IS OFF FOR THE WHOLE SUITE and this is the one test here
         * that measures it: phpunit.xml pins WARMUP_MIN_INTERVAL_SECONDS=0 so
         * the other 2,200 tests do not pay a 7.5-second gap per message, and
         * `null` is what the production .env leaves it at — "derive it from
         * the window". WarmupRateLimitTest does exactly the same thing for the
         * same reason.
         */
        config()->set('warmup.rate_limit.min_interval_seconds', null);

        $this->batch($this->seedAddresses(4), $site, $send);

        $times = WarmupSendRecipient::query()->orderBy('id')->pluck('sent_at')
            ->map(static fn (Carbon $at): int => $at->getTimestamp())->all();

        // window / max, derived — not configured separately, so lowering the
        // rate widens the gap on its own.
        for ($i = 1; $i < count($times); $i++) {
            $this->assertGreaterThanOrEqual(
                15,
                $times[$i] - $times[$i - 1],
                'sends are spaced by window/max, so 4 a minute is one every 15 seconds',
            );
        }
    }

    // ── 2. The daily cap ─────────────────────────────────────────────────────

    public function test_the_day_stops_at_exactly_the_configured_total(): void
    {
        Mail::fake();
        Queue::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(self::PER_DAY + 5);
        $send = $this->warmupRun($site);

        $this->batch($emails, $site, $send);

        $this->assertSame(
            self::PER_DAY,
            WarmupSendRecipient::count(),
            'the day holds exactly its allowance — not one more, and the rest were not attempted',
        );
        $this->assertSame(self::PER_DAY, $this->limiter()->usedToday());
        $this->assertTrue($this->limiter()->dayExhausted());
    }

    public function test_the_addresses_over_the_cap_are_deferred_not_failed(): void
    {
        Mail::fake();
        Queue::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(self::PER_DAY + 5);
        $send = $this->warmupRun($site);

        $this->batch($emails, $site, $send);

        // Nothing was recorded as failed: a message nobody attempted is not a
        // failure, and a failed row would put an error on an untried address.
        $this->assertSame(
            0,
            WarmupSendRecipient::query()->where('status', WarmupSendRecipient::STATUS_FAILED)->count(),
        );

        Queue::assertPushed(SendWarmupBatchJob::class, function (SendWarmupBatchJob $job): bool {
            return count($job->emails) === 5;
        });
    }

    public function test_the_deferred_batch_is_queued_for_after_midnight(): void
    {
        Mail::fake();
        Queue::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $send = $this->warmupRun($site);

        $this->batch($this->seedAddresses(self::PER_DAY + 2), $site, $send);

        Queue::assertPushed(SendWarmupBatchJob::class, function (SendWarmupBatchJob $job): bool {
            // Delayed, and into the NEXT day — not re-queued at once, which
            // would spin the worker against an exhausted counter until midnight.
            return $job->delay instanceof Carbon
                && $job->delay->greaterThan(Carbon::now()->endOfDay())
                && $job->delay->lessThan(Carbon::now()->addDay()->startOfDay()->addMinutes(5));
        });
    }

    // ── 3. The rollover ──────────────────────────────────────────────────────

    public function test_the_next_day_sends_the_remainder(): void
    {
        Mail::fake();
        /*
         * Queue::fake() IS LOAD-BEARING HERE, not tidiness.
         *
         * The suite runs the `sync` connection, where a DELAYED dispatch is
         * executed immediately rather than delayed. The first batch exhausts
         * the day and defers its remainder as exactly such a dispatch, so
         * without this the deferred job runs inside the dispatch that created
         * it, exhausts the day again, defers again — and the test dies of a
         * stack overflow rather than an assertion. Its sibling
         * `test_the_addresses_over_the_cap_are_deferred_not_failed` fakes the
         * queue for the same reason.
         *
         * The remainder is then run by hand below, which is what this test is
         * actually about: the same addresses, after the date has rolled.
         */
        Queue::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(self::PER_DAY + 4);
        $send = $this->warmupRun($site);

        $this->batch($emails, $site, $send);
        $this->assertSame(self::PER_DAY, WarmupSendRecipient::count());

        // The deferred addresses, run after the date rolls — which is what the
        // delayed job does when the worker picks it up.
        $remaining = array_slice($emails, self::PER_DAY);
        Carbon::setTestNow(Carbon::parse('2026-12-25 00:00:30'));

        $this->batch($remaining, $site, $send);

        $this->assertSame(
            self::PER_DAY + 4,
            WarmupSendRecipient::count(),
            'the remainder went out on the new day, with nothing dropped and nothing duplicated',
        );
        $this->assertSame(4, $this->limiter()->usedToday(), 'the new day starts from zero, not from yesterday');
    }

    public function test_yesterdays_counter_does_not_restrict_today(): void
    {
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $limiter = $this->limiter();

        // Spend the whole of today.
        for ($i = 0; $i < self::PER_DAY; $i++) {
            $limiter->record();
        }
        $this->assertTrue($limiter->dayExhausted());
        $yesterdayKey = $limiter->dailyKey();

        Carbon::setTestNow(Carbon::parse('2026-12-25 00:00:30'));

        $this->assertFalse($limiter->dayExhausted(), 'a new date is a new allowance');
        $this->assertSame(0, $limiter->usedToday());
        $this->assertNotSame($yesterdayKey, $limiter->dailyKey(), 'the counter is keyed by date');
    }

    // ── 4. No duplicates when a dead batch is retried ────────────────────────

    public function test_a_retry_does_not_re_send_what_the_first_attempt_delivered(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(3);
        $send = $this->warmupRun($site);

        $this->batch($emails, $site, $send);
        $this->assertSame(3, WarmupSendRecipient::count());

        // The worker died and the queue handed the SAME payload back.
        $this->batch($emails, $site, $send, attempt: 2);

        $this->assertSame(
            3,
            WarmupSendRecipient::count(),
            'the retry recognised the run history and sent nothing a second time',
        );
        Mail::assertSentCount(3);
    }

    public function test_a_retry_still_sends_the_addresses_the_first_attempt_never_reached(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(4);
        $send = $this->warmupRun($site);

        // A first attempt that only got through two of the four before dying.
        $this->batch(array_slice($emails, 0, 2), $site, $send);
        $this->assertSame(2, WarmupSendRecipient::count());

        // The retry carries the whole payload, as the queue would.
        $this->batch($emails, $site, $send, attempt: 2);

        $this->assertSame(4, WarmupSendRecipient::count(), 'the two unreached addresses still went out');
        Mail::assertSentCount(4);
    }

    public function test_a_first_attempt_reads_no_history(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);
        $emails = $this->seedAddresses(2);
        $send = $this->warmupRun($site);

        // A run recorded against the SAME addresses by an earlier run must not
        // suppress a new one: the guard is scoped to this job's own run id and
        // only consulted on a retry.
        $earlier = $this->warmupRun($site);
        $this->batch($emails, $site, $earlier);
        $this->assertSame(2, WarmupSendRecipient::count());

        $this->batch($emails, $site, $send);

        $this->assertSame(4, WarmupSendRecipient::count(), 'a different run mails the same seed addresses again');
    }

    // ── 5. Transactional mail counts, but never waits ────────────────────────

    public function test_a_transactional_send_counts_against_the_day(): void
    {
        $limiter = $this->limiter();

        $before = $limiter->usedToday();
        $limiter->record();

        $this->assertSame($before + 1, $limiter->usedToday(), 'a test or reset email is in the totals');
    }

    public function test_a_transactional_send_is_never_refused(): void
    {
        $limiter = $this->limiter();

        // Spend the day completely.
        for ($i = 0; $i < self::PER_DAY; $i++) {
            $limiter->record();
        }

        $this->assertTrue($limiter->dayExhausted());
        $this->assertFalse($limiter->attempt()->allowed, 'bulk is refused at the ceiling');

        // The admin pressing "Send test", or an admin locked out of the panel,
        // is not made to wait for midnight.
        $decision = $limiter->record();

        $this->assertTrue($decision->allowed, 'transactional mail is recorded, never refused');
        $this->assertSame(self::PER_DAY + 1, $limiter->usedToday(), 'and the overshoot is visible in the total');
    }

    public function test_a_transactional_send_is_not_paced_by_the_minute_either(): void
    {
        $limiter = $this->limiter();

        // Fill the minute's window.
        for ($i = 0; $i < self::PER_MINUTE; $i++) {
            $this->assertTrue($limiter->record()->allowed);
        }

        $this->assertFalse($limiter->attempt()->allowed, 'the window is full for bulk');
        $this->assertTrue($limiter->record()->allowed, 'but a person waiting on a page is not held behind it');
    }

    // ── 6. One mailbox is one quota ──────────────────────────────────────────

    public function test_warmup_and_an_smtp_schedule_share_one_counter(): void
    {
        config()->set('warmup.mailer', 'smtp');
        config()->set('mail.admin_mailer', 'smtp');

        $warmup = WarmupRateLimiter::keyForAccount(WarmupRateLimiter::warmupAccount());
        $schedule = WarmupRateLimiter::keyForAccount(SendingAccount::forProvider('smtp', null));

        $this->assertSame(WarmupRateLimiter::WINDOW_KEY, $warmup);
        $this->assertSame($warmup, $schedule, 'one mailbox, one window, one day counter');
    }

    public function test_a_send_test_counts_against_the_same_window_as_bulk(): void
    {
        config()->set('warmup.mailer', 'smtp');
        config()->set('mail.admin_test_mailer', 'smtp');

        $this->assertSame(
            WarmupRateLimiter::WINDOW_KEY,
            WarmupRateLimiter::keyForAccount(SendingAccount::forMailer((string) config('mail.admin_test_mailer'))),
        );
    }

    public function test_a_stored_smtp_server_on_the_same_host_is_not_a_second_quota(): void
    {
        config()->set('mail.mailers.smtp.host', 'mail.example-operator.com');

        $this->assertTrue(SendingAccount::isEnvSmtpHost('MAIL.Example-Operator.com'), 'host match ignores case');
        $this->assertFalse(SendingAccount::isEnvSmtpHost('smtp.elsewhere.net'));
    }

    // ── 7. The limits belong to the mailbox, not to the platform ────────────

    public function test_the_env_sendgrid_account_is_not_bound_by_the_smtp_mailboxs_limits(): void
    {
        $mailcow = app(WarmupRateLimiter::class)
            ->forAccount(SendingAccount::forProvider(EmailSchedule::PROVIDER_SMTP, null));
        $sendgrid = app(WarmupRateLimiter::class)
            ->forAccount(SendingAccount::forProvider(EmailSchedule::PROVIDER_SENDGRID_ENV, null));

        $this->assertTrue($mailcow->sendsThroughEnvSmtp());
        $this->assertFalse($sendgrid->sendsThroughEnvSmtp());

        // The hosting provider's rate applies to the hosting provider's mailbox.
        $this->assertSame(self::PER_MINUTE, $mailcow->max());
        $this->assertSame(
            (int) config('warmup.rate_limit.other_accounts.max_emails'),
            $sendgrid->max(),
            'lowering the SMTP mailbox to 4 a minute must not halve the SendGrid campaigns with it',
        );

        $this->assertTrue($mailcow->hasDailyCeiling());
        $this->assertFalse($sendgrid->hasDailyCeiling(), 'SendGrid polices and bills its own daily quota');
    }

    public function test_the_sendgrid_account_keeps_sending_when_the_smtp_mailbox_is_spent(): void
    {
        $sendgrid = app(WarmupRateLimiter::class)
            ->forAccount(SendingAccount::forProvider(EmailSchedule::PROVIDER_SENDGRID_ENV, null));

        // Spend the SMTP mailbox's entire day.
        $mailcow = $this->limiter();
        for ($i = 0; $i < self::PER_DAY; $i++) {
            $mailcow->record();
        }
        $this->assertTrue($mailcow->dayExhausted());

        // The Bonus Template and post-verification campaigns are unaffected:
        // they are a different account on a different provider.
        for ($i = 0; $i < self::PER_DAY + 5; $i++) {
            $this->assertTrue($sendgrid->acquire()->allowed, 'the SendGrid stream is not stopped by mailcow\'s day');
        }
        $this->assertFalse($sendgrid->dayExhausted());
    }

    public function test_a_stored_smtp_server_on_another_host_has_its_own_allowance(): void
    {
        config()->set('mail.mailers.smtp.host', 'mail.example-operator.com');

        $elsewhere = app(WarmupRateLimiter::class)->forAccount('smtp-credential:7');

        $this->assertFalse($elsewhere->sendsThroughEnvSmtp(), 'another server is another provider\'s limit');
        $this->assertFalse($elsewhere->hasDailyCeiling());
    }

    // ── 8. Which stream goes through which credential ───────────────────────

    public function test_the_post_verification_offer_defaults_to_the_env_sendgrid_key(): void
    {
        // The requirement stated by the operator: this stream must NOT consume
        // the SMTP mailbox's allowance.
        $this->assertSame(
            EmailSchedule::PROVIDER_SENDGRID_ENV,
            VerificationPromotionEmail::defaults()['provider'] ?? null,
        );
        $this->assertContains(EmailSchedule::PROVIDER_SENDGRID_ENV, VerificationPromotionEmail::PROVIDERS);
    }

    public function test_the_env_sendgrid_provider_resolves_to_the_sendgrid_transport(): void
    {
        config()->set('mail.mailers.sendgrid.key', 'SG.test-key-not-real');

        $account = SendingAccount::forProvider(EmailSchedule::PROVIDER_SENDGRID_ENV, null);

        // Not a `mailer:` account at all, so it can never fold onto the SMTP
        // mailbox's window the way a same-host stored SMTP server does.
        $this->assertSame('sendgrid-env', $account);
        $this->assertNotSame(WarmupRateLimiter::WINDOW_KEY, WarmupRateLimiter::keyForAccount($account));
    }
}
