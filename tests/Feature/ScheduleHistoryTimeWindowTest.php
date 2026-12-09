<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EmailSchedule;
use App\Models\ScheduleSendHistory;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Email History → Schedules, narrowed to a time rather than a whole day.
 *
 * ── The situation these pin ─────────────────────────────────────────────────
 *
 * A schedule's `time` is matched against the SERVER clock (`app.timezone`,
 * UTC), while the Sent column — and "Last run" on the Schedules screen — is an
 * instant rendered in the operator's own zone. For an operator in Asia/Yerevan
 * (UTC+4) a campaign configured to run at 19:15 is therefore listed as having
 * run at 23:15, and 23:15 is the number they will type into the filter.
 *
 * So the window has to be read in THEIR zone, and it has to accept a time at
 * all: a daily campaign's runs are minutes apart, and a whole day of a list
 * that sends every day narrows nothing.
 */
class ScheduleHistoryTimeWindowTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private const string ZONE = 'Asia/Yerevan';

    /** One history row, stamped at an exact UTC instant. */
    private function sendAt(Site $site, EmailSchedule $schedule, string $utc, string $email): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

        ScheduleSendHistory::record([[
            'email_schedule_id' => $schedule->id,
            'schedule_name'     => $schedule->name,
            'site_id'           => $site->id,
            'audience'          => EmailSchedule::AUDIENCE_NEWSLETTERS,
            'recipient_id'      => null,
            'email'             => $email,
            'template'          => 'promotion',
            'provider'          => 'sendgrid',
            'credential_id'     => 1,
            'credential_label'  => 'SendGrid · Main',
            'from_address'      => 'offers@example.com',
            'status'            => ScheduleSendHistory::STATUS_SENT,
            'error'             => null,
        ]]);

        Carbon::setTestNow();
    }

    /** @return array{Site, EmailSchedule} */
    private function campaign(): array
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $schedule = EmailSchedule::create([
            'site_id'       => $site->id,
            'name'          => 'Nightly offers',
            'audience'      => EmailSchedule::AUDIENCE_NEWSLETTERS,
            'limit'         => 100,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            // Server time. The operator sees this run as 23:15.
            'time'          => '19:15',
            'active'        => true,
        ]);

        return [$site, $schedule];
    }

    public function test_a_single_run_can_be_isolated_by_its_time_in_the_operators_zone(): void
    {
        [$site, $schedule] = $this->campaign();

        // Three nights of the same 19:15 UTC campaign, plus one other run.
        $this->sendAt($site, $schedule, '2026-12-08 19:15:12', 'mon@example.com');
        $this->sendAt($site, $schedule, '2026-12-09 19:15:40', 'tue@example.com');
        $this->sendAt($site, $schedule, '2026-12-09 07:30:00', 'morning@example.com');

        /*
         * 23:15 on the 9th, Yerevan — what the Sent column shows for the 19:15
         * UTC run. `from` and `to` are the SAME minute, which is the obvious
         * way to ask for one run and must not come back empty.
         */
        $this->getJson(
            '/api/v1/admin/schedule-history'
            . '?from=2026-12-09T23:15&to=2026-12-09T23:15&tz=' . self::ZONE,
        )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'tue@example.com');
    }

    public function test_the_count_badge_narrows_with_the_listing(): void
    {
        [$site, $schedule] = $this->campaign();

        $this->sendAt($site, $schedule, '2026-12-09 19:15:40', 'tue@example.com');
        $this->sendAt($site, $schedule, '2026-12-09 07:30:00', 'morning@example.com');

        // The badge quotes a number, so it must be filtered by the same window
        // — the two share one builder precisely so they cannot disagree.
        $this->getJson(
            '/api/v1/admin/schedule-history/count'
            . '?from=2026-12-09T23:15&to=2026-12-09T23:15&tz=' . self::ZONE,
        )->assertExactJson(['total' => 1]);
    }

    public function test_the_same_wall_clock_time_means_different_instants_in_different_zones(): void
    {
        [$site, $schedule] = $this->campaign();

        $this->sendAt($site, $schedule, '2026-12-09 19:15:40', 'tue@example.com');

        // Yerevan's 23:15 finds it...
        $this->getJson('/api/v1/admin/schedule-history/count?from=2026-12-09T23:15&to=2026-12-09T23:15&tz=' . self::ZONE)
            ->assertExactJson(['total' => 1]);

        // ...and UTC's 23:15 does not, because that is four hours later. This
        // is the whole reason `tz` travels with the filter.
        $this->getJson('/api/v1/admin/schedule-history/count?from=2026-12-09T23:15&to=2026-12-09T23:15&tz=UTC')
            ->assertExactJson(['total' => 0]);

        $this->getJson('/api/v1/admin/schedule-history/count?from=2026-12-09T19:15&to=2026-12-09T19:15&tz=UTC')
            ->assertExactJson(['total' => 1]);
    }

    public function test_a_date_with_no_time_still_means_the_whole_local_day(): void
    {
        [$site, $schedule] = $this->campaign();

        // 20:30 UTC on the 9th is 00:30 on the 10th in Yerevan — the row the
        // old day-only filter existed to place correctly. Still placed there.
        $this->sendAt($site, $schedule, '2026-12-09 20:30:00', 'after-midnight@example.com');

        $this->getJson('/api/v1/admin/schedule-history/count?from=2026-12-10&to=2026-12-10&tz=' . self::ZONE)
            ->assertExactJson(['total' => 1]);
        $this->getJson('/api/v1/admin/schedule-history/count?from=2026-12-09&to=2026-12-09&tz=' . self::ZONE)
            ->assertExactJson(['total' => 0]);
    }

    public function test_an_unreadable_window_shows_everything_rather_than_nothing(): void
    {
        [$site, $schedule] = $this->campaign();

        $this->sendAt($site, $schedule, '2026-12-09 19:15:40', 'tue@example.com');

        // A stale bookmark from before the pickers carried a time, or any other
        // value nobody can read. An empty table here would read as "there were
        // no sends", which is a lie about the data.
        $this->getJson('/api/v1/admin/schedule-history/count?from=09.12.2026&to=whenever&tz=' . self::ZONE)
            ->assertExactJson(['total' => 1]);
    }
}
