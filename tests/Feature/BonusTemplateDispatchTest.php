<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\BonusTemplates\Models\BonusCasinoUnsubscribe;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\BonusTemplates\Services\BonusSnapshot;
use App\BonusTemplates\Services\BonusTemplateEmailService;
use App\Models\{Casino, ForumUser, Newsletter, Site, Unsubscribe};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Bonus Template Builder — selection, timing, dedupe and branding.
 *
 * The properties pinned here are the ones that are expensive to get wrong in
 * production and invisible in a code review:
 *
 *  - BRANDING AND RECIPIENTS ARE SEPARATE. A Winpalack-branded template goes
 *    to every site's list under Winpalack's name. Conflating them is the
 *    obvious reading and would silently turn the feature into a per-site one.
 *  - ONCE PER ADDRESS, EVER. Across audiences, across sites, across
 *    overlapping sweeps.
 *  - THE BACKFILL LINE. Activating a campaign must not blast the history.
 *  - EMPTY MEANS EMPTY. A bonus field the offer does not carry renders blank,
 *    never a placeholder and never invented filler.
 *
 * NO REAL EMAIL, NO REAL DATABASE — enforced by Tests\TestCase.
 */
class BonusTemplateDispatchTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * THE CLOCK IS FROZEN BEFORE ANY FIXTURE IS BUILT, and this is not
         * tidiness — without it this class passes or fails depending on the
         * time of day it is run at.
         *
         * `template()` calls `activate()`, which stamps `activated_at = now`,
         * and that timestamp is the backfill floor: with the backlog switch
         * off, a recipient whose anchor is older than `activated_at` minus the
         * delay is deliberately skipped. A test that builds its template at the
         * real wall-clock and only then travels to a fixed run instant is
         * therefore comparing a FIXED anchor against a MOVING floor. Most of
         * these use an anchor of 10:00 and a one-day delay, so they passed all
         * morning and began failing at 10:00 UTC — which is exactly how they
         * were caught, hours after they were written.
         *
         * Freezing here puts the floor at a known instant for every test in the
         * class. The per-test `travelTo()` calls still move forward from it and
         * are unaffected; `travelBack()` runs in Laravel's own tearDown.
         */
        $this->travelTo(Carbon::parse('2026-12-08 00:00:00'));

        // The transport this feature sends through. Without it
        // SendgridEnvTransportProvider throws by design ("SENDGRID_API_KEY is
        // not set"), the job records `transport unavailable`, and nothing is
        // sent — which is correct behaviour and not what these tests are for.
        config(['mail.mailers.sendgrid.key' => 'test-key']);
    }

    private function site(string $slug, string $name): Site
    {
        [$site] = $this->siteWithKey(['slug' => $slug, 'name' => $name, 'domain' => $slug . '.com']);

        return $site;
    }

    /** A casino with the one field a campaign is about: its bonus line. */
    private function casino(string $name = 'BitStarz', string $bonuses = '60% + 260 FS'): Casino
    {
        return Casino::factory()->create([
            'name'    => $name,
            'bonuses' => $bonuses,
            'active'  => true,
        ]);
    }

    /** @param array<string, mixed> $attrs */
    private function template(Site $branding, array $attrs = []): BonusTemplate
    {
        $template = BonusTemplate::create([
            'name'            => 'Reload campaign',
            'site_id'         => $branding->id,
            // Passed through rather than dropped: the per-casino opt-out is
            // keyed on it, so a test that names a casino must get one.
            'casino_id'       => $attrs['casino_id'] ?? null,
            'bonus_id'        => $attrs['bonus_id'] ?? null,
            'bonus_snapshot'  => $attrs['bonus_snapshot'] ?? BonusSnapshot::take(null),
            'subject'         => $attrs['subject'] ?? 'A bonus from {{site_name}}',
            'from_name'       => $attrs['from_name'] ?? $branding->name,
            'from_email'      => $attrs['from_email'] ?? 'offers@' . $branding->domain,
            'intro_text'      => $attrs['intro_text'] ?? 'Hello from {{site_name}}.',
            'audience'        => $attrs['audience'] ?? BonusTemplate::AUDIENCE_NEWSLETTER,
            'recipient_scope' => $attrs['recipient_scope'] ?? BonusTemplate::SCOPE_ALL,
            'delay_days'      => $attrs['delay_days'] ?? 4,
            'include_existing' => $attrs['include_existing'] ?? false,
        ]);

        if (($attrs['activate'] ?? true) === true) {
            $template->activate();
        }

        return $template->refresh();
    }

    private function subscriber(Site $site, string $email, ?string $verifiedAt): Newsletter
    {
        $subscriber = Newsletter::create([
            'site_id'           => $site->id,
            'email'             => $email,
            'unsubscribe_token' => Newsletter::generateUnsubscribeToken(),
        ]);

        // forceFill: `verified` and `verified_at` are GUARDED on Newsletter —
        // only the verify endpoint stamps them, with forceFill, and passing
        // them to create() stores NULL without complaint.
        $subscriber->forceFill([
            'verified'    => $verifiedAt !== null,
            'verified_at' => $verifiedAt,
        ])->save();

        return $subscriber;
    }

    private function member(Site $site, string $email, ?string $verifiedAt): ForumUser
    {
        $user = ForumUser::create([
            'site_id'      => $site->id,
            'display_name' => 'Member',
            'email'        => $email,
            'password'     => bcrypt('secret-password'),
        ]);

        return $user->forceFill(['email_verified_at' => $verifiedAt])->fresh() ?? $user;
    }

    /** @return list<string> */
    private function queuedEmails(): array
    {
        $out = [];

        foreach (Queue::pushedJobs() as $jobs) {
            foreach ($jobs as $job) {
                $instance = $job['job'];

                if ($instance instanceof \App\BonusTemplates\Jobs\SendBonusTemplateJob) {
                    $out[] = $instance->email;
                }
            }
        }

        sort($out);

        return $out;
    }

    // ── The bonus picker ────────────────────────────────────────────────────

    public function test_the_picker_offers_the_active_casinos_only(): void
    {
        $live = $this->casino('Alpha Casino');
        $hidden = $this->casino('Hidden Casino');
        $hidden->forceFill(['active' => false])->save();

        $ids = BonusSnapshot::selectable(Casino::query())->pluck('id')->all();

        $this->assertContains($live->id, $ids);
        // A campaign cannot advertise a brand the network has switched off.
        $this->assertNotContains($hidden->id, $ids);
    }

    // ── Timing ──────────────────────────────────────────────────────────────

    public function test_the_due_time_is_the_anchor_plus_the_delay_at_the_same_time_of_day(): void
    {
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $template = $this->template($site, ['delay_days' => 4]);

        $this->subscriber($site, 'ani@example.com', '2026-12-08 15:05:00');

        // One second before: not yet.
        $this->travelTo(Carbon::parse('2026-12-12 15:04:59'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();
        $this->assertSame([], $this->queuedEmails(), 'nobody is due a second early');

        // At the minute: due.
        $this->travelTo(Carbon::parse('2026-12-12 15:05:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();
        $this->assertSame(['ani@example.com'], $this->queuedEmails());
    }

    public function test_an_unverified_recipient_is_never_due(): void
    {
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $this->template($site, ['delay_days' => 1]);
        $this->subscriber($site, 'never@example.com', null);

        $this->travelTo(Carbon::parse('2027-01-01 00:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame([], $this->queuedEmails());
    }

    // ── Backfill ────────────────────────────────────────────────────────────

    public function test_backfill_off_skips_everyone_already_due_when_the_template_was_activated(): void
    {
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');

        // Verified long ago: due date already in the past at activation.
        $this->subscriber($site, 'old@example.com', '2026-01-01 09:00:00');
        $this->subscriber($site, 'fresh@example.com', '2026-12-08 09:00:00');

        $this->travelTo(Carbon::parse('2026-12-09 09:00:00'));
        $this->template($site, ['delay_days' => 4, 'include_existing' => false]);

        $this->travelTo(Carbon::parse('2026-12-12 09:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        // Activating a campaign must never blast the historical list.
        $this->assertSame(['fresh@example.com'], $this->queuedEmails());
    }

    public function test_backfill_on_includes_recipients_whose_due_time_has_already_passed(): void
    {
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $this->subscriber($site, 'old@example.com', '2026-01-01 09:00:00');

        $this->travelTo(Carbon::parse('2026-12-09 09:00:00'));
        $this->template($site, ['delay_days' => 4, 'include_existing' => true]);

        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame(['old@example.com'], $this->queuedEmails());
    }

    // ── Scope ───────────────────────────────────────────────────────────────

    public function test_all_sites_scope_reaches_every_sites_list(): void
    {
        Queue::fake();
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');
        $nongambles = $this->site('nongambles', 'Nongambles');

        $this->template($winpalack, ['delay_days' => 1, 'recipient_scope' => BonusTemplate::SCOPE_ALL]);

        $this->subscriber($winpalack, 'a@example.com', '2026-12-08 10:00:00');
        $this->subscriber($roulettingo, 'b@example.com', '2026-12-08 10:00:00');
        $this->subscriber($nongambles, 'c@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame(['a@example.com', 'b@example.com', 'c@example.com'], $this->queuedEmails());
    }

    public function test_selected_sites_scope_excludes_every_site_not_chosen(): void
    {
        Queue::fake();
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');
        $nongambles = $this->site('nongambles', 'Nongambles');

        $template = $this->template($winpalack, [
            'delay_days'      => 1,
            'recipient_scope' => BonusTemplate::SCOPE_SELECTED,
        ]);
        $template->recipientSites()->sync([$roulettingo->id]);

        $this->subscriber($winpalack, 'branding@example.com', '2026-12-08 10:00:00');
        $this->subscriber($roulettingo, 'chosen@example.com', '2026-12-08 10:00:00');
        $this->subscriber($nongambles, 'other@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        // The branding site is NOT automatically a recipient site.
        $this->assertSame(['chosen@example.com'], $this->queuedEmails());
    }

    // ── Dedupe ──────────────────────────────────────────────────────────────

    public function test_an_address_on_three_sites_is_anchored_to_its_earliest_verification(): void
    {
        Queue::fake();
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');
        $nongambles = $this->site('nongambles', 'Nongambles');

        // Backfill ON: the earliest of the three verified before this
        // template existed, and the point of this test is which anchor wins,
        // not whether the backfill line excludes it.
        $this->template($winpalack, ['delay_days' => 1, 'include_existing' => true]);

        $this->subscriber($roulettingo, 'ani@example.com', '2026-12-08 12:00:00');
        $this->subscriber($winpalack, 'Ani@Example.com ', '2026-12-05 08:00:00');  // earliest, and messy
        $this->subscriber($nongambles, 'ANI@example.com', '2026-12-09 12:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        // Once, normalised, and anchored to the earliest of the three.
        $this->assertSame(['ani@example.com'], $this->queuedEmails());

        $jobs = Queue::pushedJobs()[\App\BonusTemplates\Jobs\SendBonusTemplateJob::class] ?? [];
        $this->assertCount(1, $jobs);
        $this->assertSame('2026-12-05 08:00:00', Carbon::parse($jobs[0]['job']->anchorAt)->toDateTimeString());
        $this->assertSame($winpalack->id, $jobs[0]['job']->sourceSiteId);
    }

    public function test_a_subscriber_who_is_also_a_member_receives_it_once(): void
    {
        $site = $this->site('winpalack', 'Winpalack');
        $template = $this->template($site, [
            'delay_days' => 1,
            'audience'   => BonusTemplate::AUDIENCE_BOTH,
        ]);

        $this->subscriber($site, 'both@example.com', '2026-12-08 10:00:00');
        $this->member($site, 'both@example.com', '2026-12-08 11:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame(1, BonusTemplateSend::query()->where('bonus_template_id', $template->id)->count());
        Mail::assertSentCount(1);
    }

    public function test_two_overlapping_runs_never_send_twice(): void
    {
        $site = $this->site('winpalack', 'Winpalack');
        $template = $this->template($site, ['delay_days' => 1]);
        $this->subscriber($site, 'ani@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();

        $this->artisan('bonus-templates:dispatch')->assertSuccessful();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        Mail::assertSentCount(1);
        $this->assertSame(1, BonusTemplateSend::query()->where('bonus_template_id', $template->id)->count());
        $this->assertSame(
            BonusTemplateSend::STATUS_SENT,
            BonusTemplateSend::query()->where('bonus_template_id', $template->id)->value('status'),
        );
    }

    // ── Suppression ─────────────────────────────────────────────────────────

    public function test_an_address_opted_out_on_any_site_is_skipped(): void
    {
        Queue::fake();
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');

        $this->template($winpalack, ['delay_days' => 1]);

        $this->subscriber($roulettingo, 'gone@example.com', '2026-12-08 10:00:00');
        $this->subscriber($winpalack, 'stays@example.com', '2026-12-08 10:00:00');

        // Opted out on a DIFFERENT site from the one they are selected from.
        Unsubscribe::record($winpalack->id, 'gone@example.com', Unsubscribe::TYPE_PROMOTION);

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame(['stays@example.com'], $this->queuedEmails());
    }

    public function test_a_paused_template_queues_nobody(): void
    {
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $template = $this->template($site, ['delay_days' => 1]);
        $template->pause();

        $this->subscriber($site, 'ani@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $this->assertSame([], $this->queuedEmails());
    }

    // ── Branding and content ────────────────────────────────────────────────

    public function test_another_sites_subscriber_receives_the_branding_sites_identity(): void
    {
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');

        $this->template($winpalack, [
            'delay_days' => 1,
            'from_name'  => 'Winpalack',
            'from_email' => 'offers@winpalack.com',
            'subject'    => 'A bonus from {{site_name}}',
            'intro_text' => 'Brought to you by {{site_name}} — {{site_url}}',
        ]);

        $this->subscriber($roulettingo, 'fan@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        Mail::assertSent(\App\BonusTemplates\Mail\BonusTemplateEmail::class, function ($mail): bool {
            $from = $mail->envelope()->from;
            $html = $mail->render();

            return $mail->hasTo('fan@example.com')
                // The BRANDING site's identity, for a recipient who has never
                // heard of it. This is the feature, not a bug.
                && $from?->name === 'Winpalack'
                && $from?->address === 'offers@winpalack.com'
                && str_contains($html, 'Brought to you by Winpalack')
                && str_contains($html, 'https://winpalack.com')
                && ! str_contains($html, 'Roulettingo');
        });
    }

    public function test_a_bonus_field_a_casino_does_not_carry_renders_empty(): void
    {
        $site = $this->site('winpalack', 'Winpalack');
        $casino = $this->casino('BitStarz');

        $template = $this->template($site, [
            'delay_days'     => 1,
            'casino_id'      => $casino->id,
            'bonus_snapshot' => BonusSnapshot::take($casino),
            'intro_text'     => 'Title: {{bonus_title}} Code: [{{bonus_code}}] Min: [{{bonus_min_deposit}}]',
        ]);

        $html = app(BonusTemplateEmailService::class)->previewMail($template)->render();

        $this->assertStringContainsString('Title: BitStarz', $html);
        // Empty, not "N/A", not invented, and never the raw placeholder.
        $this->assertStringContainsString('Code: []', $html);
        $this->assertStringContainsString('Min: []', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_the_snapshot_does_not_follow_later_edits_to_the_casino(): void
    {
        $site = $this->site('winpalack', 'Winpalack');
        $casino = $this->casino('Original Name');

        $template = $this->template($site, [
            'casino_id'      => $casino->id,
            'bonus_snapshot' => BonusSnapshot::take($casino),
            'intro_text'     => 'Offer: {{bonus_title}}',
        ]);

        $casino->forceFill(['name' => 'Edited Later'])->save();

        $html = app(BonusTemplateEmailService::class)->previewMail($template->refresh())->render();

        $this->assertStringContainsString('Offer: Original Name', $html);
        $this->assertStringNotContainsString('Edited Later', $html);
    }

    public function test_the_unsubscribe_link_uses_this_sends_own_token(): void
    {
        /*
         * It used to use the RECIPIENT's promotion token. That token resolves
         * to a person and nothing else, so the endpoint could not tell which
         * casino the reader was looking at — and, worse, it WAS the promotion
         * stream's own token, so pressing unsubscribe in a bonus email
         * silenced the newsletter too.
         *
         * The send row is the claim for one (campaign, address) pair, so its
         * token names both, and the campaign names the casino.
         */
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');
        $this->template($winpalack, ['delay_days' => 1]);

        $subscriber = $this->subscriber($roulettingo, 'fan@example.com', '2026-12-08 10:00:00');
        $promotionToken = $subscriber->unsubscribeTokenFor(Unsubscribe::TYPE_PROMOTION);

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $send = BonusTemplateSend::query()->where('email', 'fan@example.com')->firstOrFail();

        $this->assertNotSame('', (string) $send->unsubscribe_token);
        $this->assertNotSame($promotionToken, (string) $send->unsubscribe_token);

        Mail::assertSent(\App\BonusTemplates\Mail\BonusTemplateEmail::class, function ($mail) use ($send, $promotionToken): bool {
            $html = $mail->render();

            // Hosted on the branding domain so the link matches the brand the
            // reader just saw, even though they signed up on roulettingo.
            return str_contains($html, 'https://winpalack.com/unsubscribe/' . $send->unsubscribe_token)
                && ! str_contains($html, $promotionToken);
        });
    }

    public function test_pressing_unsubscribe_stops_that_casino_and_nothing_else(): void
    {
        /*
         * THE WHOLE POINT of the per-casino opt-out, in one test.
         *
         * Pressing the link must stop this casino's bonus campaigns and leave
         * every other stream — and every other casino — running.
         */
        $winpalack = $this->site('winpalack', 'Winpalack');
        $casino = $this->casino('BitStarz');
        $template = $this->template($winpalack, ['delay_days' => 1, 'casino_id' => $casino->id]);

        $this->subscriber($winpalack, 'fan@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $send = BonusTemplateSend::query()->where('email', 'fan@example.com')->firstOrFail();

        $this->postJson('/api/v1/unsubscribe/' . $send->unsubscribe_token)
            ->assertOk()
            ->assertJson(['ok' => true]);

        // Recorded against the casino, with the campaign and the reader's own
        // site kept for attribution.
        $this->assertDatabaseHas('bonus_casino_unsubscribes', [
            'casino_id'         => $template->casino_id,
            'email'             => 'fan@example.com',
            'bonus_template_id' => $template->id,
            'source_site_id'    => $winpalack->id,
        ]);

        // and NOTHING global — the newsletter, promotion, verify and
        // after-verification streams are untouched.
        $this->assertDatabaseMissing('unsubscribes', ['email' => 'fan@example.com']);
        $this->assertSame(0, Unsubscribe::query()->where('email', 'fan@example.com')->count());
    }

    public function test_an_opted_out_address_is_dropped_by_the_sweep_for_that_casino_only(): void
    {
        $winpalack = $this->site('winpalack', 'Winpalack');
        $casino = $this->casino('BitStarz');
        $first = $this->template($winpalack, ['delay_days' => 1, 'casino_id' => $casino->id]);

        $this->subscriber($winpalack, 'fan@example.com', '2026-12-08 10:00:00');

        BonusCasinoUnsubscribe::record((int) $first->casino_id, 'fan@example.com');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertDatabaseMissing('bonus_template_sends', ['email' => 'fan@example.com']);
    }

    public function test_the_opt_out_is_recorded_even_when_the_campaign_was_deleted(): void
    {
        /*
         * BonusTemplate soft-deletes, so the plain relation returns null for a
         * removed campaign. Without withTrashed() the endpoint recorded
         * nothing and still answered "ok" — an opt-out that silently did
         * nothing. The reader still wants that brand's other campaigns
         * stopped.
         */
        $winpalack = $this->site('winpalack', 'Winpalack');
        $casino = $this->casino('BitStarz');
        $template = $this->template($winpalack, ['delay_days' => 1, 'casino_id' => $casino->id]);
        $this->subscriber($winpalack, 'fan@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $send = BonusTemplateSend::query()->where('email', 'fan@example.com')->firstOrFail();
        $casinoId = (int) $template->casino_id;

        $template->delete();

        $this->postJson('/api/v1/unsubscribe/' . $send->unsubscribe_token)->assertOk();

        $this->assertDatabaseHas('bonus_casino_unsubscribes', [
            'casino_id' => $casinoId,
            'email'     => 'fan@example.com',
        ]);
    }

    public function test_the_one_click_header_points_at_an_endpoint_that_acts_on_post(): void
    {
        /*
         * REGRESSION: this header used to carry the human confirmation PAGE.
         *
         * `List-Unsubscribe-Post` tells Gmail, Yahoo and Apple Mail they may
         * POST the `List-Unsubscribe` URL directly, with no page interaction.
         * A bare POST to the Next.js confirmation page does not run its server
         * action, so the provider got a 200 holding the un-pressed form, told
         * the reader they were unsubscribed, and nothing was recorded.
         *
         * The body link must stay the confirmation page — scanners GET every
         * URL in a message — so the two targets are deliberately different.
         */
        $winpalack = $this->site('winpalack', 'Winpalack');
        $roulettingo = $this->site('roulettingo', 'Roulettingo');
        $this->template($winpalack, ['delay_days' => 1]);

        $this->subscriber($roulettingo, 'fan@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $token = (string) BonusTemplateSend::query()->where('email', 'fan@example.com')->value('unsubscribe_token');

        Mail::assertSent(\App\BonusTemplates\Mail\BonusTemplateEmail::class, function ($mail) use ($token): bool {
            $headers = $mail->headers();

            // The POST-acting pass-through, on the branding domain.
            $expected = '<https://winpalack.com/api/unsubscribe/' . $token . '>';

            return ($headers->text['List-Unsubscribe'] ?? null) === $expected
                && ($headers->text['List-Unsubscribe-Post'] ?? null) === 'List-Unsubscribe=One-Click'
                // and the body still carries the page that asks first
                && str_contains($mail->render(), 'https://winpalack.com/unsubscribe/' . $token);
        });
    }

    public function test_the_context_endpoint_names_the_casino_without_recording_anything(): void
    {
        /*
         * The confirmation page is served by the SITE, which cannot tell from
         * a token what pressing the button would do. Since this stream's
         * opt-out became per-casino, "stop receiving these emails" is not true
         * of every token — so the page asks, and this is what it asks.
         *
         * READ-ONLY: a GET that recorded an opt-out would be unsubscribed by
         * every mail scanner that follows links.
         */
        $winpalack = $this->site('winpalack', 'Winpalack');
        $casino = $this->casino('BitStarz');
        $this->template($winpalack, ['delay_days' => 1, 'casino_id' => $casino->id]);
        $this->subscriber($winpalack, 'fan@example.com', '2026-12-08 10:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        Mail::fake();
        $this->artisan('bonus-templates:dispatch')->assertSuccessful();

        $send = BonusTemplateSend::query()->where('email', 'fan@example.com')->firstOrFail();

        $this->getJson('/api/v1/unsubscribe/' . $send->unsubscribe_token . '/context')
            ->assertOk()
            ->assertExactJson(['scope' => 'casino', 'casino' => 'BitStarz']);

        $this->assertDatabaseCount('bonus_casino_unsubscribes', 0);
        $this->assertDatabaseCount('unsubscribes', 0);
    }

    public function test_the_context_endpoint_reveals_nothing_about_other_tokens(): void
    {
        /*
         * A subscriber's own token, an unknown one and a malformed one all get
         * the SAME generic answer — the page then renders its existing copy,
         * and the endpoint never confirms whether a token exists.
         */
        $winpalack = $this->site('winpalack', 'Winpalack');
        $subscriber = $this->subscriber($winpalack, 'fan@example.com', '2026-12-08 10:00:00');

        $generic = ['scope' => 'all', 'casino' => null];

        $this->getJson('/api/v1/unsubscribe/' . $subscriber->unsubscribeTokenFor(Unsubscribe::TYPE_PROMOTION) . '/context')
            ->assertOk()
            ->assertExactJson($generic);

        $this->getJson('/api/v1/unsubscribe/' . str_repeat('0', 64) . '/context')
            ->assertOk()
            ->assertExactJson($generic);

        $this->getJson('/api/v1/unsubscribe/abc/context')
            ->assertOk()
            ->assertExactJson($generic);
    }

    // ── Inspecting a campaign before switching it on ────────────────────────

    public function test_a_dry_run_of_one_named_campaign_may_be_paused(): void
    {
        /*
         * "Who would this reach before I turn it on" is the whole point of
         * --dry-run, and the only campaign an operator wants to inspect is the
         * one that is not running yet.
         */
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $template = $this->template($site, ['delay_days' => 1, 'activate' => false]);
        $this->subscriber($site, 'reader@example.com', '2026-12-01 09:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));

        $this->artisan('bonus-templates:dispatch', ['--template' => $template->id, '--dry-run' => true])
            ->expectsOutputToContain('would queue')
            // The upper-bound warning: with no activated_at there is no
            // backfill line yet, so this count is not what activating would
            // actually mail.
            ->expectsOutputToContain('never been activated')
            ->assertSuccessful();

        // Reported, never queued.
        $this->assertSame([], $this->queuedEmails());
    }

    public function test_a_real_run_still_refuses_a_paused_campaign_named_by_id(): void
    {
        // The dry-run exception must not widen to the sending path: a paused
        // campaign can never actually send, however it is addressed.
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $template = $this->template($site, ['delay_days' => 1, 'activate' => false]);
        $this->subscriber($site, 'reader@example.com', '2026-12-01 09:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));

        $this->artisan('bonus-templates:dispatch', ['--template' => $template->id])
            ->expectsOutputToContain('No active bonus templates')
            ->assertSuccessful();

        $this->assertSame([], $this->queuedEmails());
    }

    public function test_a_whole_network_dry_run_still_ignores_paused_campaigns(): void
    {
        Queue::fake();
        $site = $this->site('winpalack', 'Winpalack');
        $this->template($site, ['delay_days' => 1, 'activate' => false]);
        $this->subscriber($site, 'reader@example.com', '2026-12-01 09:00:00');

        $this->travelTo(Carbon::parse('2026-12-10 09:00:00'));

        $this->artisan('bonus-templates:dispatch', ['--dry-run' => true])
            ->expectsOutputToContain('No active bonus templates')
            ->assertSuccessful();
    }
}
