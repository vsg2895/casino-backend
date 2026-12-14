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

        $row = collect($this->lines($this->csv()))->first(fn ($l) => str_contains($l, 'pending@example.com'));

        $this->assertNotNull($row);

        // Email, created, verified, then the four origin columns — and every
        // one of the four is empty too, which is the honest answer for a
        // subscriber nothing was observed about. A dash or an "unknown" in any
        // of them would be a word in a column a spreadsheet filters on.
        $cells = str_getcsv($row);
        $this->assertCount(7, $cells);
        $this->assertSame(['', '', '', '', ''], array_slice($cells, 2));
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

        $csv = $this->csv();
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
        $this->assertSame('Berlin', $cells[6]);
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
