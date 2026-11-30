<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendPromotionBatchJob;
use App\Jobs\SendRegistrationPromotionJob;
use App\Jobs\SendVerificationPromotionJob;
use App\Mail\PostVerificationPromotionEmail;
use App\Mail\PromotionEmail;
use App\Models\EmailSchedule;
use App\Models\ForumUser;
use App\Models\Newsletter;
use App\Models\Site;
use App\Models\VerificationPromotionEmail;
use App\Services\Mail\PromotionMailerFactory;
use App\Services\Mail\WarmupRateLimiter;
use App\Services\PromotionEmailService;
use App\Support\Mail\SendingAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The post-verification and registration promotions are counted in the SAME
 * send-rate window as Schedule Setting.
 *
 * Both are one message per person, which is why they used to send unthrottled —
 * documented as deliberate, and wrong in aggregate: the sweep queues up to
 * `promotions.verification_dispatch_limit` (1,000) of them every minute through
 * the same mailbox a campaign uses, so a sweep running beside a schedule put far
 * more than WARMUP_EMAILS_PER_MINUTE into one minute. These tests pin the sum.
 *
 * They also pin what a refusal must NOT do: a person who could not be sent to
 * keeps their claim open, writes no history row, and consumes no slot — because
 * the sweep's one-send-per-person guarantee is enforced by that claim, and
 * burning it on a send that never happened would silently cost them the email.
 */
class PromotionSweepPacingTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow('2026-11-30 03:00:00');
        Sleep::fake(syncWithCarbon: true);

        [$this->site] = $this->siteWithKey();

        config([
            'warmup.rate_limit.max_emails'           => 8,
            'warmup.rate_limit.window_seconds'       => 60,
            'warmup.rate_limit.min_interval_seconds' => null,
            // One mailbox for the schedule, the sweeps and warmup, which is the
            // case that matters: all three resolve to the account `mailer:smtp`.
            'mail.admin_mailer'                      => 'smtp',
            'warmup.mailer'                          => 'smtp',
            // So the .env SendGrid branch RESOLVES in the account tests below:
            // an unresolvable transport returns early, before the rate gate,
            // and would make a "nothing sent" assertion pass for the wrong
            // reason.
            'mail.public_mailer'                     => 'sendgrid',
            'mail.mailers.sendgrid'                  => ['transport' => 'array', 'key' => 'SG.test-key'],
        ]);

        VerificationPromotionEmail::current()->update([
            'active'          => true,
            'delay_minutes'   => 5,
            'provider'        => EmailSchedule::PROVIDER_SMTP,
            'sendgrid_key_id' => null,
            'mailgun_key_id'  => null,
            'from_email'      => 'offers@example.test',
            'from_name'       => 'Offers',
        ]);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** The window the .env SMTP mailbox sends through. */
    private function smtpWindow(): WarmupRateLimiter
    {
        return app(WarmupRateLimiter::class)
            ->forAccount(SendingAccount::forProvider(EmailSchedule::PROVIDER_SMTP, null));
    }

    /** Occupy the whole window instantly, with the spacing rule out of the way. */
    private function fillWindow(?WarmupRateLimiter $limiter = null): void
    {
        config(['warmup.rate_limit.min_interval_seconds' => 0]);
        $limiter ??= $this->smtpWindow();

        foreach (range(1, 8) as $ignored) {
            $limiter->acquire();
        }

        $this->assertSame(8, $limiter->used(), 'the window must be full for this to prove anything');
    }

    /** A verified subscriber whose delay has elapsed. */
    private function subscriber(string $email): Newsletter
    {
        $newsletter = new Newsletter(['site_id' => $this->site->id, 'email' => $email, 'verified' => true]);
        $newsletter->save();

        // `verified_at` is not fillable — written the way the model intends.
        Newsletter::whereKey($newsletter->id)->update(['verified_at' => Carbon::now()->subMinutes(10)]);

        return $newsletter->refresh();
    }

    /** A verified, consenting member whose delay has elapsed. */
    private function member(string $email): ForumUser
    {
        $member = ForumUser::create([
            'site_id'      => $this->site->id,
            'display_name' => 'Member',
            'email'        => $email,
            'password'     => bcrypt('secret'),
        ]);

        // `status` and `slug` are deliberately not fillable.
        $member->forceFill([
            'slug'                 => 'member-' . md5($email),
            'status'               => ForumUser::STATUS_ACTIVE,
            'email_verified_at'    => Carbon::now()->subMinutes(10),
            'marketing_consent_at' => Carbon::now()->subMinutes(10),
        ])->save();

        return $member->refresh();
    }

    // ── The sum across streams ───────────────────────────────────────────────

    public function test_a_schedule_batch_leaves_no_slot_for_the_sweep_in_the_same_minute(): void
    {
        $emails = [];

        foreach (range(1, 8) as $i) {
            $emails[] = $this->subscriber("campaign{$i}@example.test")->email;
        }

        $waiting = $this->subscriber('sweep@example.test');

        // A campaign spends the minute: 8 messages, 7.5 s apart.
        (new SendPromotionBatchJob($this->site->id, $emails))
            ->handle(app(PromotionEmailService::class), app(PromotionMailerFactory::class));

        Mail::assertSent(PromotionEmail::class, 8);

        SendVerificationPromotionJob::dispatchSync($waiting->id);

        // Nine would be the bug. The sweep's message waits for the next window.
        Mail::assertNotSent(PostVerificationPromotionEmail::class);
        $this->assertNull(
            $waiting->refresh()->verification_promotion_sent_at,
            'a deferred subscriber must keep their claim, or the sweep never offers them again',
        );
    }

    public function test_the_two_sweeps_together_never_exceed_one_minutes_quota(): void
    {
        // Twelve people, every one of them eligible, all offered once a second
        // for a minute — the shape of a sweep running every minute beside a
        // campaign on the same mailbox.
        $subscribers = [];
        $members = [];

        foreach (range(1, 6) as $i) {
            $subscribers[] = $this->subscriber("s{$i}@example.test");
            $members[] = $this->member("m{$i}@example.test");
        }

        foreach (range(1, 60) as $ignored) {
            foreach ($subscribers as $subscriber) {
                SendVerificationPromotionJob::dispatchSync($subscriber->id);
            }

            foreach ($members as $member) {
                SendRegistrationPromotionJob::dispatchSync($member->id);
            }

            $this->travel(1)->seconds();
        }

        // 8 a minute, 7.5 s apart: t=0, 8, 16, 24, 32, 40, 48, 56. Twelve people
        // were offered 60 times each; eight messages left.
        Mail::assertSent(PostVerificationPromotionEmail::class, 8);

        // And a claim was taken ONLY where a message actually went out — the
        // four who missed out are still eligible for the next minute's quota.
        $claimed = Newsletter::whereNotNull('verification_promotion_sent_at')->count()
            + ForumUser::whereNotNull('verification_promotion_sent_at')->count();
        $this->assertSame(8, $claimed, 'a claim must cost a message, and a deferral must cost nothing');
    }

    // ── A refusal costs the recipient nothing ────────────────────────────────

    public function test_a_subscriber_refused_a_slot_is_sent_to_once_the_window_frees(): void
    {
        $this->fillWindow();
        $newsletter = $this->subscriber('later@example.test');

        SendVerificationPromotionJob::dispatchSync($newsletter->id);

        Mail::assertNothingSent();
        $this->assertSame(8, $this->smtpWindow()->used(), 'a refused attempt must not consume a slot');
        $this->assertNull($newsletter->refresh()->verification_promotion_sent_at);
        $this->assertDatabaseCount('verification_promotion_sends', 0);

        // The next sweep, a minute later, finds the window empty.
        $this->travel(61)->seconds();
        SendVerificationPromotionJob::dispatchSync($newsletter->id);

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
        $this->assertNotNull($newsletter->refresh()->verification_promotion_sent_at);
    }

    public function test_a_member_refused_a_slot_is_sent_to_once_the_window_frees(): void
    {
        $this->fillWindow();
        $member = $this->member('member-later@example.test');

        SendRegistrationPromotionJob::dispatchSync($member->id);

        Mail::assertNothingSent();
        $this->assertSame(8, $this->smtpWindow()->used(), 'a refused attempt must not consume a slot');
        $this->assertNull($member->refresh()->verification_promotion_sent_at);

        $this->travel(61)->seconds();
        SendRegistrationPromotionJob::dispatchSync($member->id);

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
        $this->assertNotNull($member->refresh()->verification_promotion_sent_at);
    }

    // ── One window per account, not one globally ─────────────────────────────

    public function test_a_busy_sendgrid_key_does_not_hold_up_an_smtp_sweep(): void
    {
        // The sweep is counted on the transport IT is configured with. A
        // campaign saturating another account is not this mailbox's problem —
        // and a global window would have made it one.
        $this->fillWindow(
            app(WarmupRateLimiter::class)
                ->forAccount(SendingAccount::forProvider(EmailSchedule::PROVIDER_SENDGRID_ENV, null)),
        );

        $newsletter = $this->subscriber('unaffected@example.test');

        SendVerificationPromotionJob::dispatchSync($newsletter->id);

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
    }

    public function test_the_sweep_is_counted_on_its_own_configured_account(): void
    {
        // The mirror of the test above: switch the feature to the .env SendGrid
        // key and the saturated window is now the one that stops it.
        VerificationPromotionEmail::current()->update(['provider' => EmailSchedule::PROVIDER_SENDGRID_ENV]);
        config(['mail.mailers.sendgrid' => ['transport' => 'array', 'key' => 'SG.test-key']]);

        $this->fillWindow(
            app(WarmupRateLimiter::class)
                ->forAccount(SendingAccount::forProvider(EmailSchedule::PROVIDER_SENDGRID_ENV, null)),
        );

        $newsletter = $this->subscriber('held@example.test');

        SendVerificationPromotionJob::dispatchSync($newsletter->id);

        Mail::assertNothingSent();
        $this->assertNull($newsletter->refresh()->verification_promotion_sent_at);

        // Proof that the transport itself was fine and the WINDOW held it back:
        // the same job sends as soon as that account has room.
        $this->travel(61)->seconds();
        SendVerificationPromotionJob::dispatchSync($newsletter->id);

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
    }
}
