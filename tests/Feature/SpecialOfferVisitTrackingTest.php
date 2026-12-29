<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ResolveVisitGeoInfo;
use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Models\SpecialOfferVisit;
use App\Models\SpecialOfferVisitIp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class SpecialOfferVisitTrackingTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->key = Site::generateApiKey();

        $this->site = Site::create([
            'name'    => 'Tracking Site',
            'slug'    => 'tracking-site',
            'domain'  => 'tracking.test',
            'api_key' => Hash::make($this->key),
            'active'  => true,
        ]);
    }

    private function offer(?string $categorySlug = null): SpecialOffer
    {
        $casino = Casino::factory()->create();
        $casino->sites()->attach($this->site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $categoryId = null;

        if ($categorySlug !== null) {
            /*
             * FIND BEFORE CREATE. A migration already seeds the standard bonus
             * categories, `special-offers` among them, and BonusCategory uses
             * spatie/laravel-sluggable — so creating a second "Special Offers"
             * here does not fail, it silently gets the slug `special-offers-1`
             * and stops being the category the feature looks for. The first
             * run of this suite failed exactly that way.
             */
            $categoryId = BonusCategory::firstWhere('slug', $categorySlug)?->id;

            if ($categoryId === null) {
                $category = new BonusCategory([
                    'name'     => ucwords(str_replace('-', ' ', $categorySlug)),
                    'position' => 0,
                    'active'   => true,
                ]);
                $category->save();
                $categoryId = $category->id;

                // Pin the slug: the generator derives it from the name, and
                // this test needs the exact value it asked for.
                $category->forceFill(['slug' => $categorySlug])->save();
            }
        }

        return SpecialOffer::factory()->create([
            'casino_id'         => $casino->id,
            'bonus_category_id' => $categoryId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function track(array $payload, array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            "/api/v1/public/sites/{$this->site->slug}/special-offer-visits",
            $payload,
            array_merge(['X-Site-Key' => $this->key], $headers)
        );
    }

    /** @return array<string, mixed> */
    private function payload(SpecialOffer $offer, array $extra = []): array
    {
        return array_merge([
            'visit_uuid'       => (string) Str::uuid(),
            'special_offer_id' => $offer->id,
            'page_url'         => 'https://tracking.test/special-offers/x',
            'consent'          => 'all',
        ], $extra);
    }

    // ── what counts as a special offer ──────────────────────────────────────

    public function test_offer_in_the_special_offers_category_is_tracked(): void
    {
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer))->assertStatus(201);

        $this->assertDatabaseCount('special_offer_visits', 1);
    }

    public function test_uncategorised_offer_is_tracked(): void
    {
        // The admin promises this in its own helper text: an uncategorised
        // offer still appears on the Special Offers page.
        $offer = $this->offer(null);

        $this->track($this->payload($offer))->assertStatus(201);

        $this->assertDatabaseCount('special_offer_visits', 1);
        $this->assertTrue($offer->fresh()->isSpecialOffer());
    }

    public function test_offer_in_another_category_is_not_tracked(): void
    {
        /*
         * THE SCREEN'S SCOPE, confirmed by the owner on 2026-12-29 after the
         * gate was briefly removed: this report is about the Special Offers,
         * so a Free Spins or Cashback page's traffic is not recorded here.
         *
         * 204 and no row — the visitor is never shown an error for it.
         */
        $offer = $this->offer('free-spins');

        $this->track($this->payload($offer))->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 0);
        $this->assertFalse($offer->fresh()->isSpecialOffer());
    }

    // ── the Claim press ─────────────────────────────────────────────────────

    /*
     * PHASE 3, which had no coverage at all until 2026-12-29 — and which only
     * one of the 33 sites was calling, because the proxy route it posts to
     * existed only on betpulsehq. The admin's conversion rate was therefore
     * one site's numerator over the whole network's denominator, and the owner
     * reported it as "my click count is very small".
     */
    private function claim(string $visitUuid): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            "/api/v1/public/sites/{$this->site->slug}/special-offer-visits/{$visitUuid}/claim-click",
            [],
            ['X-Site-Key' => $this->key],
        );
    }

    public function test_a_claim_press_is_counted_against_its_visit(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload)->assertStatus(201);
        $this->claim($payload['visit_uuid'])->assertNoContent();

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertSame(1, $visit->claim_clicks);
        $this->assertNotNull($visit->last_claim_click_at);
    }

    public function test_pressing_claim_twice_counts_twice(): void
    {
        // Summed, not flagged: the admin publishes both "how many presses" and
        // "how many visits pressed", and they are different questions.
        $payload = $this->payload($this->offer('special-offers'));

        $this->track($payload)->assertStatus(201);
        $this->claim($payload['visit_uuid']);
        $this->claim($payload['visit_uuid']);

        $this->assertSame(2, SpecialOfferVisit::firstOrFail()->claim_clicks);
    }

    /*
     * A Free Spins page records no visit (the gate above), so there is nothing
     * for a press there to attach to and the endpoint must say so quietly
     * rather than inventing a row. Pinned, because the alternative — creating
     * a visit on a press — would silently re-open the scope the gate closes.
     */
    public function test_a_claim_press_on_an_untracked_offer_writes_nothing(): void
    {
        $payload = $this->payload($this->offer('free-spins'));

        $this->track($payload)->assertNoContent();
        $this->claim($payload['visit_uuid'])->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 0);
    }

    // ── a Claim press from a LIST ───────────────────────────────────────────

    /** A press on a card, with no prior visit to the offer's own page. */
    private function listingClaim(int $offerId, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            "/api/v1/public/sites/{$this->site->slug}/special-offer-visits/listing-claim-click",
            array_merge(['special_offer_id' => $offerId], $extra),
            ['X-Site-Key' => $this->key],
        );
    }

    /*
     * THE GAP THIS CLOSES. The Claim button is on the home page, on
     * `/special-offers`, on `/bonuses/<type>` and on a casino's page, and a
     * press there used to be recorded nowhere at all — which is most of the
     * difference between this screen and what the affiliate programme counts.
     */
    public function test_a_press_from_a_list_is_recorded_without_any_prior_visit(): void
    {
        $offer = $this->offer('special-offers');

        $this->listingClaim($offer->id)->assertNoContent();

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertSame(1, $visit->claim_clicks);
        $this->assertNotNull($visit->last_claim_click_at);
        $this->assertSame($offer->id, $visit->special_offer_id);
    }

    /*
     * open_count 0 IS THE DESIGN, not an oversight: the offer page was never
     * opened, so the Opens figures must stay literally true.
     */
    public function test_a_press_from_a_list_counts_no_page_open(): void
    {
        $this->listingClaim($this->offer('special-offers')->id);

        $this->assertSame(0, SpecialOfferVisit::firstOrFail()->open_count);
    }

    public function test_a_press_from_a_list_folds_into_a_session_already_open(): void
    {
        // Read the offer page, then press Claim on a card further down. One
        // person, one session: one open and one press, not two sessions.
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload)->assertStatus(201);
        $this->listingClaim($offer->id)->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 1);

        $visit = SpecialOfferVisit::firstOrFail();
        $this->assertSame(1, $visit->open_count);
        $this->assertSame(1, $visit->claim_clicks);
    }

    public function test_two_presses_from_a_list_are_one_session_and_two_clicks(): void
    {
        $offer = $this->offer('special-offers');

        $this->listingClaim($offer->id);
        $this->listingClaim($offer->id);

        $this->assertDatabaseCount('special_offer_visits', 1);
        $this->assertSame(2, SpecialOfferVisit::firstOrFail()->claim_clicks);
    }

    /*
     * THE SCOPE HOLDS HERE TOO. A press on a Free Spins card must not create
     * the very row the offer gate exists to prevent — otherwise the gate
     * would be closed on the front door and open on the back.
     */
    public function test_a_press_on_a_card_outside_the_special_offers_category_writes_nothing(): void
    {
        $this->listingClaim($this->offer('free-spins')->id)->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 0);
    }

    public function test_a_press_for_an_unknown_offer_is_ignored_quietly(): void
    {
        $this->listingClaim(999_999)->assertNoContent();
        $this->listingClaim(0)->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 0);
    }

    public function test_a_press_from_a_list_records_the_page_it_came_from(): void
    {
        $offer = $this->offer('special-offers');

        $this->listingClaim($offer->id, ['page_url' => 'https://tracking.test/bonuses/special-offers']);

        $this->assertSame(
            'https://tracking.test/bonuses/special-offers',
            SpecialOfferVisit::firstOrFail()->page_url,
        );
    }

    public function test_a_press_from_a_list_keeps_the_device_and_the_address(): void
    {
        $offer = $this->offer('special-offers');

        $this->withHeaders([
            'X-Site-Key'  => $this->key,
            'X-Visitor-IP' => '203.0.113.77',
            'User-Agent'  => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        ])->postJson(
            "/api/v1/public/sites/{$this->site->slug}/special-offer-visits/listing-claim-click",
            ['special_offer_id' => $offer->id],
        )->assertNoContent();

        $visit = SpecialOfferVisit::firstOrFail();

        // A list press is a real visitor, so the row has to carry everything
        // the country breakdown, the device split and the client list read.
        $this->assertSame('203.0.113.77', $visit->primary_ip);
        $this->assertSame('mobile', $visit->device_type);
    }

    public function test_a_claim_press_for_an_unknown_visit_is_ignored_quietly(): void
    {
        // The visitor is mid-tap on the operator's link; an error here could
        // only ever delay that. 204 and nothing written.
        $this->claim((string) Str::uuid())->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 0);
    }


    public function test_scope_matches_the_single_model_check(): void
    {
        $special = $this->offer('special-offers');
        $uncategorised = $this->offer(null);
        $other = $this->offer('free-spins');

        $ids = SpecialOffer::specialOffers()->pluck('id')->all();

        $this->assertContains($special->id, $ids);
        $this->assertContains($uncategorised->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    // ── header extraction and proxy trust ───────────────────────────────────

    public function test_untrusted_caller_cannot_forge_its_own_address(): void
    {
        $offer = $this->offer('special-offers');

        // 8.8.8.8 is not one of our proxies, so its forwarding headers are
        // evidence of nothing.
        $this->track(
            $this->payload($offer),
            ['REMOTE_ADDR' => '8.8.8.8', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4']
        )->assertStatus(201);

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertSame('8.8.8.8', $visit->primary_ip);
        $this->assertDatabaseMissing('special_offer_visit_ips', ['ip' => '1.2.3.4']);
    }

    public function test_trusted_proxy_header_is_believed(): void
    {
        $offer = $this->offer('special-offers');

        // 172.68.1.1 is inside Cloudflare's published 172.64.0.0/13.
        $this->track(
            $this->payload($offer),
            ['REMOTE_ADDR' => '172.68.1.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.7']
        )->assertStatus(201);

        $this->assertSame('203.0.113.7', SpecialOfferVisit::firstOrFail()->primary_ip);
    }

    public function test_every_x_forwarded_for_entry_is_stored_separately(): void
    {
        $offer = $this->offer('special-offers');

        $this->track(
            $this->payload($offer),
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 70.41.3.18, 150.172.238.178']
        )->assertStatus(201);

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertSame(3, $visit->ips()->where('type', 'x_forwarded_for')->count());
        $this->assertSame('203.0.113.9', $visit->primary_ip);
    }

    public function test_ipv6_is_recorded_with_its_family(): void
    {
        $offer = $this->offer('special-offers');

        $this->track(
            $this->payload($offer),
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '2001:db8::dead:beef']
        )->assertStatus(201);

        $row = SpecialOfferVisitIp::where('ip', '2001:db8::dead:beef')->firstOrFail();

        $this->assertSame(6, $row->ip_version);
        $this->assertFalse($row->is_private);
        $this->assertSame('server_seen', $row->source);
    }

    public function test_cloudflare_country_is_used_as_an_immediate_hint(): void
    {
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer), [
            'REMOTE_ADDR'           => '172.68.1.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
            'HTTP_CF_IPCOUNTRY'     => 'gb',
        ])->assertStatus(201);

        $this->assertSame('GB', SpecialOfferVisitIp::where('ip', '203.0.113.7')->firstOrFail()->country_code);
    }

    public function test_site_reported_visitor_ip_beats_the_cloudflare_header(): void
    {
        $offer = $this->offer('special-offers');

        /*
         * THE REGRESSION THIS PINS, found in production on 2026-11-27.
         *
         * The site's Next.js server proxies the browser's beacon to this API
         * at its PUBLIC hostname, which is behind Cloudflare — so Cloudflare
         * rewrites CF-Connecting-IP with the calling server's own address on
         * the way in. Every visitor was recorded as the hosting provider's IP
         * in the datacentre's city. X-Visitor-IP is the header nothing in that
         * path claims, so it has to outrank the one that gets rewritten.
         */
        $this->track($this->payload($offer), [
            'REMOTE_ADDR'           => '172.68.1.1',       // Cloudflare edge
            'HTTP_CF_CONNECTING_IP' => '147.93.132.205',   // the Next.js host
            'HTTP_X_VISITOR_IP'     => '203.0.113.77',     // the real visitor
        ])->assertStatus(201);

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertSame('203.0.113.77', $visit->primary_ip);
        $this->assertSame(
            'site_reported',
            SpecialOfferVisitIp::where('ip', '203.0.113.77')->firstOrFail()->type
        );
    }

    public function test_site_reported_header_is_ignored_from_an_untrusted_caller(): void
    {
        $offer = $this->offer('special-offers');

        // Not one of our proxies, so nothing it claims about the caller counts.
        $this->track($this->payload($offer), [
            'REMOTE_ADDR'       => '8.8.8.8',
            'HTTP_X_VISITOR_IP' => '203.0.113.77',
        ])->assertStatus(201);

        $this->assertSame('8.8.8.8', SpecialOfferVisit::firstOrFail()->primary_ip);
        $this->assertDatabaseMissing('special_offer_visit_ips', ['ip' => '203.0.113.77']);
    }

    // ── bots and dedup ──────────────────────────────────────────────────────

    public function test_bots_are_not_recorded(): void
    {
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer), ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])
            ->assertNoContent();

        $this->assertDatabaseCount('special_offer_visits', 0);
    }

    public function test_repeat_visit_within_the_window_reuses_the_row(): void
    {
        $offer = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        $this->assertDatabaseCount('special_offer_visits', 1);
    }

    public function test_a_different_address_is_a_different_visit(): void
    {
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.51'])->assertStatus(201);

        $this->assertDatabaseCount('special_offer_visits', 2);
    }

    // ── how many times the link was opened ──────────────────────────────────

    public function test_a_repeat_open_inside_the_window_is_counted_on_the_row_it_reuses(): void
    {
        $offer = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        // THE POINT OF THE COLUMN: still one row — the dedup rule is
        // unchanged — but the three opens are no longer indistinguishable
        // from one.
        $this->assertDatabaseCount('special_offer_visits', 1);
        $this->assertSame(3, SpecialOfferVisit::sole()->open_count);
    }

    public function test_the_last_open_moves_while_the_first_one_stays(): void
    {
        $offer = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        Carbon::setTestNow('2026-12-01 10:20:00');
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        $visit = SpecialOfferVisit::sole();

        // A repeat open writes no new VALUES — same address, same agent — so
        // save() finds nothing dirty and would leave updated_at untouched.
        // The counter's own UPDATE is what keeps "last open" honest.
        $this->assertSame('2026-12-01 10:00:00', $visit->created_at->toDateTimeString());
        $this->assertSame('2026-12-01 10:20:00', $visit->updated_at->toDateTimeString());

        Carbon::setTestNow();
    }

    public function test_an_open_after_the_window_starts_a_new_record_at_one(): void
    {
        $offer = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        $this->travel(31)->minutes();

        $this->track($this->payload($offer), $headers)->assertStatus(201);

        $this->assertDatabaseCount('special_offer_visits', 2);
        $this->assertSame([2, 1], SpecialOfferVisit::orderBy('id')->pluck('open_count')->all());
    }

    public function test_a_phase_two_beacon_is_not_an_open(): void
    {
        $offer = $this->offer('special-offers');
        $uuid = (string) Str::uuid();

        $this->track($this->payload($offer, ['visit_uuid' => $uuid]), ['REMOTE_ADDR' => '203.0.113.50'])
            ->assertStatus(201);

        // The beacon retries by design. Counting it would turn one open into
        // two for every visitor whose first POST was slow.
        $this->phaseTwo($uuid, ['client_ipv4' => '198.51.100.7']);
        $this->phaseTwo($uuid, ['client_ipv4' => '198.51.100.7']);

        $this->assertSame(1, SpecialOfferVisit::sole()->open_count);
    }

    public function test_the_admin_listing_totals_the_opens_of_one_address_on_one_offer(): void
    {
        $offer = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        // Two opens folded into one record, then a third in a record of its
        // own: 3 opens across 2 records.
        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->travel(31)->minutes();
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        // A different address on the same offer, which must not be added in.
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(201);

        $this->actingAs(User::factory()->create(), 'sanctum');

        $rows = collect($this->getJson('/api/v1/admin/special-offer-visits')->assertOk()->json('data'))
            ->keyBy('primary_ip');

        $this->assertSame(3, $rows['203.0.113.50']['ip_offer_opens']);
        $this->assertSame(2, $rows['203.0.113.50']['ip_offer_visits']);
        $this->assertSame(1, $rows['203.0.113.77']['ip_offer_opens']);
        $this->assertSame(1, $rows['203.0.113.77']['ip_offer_visits']);
    }

    public function test_the_same_address_on_another_offer_is_a_separate_count(): void
    {
        $first = $this->offer('special-offers');
        $second = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        $this->track($this->payload($first), $headers)->assertStatus(201);
        $this->track($this->payload($first), $headers)->assertStatus(201);
        $this->track($this->payload($second), $headers)->assertStatus(201);

        $this->actingAs(User::factory()->create(), 'sanctum');

        $rows = collect($this->getJson('/api/v1/admin/special-offer-visits')->assertOk()->json('data'))
            ->keyBy('special_offer_id');

        $this->assertSame(2, $rows[$first->id]['ip_offer_opens']);
        $this->assertSame(1, $rows[$second->id]['ip_offer_opens']);
    }

    public function test_the_detail_endpoint_reports_the_same_totals_as_the_listing(): void
    {
        $offer = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        $this->track($this->payload($offer), $headers)->assertStatus(201);
        $this->track($this->payload($offer), $headers)->assertStatus(201);

        $visit = SpecialOfferVisit::sole();

        $this->actingAs(User::factory()->create(), 'sanctum');

        // Route-model binding fetches the row on its own, so the detail view
        // has to re-apply the aggregates or it quietly disagrees with the
        // column the operator clicked.
        $this->getJson("/api/v1/admin/special-offer-visits/{$visit->id}")
            ->assertOk()
            ->assertJsonPath('data.open_count', 2)
            ->assertJsonPath('data.ip_offer_opens', 2)
            ->assertJsonPath('data.ip_offer_visits', 1);
    }

    public function test_a_visit_with_no_address_reports_its_own_count_and_is_not_pooled(): void
    {
        $offer = $this->offer('special-offers');

        // NULL IS NOT AN IDENTITY. Two visits we could not place must never
        // be totalled together as though they were one visitor.
        foreach ([3, 5] as $opens) {
            SpecialOfferVisit::create([
                'special_offer_id' => $offer->id,
                'site_id'          => $this->site->id,
                'visit_uuid'       => (string) Str::uuid(),
                'primary_ip'       => null,
                'open_count'       => $opens,
            ]);
        }

        $this->actingAs(User::factory()->create(), 'sanctum');

        $rows = collect($this->getJson('/api/v1/admin/special-offer-visits')->assertOk()->json('data'))
            ->pluck('ip_offer_opens')
            ->sort()
            ->values()
            ->all();

        $this->assertSame([3, 5], $rows);
    }

    public function test_the_repeat_filter_keeps_a_reload_that_never_made_a_second_record(): void
    {
        $offer = $this->offer('special-offers');

        // Opened twice inside the window: ONE record, open_count 2, and no
        // sibling row to find. A filter written against the record count
        // would drop exactly this visitor.
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);

        // Opened once and never again.
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(201);

        $this->actingAs(User::factory()->create(), 'sanctum');

        $rows = $this->getJson('/api/v1/admin/special-offer-visits?repeat_only=1')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('203.0.113.50', $rows[0]['primary_ip']);
    }

    public function test_the_repeat_filter_keeps_a_visitor_who_came_back_later(): void
    {
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->travel(31)->minutes();
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);

        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(201);

        $this->actingAs(User::factory()->create(), 'sanctum');

        // Two records, one open each — the repeat is only visible across them.
        $rows = $this->getJson('/api/v1/admin/special-offer-visits?repeat_only=1')
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $rows);
        $this->assertSame(['203.0.113.50', '203.0.113.50'], array_column($rows, 'primary_ip'));
    }

    public function test_the_repeat_filter_does_not_pool_visits_that_have_no_address(): void
    {
        $offer = $this->offer('special-offers');

        // Two unidentifiable visits, one open each. Totalling them would make
        // a repeat visitor out of two different people.
        foreach ([1, 1] as $opens) {
            SpecialOfferVisit::create([
                'special_offer_id' => $offer->id,
                'site_id'          => $this->site->id,
                'visit_uuid'       => (string) Str::uuid(),
                'primary_ip'       => null,
                'open_count'       => $opens,
            ]);
        }

        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/v1/admin/special-offer-visits?repeat_only=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_same_address_on_two_different_offers_is_not_a_repeat(): void
    {
        $first = $this->offer('special-offers');
        $second = $this->offer('special-offers');
        $headers = ['REMOTE_ADDR' => '203.0.113.50'];

        $this->track($this->payload($first), $headers)->assertStatus(201);
        $this->track($this->payload($second), $headers)->assertStatus(201);

        $this->actingAs(User::factory()->create(), 'sanctum');

        // One open of each offer. The same person, but neither LINK was
        // opened twice, which is what the filter is about.
        $this->getJson('/api/v1/admin/special-offer-visits?repeat_only=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_the_badge_and_the_tiles_agree_with_the_filtered_rows(): void
    {
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->track($this->payload($offer), ['REMOTE_ADDR' => '203.0.113.77'])->assertStatus(201);

        $this->actingAs(User::factory()->create(), 'sanctum');

        // /count and /stats share the controller's filtered() builder with the
        // listing. A filter that reached only the listing would leave the
        // badge above the table describing a different set.
        $this->getJson('/api/v1/admin/special-offer-visits/count?repeat_only=1')
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->getJson('/api/v1/admin/special-offer-visits/stats?repeat_only=1')
            ->assertOk()
            ->assertJsonPath('visits_total', 1);

        // And without it, everything is still there.
        $this->getJson('/api/v1/admin/special-offer-visits/count')
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    /**
     * Three visitors on one offer, with the opens arranged so that every
     * threshold between 2 and 5 separates them differently.
     *
     * @return array{reloader: string, returner: string, single: string}
     */
    private function seedOpenCounts(SpecialOffer $offer): array
    {
        // `use ($offer)`: $this is bound automatically, a plain variable is not,
        // and without it every test that seeds through here dies on an
        // undefined $offer before it reaches its own assertion.
        $make = function (string $ip, int $opens) use ($offer): void {
            // Written directly rather than tracked: the dedup window would
            // need 30 simulated minutes per open, and what is under test is
            // the threshold, not the recorder.
            SpecialOfferVisit::create([
                'special_offer_id' => $offer->id,
                'site_id'          => $this->site->id,
                'visit_uuid'       => (string) Str::uuid(),
                'primary_ip'       => $ip,
                'open_count'       => $opens,
            ]);
        };

        // Four opens, ONE record — the visitor who kept reloading.
        $make('203.0.113.10', 4);

        // Three opens spread over three records — the visitor who came back.
        $make('203.0.113.12', 1);
        $make('203.0.113.12', 1);
        $make('203.0.113.12', 1);

        // Opened once, never again.
        $make('203.0.113.11', 1);

        return ['reloader' => '203.0.113.10', 'returner' => '203.0.113.12', 'single' => '203.0.113.11'];
    }

    /** @return array<string, int> address => how many rows the filter kept */
    private function filteredAddresses(string $query): array
    {
        $rows = $this->getJson('/api/v1/admin/special-offer-visits'.$query)
            ->assertOk()
            ->json('data');

        $counts = array_count_values(array_map(static fn (array $r): string => (string) $r['primary_ip'], $rows));

        // Sorted, because the listing orders by created_at and these rows are
        // all written in the same second — key ORDER would otherwise decide
        // whether an assertSame passes.
        ksort($counts);

        return $counts;
    }

    public function test_the_threshold_counts_opens_and_not_records(): void
    {
        $offer = $this->offer('special-offers');
        $ips = $this->seedOpenCounts($offer);

        $this->actingAs(User::factory()->create(), 'sanctum');

        // At 3: the reloader's single record qualifies on its own count, and
        // the returner's three records qualify on their sum. Counting RECORDS
        // would have dropped the first and counting only the row's own column
        // would have dropped the second.
        $this->assertSame(
            [$ips['reloader'] => 1, $ips['returner'] => 3],
            $this->filteredAddresses('?min_opens=3')
        );
    }

    public function test_a_higher_threshold_narrows_it_further(): void
    {
        $offer = $this->offer('special-offers');
        $ips = $this->seedOpenCounts($offer);

        $this->actingAs(User::factory()->create(), 'sanctum');

        // 4 opens in one record survives; 3 across three records does not.
        $this->assertSame([$ips['reloader'] => 1], $this->filteredAddresses('?min_opens=4'));
        $this->assertSame([], $this->filteredAddresses('?min_opens=5'));
    }

    public function test_the_checkbox_is_exactly_a_threshold_of_two(): void
    {
        $offer = $this->offer('special-offers');
        $this->seedOpenCounts($offer);

        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->assertSame(
            $this->filteredAddresses('?repeat_only=1'),
            $this->filteredAddresses('?min_opens=2')
        );
    }

    public function test_the_two_inputs_together_take_the_larger_threshold(): void
    {
        $offer = $this->offer('special-offers');
        $ips = $this->seedOpenCounts($offer);

        $this->actingAs(User::factory()->create(), 'sanctum');

        // The checkbox must not weaken a stricter number the operator typed.
        $this->assertSame([$ips['reloader'] => 1], $this->filteredAddresses('?min_opens=4&repeat_only=1'));
    }

    public function test_a_threshold_below_two_filters_nothing(): void
    {
        $offer = $this->offer('special-offers');
        $this->seedOpenCounts($offer);

        $this->actingAs(User::factory()->create(), 'sanctum');

        $unfiltered = $this->filteredAddresses('');

        // Every record has at least one open, so `>= 1` can only cost two
        // correlated subqueries to keep everything. Garbage reads as absent.
        $this->assertSame($unfiltered, $this->filteredAddresses('?min_opens=1'));
        $this->assertSame($unfiltered, $this->filteredAddresses('?min_opens=0'));
        $this->assertSame($unfiltered, $this->filteredAddresses('?min_opens=nonsense'));
    }

    public function test_the_badge_follows_the_threshold(): void
    {
        $offer = $this->offer('special-offers');
        $this->seedOpenCounts($offer);

        $this->actingAs(User::factory()->create(), 'sanctum');

        $this->getJson('/api/v1/admin/special-offer-visits/count?min_opens=4')
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->getJson('/api/v1/admin/special-offer-visits/stats?min_opens=4')
            ->assertOk()
            ->assertJsonPath('visits_total', 1);
    }

    // ── phase 2 ─────────────────────────────────────────────────────────────

    private function phaseTwo(string $uuid, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(
            "/api/v1/public/sites/{$this->site->slug}/special-offer-visits/{$uuid}/client-ips",
            $body,
            ['X-Site-Key' => $this->key]
        );
    }

    public function test_client_reported_addresses_are_stored_and_labelled(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload, ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);

        $this->phaseTwo($payload['visit_uuid'], [
            'client_ipv4' => '198.51.100.10',
            'client_ipv6' => '2001:db8::1',
        ])->assertNoContent();

        $v4 = SpecialOfferVisitIp::where('ip', '198.51.100.10')->firstOrFail();

        $this->assertSame('client_reported', $v4->source);
        $this->assertSame('client_ipv4', $v4->type);
        $this->assertSame('client_reported', SpecialOfferVisitIp::where('ip', '2001:db8::1')->firstOrFail()->source);
    }

    public function test_phase_two_rejects_garbage(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload)->assertStatus(201);

        $this->phaseTwo($payload['visit_uuid'], ['client_ipv4' => 'not-an-address'])
            ->assertStatus(422);

        $this->assertDatabaseMissing('special_offer_visit_ips', ['ip' => 'not-an-address']);
    }

    public function test_phase_two_rejects_an_address_of_the_wrong_family(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload)->assertStatus(201);

        // An "IPv4 endpoint" that returned IPv6 did not come from where the
        // client says it did.
        $this->phaseTwo($payload['visit_uuid'], ['client_ipv4' => '2001:db8::1'])
            ->assertStatus(422);
    }

    public function test_phase_two_is_idempotent(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload)->assertStatus(201);

        $this->phaseTwo($payload['visit_uuid'], ['client_ipv4' => '198.51.100.10'])->assertNoContent();
        $this->phaseTwo($payload['visit_uuid'], ['client_ipv4' => '198.51.100.10'])->assertNoContent();

        $this->assertSame(1, SpecialOfferVisitIp::where('ip', '198.51.100.10')->count());
    }

    public function test_phase_two_for_an_unknown_visit_is_a_quiet_no_op(): void
    {
        $this->phaseTwo((string) Str::uuid(), ['client_ipv4' => '198.51.100.10'])
            ->assertNoContent();

        $this->assertDatabaseCount('special_offer_visit_ips', 0);
    }

    // ── derived flags ───────────────────────────────────────────────────────

    public function test_two_public_addresses_in_one_family_raise_the_mismatch_flag(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        $this->track($payload, ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->phaseTwo($payload['visit_uuid'], ['client_ipv4' => '198.51.100.10'])->assertNoContent();

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertTrue($visit->ip_mismatch);

        /*
         * AND THAT IS NOT, BY ITSELF, A VPN.
         *
         * `vpn_suspected` used to be `ip_mismatch || any flagged address`, and
         * this assertion read `assertTrue`. Both halves were true on nearly
         * every real visit — the visitor's address sits beside our own
         * Cloudflare hop, which is two addresses in one family AND a hosting
         * range — so the screen reported 95% of all traffic as VPN.
         *
         * It is now the verdict on the visitor's OWN address, and neither
         * address here carries a provider flag (nothing has resolved them), so
         * there is nothing to suspect. The mismatch is still recorded, still
         * filterable and still shown; it is simply a different claim.
         */
        $this->assertFalse($visit->vpn_suspected);
    }

    public function test_one_address_per_family_is_not_a_mismatch(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);

        // A visitor legitimately has one IPv4 and one IPv6 at the same time.
        $this->track($payload, ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);
        $this->phaseTwo($payload['visit_uuid'], [
            'client_ipv4' => '203.0.113.50',
            'client_ipv6' => '2001:db8::1',
        ])->assertNoContent();

        $visit = SpecialOfferVisit::firstOrFail();

        $this->assertFalse($visit->ip_mismatch);
        $this->assertFalse($visit->vpn_suspected);
    }

    // ── geo ─────────────────────────────────────────────────────────────────

    public function test_geo_job_is_queued_for_a_consenting_visit(): void
    {
        Queue::fake();
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer))->assertStatus(201);

        Queue::assertPushed(ResolveVisitGeoInfo::class);
    }

    public function test_geo_is_queued_even_without_consent(): void
    {
        /*
         * CHANGED 2026-11-27 at the site owner's direction. This used to assert
         * the opposite: no geo lookup unless the visitor answered "all". The
         * basis stated in the Privacy Policy is now legitimate interest rather
         * than consent, so the visit is resolved either way and the answer the
         * visitor gave is kept on the row instead of deciding the outcome.
         *
         * A visitor sending Global Privacy Control never reaches this endpoint:
         * OfferVisitTracker declines to report them in the browser.
         */
        Queue::fake();
        $offer = $this->offer('special-offers');

        $this->track($this->payload($offer, ['consent' => 'necessary']))->assertStatus(201);

        Queue::assertPushed(ResolveVisitGeoInfo::class);
        $this->assertSame('necessary', SpecialOfferVisit::firstOrFail()->consent);
    }

    public function test_a_visit_with_no_consent_answer_is_still_recorded(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);
        unset($payload['consent']);

        $this->track($payload, ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(201);

        $visit = SpecialOfferVisit::firstOrFail();
        $this->assertNull($visit->consent);
        $this->assertSame('203.0.113.50', $visit->primary_ip);

        // Phase 2 must work for them too, or the IPv4/IPv6 columns stay empty
        // for every visitor who never touched the banner.
        $this->phaseTwo($payload['visit_uuid'], ['client_ipv4' => '198.51.100.10'])->assertNoContent();
        $this->assertDatabaseHas('special_offer_visit_ips', [
            'ip'     => '198.51.100.10',
            'source' => 'client_reported',
        ]);
    }

    public function test_private_addresses_are_never_sent_to_a_geo_provider(): void
    {
        $service = \App\Services\IpInfo\IpInfoService::make();

        $this->assertFalse($service->isResolvable('10.0.0.1'));
        $this->assertFalse($service->isResolvable('127.0.0.1'));
        $this->assertFalse($service->isResolvable('fe80::1'));
        $this->assertFalse($service->isResolvable('abc.local'));
        $this->assertTrue($service->isResolvable('203.0.113.7'));
    }

    // ── tenancy ─────────────────────────────────────────────────────────────

    public function test_a_site_key_cannot_append_to_another_sites_visit(): void
    {
        $offer = $this->offer('special-offers');
        $payload = $this->payload($offer);
        $this->track($payload)->assertStatus(201);

        $otherKey = Site::generateApiKey();
        $other = Site::create([
            'name' => 'Other', 'slug' => 'other-site', 'domain' => 'other.test',
            'api_key' => Hash::make($otherKey), 'active' => true,
        ]);

        $this->postJson(
            "/api/v1/public/sites/{$other->slug}/special-offer-visits/{$payload['visit_uuid']}/client-ips",
            ['client_ipv4' => '198.51.100.99'],
            ['X-Site-Key' => $otherKey]
        )->assertNoContent();

        $this->assertDatabaseMissing('special_offer_visit_ips', ['ip' => '198.51.100.99']);
    }

    public function test_tracking_requires_a_valid_site_key(): void
    {
        $offer = $this->offer('special-offers');

        $this->postJson(
            "/api/v1/public/sites/{$this->site->slug}/special-offer-visits",
            $this->payload($offer),
            ['X-Site-Key' => 'wrong-key']
        )->assertStatus(403);
    }
}
