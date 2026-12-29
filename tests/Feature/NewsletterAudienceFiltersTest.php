<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Newsletter;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Three filters on the admin subscriber list, each answering a question the
 * screen could show but not ask.
 *
 *  - COUNTRY vs DECLARED. Two different kinds of fact in two columns: one
 *    geolocated from the signup address, one chosen on the form. The row worth
 *    looking at is the one where they disagree — a VPN, somebody travelling,
 *    or a form answered carelessly — because that is the row a campaign
 *    targeted by country gets wrong.
 *  - DEVICE. Already recorded on every signup, never filterable.
 *  - ONE ROW PER ADDRESS. The list is per site, so one person on three of the
 *    network's domains is three rows and the total counts them three times.
 *
 * Every one of them is applied in `filtered()`, which the listing AND the
 * count share — a badge that describes a different set from the rows under it
 * is worse than no badge.
 */
class NewsletterAudienceFiltersTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    private Site $other;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->site] = $this->siteWithKey(['slug' => 'alpha', 'domain' => 'alpha.test']);
        [$this->other] = $this->siteWithKey(['slug' => 'beta', 'domain' => 'beta.test']);
        $this->actingAsAdmin();
    }

    /**
     * `country_code` and `signup_device` are deliberately NOT fillable on the
     * model — they are OBSERVED facts, and a request must never be able to
     * state them (see Newsletter::$fillable). So the fixture writes them the
     * way the application does: through forceFill on an already-created row.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function subscriber(string $email, array $attributes = [], ?Site $site = null): Newsletter
    {
        $row = Newsletter::create([
            'site_id' => ($site ?? $this->site)->id,
            'email'   => $email,
        ]);

        if ($attributes !== []) {
            $row->forceFill($attributes)->save();
        }

        return $row;
    }

    /** @return list<string> */
    private function listing(array $query = []): array
    {
        return array_column(
            $this->getJson('/api/v1/admin/newsletters?' . http_build_query($query))->assertOk()->json('data'),
            'email',
        );
    }

    /** Named `badge`, not `count`: PHPUnit\Framework\TestCase::count() is final. */
    private function badge(array $query = []): int
    {
        return (int) $this->getJson('/api/v1/admin/newsletters/count?' . http_build_query($query))
            ->assertOk()
            ->json('total');
    }

    // ── Country vs Declared ─────────────────────────────────────────────────

    public function test_it_finds_the_rows_whose_two_countries_disagree(): void
    {
        $this->subscriber('agrees@example.com', ['country_code' => 'ZA', 'declared_country_code' => 'ZA']);
        $this->subscriber('disagrees@example.com', ['country_code' => 'DE', 'declared_country_code' => 'IT']);

        $this->assertSame(['disagrees@example.com'], $this->listing(['country_mismatch' => 1]));
    }

    /*
     * A MISSING DECLARATION IS NOT A DISAGREEMENT. The field is optional and
     * most rows leave it empty, so counting a null as a mismatch would return
     * almost the whole list and tell an operator nothing.
     */
    public function test_a_row_with_nothing_declared_is_not_a_mismatch(): void
    {
        $this->subscriber('nothing-declared@example.com', ['country_code' => 'DE']);
        $this->subscriber('nothing-located@example.com', ['declared_country_code' => 'DE']);
        $this->subscriber('neither@example.com');

        $this->assertSame([], $this->listing(['country_mismatch' => 1]));
        $this->assertSame(0, $this->badge(['country_mismatch' => 1]));
    }

    public function test_the_same_country_in_different_case_is_not_a_mismatch(): void
    {
        // The two columns are written by different paths — the IP provider and
        // the site's picker — and a case difference is not a country.
        $this->subscriber('case@example.com', ['country_code' => 'de', 'declared_country_code' => 'DE']);

        $this->assertSame([], $this->listing(['country_mismatch' => 1]));
    }

    public function test_the_count_agrees_with_the_mismatch_listing(): void
    {
        $this->subscriber('a@example.com', ['country_code' => 'DE', 'declared_country_code' => 'IT']);
        $this->subscriber('b@example.com', ['country_code' => 'GB', 'declared_country_code' => 'FR']);
        $this->subscriber('c@example.com', ['country_code' => 'ZA', 'declared_country_code' => 'ZA']);

        $this->assertSame(2, $this->badge(['country_mismatch' => 1]));
        $this->assertCount(2, $this->listing(['country_mismatch' => 1]));
    }

    // ── Device ──────────────────────────────────────────────────────────────

    public function test_it_filters_by_the_device_the_person_signed_up_on(): void
    {
        $this->subscriber('phone@example.com', ['signup_device' => ['type' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome']]);
        $this->subscriber('laptop@example.com', ['signup_device' => ['type' => 'desktop', 'os' => 'macOS', 'browser' => 'Safari']]);
        $this->subscriber('slate@example.com', ['signup_device' => ['type' => 'tablet', 'os' => 'iPadOS', 'browser' => 'Safari']]);

        $this->assertSame(['phone@example.com'], $this->listing(['device' => 'mobile']));
        $this->assertSame(['laptop@example.com'], $this->listing(['device' => 'desktop']));
        $this->assertSame(['slate@example.com'], $this->listing(['device' => 'tablet']));
    }

    /*
     * `unknown` is BOTH shapes of "we do not know" — no device block at all
     * (a subscriber from before this was collected) and a block whose type the
     * browser never stated. Two buckets for one answer would split it in half.
     */
    public function test_unknown_covers_both_a_missing_block_and_a_missing_type(): void
    {
        $this->subscriber('old@example.com');
        $this->subscriber('typeless@example.com', ['signup_device' => ['type' => null, 'os' => 'Linux', 'browser' => 'Firefox']]);
        $this->subscriber('phone@example.com', ['signup_device' => ['type' => 'mobile']]);

        // Sorted: the listing has its own order and this test is about WHICH
        // rows come back, not in what sequence.
        $this->assertSame(
            ['old@example.com', 'typeless@example.com'],
            $this->sorted($this->listing(['device' => 'unknown'])),
        );
        $this->assertSame(2, $this->badge(['device' => 'unknown']));
    }

    public function test_an_unrecognised_device_shows_everything_rather_than_nothing(): void
    {
        $this->subscriber('a@example.com', ['signup_device' => ['type' => 'mobile']]);
        $this->subscriber('b@example.com');

        $this->assertCount(2, $this->listing(['device' => 'smart-fridge']));
    }

    // ── One row per address ─────────────────────────────────────────────────

    public function test_one_person_on_two_websites_is_one_row(): void
    {
        $this->subscriber('both@example.com');
        $this->subscriber('both@example.com', [], $this->other);
        $this->subscriber('only-here@example.com');

        $this->assertCount(3, $this->listing(), 'without the filter the list is per site');

        $unique = $this->listing(['unique_emails' => 1]);

        $this->assertCount(2, $unique);
        $this->assertSame(2, $this->badge(['unique_emails' => 1]));
        $this->assertSame(['both@example.com', 'only-here@example.com'], $this->sorted($unique));
    }

    /*
     * THE VERIFIED COPY IS THE ONE THAT SURVIVES, whichever site it is on and
     * whenever it was created. Showing the pending copy of an address that is
     * confirmed elsewhere would make the Verified column lie about that person
     * — and that person IS mailable.
     */
    public function test_the_verified_copy_wins_over_an_earlier_pending_one(): void
    {
        $pending = $this->subscriber('person@example.com', ['verified' => false]);
        $verified = $this->subscriber('person@example.com', ['verified' => true], $this->other);

        $this->assertTrue($verified->id > $pending->id, 'the verified row is the LATER one here');

        $rows = $this->getJson('/api/v1/admin/newsletters?unique_emails=1')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($verified->id, $rows[0]['id']);
    }

    public function test_among_equals_the_first_subscription_wins(): void
    {
        $first = $this->subscriber('person@example.com', ['verified' => true]);
        $this->subscriber('person@example.com', ['verified' => true], $this->other);

        $rows = $this->getJson('/api/v1/admin/newsletters?unique_emails=1')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($first->id, $rows[0]['id'], 'stable between two runs over unchanged data');
    }

    public function test_the_same_address_in_different_case_is_one_person(): void
    {
        $this->subscriber('person@example.com');
        $this->subscriber('Person@Example.com', [], $this->other);

        $this->assertCount(1, $this->listing(['unique_emails' => 1]));
    }

    /*
     * The Trash view must deduplicate against the rows it is SHOWING. Scoped
     * to the wrong soft-delete state, a live duplicate would hide a deleted
     * row from the only screen that can restore it.
     */
    public function test_trash_deduplicates_against_trashed_rows_only(): void
    {
        $live = $this->subscriber('person@example.com');
        $deleted = $this->subscriber('person@example.com', [], $this->other);
        $deleted->delete();

        $trashed = $this->getJson('/api/v1/admin/newsletters?trashed=1&unique_emails=1')->assertOk()->json('data');

        $this->assertCount(1, $trashed);
        $this->assertSame($deleted->id, $trashed[0]['id']);

        // And the live view still shows the live one.
        $this->assertSame([$live->id], array_column(
            $this->getJson('/api/v1/admin/newsletters?unique_emails=1')->assertOk()->json('data'),
            'id',
        ));
    }

    // ── they compose ────────────────────────────────────────────────────────

    public function test_the_filters_narrow_together(): void
    {
        $this->subscriber('match@example.com', [
            'country_code' => 'DE', 'declared_country_code' => 'IT',
            'signup_device' => ['type' => 'mobile'],
        ]);
        // Same mismatch, wrong device.
        $this->subscriber('desktop@example.com', [
            'country_code' => 'DE', 'declared_country_code' => 'IT',
            'signup_device' => ['type' => 'desktop'],
        ]);
        // Right device, no mismatch.
        $this->subscriber('agrees@example.com', [
            'country_code' => 'DE', 'declared_country_code' => 'DE',
            'signup_device' => ['type' => 'mobile'],
        ]);

        $query = ['country_mismatch' => 1, 'device' => 'mobile'];

        $this->assertSame(['match@example.com'], $this->listing($query));
        $this->assertSame(1, $this->count($query));
    }

    /** @param  list<string>  $emails @return list<string> */
    private function sorted(array $emails): array
    {
        sort($emails);

        return $emails;
    }
}
