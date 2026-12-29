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
 * "My real unique clients" — one row per visitor, and the device split.
 *
 * The visits table answers "what happened"; this answers "who". They are two
 * different questions and the screen used to be able to ask only the first:
 * it could say how many distinct addresses there had been, but not what any
 * of them did.
 *
 * TWO THINGS ARE PINNED HERE ABOVE ALL:
 *
 *  - the grouped query runs under `ONLY_FULL_GROUP_BY`, which is on by
 *    default on MySQL 8 and on this installation. A column selected but not
 *    grouped or aggregated is a hard error there and a silently arbitrary
 *    value elsewhere, so every non-grouped column in the visitor query is
 *    wrapped in MIN/MAX/SUM/COUNT and this suite is what proves it;
 *
 *  - the visitor figures AGREE WITH THE TILES. A screen whose header says 38
 *    unique and whose client list holds 41 rows is worse than one with no
 *    client list, because both numbers look authoritative.
 */
class SpecialOfferVisitorsTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private SpecialOffer $offer;

    private SpecialOffer $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->site = Site::create([
            'name'    => 'Visitors Site',
            'slug'    => 'visitors-site',
            'domain'  => 'visitors.test',
            'api_key' => Hash::make(Site::generateApiKey()),
            'active'  => true,
        ]);

        $casino = Casino::factory()->create();
        $casino->sites()->attach($this->site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $special = BonusCategory::firstWhere('slug', 'special-offers')?->id;

        $this->offer = SpecialOffer::factory()->create(['casino_id' => $casino->id, 'bonus_category_id' => $special]);
        $this->other = SpecialOffer::factory()->create(['casino_id' => $casino->id, 'bonus_category_id' => $special]);

        $this->actingAs(User::factory()->create(), 'sanctum');
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $attributes */
    private function visit(?string $ip, array $attributes = []): SpecialOfferVisit
    {
        return SpecialOfferVisit::create(array_merge([
            'special_offer_id' => $this->offer->id,
            'site_id'          => $this->site->id,
            'visit_uuid'       => (string) Str::uuid(),
            'primary_ip'       => $ip,
            'open_count'       => 1,
            'claim_clicks'     => 0,
            'device_type'      => 'desktop',
            'created_at'       => Carbon::now(),
        ], $attributes));
    }

    /** The geography a lookup would have written for a visit's own address. */
    private function geo(SpecialOfferVisit $visit, string $ip, string $code, string $name): void
    {
        SpecialOfferVisitIp::create([
            'special_offer_visit_id' => $visit->id,
            'ip'                     => $ip,
            'ip_version'             => 4,
            'is_private'             => false,
            'is_mdns'                => false,
            'type'                   => SpecialOfferVisitIp::SITE_REPORTED,
            'source'                 => 'server_seen',
            'country_code'           => $code,
            'country'                => $name,
            'geo_resolved_at'        => Carbon::now(),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function visitors(string $query = ''): array
    {
        return $this->getJson('/api/v1/admin/special-offer-visits/visitors' . $query)
            ->assertOk()
            ->json('data');
    }

    /** @return array<string, mixed> */
    private function stats(string $query = ''): array
    {
        return $this->getJson('/api/v1/admin/special-offer-visits/stats' . $query)
            ->assertOk()
            ->json();
    }

    // ── one row per person, not per visit ───────────────────────────────────

    public function test_three_visits_from_one_address_are_one_client(): void
    {
        $this->visit('203.0.113.10');
        $this->visit('203.0.113.10', ['special_offer_id' => $this->other->id]);
        $this->visit('203.0.113.10');

        $rows = $this->visitors();

        $this->assertCount(1, $rows, 'one address is one client');
        $this->assertSame('203.0.113.10', $rows[0]['ip']);
        $this->assertSame(3, $rows[0]['visits']);
        $this->assertSame(2, $rows[0]['offers'], 'they looked at two different offers');
    }

    public function test_the_client_list_carries_what_that_client_did(): void
    {
        $this->visit('203.0.113.11', ['open_count' => 4, 'claim_clicks' => 2]);
        $this->visit('203.0.113.11', ['open_count' => 3, 'claim_clicks' => 1]);

        $row = $this->visitors()[0];

        $this->assertSame(2, $row['visits']);
        $this->assertSame(7, $row['opens'], 'opens are summed across the sessions');
        $this->assertSame(3, $row['claim_clicks'], 'so are the Claim presses');
    }

    public function test_the_busiest_client_is_first(): void
    {
        $this->visit('203.0.113.20', ['open_count' => 2]);
        $this->visit('203.0.113.21', ['open_count' => 9]);
        $this->visit('203.0.113.22', ['open_count' => 5]);

        $this->assertSame(
            ['203.0.113.21', '203.0.113.22', '203.0.113.20'],
            array_column($this->visitors(), 'ip'),
        );
    }

    public function test_the_client_count_matches_the_unique_tile(): void
    {
        $this->visit('203.0.113.30');
        $this->visit('203.0.113.30');
        $this->visit('203.0.113.31');

        $total = $this->getJson('/api/v1/admin/special-offer-visits/visitors/count')->assertOk()->json('total');

        $this->assertSame(2, $total);
        $this->assertSame($this->stats()['unique_ips_total'], $total, 'the tile and the list must not disagree');
        $this->assertCount(2, $this->visitors());
    }

    /*
     * A visit whose address could not be resolved has no identity, so it is
     * not a client. This is the SAME rule COUNT(DISTINCT) already applies to
     * the unique tiles — folding every unknown into one row would invent a
     * person who opened everything.
     */
    public function test_a_visit_with_no_address_is_not_a_client(): void
    {
        $this->visit(null);
        $this->visit('203.0.113.40');

        $this->assertCount(1, $this->visitors());
        $this->assertSame(1, $this->getJson('/api/v1/admin/special-offer-visits/visitors/count')->json('total'));
    }

    // ── geography ───────────────────────────────────────────────────────────

    public function test_a_client_carries_their_country(): void
    {
        $visit = $this->visit('203.0.113.50');
        $this->geo($visit, '203.0.113.50', 'DE', 'Germany');

        $row = $this->visitors()[0];

        $this->assertSame('DE', $row['country_code']);
        $this->assertSame('Germany', $row['country']);
    }

    /*
     * Geography is resolved by a queued job against a paid provider, so an
     * address recorded seconds ago has none yet. That client still belongs in
     * their own operator's list — a LEFT join, not an inner one.
     */
    public function test_a_client_with_no_lookup_yet_is_still_listed(): void
    {
        $this->visit('203.0.113.51');

        $row = $this->visitors()[0];

        $this->assertSame('203.0.113.51', $row['ip']);
        $this->assertNull($row['country_code']);
    }

    // ── the device split ────────────────────────────────────────────────────

    public function test_the_device_breakdown_partitions_the_whole_set(): void
    {
        $this->visit('203.0.113.60', ['device_type' => 'desktop']);
        $this->visit('203.0.113.61', ['device_type' => 'mobile']);
        $this->visit('203.0.113.62', ['device_type' => 'mobile']);
        $this->visit('203.0.113.63', ['device_type' => 'tablet']);
        $this->visit('203.0.113.64', ['device_type' => null]);

        $devices = collect($this->stats()['devices'])->keyBy('device_type');

        $this->assertSame(1, $devices['desktop']['visits']);
        $this->assertSame(2, $devices['mobile']['visits']);
        $this->assertSame(1, $devices['tablet']['visits']);
        $this->assertSame(1, $devices['unknown']['visits'], 'a visit with no user-agent is reported, not filed as desktop');

        $this->assertSame(
            $this->stats()['visits_total'],
            (int) collect($this->stats()['devices'])->sum('visits'),
            'the four buckets add up to the total',
        );
    }

    public function test_the_device_filter_narrows_everything_together(): void
    {
        $this->visit('203.0.113.70', ['device_type' => 'desktop', 'open_count' => 3]);
        $this->visit('203.0.113.71', ['device_type' => 'mobile', 'open_count' => 5]);
        $this->visit('203.0.113.72', ['device_type' => 'mobile', 'open_count' => 2]);

        $stats = $this->stats('?device_type=mobile');

        $this->assertSame(2, $stats['visits_total']);
        $this->assertSame(7, $stats['opens_total']);
        $this->assertSame(2, $stats['unique_ips_total']);

        // The client list follows the same filter — one control, one set.
        $this->assertSame(['203.0.113.71', '203.0.113.72'], array_column($this->visitors('?device_type=mobile'), 'ip'));

        $this->assertSame(
            1,
            $this->getJson('/api/v1/admin/special-offer-visits/count?device_type=desktop')->json('total'),
        );
    }

    public function test_the_unknown_device_bucket_is_selectable(): void
    {
        $this->visit('203.0.113.80', ['device_type' => 'desktop']);
        $this->visit('203.0.113.81', ['device_type' => null]);

        $this->assertSame(1, $this->stats('?device_type=unknown')['visits_total']);
        $this->assertSame(['203.0.113.81'], array_column($this->visitors('?device_type=unknown'), 'ip'));
    }

    /*
     * A value nobody offers must leave the screen showing EVERYTHING. A filter
     * that silently matches nothing reads as "you have no traffic".
     */
    public function test_an_unknown_device_value_is_ignored_rather_than_matched(): void
    {
        $this->visit('203.0.113.90');
        $this->visit('203.0.113.91');

        $this->assertSame(2, $this->stats('?device_type=smart-fridge')['visits_total']);
        $this->assertCount(2, $this->visitors('?device_type=smart-fridge'));
    }

    // ── paging ──────────────────────────────────────────────────────────────

    public function test_the_client_list_pages_and_says_whether_there_is_more(): void
    {
        foreach (range(1, 5) as $n) {
            $this->visit('203.0.113.' . (100 + $n), ['open_count' => 10 - $n]);
        }

        $first = $this->getJson('/api/v1/admin/special-offer-visits/visitors?per_page=2')->assertOk();
        $first->assertJsonCount(2, 'data');
        $this->assertTrue($first->json('meta.has_more'));

        $last = $this->getJson('/api/v1/admin/special-offer-visits/visitors?per_page=2&page=3')->assertOk();
        $last->assertJsonCount(1, 'data');
        $this->assertFalse($last->json('meta.has_more'), 'the final page says so, so the pager can stop');
    }

    /*
     * The order has to be TOTAL. Ordered by opens alone, two clients with the
     * same figure may come back in either order on either page, and a row can
     * appear on both pages while another appears on neither.
     */
    public function test_clients_with_equal_activity_still_page_without_repeating(): void
    {
        foreach (range(1, 6) as $n) {
            $this->visit('203.0.113.' . (200 + $n), ['open_count' => 1]);
        }

        $seen = [];

        foreach ([1, 2, 3] as $page) {
            foreach ($this->visitors('?per_page=2&page=' . $page) as $row) {
                $seen[] = $row['ip'];
            }
        }

        $this->assertCount(6, $seen);
        $this->assertSame($seen, array_values(array_unique($seen)), 'no address appears on two pages');
    }
}
