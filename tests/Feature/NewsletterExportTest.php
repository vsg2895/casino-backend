<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * GET /api/v1/admin/newsletters/export
 *
 * The export is what leaves the system and lands in someone's spreadsheet, so
 * the columns are a contract: assert the header row and the cells, not just that
 * a file came back.
 */
class NewsletterExportTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private function csv(?int $siteId = null): string
    {
        $this->actingAsAdmin();

        $url = '/api/v1/admin/newsletters/export' . ($siteId ? '?site_id=' . $siteId : '');

        return $this->get($url)->assertOk()->streamedContent();
    }

    /** @return list<string> */
    private function lines(string $csv): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $csv)), fn ($l) => $l !== ''));
    }

    public function test_the_header_row_carries_verified_at(): void
    {
        $header = $this->lines($this->csv())[0] ?? '';

        $this->assertStringContainsString('Email address', $header);
        $this->assertStringContainsString('Created at', $header);
        $this->assertStringContainsString('Verified at', $header);
    }

    public function test_a_verified_subscriber_exports_its_verification_time(): void
    {
        $site = Site::factory()->create();

        $subscriber = Newsletter::create([
            'site_id'  => $site->id,
            'email'    => 'confirmed@example.com',
            'verified' => true,
        ]);
        $subscriber->forceFill([
            'created_at'  => Carbon::parse('2026-09-06 10:43:45'),
            'verified_at' => Carbon::parse('2026-09-06 13:56:45'),
        ])->saveQuietly();

        $csv = $this->csv();

        $this->assertStringContainsString('confirmed@example.com', $csv);
        $this->assertStringContainsString('06/09/2026, 10:43 AM', $csv);
        $this->assertStringContainsString('06/09/2026, 1:56 PM', $csv);
    }

    /**
     * An unverified subscriber must produce an EMPTY cell, not a placeholder —
     * the column is a date, and a spreadsheet can filter a blank but not a dash
     * pretending to be one.
     */
    public function test_an_unverified_subscriber_exports_an_empty_verified_cell(): void
    {
        $site = Site::factory()->create();

        Newsletter::create([
            'site_id'  => $site->id,
            'email'    => 'pending@example.com',
            'verified' => false,
        ]);

        // Scoped to the site on purpose: the all-sites export carries an extra
        // leading Website column, and this test is about the cells, not the scope.
        $row = collect($this->lines($this->csv($site->id)))->first(fn ($l) => str_contains($l, 'pending@example.com'));

        $this->assertNotNull($row);

        // Email, created, verified, then the FIVE origin columns, the THREE
        // signup-source columns and the device — and every one of those is
        // empty too, which is the honest answer for a subscriber nothing was
        // observed about, who stated nothing and whose page we were never told.
        // A dash or an "unknown" in any of them would be a word in a column a
        // spreadsheet filters on. `Declared country` is among them: the field is
        // optional, so empty is its ordinary value, not a gap. So are
        // `Signed up from`, `Special offer` and `Free spins type`, added on
        // 2026-12-28 — a subscription carrying no page is completely normal (an
        // old cached page, JavaScript off, a direct API call).
        $cells = str_getcsv($row);
        $this->assertCount(12, $cells);
        $this->assertSame(array_fill(0, 10, ''), array_slice($cells, 2));
    }

    /**
     * WHERE a subscriber signed up from, and the provenance beside it.
     *
     * The source column is exported with the address on purpose: without it a
     * reader cannot tell a subscriber's own country from one of our own hops,
     * and a file gets forwarded to people who never saw the screen's
     * explanation of the difference.
     */
    public function test_the_export_carries_the_signup_origin(): void
    {
        $site = Site::factory()->create();

        $subscriber = Newsletter::create(['site_id' => $site->id, 'email' => 'located@example.com']);
        $subscriber->recordSignupOrigin('203.0.113.42', 'site_reported', 'DE');
        $subscriber->applySignupGeo([
            'country_code' => 'DE',
            'country'      => 'Germany',
            'region'       => 'Berlin',
            'city'         => 'Berlin',
        ]);

        // Site-scoped, so the cell indices below are the plain column order.
        $csv = $this->csv($site->id);
        $header = $this->lines($csv)[0] ?? '';

        $this->assertStringContainsString('IP address', $header);
        $this->assertStringContainsString('IP source', $header);
        $this->assertStringContainsString('Country', $header);

        $row = collect($this->lines($csv))->first(fn ($l) => str_contains($l, 'located@example.com'));

        $this->assertNotNull($row);

        $cells = str_getcsv($row);

        $this->assertSame('203.0.113.42', $cells[3]);
        $this->assertSame('site_reported', $cells[4]);
        // The NAME, not the code, once the lookup has supplied one.
        $this->assertSame('Germany', $cells[5]);
        // `Declared country` sits BETWEEN Country and City. Empty here because
        // this subscriber was geolocated and stated nothing — which is exactly
        // the pair the two columns exist to tell apart.
        $this->assertSame('', $cells[6]);
        $this->assertSame('Berlin', $cells[7]);
    }

    /**
     * The country a subscriber CHOSE is its own column, beside the observed one.
     *
     * Pinned because the two are one `??` away from being collapsed into a
     * single cell, and the row worth reading is the one where they disagree:
     * an address in Germany under a subscriber who said Austria is a traveller
     * or a VPN, and one column cannot say so.
     */
    public function test_the_export_separates_the_declared_country_from_the_observed_one(): void
    {
        $site = Site::factory()->create();

        $subscriber = Newsletter::create([
            'site_id'               => $site->id,
            'email'                 => 'traveller@example.com',
            'declared_country_code' => 'AT',
        ]);
        $subscriber->recordSignupOrigin('203.0.113.9', 'site_reported', 'DE');
        $subscriber->applySignupGeo([
            'country_code' => 'DE',
            'country'      => 'Germany',
            'region'       => null,
            'city'         => null,
        ]);

        $csv = $this->csv($site->id);

        $this->assertStringContainsString('Declared country', $this->lines($csv)[0] ?? '');

        $row = collect($this->lines($csv))->first(fn ($l) => str_contains($l, 'traveller@example.com'));
        $this->assertNotNull($row);

        $cells = str_getcsv($row);

        $this->assertSame('Germany', $cells[5], 'the observed country keeps its column');
        $this->assertSame('Austria', $cells[6], 'the declared one is exported as a NAME, not a code');
    }

    public function test_the_site_filter_still_applies(): void
    {
        $a = Site::factory()->create();
        $b = Site::factory()->create();

        Newsletter::create(['site_id' => $a->id, 'email' => 'ours@example.com', 'verified' => true]);
        Newsletter::create(['site_id' => $b->id, 'email' => 'theirs@example.com', 'verified' => true]);

        $csv = $this->csv($a->id);

        $this->assertStringContainsString('ours@example.com', $csv);
        $this->assertStringNotContainsString('theirs@example.com', $csv);
    }

    /**
     * EVERY site in one file has to say which site each row is on.
     *
     * (site_id, email) is the unique key, so the same address legitimately
     * exists on several sites. Without this column those rows read as
     * duplicates of one another in a spreadsheet.
     */
    public function test_the_all_sites_export_names_each_subscribers_website(): void
    {
        $a = Site::factory()->create(['name' => 'Alpha Site']);
        $b = Site::factory()->create(['name' => 'Beta Site']);

        // The same address on both — the case the column exists for.
        Newsletter::create(['site_id' => $a->id, 'email' => 'shared@example.com']);
        Newsletter::create(['site_id' => $b->id, 'email' => 'shared@example.com']);

        $lines = $this->lines($this->csv());

        $this->assertStringContainsString('Website', $lines[0]);

        $rows = collect($lines)
            ->filter(fn ($l) => str_contains($l, 'shared@example.com'))
            ->map(fn ($l) => str_getcsv($l))
            ->values();

        $this->assertCount(2, $rows);
        // The site name leads the row; the address follows it.
        $this->assertSame(['Alpha Site', 'Beta Site'], $rows->pluck(0)->sort()->values()->all());
        foreach ($rows as $cells) {
            $this->assertSame('shared@example.com', $cells[1]);
        }
    }

    /**
     * The per-site file keeps the shape people already have spreadsheets built
     * around: no Website column repeating one value on every line.
     */
    public function test_the_single_site_export_carries_no_website_column(): void
    {
        $site = Site::factory()->create(['name' => 'Alpha Site']);
        Newsletter::create(['site_id' => $site->id, 'email' => 'only@example.com']);

        $lines = $this->lines($this->csv($site->id));

        $this->assertStringNotContainsString('Website', $lines[0]);
        $this->assertStringNotContainsString('Alpha Site', $this->csv($site->id));

        $row = collect($lines)->first(fn ($l) => str_contains($l, 'only@example.com'));
        $this->assertNotNull($row);
        $this->assertSame('only@example.com', str_getcsv($row)[0]);
    }

    /** Tokens are secrets and must never reach an exported file. */
    public function test_the_export_leaks_no_unsubscribe_tokens(): void
    {
        $site = Site::factory()->create();
        $subscriber = Newsletter::create([
            'site_id'  => $site->id,
            'email'    => 'tokens@example.com',
            'verified' => true,
        ]);

        $csv = $this->csv();

        foreach ([
            $subscriber->unsubscribe_token,
            $subscriber->promotion_unsubscribe_token,
            $subscriber->verify_unsubscribe_token,
            $subscriber->verification_promotion_unsubscribe_token,
        ] as $token) {
            $this->assertNotEmpty($token, 'The fixture should have generated a token.');
            $this->assertStringNotContainsString($token, $csv);
        }
    }
}
