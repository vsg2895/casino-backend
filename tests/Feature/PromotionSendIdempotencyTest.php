<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\BonusTemplates\Jobs\SendBonusTemplateJob;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\BonusTemplates\Services\BonusSnapshot;
use App\Mail\PostVerificationPromotionEmail;
use App\Models\{Continent, Country, EmailSchedule, ForumUser, FreeSpinsType, Newsletter, Site, VerificationPromotionEmail, VerificationPromotionSend};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * SENDING: at most one email per address, per section, per delay.
 *
 * Phase 6 proved the RULE — which campaign a person gets — against no database
 * at all. This proves the SENDING, which is where the rule meets a cron that
 * runs late, two queue workers, a retry, an operator pausing one campaign and
 * starting another, and the same human being on two lists at once. Each of
 * those is a way to send the same person the same thing twice, and every one of
 * them has to collapse onto one constraint.
 *
 * The cases are the brief's own, run against BOTH sections because both are
 * driven by one selector and one idempotency rule:
 *
 *   LATE CRON              a sweep that misses its minute must still find
 *                          everybody — `due <= now`, never an exact match.
 *   RETRIES AND PARALLEL   the same job twice, and two sweeps in a row, send
 *                          once.
 *   SIBLINGS AT ONE DELAY  several campaigns share a delay; exactly one of them
 *                          ever reaches a given person, including after the
 *                          first is paused and another activated.
 *   A DELAY CHANGE         must not re-mail the people a campaign has already
 *                          reached.
 *   BOTH LISTS, ONE PERSON one email, carrying the SUBSCRIBER's free-spin data.
 *   THE OLD BACK CATALOGUE activating a campaign must not mail people whose
 *                          due time is already behind it.
 *
 * NO REAL EMAIL, NO REAL DATABASE — enforced by Tests\TestCase.
 */
class PromotionSendIdempotencyTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * THE CLOCK IS FROZEN BEFORE ANY FIXTURE IS BUILT.
         *
         * Activation stamps `activated_at = now`, and that timestamp is the
         * backfill floor every one of these tests is measured against. Built at
         * the real wall-clock and then travelled from, a fixed anchor would be
         * compared against a moving floor — which is how the sibling bonus suite
         * came to pass all morning and fail at 10:00 UTC.
         */
        $this->travelTo(Carbon::parse('2026-12-10 00:00:00'));

        [$this->site] = $this->siteWithKey(['slug' => 'brandsite', 'name' => 'Brand', 'domain' => 'brand.test']);

        // The transports both sections send through. Without them the jobs
        // record "transport unavailable" and send nothing, which is correct
        // behaviour and not what these tests are about.
        config(['mail.mailers.sendgrid.key' => 'test-key']);
        config()->set('mail.public_mailer', 'sendgrid');
        config()->set('mail.mailers.sendgrid', ['transport' => 'array', 'key' => 'SG.test-key']);
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $attrs */
    private function bonusTemplate(array $attrs = []): BonusTemplate
    {
        $template = BonusTemplate::create([
            'name'             => $attrs['name'] ?? 'Reload campaign',
            'site_id'          => $this->site->id,
            'casino_id'        => null,
            'bonus_id'         => null,
            'bonus_snapshot'   => BonusSnapshot::take(null),
            'subject'          => 'A bonus from {{site_name}}',
            'from_name'        => 'Brand',
            'from_email'       => 'offers@brand.test',
            'intro_text'       => 'Hello.',
            'audience'         => $attrs['audience'] ?? BonusTemplate::AUDIENCE_NEWSLETTER,
            'recipient_scope'  => BonusTemplate::SCOPE_ALL,
            'delay_days'       => $attrs['delay_days'] ?? 4,
            'include_existing' => $attrs['include_existing'] ?? true,
        ]);

        $template->forceFill([
            'default_country'      => $attrs['default_country'] ?? true,
            'for_free_spin_offer'  => $attrs['for_free_spin_offer'] ?? false,
            'all_free_spins_types' => $attrs['all_free_spins_types'] ?? false,
            'free_spins_type_id'   => $attrs['free_spins_type_id'] ?? null,
        ])->save();

        if (($attrs['activate'] ?? true) === true) {
            $template->activate();
        }

        return $template->refresh();
    }

    /** @param  array<string, mixed>  $attrs */
    private function verificationTemplate(array $attrs = []): VerificationPromotionEmail
    {
        $template = VerificationPromotionEmail::create(
            array_merge(VerificationPromotionEmail::defaults(), [
                'name'            => $attrs['name'] ?? 'Default',
                'active'          => true,
                'delay_minutes'   => $attrs['delay_minutes'] ?? 2,
                'provider'        => EmailSchedule::PROVIDER_SENDGRID_ENV,
                'sendgrid_key_id' => null,
                'mailgun_key_id'  => null,
                'from_email'      => 'offers@brand.test',
                'from_name'       => 'Offers',
            ]),
        );

        $template->forceFill([
            'include_existing'     => $attrs['include_existing'] ?? true,
            'activated_at'         => $attrs['activated_at'] ?? Carbon::now(),
            'default_country'      => $attrs['default_country'] ?? true,
            'for_free_spin_offer'  => $attrs['for_free_spin_offer'] ?? false,
            'all_free_spins_types' => $attrs['all_free_spins_types'] ?? false,
            'free_spins_type_id'   => $attrs['free_spins_type_id'] ?? null,
        ])->save();

        return $template->refresh();
    }

    private function subscriber(string $email, string $verifiedAt, ?int $freeSpinsTypeId = null): Newsletter
    {
        $subscriber = Newsletter::create([
            'site_id'           => $this->site->id,
            'email'             => $email,
            'unsubscribe_token' => Newsletter::generateUnsubscribeToken(),
        ]);

        // `verified`, `verified_at` and the signup snapshot are GUARDED — only
        // the verify endpoint and the subscribe job write them.
        $subscriber->forceFill(array_filter([
            'verified'                   => true,
            'verified_at'                => $verifiedAt,
            'signup_is_free_spin_offer'  => $freeSpinsTypeId !== null,
            'signup_free_spins_type_id'  => $freeSpinsTypeId,
        ], static fn (mixed $v): bool => $v !== null))->save();

        return $subscriber->refresh();
    }

    private function member(string $email, string $verifiedAt): ForumUser
    {
        $member = ForumUser::create([
            'site_id'      => $this->site->id,
            'display_name' => 'Member',
            'email'        => $email,
            'password'     => bcrypt('secret-password'),
        ]);

        $member->forceFill([
            'slug'                 => 'member-' . md5($email),
            'status'               => ForumUser::STATUS_ACTIVE,
            'email_verified_at'    => $verifiedAt,
            'marketing_consent_at' => $verifiedAt,
        ])->save();

        return $member->refresh();
    }

    /** @return list<array{email: string, template: int, delay: ?int}> */
    private function queuedBonusJobs(): array
    {
        $out = [];

        foreach (Queue::pushedJobs() as $jobs) {
            foreach ($jobs as $job) {
                if ($job['job'] instanceof SendBonusTemplateJob) {
                    $out[] = [
                        'email'    => $job['job']->email,
                        'template' => $job['job']->templateId,
                        'delay'    => $job['job']->delayDays,
                    ];
                }
            }
        }

        return $out;
    }

    // ── Bonus Templates ─────────────────────────────────────────────────────

    public function test_a_late_cron_still_finds_everybody_it_missed(): void
    {
        // The rule is `due <= now`, never "due is exactly now". A sweep that
        // did not run for two days must catch up rather than skip the window.
        Queue::fake();

        $this->bonusTemplate(['delay_days' => 4]);
        $this->subscriber('late@example.test', '2026-12-01 09:00:00');

        // Due on the 5th; the sweep does not run until the 10th.
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame(['late@example.test'], array_column($this->queuedBonusJobs(), 'email'));
    }

    public function test_siblings_sharing_a_delay_send_one_email_between_them(): void
    {
        /*
         * THE CASE THE OLD SWEEP COULD NOT EXPRESS.
         *
         * Two active campaigns, same delay, both reaching this person. Swept
         * campaign by campaign each one answers "yes, they are due me" and the
         * reader gets two identical-looking emails. Swept person by person,
         * exactly one campaign is chosen — the lowest id on a tie.
         */
        Queue::fake();

        $first = $this->bonusTemplate(['name' => 'Campaign A', 'delay_days' => 4]);
        $this->bonusTemplate(['name' => 'Campaign B', 'delay_days' => 4]);
        $this->subscriber('one@example.test', '2026-12-01 09:00:00');

        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $jobs = $this->queuedBonusJobs();

        $this->assertCount(1, $jobs, 'one email, not one per campaign');
        $this->assertSame($first->id, $jobs[0]['template'], 'and the tie goes to the lowest id');
        $this->assertSame(4, $jobs[0]['delay'], 'the job carries the delay it was chosen at');
    }

    public function test_a_sibling_cannot_send_after_the_first_campaign_already_did(): void
    {
        /*
         * The duplicate the unique `send_key` exists for, which no amount of
         * per-campaign bookkeeping can catch: pause A, activate B at the same
         * delay, and B is a campaign that has never mailed this address.
         */
        Mail::fake();

        $first = $this->bonusTemplate(['name' => 'Campaign A', 'delay_days' => 4]);
        $subscriber = $this->subscriber('once@example.test', '2026-12-01 09:00:00');

        SendBonusTemplateJob::dispatchSync(
            $first->id,
            BonusTemplateSend::TYPE_NEWSLETTER,
            $subscriber->id,
            'once@example.test',
            $this->site->id,
            '2026-12-01 09:00:00',
            4,
        );

        $first->update(['is_active' => false]);
        $second = $this->bonusTemplate(['name' => 'Campaign B', 'delay_days' => 4]);

        Queue::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame([], $this->queuedBonusJobs(), 'the sweep does not offer an address already mailed at this delay');

        // And even if a stale job were still in the queue, the claim refuses it.
        SendBonusTemplateJob::dispatchSync(
            $second->id,
            BonusTemplateSend::TYPE_NEWSLETTER,
            $subscriber->id,
            'once@example.test',
            $this->site->id,
            '2026-12-01 09:00:00',
            4,
        );

        $this->assertSame(1, BonusTemplateSend::query()->where('email', 'once@example.test')->count());
    }

    public function test_a_retry_of_the_same_job_sends_once(): void
    {
        // What a queue retry, a second worker and an overlapping sweep all look
        // like from here: the same job, twice.
        Mail::fake();

        $template = $this->bonusTemplate(['delay_days' => 4]);
        $subscriber = $this->subscriber('retry@example.test', '2026-12-01 09:00:00');

        foreach ([1, 2] as $ignored) {
            SendBonusTemplateJob::dispatchSync(
                $template->id,
                BonusTemplateSend::TYPE_NEWSLETTER,
                $subscriber->id,
                'retry@example.test',
                $this->site->id,
                '2026-12-01 09:00:00',
                4,
            );
        }

        $this->assertSame(1, BonusTemplateSend::query()->where('email', 'retry@example.test')->count());
    }

    public function test_raising_the_delay_does_not_re_mail_the_people_already_reached(): void
    {
        /*
         * The one-per-delay key cannot see this on its own: a campaign whose
         * delay goes from 4 days to 7 puts everybody it has already mailed into
         * a group they hold no key in. The per-campaign exclusion is what makes
         * changing a delay a safe thing for an operator to do.
         */
        Mail::fake();

        $template = $this->bonusTemplate(['delay_days' => 4]);
        $subscriber = $this->subscriber('moved@example.test', '2026-12-01 09:00:00');

        SendBonusTemplateJob::dispatchSync(
            $template->id,
            BonusTemplateSend::TYPE_NEWSLETTER,
            $subscriber->id,
            'moved@example.test',
            $this->site->id,
            '2026-12-01 09:00:00',
            4,
        );

        $template->update(['delay_days' => 7]);

        Queue::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame([], $this->queuedBonusJobs());
    }

    public function test_one_address_on_both_lists_is_one_recipient_with_the_subscriber_s_free_spins(): void
    {
        /*
         * The merge. The free-spin snapshot exists ONLY on the subscriber row,
         * so folding this person to whichever row was seen first — which is what
         * the old sweep did, by earliest anchor — would make somebody who signed
         * up for 100 spins look like somebody who never signed up for any, and a
         * free-spin campaign would then skip them.
         */
        Queue::fake();

        $type = FreeSpinsType::create(['name' => '100 free spins']);

        $spins = $this->bonusTemplate([
            'name'                => 'Spins campaign',
            'delay_days'          => 4,
            'audience'            => BonusTemplate::AUDIENCE_NEWSLETTER,
            'for_free_spin_offer' => true,
            'free_spins_type_id'  => $type->id,
        ]);

        // The member row is the EARLIER one, so a first-row-wins fold would
        // pick it — and it carries no free-spin signup at all.
        $this->member('both@example.test', '2026-11-20 09:00:00');
        $this->subscriber('both@example.test', '2026-12-01 09:00:00', $type->id);

        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $jobs = $this->queuedBonusJobs();

        $this->assertCount(1, $jobs, 'one person, one email');
        $this->assertSame($spins->id, $jobs[0]['template'], 'chosen by the subscriber row\'s free-spin signup');
    }

    public function test_a_batch_boundary_cannot_split_a_person_in_half(): void
    {
        /*
         * THE QUIET ONE.
         *
         * The sweep reads a fixed number of ROWS, ordered by anchor. A person on
         * both lists is two rows, and nothing stops the cut falling between
         * them — their member row inside the window, their subscriber row just
         * outside. They then arrive looking like a member alone, and a member
         * carries no free-spin signup, so somebody who signed up for 100 spins
         * is judged as somebody who never signed up for any and the free-spin
         * campaign skips them. Under a backlog, silently.
         *
         * `--limit=1` reproduces it exactly: a window of two rows, with the
         * subscriber row deliberately third.
         */
        Queue::fake();

        $type = FreeSpinsType::create(['name' => '100 free spins']);

        $spins = $this->bonusTemplate([
            'name'                => 'Spins campaign',
            'delay_days'          => 4,
            // Both audiences, so both are streamed and the cut CAN fall between
            // one person's two rows. (A grandfathered value — new campaigns
            // choose one list — and the only shape that reproduces this.)
            'audience'            => BonusTemplate::AUDIENCE_BOTH,
            'for_free_spin_offer' => true,
            'free_spins_type_id'  => $type->id,
        ]);

        // Ordered by anchor: this member row, then somebody else, then this
        // person's own subscriber row — which falls outside a two-row window.
        $this->member('split@example.test', '2026-11-20 09:00:00');
        $this->subscriber('filler@example.test', '2026-11-25 09:00:00');
        $this->subscriber('split@example.test', '2026-12-02 09:00:00', $type->id);

        $this->artisan('bonus-templates:dispatch', ['--limit' => 1])->assertSuccessful();

        $jobs = $this->queuedBonusJobs();

        $this->assertCount(1, $jobs);
        $this->assertSame('split@example.test', $jobs[0]['email']);
        $this->assertSame(
            $spins->id,
            $jobs[0]['template'],
            'their subscriber row was pulled in, so the free-spin campaign still matches',
        );
    }

    public function test_activating_a_campaign_does_not_mail_the_old_back_catalogue(): void
    {
        // The brief: a campaign may only be considered if the person's DUE TIME
        // is at or after the moment it was switched on.
        Queue::fake();

        $this->bonusTemplate(['delay_days' => 4, 'include_existing' => false]);

        // Verified in October, so due in October — long before this campaign
        // was activated a moment ago.
        $this->subscriber('veteran@example.test', '2026-10-01 09:00:00');
        // Verified four days ago, so due right now, which is after activation.
        $this->subscriber('fresh@example.test', '2026-12-06 00:00:00');

        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame(['fresh@example.test'], array_column($this->queuedBonusJobs(), 'email'));
    }

    public function test_two_parallel_claims_for_one_address_and_delay_cannot_both_win(): void
    {
        /*
         * THE CONSTRAINT ITSELF, asserted without a queue.
         *
         * Two workers reaching the claim at the same instant is the case no
         * amount of checking-then-inserting can close, and it is the reason the
         * guarantee is a unique index rather than an `exists()`. Both sections
         * are keyed the same way, so both are pinned here.
         */
        $first = $this->bonusTemplate(['name' => 'A', 'delay_days' => 4]);
        $second = $this->bonusTemplate(['name' => 'B', 'delay_days' => 4]);

        $attributes = [
            'recipient_type'   => BonusTemplateSend::TYPE_NEWSLETTER,
            'recipient_id'     => 1,
            'email'            => 'race@example.test',
            'branding_site_id' => $this->site->id,
            'source_site_id'   => $this->site->id,
            'delay_days'       => 4,
            'send_key'         => BonusTemplateSend::sendKeyFor('race@example.test', 4),
        ];

        $this->assertNotNull(
            BonusTemplateSend::claim($attributes + ['bonus_template_id' => $first->id]),
        );
        $this->assertNull(
            BonusTemplateSend::claim($attributes + ['bonus_template_id' => $second->id]),
            'the second campaign at the same delay loses the race on the key',
        );

        $template = $this->verificationTemplate(['name' => 'A', 'delay_minutes' => 2]);
        $other = $this->verificationTemplate(['name' => 'B', 'delay_minutes' => 2]);

        $shared = [
            'site_id'       => $this->site->id,
            'email'         => 'race@example.test',
            'delay_minutes' => 2,
            'send_key'      => VerificationPromotionSend::sendKeyFor('race@example.test', 2),
        ];

        $this->assertNotNull(
            VerificationPromotionSend::claim($shared + [
                'template_id' => $template->id,
                'source'      => VerificationPromotionSend::SOURCE_NEWSLETTER,
            ]),
        );
        $this->assertNull(
            VerificationPromotionSend::claim($shared + [
                'template_id' => $other->id,
                // The OTHER audience, which is the cross-audience duplicate:
                // one address, one delay, whoever gets there first.
                'source'      => VerificationPromotionSend::SOURCE_REGISTRATION,
            ]),
            'and so does the other audience',
        );
    }

    public function test_a_failed_verification_send_leaves_the_address_eligible(): void
    {
        /*
         * The deliberate asymmetry between the two sections, pinned on the side
         * that releases: one SendGrid outage must not consume somebody's send.
         * The row stays as a visible failure and the key goes back.
         */
        $template = $this->verificationTemplate(['delay_minutes' => 2]);

        $send = VerificationPromotionSend::claim([
            'site_id'       => $this->site->id,
            'template_id'   => $template->id,
            'source'        => VerificationPromotionSend::SOURCE_NEWSLETTER,
            'email'         => 'outage@example.test',
            'delay_minutes' => 2,
            'send_key'      => VerificationPromotionSend::sendKeyFor('outage@example.test', 2),
        ]);

        $this->assertNotNull($send);

        $send->markFailed('SendGrid timed out');

        $this->assertNull($send->refresh()->send_key, 'the key is released');
        $this->assertFalse(
            VerificationPromotionSend::alreadySentAtDelay('outage@example.test', 2),
            'so the next sweep offers the address again',
        );
        $this->assertSame(
            VerificationPromotionSend::STATUS_FAILED,
            $send->status,
            'and the failure is still on the history screen',
        );
    }

    // ── Promotion After Verification ────────────────────────────────────────

    public function test_the_verification_sweep_catches_up_after_a_late_cron(): void
    {
        Mail::fake();

        $this->verificationTemplate(['delay_minutes' => 2]);
        $this->subscriber('slow@example.test', '2026-12-09 09:00:00');

        // Due on the 9th at 09:02; the sweep runs a day later.
        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
    }

    public function test_two_verification_campaigns_at_one_delay_send_one_email(): void
    {
        Mail::fake();

        $first = $this->verificationTemplate(['name' => 'A', 'delay_minutes' => 2]);
        $this->verificationTemplate(['name' => 'B', 'delay_minutes' => 2]);
        $this->subscriber('pick@example.test', '2026-12-09 09:00:00');

        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);

        $this->assertSame(
            $first->id,
            VerificationPromotionSend::query()->where('email', 'pick@example.test')->value('template_id'),
            'the tie goes to the lowest id, and the row records which campaign it was',
        );
    }

    public function test_two_verification_campaigns_at_different_delays_are_a_drip(): void
    {
        /*
         * The reason the gate could not stay on
         * `verification_promotion_sent_at`: one timestamp per person cannot say
         * WHICH of two campaigns at two delays has gone out, so read as the gate
         * it would silently kill every drip after the first. This is the test
         * that would have caught that.
         */
        Mail::fake();

        $this->verificationTemplate(['name' => 'Right away', 'delay_minutes' => 2]);
        $this->verificationTemplate(['name' => 'Three days later', 'delay_minutes' => 4320]);
        $this->subscriber('drip@example.test', '2026-12-09 23:00:00');

        $this->artisan('promotions:dispatch-verification')->assertSuccessful();
        Mail::assertSent(PostVerificationPromotionEmail::class, 1);

        $this->travel(4)->days();
        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(PostVerificationPromotionEmail::class, 2);
        $this->assertSame(2, VerificationPromotionSend::query()->where('email', 'drip@example.test')->count());
    }

    public function test_the_verification_sweep_run_twice_sends_once(): void
    {
        Mail::fake();

        $this->verificationTemplate(['delay_minutes' => 2]);
        $this->subscriber('twice@example.test', '2026-12-09 09:00:00');

        $this->artisan('promotions:dispatch-verification')->assertSuccessful();
        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
        $this->assertSame(1, VerificationPromotionSend::query()->where('email', 'twice@example.test')->count());
    }

    public function test_raising_a_verification_delay_does_not_re_mail(): void
    {
        Mail::fake();

        $template = $this->verificationTemplate(['delay_minutes' => 2]);
        $this->subscriber('kept@example.test', '2026-12-09 09:00:00');

        $this->artisan('promotions:dispatch-verification')->assertSuccessful();
        Mail::assertSent(PostVerificationPromotionEmail::class, 1);

        $template->update(['delay_minutes' => 60]);
        $this->travel(2)->hours();
        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
    }

    public function test_activating_a_verification_campaign_does_not_mail_the_old_base(): void
    {
        Mail::fake();

        $this->verificationTemplate([
            'delay_minutes'    => 2,
            'include_existing' => false,
            // Switched on five days ago. The floor is a line in TIME, so the
            // test needs people on both sides of it.
            'activated_at'     => Carbon::parse('2026-12-05 00:00:00'),
        ]);

        // Verified in October — due in October, long before activation.
        $this->subscriber('old@example.test', '2026-10-01 09:00:00');
        // Verified ten minutes ago, so due now, which is after activation.
        $this->subscriber('new@example.test', Carbon::now()->subMinutes(10)->toDateTimeString());

        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(
            PostVerificationPromotionEmail::class,
            static fn (PostVerificationPromotionEmail $mail): bool => $mail->hasTo('new@example.test'),
        );
        Mail::assertNotSent(
            PostVerificationPromotionEmail::class,
            static fn (PostVerificationPromotionEmail $mail): bool => $mail->hasTo('old@example.test'),
        );
    }

    public function test_one_address_on_both_lists_receives_one_verification_promotion(): void
    {
        // Two rows, two tables, one person — and one email, whichever audience
        // the sweep reaches first.
        Mail::fake();

        $this->verificationTemplate(['delay_minutes' => 2]);
        $this->member('shared@example.test', '2026-12-09 09:00:00');
        $this->subscriber('shared@example.test', '2026-12-09 10:00:00');

        $this->artisan('promotions:dispatch-verification')->assertSuccessful();

        Mail::assertSent(PostVerificationPromotionEmail::class, 1);
        $this->assertSame(
            1,
            VerificationPromotionSend::query()
                ->where('email', 'shared@example.test')
                ->where('status', VerificationPromotionSend::STATUS_SUCCESS)
                ->count(),
        );
    }

    public function test_a_country_campaign_outranks_the_default_one_in_both_sections(): void
    {
        /*
         * One assertion that the SENDING path really is driven by the shared
         * selector rather than by a second copy of the rule — the twelve
         * targeting cases themselves are pinned, database-free, in
         * TemplateSelectorTest.
         */
        Mail::fake();
        Queue::fake();

        // `continent_id` is NOT NULL on this table — the grid is grouped by
        // continent — so a country fixture needs one.
        $continent = Continent::create(['name' => 'Europe']);
        $germany = Country::create([
            'continent_id' => $continent->id,
            'name'         => 'Germany',
            'code'         => 'DE',
            'active'       => true,
        ]);

        $default = $this->bonusTemplate(['name' => 'Everyone', 'delay_days' => 4]);
        $german = $this->bonusTemplate(['name' => 'Germans', 'delay_days' => 4, 'default_country' => false]);
        $german->countries()->sync([$germany->id]);

        $subscriber = $this->subscriber('de@example.test', '2026-12-01 09:00:00');
        $subscriber->forceFill(['declared_country_code' => 'DE'])->save();

        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $jobs = $this->queuedBonusJobs();

        $this->assertCount(1, $jobs);
        $this->assertSame($german->id, $jobs[0]['template'], 'the exact-country campaign wins');
        $this->assertNotSame($default->id, $jobs[0]['template']);
    }
}
