<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Casino;
use App\Models\OfferPageText;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Support\OfferPageCopy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Per-site and per-casino wording on the special-offer page.
 *
 * Two things are worth defending here, and neither is "an override shows up" —
 * an operator sees that themselves within a minute:
 *
 *   1. AN UNTOUCHED KEY IS ABSENT. Each of the 14 sites that render this page
 *      ships its own sentences, and the moment this API starts publishing a
 *      canonical default for a key nobody set, every one of those sites is
 *      flattened onto one voice. The regression would look like a feature.
 *
 *   2. SCOPES DO NOT BLEED. BitStarz's wording on this site must not reach
 *      Winbolt on the same site, nor BitStarz on another site.
 */
class OfferPageCopyTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function offerOn(Site $site, string $casinoName = 'Parabet', array $attrs = []): SpecialOffer
    {
        $casino = Casino::factory()->create(['name' => $casinoName]);
        $casino->sites()->attach($site->id, ['affiliate_url' => 'https://x.test/go', 'active' => true]);

        return SpecialOffer::factory()->for($casino)->create($attrs);
    }

    private function set(Site $site, ?Casino $casino, string $key, string $value): void
    {
        OfferPageText::create([
            'site_id'   => $site->id,
            'casino_id' => $casino?->id,
            'key'       => $key,
            'value'     => $value,
        ]);
    }

    private function copy(Site $site, string $key, SpecialOffer $offer): array
    {
        return (array) $this->getJson($this->publicBase($site).'/special-offers/'.$offer->slug, $this->siteHeaders($key))
            ->assertOk()
            ->json('data.page_copy');
    }

    // ── Absence is the contract ───────────────────────────────────────────

    public function test_a_site_with_no_overrides_publishes_nothing(): void
    {
        [$site, $key] = $this->siteWithKey();

        $this->assertSame([], $this->copy($site, $key, $this->offerOn($site)));
    }

    public function test_only_the_overridden_keys_are_published(): void
    {
        [$site, $key] = $this->siteWithKey();
        $this->set($site, null, 'about_heading', 'Why this bonus');

        $this->assertSame(['about_heading' => 'Why this bonus'], $this->copy($site, $key, $this->offerOn($site)));
    }

    // ── Two levels of scope ───────────────────────────────────────────────

    public function test_a_casino_override_beats_the_site_and_leaves_the_rest_inherited(): void
    {
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz');

        $this->set($site, null, 'claim_heading', 'Three steps');
        $this->set($site, null, 'terms_heading', 'The small print');
        $this->set($site, $offer->casino, 'claim_heading', 'Three steps at BitStarz');

        $copy = $this->copy($site, $key, $offer);

        $this->assertSame('Three steps at BitStarz', $copy['claim_heading']);
        $this->assertSame('The small print', $copy['terms_heading'], 'an unset key must still inherit the site');
    }

    public function test_one_casinos_wording_does_not_reach_another_on_the_same_site(): void
    {
        [$site, $key] = $this->siteWithKey();
        $bitstarz = $this->offerOn($site, 'BitStarz');
        $winbolt = $this->offerOn($site, 'Winbolt');

        $this->set($site, $bitstarz->casino, 'claim_heading', 'Only for BitStarz');

        $this->assertSame('Only for BitStarz', $this->copy($site, $key, $bitstarz)['claim_heading']);
        $this->assertArrayNotHasKey('claim_heading', $this->copy($site, $key, $winbolt));
    }

    public function test_one_sites_wording_does_not_reach_another(): void
    {
        [$siteA] = $this->siteWithKey();
        [$siteB, $keyB] = $this->siteWithKey();
        $this->set($siteA, null, 'about_heading', 'Only on site A');

        $this->assertSame([], $this->copy($siteB, $keyB, $this->offerOn($siteB)));
    }

    // ── Tokens and the alternating pairs ──────────────────────────────────

    public function test_tokens_are_substituted(): void
    {
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz', ['bonuses' => '100 Free Spins', 'min_deposit' => '€20']);

        $this->set($site, null, 'review_link', 'Our {casino} verdict');
        $this->set($site, null, 'claim_cta', 'Grab {bonus}');
        $this->set($site, null, 'microcopy_deposit', 'From {min_deposit}');

        $copy = $this->copy($site, $key, $offer);

        $this->assertSame('Our BitStarz verdict', $copy['review_link']);
        $this->assertSame('Grab 100 Free Spins', $copy['claim_cta']);
        $this->assertSame('From €20', $copy['microcopy_deposit']);
    }

    public function test_an_offer_with_a_code_gets_the_code_step_as_step_three(): void
    {
        // The page never learns that a `code_step_*` key exists: the server
        // publishes whichever variant applies under the one key it reads.
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz', ['bonus_code' => 'SPIN50']);

        $this->set($site, null, 'step_three_title', 'It lands in your account');
        $this->set($site, null, 'code_step_title', 'Paste {code} at the cashier');

        $copy = $this->copy($site, $key, $offer);

        $this->assertSame('Paste SPIN50 at the cashier', $copy['step_three_title']);
        $this->assertArrayNotHasKey('code_step_title', $copy);
    }

    public function test_a_long_bonus_line_falls_back_to_the_short_claim_label(): void
    {
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz', [
            'bonuses' => 'A bonus sentence far too long to sit inside a button without wrapping',
        ]);

        $this->set($site, null, 'claim_cta', 'Grab {bonus}');
        $this->set($site, null, 'claim_cta_fallback', 'Go to {casino}');

        $copy = $this->copy($site, $key, $offer);

        $this->assertSame('Go to BitStarz', $copy['claim_cta']);
        $this->assertArrayNotHasKey('claim_cta_fallback', $copy);
    }

    public function test_the_expired_notice_carries_the_end_date(): void
    {
        // One key for the whole sentence, so {expires_at} is EMPTY rather than
        // absent on an offer with no stated end — an operator who writes
        // "Ended {expires_at}" is choosing that.
        [$site, $key] = $this->siteWithKey();
        $dated = $this->offerOn($site, 'BitStarz', ['expires_at' => '2026-12-20', 'active' => true]);
        $undated = $this->offerOn($site, 'Winbolt');

        $this->set($site, null, 'expired_note', 'Ended {expires_at}.');

        $this->assertSame('Ended 2026-12-20.', $this->copy($site, $key, $dated)['expired_note']);
        $this->assertSame('Ended .', $this->copy($site, $key, $undated)['expired_note']);
    }

    public function test_the_breadcrumb_and_hero_labels_are_overridable(): void
    {
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz');

        $this->set($site, null, 'breadcrumb_home', 'Main page');
        $this->set($site, $offer->casino, 'hero_offer_by', 'Brought to you by');

        $copy = $this->copy($site, $key, $offer);

        $this->assertSame('Main page', $copy['breadcrumb_home']);
        $this->assertSame('Brought to you by', $copy['hero_offer_by']);
    }

    // ── Where it is and is not served ─────────────────────────────────────

    public function test_the_listing_does_not_carry_the_copy(): void
    {
        [$site, $key] = $this->siteWithKey();
        $this->offerOn($site);
        $this->set($site, null, 'about_heading', 'Why this bonus');

        $rows = $this->getJson($this->publicBase($site).'/special-offers', $this->siteHeaders($key))
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($rows);
        $this->assertArrayNotHasKey('page_copy', $rows[0]);
    }

    public function test_an_edit_is_visible_immediately_despite_the_cache(): void
    {
        // Without OfferPageTextObserver the save waits out an hour-long cache
        // entry, which an operator reads as "Save did not work".
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site);

        $this->assertSame([], $this->copy($site, $key, $offer));

        $this->set($site, null, 'about_heading', 'Why this bonus');

        $this->assertSame('Why this bonus', $this->copy($site, $key, $offer)['about_heading']);
    }

    // ── The listing page ──────────────────────────────────────────────────

    public function test_the_listing_endpoint_is_empty_until_something_is_set(): void
    {
        [$site, $key] = $this->siteWithKey();

        $this->getJson($this->publicBase($site).'/special-offers/page-copy', $this->siteHeaders($key))
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_the_listing_endpoint_carries_only_listing_keys(): void
    {
        [$site, $key] = $this->siteWithKey();
        $this->set($site, null, 'listing_title', 'All {site} bonuses');
        $this->set($site, null, 'about_heading', 'Why this bonus');

        $copy = (array) $this->getJson($this->publicBase($site).'/special-offers/page-copy', $this->siteHeaders($key))
            ->assertOk()
            ->json('data');

        $this->assertSame(['listing_title' => 'All '.$site->name.' bonuses'], $copy);
    }

    public function test_the_offer_payload_never_carries_listing_keys(): void
    {
        // They describe a different page; publishing them here would invite an
        // offer page to render the listing's heading.
        [$site, $key] = $this->siteWithKey();
        $this->set($site, null, 'listing_title', 'All bonuses');

        $this->assertSame([], $this->copy($site, $key, $this->offerOn($site)));
    }

    public function test_a_listing_key_cannot_be_saved_for_one_casino(): void
    {
        // The listing shows many casinos at once, so a casino-scoped row for
        // one of these would be wording nothing could ever read.
        [$site] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz');
        $this->actingAsAdmin();

        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/offer-page-copy?casino={$offer->casino_id}",
            ['texts' => ['listing_title' => 'Only BitStarz bonuses']],
        )->assertStatus(422);

        $this->assertSame(0, OfferPageText::where('key', 'listing_title')->count());
    }

    // ── The site chrome: header, newsletter bar, footer ───────────────────

    public function test_the_chrome_endpoint_is_empty_until_something_is_set(): void
    {
        [$site, $key] = $this->siteWithKey();

        $this->getJson($this->publicBase($site).'/site-copy', $this->siteHeaders($key))
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_the_chrome_endpoint_carries_only_chrome_keys(): void
    {
        [$site, $key] = $this->siteWithKey();
        $this->set($site, null, 'footer_copyright', '© {year} {site}. Every right reserved.');
        $this->set($site, null, 'listing_title', 'All bonuses');
        $this->set($site, null, 'about_heading', 'Why this bonus');

        $copy = (array) $this->getJson($this->publicBase($site).'/site-copy', $this->siteHeaders($key))
            ->assertOk()
            ->json('data');

        // {site} is substituted here; {year} deliberately is NOT — see the
        // catalogue note, the page replaces it so an hour of cache cannot
        // print last year's into January.
        $this->assertSame(
            ['footer_copyright' => '© {year} '.$site->name.'. Every right reserved.'],
            $copy,
        );
    }

    public function test_the_offer_payload_never_carries_chrome_keys(): void
    {
        // The footer under one offer is the footer under every page; publishing
        // it per offer would invite an offer page to render its own chrome.
        [$site, $key] = $this->siteWithKey();
        $this->set($site, null, 'footer_disclaimer', 'Please play within your means.');

        $this->assertSame([], $this->copy($site, $key, $this->offerOn($site)));
    }

    public function test_the_listing_endpoint_never_carries_chrome_keys(): void
    {
        [$site, $key] = $this->siteWithKey();
        $this->set($site, null, 'nav_casinos', 'Operators');

        $this->getJson($this->publicBase($site).'/special-offers/page-copy', $this->siteHeaders($key))
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_a_chrome_key_cannot_be_saved_for_one_casino(): void
    {
        // The header and footer wrap every page on the site, so there is no
        // casino whose wording they could be.
        [$site] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz');
        $this->actingAsAdmin();

        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/offer-page-copy?casino={$offer->casino_id}",
            ['texts' => ['footer_tagline' => 'BitStarz only']],
        )->assertStatus(422);

        $this->assertSame(0, OfferPageText::where('key', 'footer_tagline')->count());
    }

    public function test_a_casino_scoped_chrome_row_never_reaches_the_chrome_endpoint(): void
    {
        /*
         * The Form Request refuses this combination, so it can only arrive by
         * a direct write. It is still asserted, because forChrome() reads the
         * SITE scope and nothing else — the guarantee has to hold even when a
         * row exists that the API would not have accepted.
         */
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, 'BitStarz');
        $this->set($site, $offer->casino, 'footer_tagline', 'BitStarz only');

        $this->getJson($this->publicBase($site).'/site-copy', $this->siteHeaders($key))
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_every_site_only_key_is_a_real_catalogue_key(): void
    {
        // A typo here would silently stop refusing that key at casino scope.
        foreach (OfferPageCopy::SITE_ONLY_KEYS as $key) {
            $this->assertTrue(OfferPageCopy::isKey($key), "[{$key}] is not in the catalogue.");
        }

        $this->assertSame(
            OfferPageCopy::SITE_ONLY_KEYS,
            array_values(array_unique(OfferPageCopy::SITE_ONLY_KEYS)),
        );
    }

    // ── The schema's own invariant ────────────────────────────────────────

    public function test_a_site_cannot_hold_two_rows_for_the_same_key(): void
    {
        // The site-wide row carries a NULL casino_id, and a plain UNIQUE index
        // does not constrain NULLs — which is why the index is on the generated
        // `casino_scope` column instead. This is that index.
        [$site] = $this->siteWithKey();
        $this->set($site, null, 'about_heading', 'first');

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->set($site, null, 'about_heading', 'second');
    }

    public function test_every_catalogue_key_is_a_known_key(): void
    {
        foreach (array_keys(OfferPageCopy::CATALOGUE) as $key) {
            $this->assertTrue(OfferPageCopy::isKey($key));
        }
    }
}
