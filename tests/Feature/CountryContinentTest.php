<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Continent;
use App\Models\Country;
use App\Support\Countries;
use Database\Seeders\CompleteEuropeCountrySeeder;
use Database\Seeders\DenmarkGreeceCountrySeeder;
use Database\Seeders\GermanySlovakiaCountrySeeder;
use Database\Seeders\TurkeyCountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The ISO → continent map, and its agreement with the `countries` grid.
 *
 * TWO DATASETS DESCRIBE THE SAME WORLD and they are allowed to differ in
 * COVERAGE but never in CONTENT:
 *
 *   App\Support\Countries::CONTINENTS   reference data, all 251 ISO codes,
 *                                       decides what "European" means for
 *                                       email targeting
 *   `countries` + `continents`          the editable marketing grid, a
 *                                       subset, decides what the public
 *                                       country pages are
 *
 * The one that matters is the FIRST test below: every coded row of the grid
 * must sit on the continent the map puts it on. Without it the two drift —
 * somebody moves Turkey to Asia in the admin, the selector keeps treating it as
 * European, and the only symptom is a campaign reaching the wrong list weeks
 * later with nothing in any log to explain it.
 *
 * These tests read the REAL migrated country list rather than fixtures, on
 * purpose: the thing being defended is that the shipped data agrees, not that
 * two invented rows can be made to.
 */
class CountryContinentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The two rows of `countries` that are not countries.
     *
     * `europe` is an EU-wide marketing card carrying the code `EU`, and
     * `worldwide` is the wildcard carrying `WW`. Neither is an ISO country and
     * neither has a place in a reference list of them — see the class docblocks
     * on Country and Countries.
     */
    private const array PSEUDO_SLUGS = ['europe', 'worldwide'];

    public function test_every_iso_country_has_a_continent(): void
    {
        $unmapped = [];

        foreach (Countries::codes() as $code) {
            if (Countries::continentOf($code) === null) {
                $unmapped[] = $code . ' (' . Countries::name($code) . ')';
            }
        }

        // A code the form offers and the map cannot place would fall to the
        // Default tier with nothing recording why.
        $this->assertSame([], $unmapped, 'ISO codes with no continent: ' . implode(', ', $unmapped));
    }

    public function test_the_map_agrees_with_the_countries_grid(): void
    {
        // The whole shipped list, not just the migration's base rows — the 26
        // countries the incremental seeders add are exactly the ones a drift
        // between the two datasets would show up in first.
        $this->seedShippedCountries();

        $rows = Country::query()
            ->join('continents', 'continents.id', '=', 'countries.continent_id')
            ->whereNotNull('countries.code')
            ->whereNotIn('countries.slug', self::PSEUDO_SLUGS)
            ->get(['countries.code as code', 'countries.slug as slug', 'continents.slug as continent']);

        // Guards the guard: an empty result would make this test pass for the
        // wrong reason on a database where the country migration never ran.
        $this->assertGreaterThan(50, $rows->count(), 'The country grid looks unseeded.');

        $mismatches = [];

        foreach ($rows as $row) {
            $mapped = Countries::continentOf($row->code);

            if ($mapped !== $row->continent) {
                $mismatches[] = sprintf(
                    '%s (%s): grid says %s, map says %s',
                    $row->code,
                    $row->slug,
                    $row->continent,
                    $mapped ?? 'nothing',
                );
            }
        }

        $this->assertSame([], $mismatches, implode('; ', $mismatches));
    }

    /**
     * Seed the country list the way PRODUCTION has it.
     *
     * The grid's base 80-odd rows come from a migration, so a fresh test
     * database has those and nothing else. Germany, Slovakia, Denmark, Greece
     * and Turkey were each added later by their own incremental seeder, and the
     * remaining 21 by CompleteEuropeCountrySeeder — none of which
     * RefreshDatabase runs.
     *
     * So the completeness test has to assemble the shipped list itself, or it
     * would be asserting against a 2026-era snapshot and failing for a reason
     * that has nothing to do with the code under test.
     *
     * NO NETWORK AND NO REAL DISK. Every one of those seeders hands its new
     * rows to `countries:fetch-flags`, which downloads artwork and WRITES it to
     * the public disk. Faking only the HTTP response leaves the write real, and
     * running this test would then replace the actual flag artwork in
     * storage/app/public/flags with the stub below — silently, for every country
     * it touches.
     */
    private function seedShippedCountries(): void
    {
        Storage::fake('public');
        Http::fake(['*' => Http::response('<svg/>', 200)]);

        $this->seed(GermanySlovakiaCountrySeeder::class);
        $this->seed(DenmarkGreeceCountrySeeder::class);
        $this->seed(TurkeyCountrySeeder::class);
        $this->seed(CompleteEuropeCountrySeeder::class);
    }

    public function test_europe_is_complete_in_the_grid(): void
    {
        $this->seedShippedCountries();

        /*
         * Every European country the subscribe form offers must have a grid row,
         * because a promotion template names its countries through a pivot on
         * that table — a country with no row cannot be targeted at all.
         *
         * SARK (CQ) is the single exception and is excluded here for the reason
         * CompleteEuropeCountrySeeder states: it is the one European ISO code
         * the public picker no longer offers, so a grid row for it would be
         * unreachable by any subscriber and unusable by any template.
         */
        $europe = Continent::where('slug', 'europe')->first();

        $this->assertNotNull($europe, 'No continent with slug "europe".');

        $have = Country::query()
            ->where('continent_id', $europe->id)
            ->whereNotNull('code')
            ->pluck('code')
            ->all();

        $missing = [];

        foreach (Countries::codes() as $code) {
            if ($code === 'CQ' || ! Countries::isEuropean($code)) {
                continue;
            }

            if (! in_array($code, $have, true)) {
                $missing[] = $code . ' (' . Countries::name($code) . ')';
            }
        }

        $this->assertSame(
            [],
            $missing,
            'European countries with no grid row, so no template can name them: ' . implode(', ', $missing),
        );
    }

    public function test_is_european_answers_the_cases_the_selector_asks_about(): void
    {
        // The three countries the brief's test matrix leans on, plus the four
        // transcontinental codes whose placement was a decision rather than a
        // lookup — see the CONTINENTS docblock.
        foreach (['DE', 'ES', 'FR', 'IS', 'AL', 'NO', 'PL', 'TR', 'CY', 'RU', 'XK'] as $code) {
            $this->assertTrue(Countries::isEuropean($code), $code . ' should be European.');
        }

        foreach (['JP', 'BR', 'AR', 'AU', 'NZ', 'CA', 'KZ', 'AZ', 'AM', 'GE', 'ZA'] as $code) {
            $this->assertFalse(Countries::isEuropean($code), $code . ' should not be European.');
        }
    }

    public function test_an_unknown_country_is_never_european(): void
    {
        // Unknown routes straight to the Default tier, which is what "unknown
        // country goes directly to C" means. It must not be able to reach the
        // Europe tier by accident.
        foreach ([null, '', '  ', 'QQ', 'ZZ', 'EU', 'XX', 'europe'] as $value) {
            $this->assertFalse(Countries::isEuropean($value), var_export($value, true) . ' is not a country.');
            $this->assertNull(Countries::continentOf($value), var_export($value, true) . ' has no continent.');
        }
    }

    public function test_a_code_is_read_however_it_is_written(): void
    {
        // The value can arrive from a stored column, a `cf-ipcountry` header or
        // a form, and all three must answer identically.
        foreach (['DE', 'de', ' de ', "\tDE\n"] as $value) {
            $this->assertSame('europe', Countries::continentOf($value));
            $this->assertTrue(Countries::isEuropean($value));
        }
    }
}
