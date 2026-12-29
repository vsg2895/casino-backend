<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\OfferPageText;
use App\Models\Site;
use App\Support\OfferPageCopy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * `sites:set-legal-identity --address=` points the FOOTER at the address too.
 *
 * ── THE DIVERGENCE THIS CLOSES ──────────────────────────────────────────────
 *
 * The registered address a visitor reads at the bottom of every page is NOT
 * `sites.registered_address`. It is `footer_postal_address` in the site's own
 * copy, falling back to the string compiled into that site's
 * `constants/copy.ts`. So a run that set the legal identity left the site
 * printing the OLD address in its footer and the NEW one on its legal pages,
 * on every page, with nothing anywhere to say the two had diverged — the kind
 * of thing nobody notices until a compliance check does.
 *
 * One command now moves both, and `--no-footer` is the way out for the rare
 * case where they are meant to differ.
 */
class SetSiteLegalIdentityFooterTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->site] = $this->siteWithKey(['slug' => 'legalsite', 'domain' => 'legalsite.test']);
    }

    private function footer(): ?string
    {
        return OfferPageText::query()
            ->where('site_id', $this->site->id)
            ->whereNull('casino_id')
            ->where('key', 'footer_postal_address')
            ->value('value');
    }

    public function test_setting_the_address_points_the_footer_at_it(): void
    {
        $address = '27 Bracken Close, Millthorpe, Lancashire, LA6 4HT, United Kingdom';

        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => $address])
            ->assertSuccessful();

        $this->assertSame($address, $this->site->fresh()->registered_address, 'the legal pages read this');
        $this->assertSame($address, $this->footer(), 'and so does the footer');

        // What the site's layout actually receives.
        $this->assertSame(
            $address,
            OfferPageCopy::forChrome($this->site->fresh())['footer_postal_address'] ?? null,
        );
    }

    public function test_a_second_run_with_the_same_address_writes_nothing_new(): void
    {
        $address = '14 Fernwood Avenue, Ashcombe, Devon, EX15 2NR, United Kingdom';

        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => $address])->assertSuccessful();

        $before = OfferPageText::query()->where('key', 'footer_postal_address')->count();

        // Idempotent, as the command's own docblock promises: the run
        // succeeds and changes nothing. The footer step sees the override
        // already reads this value and reports nothing to do, so no second row
        // is created and no cache flush is triggered for a no-op.
        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => $address])
            ->assertSuccessful();

        $this->assertSame($before, OfferPageText::query()->where('key', 'footer_postal_address')->count());
        $this->assertSame($address, $this->footer());
    }

    public function test_changing_the_address_moves_the_footer_with_it(): void
    {
        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => 'Old Place, London, E1 1AA'])
            ->assertSuccessful();

        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => 'New Place, York, YO1 1AA'])
            ->assertSuccessful();

        $this->assertSame('New Place, York, YO1 1AA', $this->footer());
        $this->assertSame('New Place, York, YO1 1AA', $this->site->fresh()->registered_address);

        // One row, not two — the override is upserted, never appended.
        $this->assertSame(1, OfferPageText::query()->where('key', 'footer_postal_address')->count());
    }

    /*
     * A ROW MEANS "OVERRIDDEN" in this feature, so clearing DELETES rather
     * than storing an empty string. The footer then falls back to the string
     * compiled into that site's copy.ts, which is the only thing the override
     * can express — see the note on OfferPageCopy::forChrome.
     */
    public function test_clearing_the_address_removes_the_override(): void
    {
        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => 'Somewhere, London, E1 1AA'])
            ->assertSuccessful();

        $this->assertNotNull($this->footer());

        $this->artisan('sites:set-legal-identity', ['site' => 'legalsite', '--address' => ''])
            ->assertSuccessful();

        $this->assertNull($this->footer(), 'the row is gone, not blank');
        $this->assertArrayNotHasKey('footer_postal_address', OfferPageCopy::forChrome($this->site->fresh()));
    }

    public function test_no_footer_leaves_the_footer_alone(): void
    {
        $this->artisan('sites:set-legal-identity', [
            'site'        => 'legalsite',
            '--address'   => '63 Willowbank Road, Hatherleigh, North Yorkshire, YO12 5QW',
            '--no-footer' => true,
        ])->assertSuccessful();

        $this->assertSame(
            '63 Willowbank Road, Hatherleigh, North Yorkshire, YO12 5QW',
            $this->site->fresh()->registered_address,
        );
        $this->assertNull($this->footer(), 'the escape hatch for the rare case where the two differ');
    }

    /*
     * Setting something OTHER than the address must not touch the footer —
     * the step is keyed on `--address` being given, not on the command having
     * run at all.
     */
    public function test_setting_another_field_does_not_touch_the_footer(): void
    {
        $this->artisan('sites:set-legal-identity', [
            'site'     => 'legalsite',
            '--entity' => 'Legalsite LTD',
        ])->assertSuccessful();

        $this->assertSame('Legalsite LTD', $this->site->fresh()->legal_entity_name);
        $this->assertNull($this->footer());
    }

    public function test_a_dry_run_writes_neither_the_column_nor_the_footer(): void
    {
        $this->artisan('sites:set-legal-identity', [
            'site'      => 'legalsite',
            '--address' => '27 Bracken Close, Millthorpe, Lancashire, LA6 4HT',
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertNull($this->site->fresh()->registered_address);
        $this->assertNull($this->footer());
    }
}
