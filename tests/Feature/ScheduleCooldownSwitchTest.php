<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendPromotionBatchJob;
use App\Jobs\SendScheduleListBatchJob;
use App\Mail\PromotionEmail;
use App\Models\EmailSchedule;
use App\Models\MailgunReceiver;
use App\Models\Newsletter;
use App\Models\PromotionEmailHistory;
use App\Models\ScheduleSendHistory;
use App\Models\Site;
use App\Models\Unsubscribe;
use App\Models\WarmupEmail;
use App\Services\Mail\PromotionMailerFactory;
use App\Services\PromotionEmailService;
use App\Services\ScheduleRecipientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * `ignore_cooldown` — the schedule form's "No rest period" box.
 *
 * The rest period could not be expressed as a number: `cooldownDays()` clamps
 * to at least one day and `cooldownCutoff()` clamps again, so that a 0 or a
 * legacy NULL can never quietly remove the protection. This flag is the only
 * way past those clamps, and what has to be pinned about it is:
 *
 *   1. OFF BY DEFAULT, including for every row written before the column. A
 *      campaign setting that changed behaviour on deploy would be discovered
 *      as "it mailed everyone again".
 *   2. On, it is honoured in BOTH places — the audience query and the
 *      send-time re-check. Honoured in one only, a run would select the
 *      addresses and then skip every one of them, reporting a send to nobody.
 *   3. It switches off ONE rule. The site opt-out, the receiver lists'
 *      one-send-per-day claim and the newsletter stream's own 24-hour
 *      promotion dedup are untouched — otherwise "no rest period" would
 *      quietly mean "mail opted-out people twice a day".
 */
class ScheduleCooldownSwitchTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attrs */
    private function schedule(Site $site, string $audience, array $attrs = []): EmailSchedule
    {
        return EmailSchedule::create([
            'site_id'       => $site->id,
            'name'          => 'Blast',
            'audience'      => $audience,
            'limit'         => 100,
            'cooldown_days' => 7,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '03:00',
            'active'        => true,
            ...$attrs,
        ]);
    }

    /** A delivered send of this schedule's template, $hoursAgo hours ago. */
    private function mailed(EmailSchedule $schedule, string $email, int $hoursAgo = 1): void
    {
        Carbon::setTestNow(now()->subHours($hoursAgo));

        ScheduleSendHistory::record([[
            'email_schedule_id' => $schedule->id,
            'schedule_name'     => $schedule->name,
            'site_id'           => (int) $schedule->site_id,
            'audience'          => $schedule->audienceKey(),
            'recipient_id'      => null,
            'email'             => $email,
            'template'          => $schedule->templateKey(),
            'provider'          => 'smtp',
            'credential_id'     => null,
            'credential_label'  => 'SMTP (.env)',
            'from_address'      => null,
            'status'            => ScheduleSendHistory::STATUS_SENT,
            'error'             => null,
        ]]);

        Carbon::setTestNow();
    }

    private function runListBatch(SendScheduleListBatchJob $job): void
    {
        $job->handle(app(PromotionEmailService::class), app(PromotionMailerFactory::class));
    }

    // ── The default ─────────────────────────────────────────────────────────

    public function test_the_rest_period_applies_unless_it_is_switched_off(): void
    {
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);

        // Not merely false: the accessor every caller reads says the window
        // applies, for a row that never mentioned the column.
        $this->assertFalse((bool) $schedule->ignore_cooldown);
        $this->assertTrue($schedule->honoursCooldown());

        MailgunReceiver::create(['email' => 'rested@example.com', 'source' => 'manual']);
        $this->mailed($schedule, 'rested@example.com');

        $this->assertSame(0, app(ScheduleRecipientService::class)->count($schedule));
    }

    // ── Switched off ────────────────────────────────────────────────────────

    public function test_the_audience_offers_an_address_mailed_an_hour_ago(): void
    {
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, ['ignore_cooldown' => true]);
        MailgunReceiver::create(['email' => 'rested@example.com', 'source' => 'manual']);
        $this->mailed($schedule, 'rested@example.com');

        $this->assertFalse($schedule->honoursCooldown());
        $this->assertSame(1, app(ScheduleRecipientService::class)->count($schedule));
    }

    public function test_the_same_head_of_the_list_is_offered_on_every_run(): void
    {
        /*
         * The consequence the form states, and the reason this is a choice
         * rather than a default: with the window off, `limit` no longer walks
         * down the list — it re-offers the newest addresses for as long as the
         * schedule runs. That is what a warmup list is for.
         */
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_WARMUP, [
            'limit'           => 1,
            'ignore_cooldown' => true,
        ]);
        $newest = WarmupEmail::create(['email' => 'newest@example.com']);
        WarmupEmail::create(['email' => 'older@example.com'])
            ->forceFill(['created_at' => now()->subDay()])->save();

        $service = app(ScheduleRecipientService::class);
        $this->assertSame(['newest@example.com'], $service->sample($schedule, 5)->pluck('email')->all());

        $this->mailed($schedule, 'newest@example.com');

        // The same address, not the next one down: the run does not move on.
        $this->assertSame(['newest@example.com'], $service->sample($schedule, 5)->pluck('email')->all());
        $this->assertSame((int) $newest->id, (int) $service->sample($schedule, 5)->first()->id);
    }

    public function test_the_send_time_recheck_does_not_skip_a_rested_address(): void
    {
        /*
         * The failure this prevents: the audience query includes the address,
         * the job re-reads the cooldown anyway, and the run reports "100
         * skipped" to an operator who just asked for the opposite.
         */
        Mail::fake();
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, ['ignore_cooldown' => true]);
        $receiver = MailgunReceiver::create(['email' => 'rested@example.com', 'source' => 'manual']);
        $this->mailed($schedule, 'rested@example.com');

        $this->runListBatch(new SendScheduleListBatchJob(
            $schedule->id,
            (int) $site->id,
            EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            [(int) $receiver->id],
        ));

        Mail::assertSent(PromotionEmail::class, fn (PromotionEmail $mail): bool => $mail->hasTo('rested@example.com'));
    }

    public function test_the_newsletter_batch_recheck_sends_too(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey();
        // A custom campaign: the promotion stream's own 24-hour dedup does not
        // apply to it, so the cooldown is the only thing in the way — which is
        // what makes this the honest test of the switch on this path.
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_NEWSLETTERS, [
            'template'            => EmailSchedule::TEMPLATE_CUSTOM,
            'custom_from_name'    => 'Offers',
            'custom_from_address' => 'offers@example.com',
            'custom_subject'      => 'Today',
            'custom_html'         => '<p>Hi</p>',
            'ignore_cooldown'     => true,
        ]);
        Newsletter::create(['site_id' => $site->id, 'email' => 'sub@example.com']);
        $this->mailed($schedule, 'sub@example.com');

        (new SendPromotionBatchJob((int) $site->id, ['sub@example.com'], scheduleId: (int) $schedule->id))
            ->handle(app(PromotionEmailService::class), app(PromotionMailerFactory::class));

        $this->assertDatabaseHas('schedule_send_histories', [
            'email'  => 'sub@example.com',
            'status' => ScheduleSendHistory::STATUS_SENT,
            'email_schedule_id' => $schedule->id,
        ]);
    }

    // ── What it does NOT switch off ─────────────────────────────────────────

    public function test_the_site_opt_out_still_applies(): void
    {
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, ['ignore_cooldown' => true]);
        MailgunReceiver::create(['email' => 'gone@example.com', 'source' => 'manual']);
        Unsubscribe::create([
            'site_id' => $site->id,
            'email'   => 'gone@example.com',
            'type'    => Unsubscribe::TYPE_PROMOTION,
            // NOT NULL on this table: an opt-out is a moment, not a flag.
            'unsubscribed_at' => now(),
        ]);

        $this->assertSame(0, app(ScheduleRecipientService::class)->count($schedule));
    }

    public function test_the_receiver_lists_one_send_per_day_claim_still_applies(): void
    {
        // Two different rules with the same shape. The claim is the list's own
        // and is shared with the credential campaigns, so switching a
        // schedule's rest period off must not let one address take two sends
        // in a day.
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, ['ignore_cooldown' => true]);
        $receiver = MailgunReceiver::create(['email' => 'claimed@example.com', 'source' => 'manual']);

        DB::table('receiver_daily_claims')->insert([
            'mailgun_receiver_id' => $receiver->id,
            'claim_on'            => now()->toDateString(),
            'channel'             => 'mailgun',
            'credential_id'       => 1,
            'created_at'          => now(),
        ]);

        $this->assertSame(0, app(ScheduleRecipientService::class)->count($schedule));
    }

    public function test_the_newsletter_promotion_keeps_its_24_hour_dedup(): void
    {
        [$site] = $this->siteWithKey();
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_NEWSLETTERS, ['ignore_cooldown' => true]);
        Newsletter::create(['site_id' => $site->id, 'email' => 'sub@example.com']);

        /*
         * Written through the production path, not Eloquent::create().
         *
         * `sent_date` is a DATE column and the dedup matches it against the
         * two calendar days its window spans. recordAttempts() writes the bare
         * 'Y-m-d' the campaign writes; create() goes through the model's
         * `date` cast, which on SQLite stores '…-06 00:00:00' and no longer
         * equals '…-06'. The row then exists and the dedup still misses it —
         * a test-only miss, since MySQL's DATE column truncates either way,
         * but one that reads exactly like "the dedup is broken".
         */
        PromotionEmailHistory::recordAttempts(
            (int) $site->id,
            ['sub@example.com' => PromotionEmailHistory::STATUS_SUCCESS],
        );

        // The promotion stream's own record, shared with the after-verification
        // offer. It is not the schedule's cooldown and is not switched off with
        // it, so the same person cannot get two promotions in one day.
        $this->assertSame(0, app(ScheduleRecipientService::class)->count($schedule));
    }

    // ── The endpoint ────────────────────────────────────────────────────────

    public function test_the_api_saves_and_reports_the_switch_and_keeps_the_days(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'         => $site->id,
            'name'            => 'Warmup blast',
            'audience'        => EmailSchedule::AUDIENCE_WARMUP,
            'limit'           => 55,
            'cooldown_days'   => 2,
            'ignore_cooldown' => true,
            'frequency'       => 'daily',
            'time'            => '03:00',
            'active'          => true,
        ])->assertCreated()
            ->assertJsonPath('data.ignore_cooldown', true)
            // The number is kept, not cleared: unchecking the box has to give
            // the schedule back the window it already had.
            ->assertJsonPath('data.cooldown_days', 2);

        $this->assertDatabaseHas('email_schedules', [
            'name'            => 'Warmup blast',
            'ignore_cooldown' => true,
            'cooldown_days'   => 2,
        ]);
    }

    public function test_a_schedule_saved_without_the_field_keeps_the_rest_period(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'       => $site->id,
            'audience'      => EmailSchedule::AUDIENCE_NEWSLETTERS,
            'limit'         => 10,
            'cooldown_days' => 1,
            'frequency'     => 'daily',
            'time'          => '03:00',
        ])->assertCreated()->assertJsonPath('data.ignore_cooldown', false);
    }
}
