<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Continent;
use App\Models\Country;
use App\Support\Countries;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * Fills in every European country the `countries` grid was missing.
 *
 * ── WHY ────────────────────────────────────────────────────────────────────
 *
 * `countries` is the network's MARKETING grid — the places casino guides are
 * written for — and it was seeded with 33 European entries. The subscribe form,
 * meanwhile, offers all 251 ISO countries, so a visitor could state Spain,
 * France, Iceland or Albania and land in a country the grid had never heard of.
 *
 * That stopped being only cosmetic when email targeting arrived: a promotion
 * template names its countries through a PIVOT ON THIS TABLE, so a country with
 * no row here cannot be named by a template at all. Spain's subscribers could
 * only ever be reached by the Europe tier or the Default tier, never by a
 * Spain-specific message — and nothing anywhere said so.
 *
 * This adds the 21 that were absent. Europe is complete afterwards, so any
 * country a visitor can declare on the form is a country an operator can target.
 *
 * ── WHAT THIS CHANGES ON THE PUBLIC SITES, AND IT IS NOT NOTHING ───────────
 *
 * These are rows in the grid every site renders. Each one gains a
 * `/countries/<slug>` page and a sitemap entry on all 32 sites. A new country
 * starts with NO casinos attached, so its page lists the Worldwide wildcard's
 * operators and nothing else.
 *
 * Switch any of them off in admin → Countries if that is not wanted; `active`
 * is written only on CREATION (see below), so a re-run will not switch it back
 * on. The 13 micro-states and crown dependencies — Andorra, Åland, Faroes,
 * Guernsey, Isle of Man, Jersey, Kosovo, Liechtenstein, Monaco's neighbours,
 * San Marino, Svalbard, Vatican City — are the likely candidates; they are
 * included because they are TARGETABLE, not because anybody will write a guide
 * for them.
 *
 * SARK (CQ) IS DELIBERATELY ABSENT. It is the one European ISO code the public
 * picker no longer offers (removed from `shared/types/countries.ts` on
 * 2026-12-28 — it is not a country anybody selects), so a grid row for it would
 * be unreachable by any subscriber and unusable by any template.
 *
 * ── SAFE TO RE-RUN, AND SAFE IN PRODUCTION ────────────────────────────────
 *
 * Every row is matched ON SLUG and updated in place, so it can never duplicate
 * one. Two fields are written only on creation, exactly as the four earlier
 * incremental country seeders do it:
 *
 *   - `name`, because renaming a country in the admin is legitimate and a
 *     re-run must not undo it;
 *   - `active`, because an operator who switched a country off did so on
 *     purpose, and a seeder must not switch it back on across every site.
 *
 * It therefore also SUBSUMES SpainFranceCountrySeeder, which added two of these
 * 21. France and Spain keep that seeder's positions (92 and 265) rather than
 * fresh ones, so the two can be run in either order, any number of times, and
 * can never disagree about where those rows sit.
 *
 * ── POSITIONS ──────────────────────────────────────────────────────────────
 *
 * Chosen to keep Europe alphabetical. The original list steps by ten and the
 * four incremental seeders have since used some of the fives, so each new entry
 * is placed strictly BETWEEN its alphabetical neighbours' existing positions —
 * checked, and every one fits. Nothing already in the table is renumbered: the
 * grid's order is an operator's to edit and this seeder does not own it.
 *
 * (`countries` is ordered by `position` then `name`, and the "Europe" card is
 * pinned at 10 ahead of everything, which is why the list is not alphabetical
 * by position in the strict sense.)
 *
 * ── FLAGS ──────────────────────────────────────────────────────────────────
 *
 * From the existing `countries:fetch-flags` command, scoped with `--only` to
 * the slugs below so a seeder for 21 countries can never re-download 105. That
 * command already knows the source (HatScripts/circle-flags, keyed by ISO
 * code), the storage disk and the `image_path` convention, and it skips any
 * country that already carries an image — so a designer's upload survives.
 *
 * Never fatal. The rows are the point; a flag is a file that can be fetched
 * later or uploaded in the admin, and a seeder that rolled back 21 countries
 * because a CDN was unreachable would be the wrong trade. A box with no
 * outbound network gets the rows and is told which flags are missing.
 *
 *   php artisan db:seed --class=CompleteEuropeCountrySeeder --force
 */
class CompleteEuropeCountrySeeder extends Seeder
{
    /**
     * The 21 countries, with the ISO 3166-1 alpha-2 codes the flag source is
     * keyed by, and the position that keeps Europe in alphabetical order.
     *
     * Ordered as the grid will read them.
     *
     * @var list<array{slug: string, name: string, code: string, position: int}>
     */
    private const array COUNTRIES = [
        ['slug' => 'aland-islands',      'name' => 'Åland Islands',        'code' => 'AX', 'position' => 12],
        ['slug' => 'albania',            'name' => 'Albania',              'code' => 'AL', 'position' => 15],
        ['slug' => 'andorra',            'name' => 'Andorra',              'code' => 'AD', 'position' => 18],
        ['slug' => 'belarus',            'name' => 'Belarus',              'code' => 'BY', 'position' => 25],
        ['slug' => 'bosnia-herzegovina', 'name' => 'Bosnia & Herzegovina', 'code' => 'BA', 'position' => 35],
        ['slug' => 'faroe-islands',      'name' => 'Faroe Islands',        'code' => 'FO', 'position' => 85],
        // 92 and 265, not 93 and 263 — SpainFranceCountrySeeder's own numbers.
        // See the class docblock: the two seeders must not fight over a row.
        ['slug' => 'france',             'name' => 'France',               'code' => 'FR', 'position' => 92],
        ['slug' => 'guernsey',           'name' => 'Guernsey',             'code' => 'GG', 'position' => 108],
        ['slug' => 'iceland',            'name' => 'Iceland',              'code' => 'IS', 'position' => 115],
        ['slug' => 'isle-of-man',        'name' => 'Isle of Man',          'code' => 'IM', 'position' => 125],
        ['slug' => 'jersey',             'name' => 'Jersey',               'code' => 'JE', 'position' => 133],
        ['slug' => 'kosovo',             'name' => 'Kosovo',               'code' => 'XK', 'position' => 137],
        ['slug' => 'liechtenstein',      'name' => 'Liechtenstein',        'code' => 'LI', 'position' => 145],
        ['slug' => 'moldova',            'name' => 'Moldova',              'code' => 'MD', 'position' => 175],
        ['slug' => 'montenegro',         'name' => 'Montenegro',           'code' => 'ME', 'position' => 185],
        ['slug' => 'north-macedonia',    'name' => 'North Macedonia',      'code' => 'MK', 'position' => 195],
        ['slug' => 'san-marino',         'name' => 'San Marino',           'code' => 'SM', 'position' => 245],
        ['slug' => 'spain',              'name' => 'Spain',                'code' => 'ES', 'position' => 265],
        ['slug' => 'svalbard-jan-mayen', 'name' => 'Svalbard & Jan Mayen', 'code' => 'SJ', 'position' => 267],
        ['slug' => 'ukraine',            'name' => 'Ukraine',              'code' => 'UA', 'position' => 288],
        ['slug' => 'vatican-city',       'name' => 'Vatican City',         'code' => 'VA', 'position' => 295],
    ];

    public function run(): void
    {
        $continent = Continent::where('slug', 'europe')->first();

        if ($continent === null) {
            // `continent_id` is NOT NULL and every row here belongs to one
            // continent. Guessing — or creating a second "Europe" — would be
            // worse than stopping and saying so.
            $this->command?->error('No continent with slug "europe". Seed the continents first.');

            return;
        }

        $slugs = [];
        $created = 0;

        foreach (self::COUNTRIES as $row) {
            /*
             * A guard against this list drifting away from the one that decides
             * what "European" means. Every code here must be European according
             * to App\Support\Countries, or the selector's Europe tier and this
             * grid would disagree about the same country — which is the exact
             * class of bug CountryContinentTest exists to catch, caught one
             * layer earlier.
             */
            if (! Countries::isEuropean($row['code'])) {
                $this->command?->error(
                    "  {$row['code']} ({$row['name']}) is not European according to App\\Support\\Countries — skipped.",
                );

                continue;
            }

            $country = Country::firstOrNew(['slug' => $row['slug']]);
            $isNew = ! $country->exists;

            if ($isNew) {
                $country->name = $row['name'];
                $country->slug = $row['slug'];
                // Only on creation — see the class docblock.
                $country->active = true;
                $created++;
            }

            $country->fill([
                'continent_id' => $continent->id,
                'code'         => $row['code'],
                'position'     => $row['position'],
            ])->save();

            $slugs[] = $row['slug'];

            $this->command?->line(sprintf(
                '  %-4s %-26s %s%s',
                $row['code'],
                $row['name'],
                $isNew ? 'created' : 'already present — updated in place',
                $country->active ? '' : ' (INACTIVE — switch it on in the admin)',
            ));
        }

        $this->command?->info(sprintf(
            '%d created, %d already present. Europe is now complete: every country the '
            . 'subscribe form offers can be named by a promotion template.',
            $created,
            count($slugs) - $created,
        ));

        $this->fetchFlags($slugs);
    }

    /**
     * Hand the new rows to `countries:fetch-flags`.
     *
     * Scoped with `--only`, and with no `--force`: a country that already
     * carries an image keeps it. See the class docblock for why a failure here
     * is reported rather than thrown.
     *
     * @param  list<string>  $slugs
     */
    private function fetchFlags(array $slugs): void
    {
        if ($this->command === null || $slugs === []) {
            return;
        }

        try {
            $this->command->call('countries:fetch-flags', ['--only' => implode(',', $slugs)]);
        } catch (Throwable $e) {
            $this->command->warn(
                'Could not download the flags: ' . $e->getMessage()
                . ' — the countries exist; run `php artisan countries:fetch-flags --only='
                . implode(',', $slugs) . '` when the box has network, or upload them in the admin.',
            );
        }
    }
}
