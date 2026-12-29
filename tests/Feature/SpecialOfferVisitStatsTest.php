<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Models\SpecialOfferVisit;
use App\Models\SpecialOfferVisitIp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Special Offers Visitors Ip Info" — what the numbers above the table mean.
 *
 * Every assertion here exists because the screen reported something that was
 * not true, and each failure had the same shape: a figure that LOOKED
 * plausible, was arithmetically wrong, and had no way of saying so.
 *
 *  - THE COUNTRY BREAKDOWN counted a visit once per country any of its
 *    addresses touched. A visit carries several — the transport peer, every
 *    proxy header, both browser probes — so the columns summed to far more
 *    than the visit total and the largest entry was the hosting country, which
 *    appeared on every single visit because `remote_addr` always does. Read as
 *    an audience, that said the United States was the biggest market. It was
 *    our own servers.
 *
 *  - `vpn_suspected` was `mismatch || ANY flagged address`, which is the same
 *    mistake in another column: both halves are true on essentially every
 *    visit for the same reason, and production read 95%.
 *
 *  - THE VISIT COUNT is sessions, not page opens — a reload inside the
 *    30-minute window increments `open_count` instead of adding a row — and
 *    nothing on the screen published the open count, which is the figure an
 *    owner means by "how many people opened this page".
 *
 *  - THE CONVERSION RATE was an integer percent, so every real value on this
 *    screen printed as "0%" beside a non-zero count.
 *
 * Written directly to the tables rather than through the public endpoint: what
 * is under test is the arithmetic of the read side, and the recorder has its
 * own suite ({@see SpecialOfferVisitTrackingTest}).
 */
class SpecialOfferVisitStatsTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private SpecialOffer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->site = Site::create([
            'name'    => 'Stats Site',
            'slug'    => 'stats-site',
            'domain'  => 'stats.test',
            'api_key' => Hash::make(Site::generateApiKey()),
            'active'  => true,
        ]);

        $casino = Casino::factory()->create();
        $casino->sites()->attach($this->site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $this->offer = SpecialOffer::factory()->create([
            'casino_id'         => $casino->id,
            'bonus_category_id' => BonusCategory::firstWhere('slug', 'special-offers')?->id,
        ]);

        $this->actingAs(User::factory()->create(), 'sanctum');
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    /** One visit anchored to `$primaryIp`, with `$opens` page opens. */
    private function visit(string $primaryIp, int $opens = 1, int $clicks = 0): SpecialOfferVisit
    {
        return SpecialOfferVisit::create([
            'special_offer_id' => $this->offer->id,
            'site_id'          => $this->site->id,
            'visit_uuid'       => (string) Str::uuid(),
            'primary_ip'       => $primaryIp,
            'open_count'       => $opens,
            'claim_clicks'     => $clicks,
            'created_at'       => Carbon::now(),
        ]);
    }

    /**
     * One address row on a visit, with the geography and the provider verdict
     * a lookup would have written.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function address(SpecialOfferVisit $visit, string $ip, string $type, array $attributes = []): SpecialOfferVisitIp
    {
        return SpecialOfferVisitIp::create(array_merge([
            'special_offer_visit_id' => $visit->id,
            'ip'                     => $ip,
            'ip_version'             => 4,
            'is_private'             => false,
            'is_mdns'                => false,
            'type'                   => $type,
            'source'                 => 'server_seen',
            'geo_resolved_at'        => Carbon::now(),
        ], $attributes));
    }

    /** @return array<string, mixed> */
    private function stats(string $query = ''): array
    {
        return $this->getJson('/api/v1/admin/special-offer-visits/stats' . $query)
            ->assertOk()
            ->json();
    }

    // ── the country breakdown ───────────────────────────────────────────────

    public function test_a_visit_is_counted_in_one_country_only(): void
    {
        /*
         * THE BUG, in its smallest form.
         *
         * One German visitor. The row also carries our Cloudflare hop and the
         * site's own server, both of which geolocate to the United States —
         * and both of which are recorded on every visit this platform takes.
         * Counted the old way this visitor was one German AND one American.
         */
        $visit = $this->visit('203.0.113.50');

        $this->address($visit, '203.0.113.50', SpecialOfferVisitIp::SITE_REPORTED, [
            'country_code' => 'DE', 'country' => 'Germany',
        ]);
        $this->address($visit, '198.51.100.10', 'cf_connecting_ip', [
            'country_code' => 'US', 'country' => 'United States',
        ]);
        $this->address($visit, '198.51.100.11', 'remote_addr', [
            'country_code' => 'US', 'country' => 'United States',
        ]);

        $countries = $this->stats()['top_countries'];

        $this->assertCount(1, $countries, 'one visit, one country');
        $this->assertSame('DE', $countries[0]['country_code']);
        $this->assertSame(1, $countries[0]['visitors']);
    }

    public function test_the_country_figures_add_up_to_the_visit_total(): void
    {
        // The property the old query could not hold, and the one an operator
        // checks first: the breakdown has to account for every visit exactly
        // once.
        foreach ([['1.1.1.1', 'DE'], ['1.1.1.2', 'DE'], ['1.1.1.3', 'GB'], ['1.1.1.4', 'FI']] as [$ip, $code]) {
            $visit = $this->visit($ip);
            $this->address($visit, $ip, SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => $code]);
            // Every one of them also carries our own hop, as production does.
            $this->address($visit, '198.51.100.10', 'remote_addr', ['country_code' => 'US']);
        }

        $stats = $this->stats();

        $counted = array_sum(array_column($stats['top_countries'], 'visits'))
            + $stats['countries_unresolved']['visits'];

        $this->assertSame($stats['visits_total'], $counted);
        $this->assertNotContains('US', array_column($stats['top_countries'], 'country_code'));
    }

    public function test_countries_report_people_sessions_and_opens(): void
    {
        // Two people in Germany; one of them reloaded the page three times, so
        // the three figures are deliberately all different.
        $first = $this->visit('1.1.1.1', opens: 3);
        $this->address($first, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE', 'country' => 'Germany']);

        $second = $this->visit('1.1.1.2', opens: 1);
        $this->address($second, '1.1.1.2', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);

        // The same person back later: a second session, not a second person.
        $again = $this->visit('1.1.1.1', opens: 2);
        $this->address($again, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);

        $germany = $this->stats()['top_countries'][0];

        $this->assertSame('DE', $germany['country_code']);
        $this->assertSame(2, $germany['visitors'], 'two people');
        $this->assertSame(3, $germany['visits'], 'three sessions');
        $this->assertSame(6, $germany['opens'], 'six page opens');
    }

    public function test_countries_are_ordered_by_people(): void
    {
        // Britain has more sessions, Germany more people. The owner asked how
        // many PEOPLE open the pages, so Germany leads.
        foreach (['2.2.2.1', '2.2.2.2', '2.2.2.3'] as $ip) {
            $visit = $this->visit($ip);
            $this->address($visit, $ip, SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);
        }

        foreach (range(1, 5) as $ignored) {
            $visit = $this->visit('3.3.3.1');
            $this->address($visit, '3.3.3.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'GB']);
        }

        $countries = $this->stats()['top_countries'];

        $this->assertSame('DE', $countries[0]['country_code']);
        $this->assertSame(3, $countries[0]['visitors']);
        $this->assertSame('GB', $countries[1]['country_code']);
        $this->assertSame(1, $countries[1]['visitors']);
        $this->assertSame(5, $countries[1]['visits']);
    }

    public function test_one_address_seen_under_two_header_names_is_not_two_visits(): void
    {
        /*
         * The unique key on the addresses table is (visit, ip, TYPE), so the
         * same address arriving as both `X-Visitor-IP` and in an
         * X-Forwarded-For chain is two rows. Joined ungrouped, this visit
         * would be counted twice in its own country.
         */
        $visit = $this->visit('1.1.1.1');
        $this->address($visit, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);
        $this->address($visit, '1.1.1.1', 'x_forwarded_for', ['country_code' => 'DE']);

        $germany = $this->stats()['top_countries'][0];

        $this->assertSame(1, $germany['visits']);
        $this->assertSame(1, $germany['visitors']);
    }

    public function test_a_visit_with_no_resolved_country_is_reported_not_dropped(): void
    {
        // Geography is resolved by a queued job against a paid provider, so
        // "not yet" and "quota spent" are ordinary states. Dropping these made
        // the breakdown quietly fall short of the total.
        $placed = $this->visit('1.1.1.1', opens: 2);
        $this->address($placed, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);

        $pending = $this->visit('4.4.4.4', opens: 5);
        $this->address($pending, '4.4.4.4', SpecialOfferVisitIp::SITE_REPORTED, ['geo_resolved_at' => null]);

        // No address at all — nothing to place it by.
        $this->visit('5.5.5.5');

        $unresolved = $this->stats()['countries_unresolved'];

        $this->assertSame(2, $unresolved['visits']);
        $this->assertSame(2, $unresolved['visitors']);
        $this->assertSame(6, $unresolved['opens']);
    }

    public function test_the_breakdown_follows_the_filters(): void
    {
        // The tiles, the badge and the table all run through one builder, and
        // the country table must not be the exception.
        $recent = $this->visit('1.1.1.1');
        $this->address($recent, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);

        $old = $this->visit('2.2.2.2');
        $old->forceFill(['created_at' => Carbon::now()->subDays(40)])->save();
        $this->address($old, '2.2.2.2', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'GB']);

        $codes = array_column($this->stats('?date_from=' . Carbon::now()->subDay()->toDateString())['top_countries'], 'country_code');

        $this->assertSame(['DE'], $codes);
    }

    public function test_the_address_filter_and_the_breakdown_query_the_same_table_without_colliding(): void
    {
        /*
         * The one filter combination that could have broken on the rewrite:
         * `?country_code=` is a `whereHas('ips')`, and the breakdown now JOINS
         * the same table. Two independent subqueries over one table is fine,
         * but it is worth pinning — and the RESULT is the interesting half.
         *
         * The filter asks "does this visit have ANY address in Germany", which
         * is what an operator searching for a country means. The breakdown
         * then still places each surviving visit by its OWN address, so a
         * German-filtered set can legitimately show a non-German row: the
         * visit below is a Briton whose proxy chain passes through Germany.
         */
        $german = $this->visit('1.1.1.1');
        $this->address($german, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);

        $viaGermany = $this->visit('2.2.2.2');
        $this->address($viaGermany, '2.2.2.2', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'GB']);
        $this->address($viaGermany, '3.3.3.3', 'x_forwarded_for', ['country_code' => 'DE']);

        $elsewhere = $this->visit('4.4.4.4');
        $this->address($elsewhere, '4.4.4.4', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'FI']);

        $stats = $this->stats('?country_code=DE');

        $this->assertSame(2, $stats['visits_total'], 'both visits touch Germany');

        $byCode = array_column($stats['top_countries'], 'visitors', 'country_code');

        $this->assertSame(1, $byCode['DE']);
        $this->assertSame(1, $byCode['GB'], 'placed by their own address, not by the filter');
    }

    // ── page opens ──────────────────────────────────────────────────────────

    public function test_opens_count_reloads_that_visits_cannot(): void
    {
        /*
         * The gap the owner reported. A reload inside the 30-minute window
         * reuses the row, so three opens are one visit — and before this the
         * screen published only the visit.
         */
        $visit = $this->visit('1.1.1.1', opens: 3);
        $this->address($visit, '1.1.1.1', SpecialOfferVisitIp::SITE_REPORTED, ['country_code' => 'DE']);

        $stats = $this->stats();

        $this->assertSame(1, $stats['visits_total']);
        $this->assertSame(3, $stats['opens_total']);
        $this->assertSame(3, $stats['opens_today']);
        $this->assertGreaterThanOrEqual($stats['visits_total'], $stats['opens_total']);
    }

    public function test_opens_follow_the_window_they_are_reported_for(): void
    {
        $this->visit('1.1.1.1', opens: 4);

        $old = $this->visit('2.2.2.2', opens: 7);
        $old->forceFill(['created_at' => Carbon::now()->subDays(10)])->save();

        $stats = $this->stats();

        $this->assertSame(4, $stats['opens_today']);
        $this->assertSame(11, $stats['opens_30d']);
        $this->assertSame(11, $stats['opens_total']);
    }

    // ── the conversion rate ─────────────────────────────────────────────────

    public function test_a_fraction_of_a_percent_is_not_reported_as_zero(): void
    {
        // 1 clicked visit in 200 is 0.5%. As an integer percent it printed as
        // "0%" beside a non-zero count, which reads as a broken tile.
        foreach (range(1, 199) as $n) {
            $this->visit('10.0.' . intdiv($n, 250) . '.' . ($n % 250));
        }

        $this->visit('10.9.9.9', clicks: 1);

        $stats = $this->stats();

        $this->assertSame(200, $stats['visits_total']);
        $this->assertSame(1, $stats['clicked_visits']);
        $this->assertSame(0.5, $stats['click_rate_percent']);
    }

    // ── the VPN verdict ─────────────────────────────────────────────────────

    public function test_our_own_hop_being_a_hosting_range_does_not_flag_the_visitor(): void
    {
        /*
         * THE 95% BUG. Every visit carries the transport peer, which on this
         * platform is Cloudflare or the load balancer — a hosting range by
         * definition. Flagging a visit because SOME address on it is hosted
         * measured our infrastructure, not anybody's browsing.
         */
        $visit = $this->visit('203.0.113.50');

        $this->address($visit, '203.0.113.50', SpecialOfferVisitIp::SITE_REPORTED, [
            'country_code' => 'DE', 'is_proxy' => false, 'is_vpn' => false, 'is_hosting' => false,
        ]);
        $this->address($visit, '198.51.100.10', 'remote_addr', [
            'country_code' => 'US', 'is_hosting' => true,
        ]);

        $visit->refreshDerivedFlags();

        $this->assertTrue($visit->fresh()->ip_mismatch, 'the addresses still disagree, and that is still recorded');
        $this->assertFalse($visit->fresh()->vpn_suspected);
        // Compared numerically: json_encode drops the fraction on a whole
        // number, so 0.0 arrives as an int and a strict compare would be
        // asserting about the serialiser rather than about the figure.
        $this->assertEqualsWithDelta(0, $this->stats()['vpn_percent'], 0.01);
    }

    public function test_a_flagged_visitor_address_is_still_suspected(): void
    {
        // The other direction, so the fix cannot have been "always false".
        $visit = $this->visit('203.0.113.50');

        $this->address($visit, '203.0.113.50', SpecialOfferVisitIp::SITE_REPORTED, [
            'country_code' => 'DE', 'is_vpn' => true,
        ]);
        $this->address($visit, '198.51.100.10', 'remote_addr', ['is_hosting' => true]);

        $visit->refreshDerivedFlags();

        $this->assertTrue($visit->fresh()->vpn_suspected);

        $stats = $this->stats();

        $this->assertSame(1, $stats['vpn_suspected']);
        $this->assertEqualsWithDelta(100, $stats['vpn_percent'], 0.01);
    }

    public function test_a_visit_with_no_verdict_is_not_suspected(): void
    {
        // An unknown must never be published as a positive.
        $visit = $this->visit('203.0.113.50');
        $this->address($visit, '203.0.113.50', SpecialOfferVisitIp::SITE_REPORTED, ['geo_resolved_at' => null]);

        $visit->refreshDerivedFlags();

        $this->assertFalse($visit->fresh()->vpn_suspected);
    }
}
