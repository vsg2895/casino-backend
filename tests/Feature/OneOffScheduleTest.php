<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendScheduledPromotionJob;
use App\Models\EmailSchedule;
use App\Models\ReceiverTag;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * `frequency = once`: run at one exact moment, then never again.
 *
 * The recurring cadences are asserted alongside the one-off throughout, because
 * the thing most worth proving is that nothing about them changed.
 */
class OneOffScheduleTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private function onceAt(Site $site, string $when, array $attrs = []): EmailSchedule
    {
        $at = Carbon::parse($when);

        return EmailSchedule::create([
            'site_id'       => $site->id,
            'name'          => 'One-off blast',
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 100,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_ONCE,
            'run_once_at'   => $at,
            // Derived, exactly as the Form Request derives it — the dispatcher
            // pre-filters on this column for every schedule in the network.
            'time'          => $at->format('H:i'),
            'active'        => true,
            ...$attrs,
        ]);
    }

    private function daily(Site $site, string $time): EmailSchedule
    {
        return EmailSchedule::create([
            'site_id'       => $site->id,
            'name'          => 'Daily blast',
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 100,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => $time,
            'active'        => true,
        ]);
    }

    // ── when it fires ───────────────────────────────────────────────────────

    public function test_it_fires_in_its_own_minute_and_not_before(): void
    {
        [$site] = $this->siteWithKey();
        $once = $this->onceAt($site, '2027-01-20 18:33:00');

        $this->assertFalse($once->isDue(Carbon::parse('2027-01-20 18:32:59')));
        $this->assertTrue($once->isDue(Carbon::parse('2027-01-20 18:33:00')));
    }

    public function test_a_run_lost_to_a_restart_is_still_sent_inside_the_catch_up_window(): void
    {
        [$site] = $this->siteWithKey();
        $once = $this->onceAt($site, '2027-01-20 18:33:00');

        // A one-off has no tomorrow: without this window a cron tick lost to a
        // deploy would mean the campaign simply never went out.
        $this->assertTrue($once->isDue(Carbon::parse('2027-01-20 18:41:00')));
        $this->assertFalse($once->isDue(Carbon::parse('2027-01-20 18:49:00')));
    }

    public function test_it_never_fires_on_another_day(): void
    {
        [$site] = $this->siteWithKey();
        $once = $this->onceAt($site, '2027-01-20 18:33:00');

        $this->assertFalse($once->isDue(Carbon::parse('2027-01-21 18:33:00')));
        $this->assertFalse($once->isDue(Carbon::parse('2027-01-19 18:33:00')));
    }

    public function test_once_it_has_run_it_is_never_due_again(): void
    {
        [$site] = $this->siteWithKey();
        $once = $this->onceAt($site, '2027-01-20 18:33:00');

        // last_run_at is written by the dispatcher's atomic claim BEFORE
        // anything fans out, so this is also what stops a second worker.
        $once->forceFill(['last_run_at' => Carbon::parse('2027-01-20 18:33:00')])->save();

        $this->assertFalse($once->fresh()->isDue(Carbon::parse('2027-01-20 18:33:00')));
        $this->assertTrue($once->fresh()->onceCompleted());
    }

    public function test_a_one_off_with_no_date_never_fires(): void
    {
        [$site] = $this->siteWithKey();
        $broken = $this->onceAt($site, '2027-01-20 18:33:00');
        $broken->forceFill(['run_once_at' => null])->save();

        // Half-filled by an admin. Refusing beats guessing a date for a campaign.
        $this->assertFalse($broken->fresh()->isDue(Carbon::parse('2027-01-20 18:33:00')));
    }

    public function test_an_inactive_one_off_never_fires(): void
    {
        [$site] = $this->siteWithKey();
        $once = $this->onceAt($site, '2027-01-20 18:33:00', ['active' => false]);

        $this->assertFalse($once->isDue(Carbon::parse('2027-01-20 18:33:00')));
    }

    // ── nothing about the recurring cadences moved ──────────────────────────

    public function test_a_daily_schedule_is_unaffected_by_the_new_branch(): void
    {
        [$site] = $this->siteWithKey();
        $daily = $this->daily($site, '18:33');

        $this->assertTrue($daily->isDue(Carbon::parse('2027-01-20 18:33:00')));
        $this->assertTrue($daily->isDue(Carbon::parse('2027-01-21 18:33:00')));
        // Still exact-minute: the catch-up window belongs to the one-off alone.
        $this->assertFalse($daily->isDue(Carbon::parse('2027-01-20 18:41:00')));
    }

    // ── the dispatcher ──────────────────────────────────────────────────────

    public function test_the_dispatcher_queues_it_in_the_catch_up_window_and_claims_the_minute(): void
    {
        Queue::fake();

        [$site] = $this->siteWithKey();
        $once = $this->onceAt($site, '2027-01-20 18:33:00');

        // Eight minutes late: the pre-filter has to load the row at a minute
        // its `time` column does not match.
        Carbon::setTestNow('2027-01-20 18:41:00');

        $this->artisan('promotions:dispatch-due')->assertSuccessful();

        Queue::assertPushed(SendScheduledPromotionJob::class);
        $this->assertNotNull($once->fresh()->last_run_at);

        Carbon::setTestNow();
    }

    public function test_the_dispatcher_will_not_queue_it_a_second_time(): void
    {
        Queue::fake();

        [$site] = $this->siteWithKey();
        $this->onceAt($site, '2027-01-20 18:33:00');

        Carbon::setTestNow('2027-01-20 18:33:00');
        $this->artisan('promotions:dispatch-due')->assertSuccessful();

        // A minute later, still inside the catch-up window — and already run.
        Carbon::setTestNow('2027-01-20 18:34:00');
        $this->artisan('promotions:dispatch-due')->assertSuccessful();

        Queue::assertPushed(SendScheduledPromotionJob::class, 1);

        Carbon::setTestNow();
    }

    // ── the admin endpoints ─────────────────────────────────────────────────

    public function test_saving_a_one_off_derives_its_time_from_the_date(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $when = Carbon::now()->addDay()->setTime(18, 33);

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_ONCE,
            'run_once_at'   => $when->format('Y-m-d H:i'),
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertCreated();

        $schedule = EmailSchedule::sole();

        // The form shows one control; `time` is filled from it so the
        // dispatcher's pre-filter keeps working untouched.
        $this->assertSame('18:33', substr((string) $schedule->time, 0, 5));
        $this->assertSame($when->format('Y-m-d H:i'), $schedule->run_once_at?->format('Y-m-d H:i'));
    }

    public function test_a_one_off_in_the_past_is_refused(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_ONCE,
            'run_once_at'   => Carbon::now()->subHour()->format('Y-m-d H:i'),
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertStatus(422)->assertJsonValidationErrors('run_once_at');
    }

    public function test_a_one_off_with_no_date_is_refused(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_ONCE,
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertStatus(422)->assertJsonValidationErrors('run_once_at');
    }

    public function test_moving_the_date_of_a_sent_one_off_lets_it_run_again(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $schedule = $this->onceAt($site, Carbon::now()->addDay()->format('Y-m-d H:i:s'));
        $schedule->forceFill(['last_run_at' => Carbon::now()])->save();

        $newWhen = Carbon::now()->addDays(3)->setTime(9, 0);

        $this->putJson("/api/v1/admin/schedules/{$schedule->id}", [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_ONCE,
            'run_once_at'   => $newWhen->format('Y-m-d H:i'),
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertOk();

        // Otherwise the admin moves the date, saves, and watches nothing
        // happen forever with no explanation.
        $this->assertNull($schedule->fresh()->last_run_at);
    }

    public function test_editing_a_sent_one_off_without_moving_it_keeps_the_run(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $when = Carbon::now()->addDay()->setTime(9, 0);
        $schedule = $this->onceAt($site, $when->format('Y-m-d H:i:s'));
        $ranAt = Carbon::now()->startOfMinute();
        $schedule->forceFill(['last_run_at' => $ranAt])->save();

        $this->putJson("/api/v1/admin/schedules/{$schedule->id}", [
            'site_id'       => $site->id,
            'name'          => 'Renamed, same date',
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_ONCE,
            'run_once_at'   => $when->format('Y-m-d H:i'),
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertOk();

        // Renaming a campaign that already went out must not re-arm it.
        $this->assertNotNull($schedule->fresh()->last_run_at);
        $this->assertSame('Renamed, same date', $schedule->fresh()->name);
    }

    public function test_switching_a_one_off_to_daily_clears_its_date(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $schedule = $this->onceAt($site, Carbon::now()->addDay()->format('Y-m-d H:i:s'));

        $this->putJson("/api/v1/admin/schedules/{$schedule->id}", [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '07:15',
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertOk();

        // Cleared the same way switching cadence clears the weekday and the
        // day of month, so no stale value can be read later.
        $this->assertNull($schedule->fresh()->run_once_at);
        $this->assertSame('07:15', substr((string) $schedule->fresh()->time, 0, 5));
    }

    // ── tags on the same form ───────────────────────────────────────────────

    public function test_tags_are_saved_with_the_schedule(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $tag = ReceiverTag::findOrCreateNamed('VIP');

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '03:00',
            'provider'      => EmailSchedule::PROVIDER_SMTP,
            'tag_ids'       => [$tag->id],
        ])->assertCreated()->assertJsonPath('data.tags.0.name', 'VIP');

        $this->assertSame([$tag->id], EmailSchedule::sole()->tagIds());
    }

    public function test_tags_are_refused_on_the_newsletters_audience(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $tag = ReceiverTag::findOrCreateNamed('VIP');

        $this->postJson('/api/v1/admin/schedules', [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_NEWSLETTERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '03:00',
            'provider'      => EmailSchedule::PROVIDER_SMTP,
            'tag_ids'       => [$tag->id],
        ])->assertStatus(422)->assertJsonValidationErrors('tag_ids');
    }

    public function test_a_save_that_omits_tag_ids_leaves_the_selection_alone(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $tag = ReceiverTag::findOrCreateNamed('VIP');

        $schedule = $this->daily($site, '03:00');
        $schedule->tags()->sync([$tag->id]);

        // A client that predates tags must not un-tag a campaign by saving.
        $this->putJson("/api/v1/admin/schedules/{$schedule->id}", [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '03:00',
            'provider'      => EmailSchedule::PROVIDER_SMTP,
        ])->assertOk();

        $this->assertSame([$tag->id], $schedule->fresh()->tagIds());
    }

    public function test_an_empty_tag_array_clears_the_selection(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $tag = ReceiverTag::findOrCreateNamed('VIP');

        $schedule = $this->daily($site, '03:00');
        $schedule->tags()->sync([$tag->id]);

        $this->putJson("/api/v1/admin/schedules/{$schedule->id}", [
            'site_id'       => $site->id,
            'template'      => EmailSchedule::TEMPLATE_PROMOTION,
            'audience'      => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'limit'         => 50,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '03:00',
            'provider'      => EmailSchedule::PROVIDER_SMTP,
            'tag_ids'       => [],
        ])->assertOk();

        $this->assertSame([], $schedule->fresh()->tagIds());
    }
}
