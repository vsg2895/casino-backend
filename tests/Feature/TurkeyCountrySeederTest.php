<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Continent;
use App\Models\Country;
use Database\Seeders\TurkeyCountrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The one-country seeder.
 *
 * What these tests actually defend is RE-RUNNABILITY. The seeder is meant to be
 * safe on production, where the country list has already been edited by hand —
 * so running it twice must not duplicate the row, must not undo a rename (and a
 * rename to "Türkiye" is a likely one here), and must not switch the country
 * back on after an operator deliberately switched it off.
 *
 * NO NETWORK. The seeder hands its new row to `countries:fetch-flags`, which
 * downloads artwork; Http::fake() keeps that off the wire here while still
 * exercising the call.
 */
class TurkeyCountrySeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * BOTH fakes, and the Storage one is not optional.
         *
         * The seeder calls `countries:fetch-flags`, which WRITES the downloaded
         * bytes to the public disk. Faking only the HTTP response leaves the
         * write real, which replaces the actual flag artwork in
         * storage/app/public/flags with the stub below — silently.
         */
        Storage::fake('public');
        Http::fake(['*' => Http::response('<svg/>', 200)]);

        /*
         * firstOrCreate, not create: `2026_09_15_110000_seed_continents_and_
         * countries` already inserts Europe, and RefreshDatabase runs it. A
         * plain create() here either hits the unique index on `slug` or leaves
         * two rows called Europe, and the seeder would then attach Turkey to
         * whichever one came first.
         */
        Continent::firstOrCreate(
            ['slug' => 'europe'],
            ['name' => 'Europe', 'position' => 10],
        );
    }

    private function seedCountry(): void
    {
        $this->seed(TurkeyCountrySeeder::class);
    }

    public function test_it_creates_turkey_in_europe(): void
    {
        $this->seedCountry();

        $turkey = Country::where('slug', 'turkey')->sole();

        $this->assertSame('Turkey', $turkey->name);
        $this->assertSame('TR', $turkey->code);
        $this->assertTrue($turkey->active);

        $europeId = Continent::where('slug', 'europe')->value('id');
        $this->assertSame($europeId, $turkey->continent_id);
    }

    public function test_it_adds_only_turkey(): void
    {
        // "Only Turkey" is the whole brief. A migration already populates the
        // country list, so the measure is the DELTA, not the total — and which
        // slugs appeared, not merely how many.
        $before = Country::pluck('slug')->all();

        $this->seedCountry();

        $added = array_values(array_diff(Country::pluck('slug')->all(), $before));

        $this->assertSame(['turkey'], $added);
    }

    public function test_the_position_keeps_europe_alphabetical(): void
    {
        // The list steps by ten; Turkey lands in the free gap between
        // Switzerland (280) and United Kingdom (290).
        $this->seedCountry();

        $this->assertSame(285, Country::where('slug', 'turkey')->value('position'));
    }

    public function test_running_it_twice_duplicates_nothing(): void
    {
        $this->seedCountry();
        $afterFirstRun = Country::count();

        $this->seedCountry();

        $this->assertSame(1, Country::where('slug', 'turkey')->count());
        $this->assertSame($afterFirstRun, Country::count(), 'a second run must add nothing');
    }

    public function test_a_re_run_does_not_undo_an_admin_rename(): void
    {
        // "Türkiye" is the country's own official English name, and an operator
        // switching to it is exactly the rename a seeder must not reverse. The
        // slug stays `turkey`, which is what the seeder matches on.
        $this->seedCountry();
        Country::where('slug', 'turkey')->update(['name' => 'Türkiye']);

        $this->seedCountry();

        $this->assertSame('Türkiye', Country::where('slug', 'turkey')->value('name'));
        $this->assertSame(1, Country::where('slug', 'turkey')->count());
    }

    public function test_a_re_run_does_not_switch_a_disabled_country_back_on(): void
    {
        // The one that would be most damaging: switching a country off is a
        // deliberate act across every site, and a re-run must respect it.
        $this->seedCountry();
        Country::where('slug', 'turkey')->update(['active' => false]);

        $this->seedCountry();

        $this->assertFalse((bool) Country::where('slug', 'turkey')->value('active'));
    }

    public function test_it_fetches_the_flag_from_the_iso_code(): void
    {
        // `TR` needs no override — the circular set files the Turkish flag under
        // its ISO code — so the row must come out pointing at the downloaded
        // file rather than at nothing.
        $this->seedCountry();

        $this->assertSame('flags/turkey.svg', Country::where('slug', 'turkey')->value('image_path'));
        Storage::disk('public')->assertExists('flags/turkey.svg');

        Http::assertSent(static fn ($request): bool => $request->url()
            === 'https://hatscripts.github.io/circle-flags/flags/tr.svg');
    }

    public function test_it_stops_cleanly_when_europe_is_missing(): void
    {
        // `continent_id` is NOT NULL, and guessing a continent — or creating a
        // second "Europe" — would be worse than doing nothing.
        Country::query()->delete();
        Continent::query()->delete();

        $this->seedCountry();

        $this->assertSame(0, Country::count());
    }
}
