<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Site;
use App\Models\SpecialOffer;
use App\Models\SpecialOfferVisit;
use App\Models\SpecialOfferVisitIp;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The retention window on "Special Offers Visitors Ip Info".
 *
 * Two things are worth pinning here and nothing else is. First, that the sweep
 * takes the ADDRESS rows with the visit: they outnumber the visits several to
 * one and they are the rows that actually hold personal data, so a prune that
 * quietly left them behind would look like it worked while deleting the index
 * card and keeping the file. Second, that the scheduled invocation carries
 * `--force` — without it an unattended run refuses at the confirmation prompt
 * and the table grows for ever while a green cron line says otherwise.
 */
class PruneSpecialOfferVisitsTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private SpecialOffer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-30 02:00:00');

        $this->site = Site::factory()->create();
        $this->offer = SpecialOffer::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** A visit recorded this many days ago, with two addresses attached. */
    private function visit(int $daysAgo): SpecialOfferVisit
    {
        $visit = SpecialOfferVisit::create([
            'special_offer_id' => $this->offer->id,
            'site_id'          => $this->site->id,
            'visit_uuid'       => (string) \Illuminate\Support\Str::uuid(),
            'primary_ip'       => '203.0.113.' . $daysAgo,
        ]);

        foreach (['remote_addr', 'x_forwarded_for'] as $type) {
            SpecialOfferVisitIp::create([
                'special_offer_visit_id' => $visit->id,
                'ip'                     => '203.0.113.' . $daysAgo,
                'type'                   => $type,
                'source'                 => 'server_seen',
            ]);
        }

        // created_at is managed by the model, so it is written afterwards.
        SpecialOfferVisit::whereKey($visit->id)->update([
            'created_at' => Carbon::now()->subDays($daysAgo),
        ]);

        return $visit->refresh();
    }

    public function test_it_deletes_visits_past_the_window_with_their_addresses(): void
    {
        $old = $this->visit(45);
        $alsoOld = $this->visit(31);
        $recent = $this->visit(29);

        $this->artisan('special-offer-visits:prune --force')->assertSuccessful();

        $this->assertDatabaseMissing('special_offer_visits', ['id' => $old->id]);
        $this->assertDatabaseMissing('special_offer_visits', ['id' => $alsoOld->id]);
        $this->assertDatabaseHas('special_offer_visits', ['id' => $recent->id]);

        // The addresses went with them, and only with them.
        $this->assertDatabaseMissing('special_offer_visit_ips', ['special_offer_visit_id' => $old->id]);
        $this->assertDatabaseMissing('special_offer_visit_ips', ['special_offer_visit_id' => $alsoOld->id]);
        $this->assertSame(2, SpecialOfferVisitIp::where('special_offer_visit_id', $recent->id)->count());
        $this->assertSame(2, SpecialOfferVisitIp::count());
    }

    public function test_the_window_is_configurable(): void
    {
        $this->visit(10);
        $keeper = $this->visit(3);

        $this->artisan('special-offer-visits:prune --days=7 --force')->assertSuccessful();

        $this->assertSame(1, SpecialOfferVisit::count());
        $this->assertDatabaseHas('special_offer_visits', ['id' => $keeper->id]);
    }

    public function test_a_day_zero_window_is_refused_rather_than_deleting_everything(): void
    {
        // `--days=0` would mean "older than now", i.e. the whole table. A
        // retention command must not read a typo as an instruction to empty it.
        $this->visit(1);

        $this->artisan('special-offer-visits:prune --days=0 --force')->assertExitCode(2);

        $this->assertSame(1, SpecialOfferVisit::count());
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $this->visit(40);

        $this->artisan('special-offer-visits:prune --dry-run')
            ->expectsOutputToContain('Would delete: 1 visit(s) and 2 address row(s)')
            ->assertSuccessful();

        $this->assertSame(1, SpecialOfferVisit::count());
        $this->assertSame(2, SpecialOfferVisitIp::count());
    }

    public function test_an_unattended_run_without_force_deletes_nothing_and_says_so(): void
    {
        $this->visit(40);

        // --no-interaction is what a cron looks like to Symfony, and the branch
        // under test is the one a cron would hit.
        $this->artisan('special-offer-visits:prune --no-interaction')
            ->expectsOutputToContain('Refusing to delete without confirmation')
            ->assertExitCode(2);

        $this->assertSame(1, SpecialOfferVisit::count());
    }

    public function test_an_empty_window_is_not_an_error(): void
    {
        $this->visit(2);

        $this->artisan('special-offer-visits:prune --force')
            ->expectsOutputToContain('Nothing to prune')
            ->assertSuccessful();

        $this->assertSame(1, SpecialOfferVisit::count());
    }

    public function test_it_runs_every_night_and_carries_force(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'special-offer-visits:prune'));

        $this->assertCount(1, $events, 'the prune must be scheduled exactly once');

        $event = $events->first();

        $this->assertSame('40 3 * * *', $event->expression, 'nightly, clear of the other sweeps');
        $this->assertStringContainsString(
            '--force',
            (string) $event->command,
            'without --force an unattended run refuses at the prompt and the table never shrinks',
        );
    }
}
