<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Casino;
use App\Models\Site;
use App\Models\SiteClaimGuide;
use App\Models\SpecialOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The per-site "Claim it in 3 steps" block.
 *
 * What these tests defend is the FALLBACK. The feature's whole promise is that
 * an empty field keeps the shipped wording — so the dangerous regression is not
 * "an override is ignored", which an operator sees immediately, but "a field
 * nobody touched quietly became this site's own copy", which nobody sees until
 * the default improves and one site is left behind.
 */
class SiteClaimGuideTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function offerOn(Site $site, array $attrs = []): SpecialOffer
    {
        $casino = Casino::factory()->create(['name' => 'Parabet']);
        $casino->sites()->attach($site->id, ['affiliate_url' => 'https://x.test/go', 'active' => true]);

        return SpecialOffer::factory()->for($casino)->create($attrs);
    }

    private function claimGuide(Site $site, string $key, SpecialOffer $offer): array
    {
        return $this->getJson($this->publicBase($site).'/special-offers/'.$offer->slug, $this->siteHeaders($key))
            ->assertOk()
            ->json('data.claim_guide');
    }

    // ── Defaults ──────────────────────────────────────────────────────────

    public function test_a_site_with_no_row_gets_the_shipped_wording(): void
    {
        [$site, $key] = $this->siteWithKey();
        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => null]));

        $this->assertSame('Claim it in 3 steps', $guide['heading']);
        $this->assertCount(3, $guide['steps']);
        $this->assertSame('Register and verify your email', $guide['steps'][1]['title']);
        // No row was written by reading the page — see Site::claimGuideOrDefault.
        $this->assertSame(0, SiteClaimGuide::count());
    }

    public function test_the_casino_placeholder_becomes_the_operator_name(): void
    {
        [$site, $key] = $this->siteWithKey();
        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => null]));

        $this->assertSame('Open Parabet', $guide['steps'][0]['title']);
        $this->assertStringNotContainsString('{casino}', json_encode($guide));
    }

    public function test_an_offer_with_a_bonus_code_gets_the_code_step(): void
    {
        [$site, $key] = $this->siteWithKey();
        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => 'WELCOME100']));

        $this->assertSame('Enter the code WELCOME100', $guide['steps'][2]['title']);
    }

    public function test_an_offer_without_a_bonus_code_gets_the_plain_third_step(): void
    {
        [$site, $key] = $this->siteWithKey();
        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => null]));

        $this->assertSame('Claim it in your account', $guide['steps'][2]['title']);
    }

    // ── Overrides ─────────────────────────────────────────────────────────

    public function test_one_overridden_field_leaves_the_other_eight_on_the_default(): void
    {
        // THE central guarantee. Changing a sentence must not freeze the rest
        // as this site's own copy.
        [$site, $key] = $this->siteWithKey();
        SiteClaimGuide::create(['site_id' => $site->id, 'step_two_title' => 'Sign up and confirm your address']);

        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => null]));

        $this->assertSame('Sign up and confirm your address', $guide['steps'][1]['title']);
        $this->assertSame('Claim it in 3 steps', $guide['heading']);
        $this->assertSame('Open Parabet', $guide['steps'][0]['title']);
        $this->assertSame(
            'The casino confirms the address before it credits anything.',
            $guide['steps'][1]['body'],
            'the body of an overridden title must stay on the default',
        );
    }

    public function test_an_override_may_use_the_placeholders_itself(): void
    {
        [$site, $key] = $this->siteWithKey();
        SiteClaimGuide::create([
            'site_id'         => $site->id,
            'step_one_title'  => 'Head over to {casino}',
            'code_step_title' => 'Type {code} at the cashier',
        ]);

        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => 'SPIN50']));

        $this->assertSame('Head over to Parabet', $guide['steps'][0]['title']);
        $this->assertSame('Type SPIN50 at the cashier', $guide['steps'][2]['title']);
    }

    public function test_a_whitespace_only_override_falls_back_to_the_default(): void
    {
        // The Form Request stores blank as NULL, but a row edited straight in
        // the database must not publish an empty card either.
        [$site, $key] = $this->siteWithKey();
        SiteClaimGuide::create(['site_id' => $site->id, 'heading' => '   ']);

        $guide = $this->claimGuide($site, $key, $this->offerOn($site, ['bonus_code' => null]));

        $this->assertSame('Claim it in 3 steps', $guide['heading']);
    }

    public function test_one_sites_wording_does_not_leak_into_another(): void
    {
        [$siteA] = $this->siteWithKey();
        [$siteB, $keyB] = $this->siteWithKey();
        SiteClaimGuide::create(['site_id' => $siteA->id, 'heading' => 'Only on site A']);

        $guide = $this->claimGuide($siteB, $keyB, $this->offerOn($siteB, ['bonus_code' => null]));

        $this->assertSame('Claim it in 3 steps', $guide['heading']);
    }

    // ── Where it is and is not served ─────────────────────────────────────

    public function test_the_listing_does_not_carry_the_block(): void
    {
        // Nine strings repeated on every card is the reason it is on show()
        // alone; a regression here is invisible except in payload size.
        [$site, $key] = $this->siteWithKey();
        $this->offerOn($site);

        $rows = $this->getJson($this->publicBase($site).'/special-offers', $this->siteHeaders($key))
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($rows);
        $this->assertArrayNotHasKey('claim_guide', $rows[0]);
    }

    public function test_an_edit_is_visible_immediately_despite_the_cache(): void
    {
        // Without SiteClaimGuideObserver the save would wait out an hour-long
        // cache entry, which an operator reads as "Save did not work".
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, ['bonus_code' => null]);

        $this->assertSame('Claim it in 3 steps', $this->claimGuide($site, $key, $offer)['heading']);

        SiteClaimGuide::create(['site_id' => $site->id, 'heading' => 'How to claim this bonus']);

        $this->assertSame('How to claim this bonus', $this->claimGuide($site, $key, $offer)['heading']);
    }

    public function test_deleting_the_row_restores_the_defaults_immediately(): void
    {
        [$site, $key] = $this->siteWithKey();
        $offer = $this->offerOn($site, ['bonus_code' => null]);
        $guide = SiteClaimGuide::create(['site_id' => $site->id, 'heading' => 'Temporary wording']);

        $this->assertSame('Temporary wording', $this->claimGuide($site, $key, $offer)['heading']);

        $guide->delete();

        $this->assertSame('Claim it in 3 steps', $this->claimGuide($site, $key, $offer)['heading']);
    }
}
