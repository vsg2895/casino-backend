<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Continent;
use App\Models\Country;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * Adds Turkey to `countries`, and nothing else.
 *
 * Same shape as {@see DenmarkGreeceCountrySeeder},
 * {@see GermanySlovakiaCountrySeeder} and {@see SpainFranceCountrySeeder}, for
 * the same reason: the main country list was seeded once and has been edited in
 * the admin since — positions reordered, entries switched off — so re-running it
 * would overwrite an operator's work to deliver one row. This touches exactly
 * one slug.
 *
 * SAFE TO RE-RUN, and safe in production. The country is matched on slug and
 * updated in place, so it can never be duplicated. Two fields are written only
 * on creation:
 *
 *   - `name`, because renaming a country in the admin is legitimate — and more
 *     likely here than for most: an operator may well prefer "Türkiye", which
 *     is the country's own official English name since 2022, and a re-run must
 *     not put "Turkey" back. The SLUG stays `turkey` whatever the name becomes,
 *     because slugs never change on this model.
 *   - `active`, because an operator who switched it off did so on purpose, and
 *     a seeder must not switch it back on across every site.
 *
 * EUROPE, not Asia. Turkey is transcontinental and either heading is arguable;
 * this follows the list's own precedent, where Russia and Cyprus — both at least
 * as split — sit under Europe. Moving it is one edit here plus a position of 185
 * (between Thailand, 180, and United Arab Emirates, 190) if that is ever the
 * call; nothing else in the codebase depends on which continent it is under.
 *
 * POSITION keeps Europe alphabetical. The list steps by ten, so Turkey lands at
 * 285, in the free gap between Switzerland (280) and United Kingdom (290) —
 * exactly how Denmark (75), Germany (95), Greece (105), Slovakia (255), France
 * (92) and Spain (265) were fitted in before. Nothing else has to move.
 *
 * THE FLAG comes from the existing `countries:fetch-flags` command rather than
 * artwork inlined here. That command already knows the source, the circular
 * crop, the storage disk and the `image_path` convention, and it skips any
 * country that already has an image — so a designer's upload survives a re-run.
 * `TR` needs no override: the circular set files the Turkish flag under its ISO
 * code like any other country. A box with no outbound network gets the row
 * anyway and is told the flag is missing; nothing about the country depends on
 * the file existing.
 *
 *   php artisan db:seed --class=TurkeyCountrySeeder --force
 */
class TurkeyCountrySeeder extends Seeder
{
    /**
     * The country, with the ISO 3166-1 alpha-2 code the flag source is keyed by,
     * and the position that keeps Europe in alphabetical order.
     *
     * A list of one, rather than scalars, so this reads as its three siblings do
     * and a second country can be added without reshaping the class.
     *
     * @var list<array{slug: string, name: string, code: string, position: int}>
     */
    private const array COUNTRIES = [
        ['slug' => 'turkey', 'name' => 'Turkey', 'code' => 'TR', 'position' => 285],
    ];

    public function run(): void
    {
        $continent = Continent::where('slug', 'europe')->first();

        if ($continent === null) {
            // `continent_id` is NOT NULL. Guessing — or creating a second
            // "Europe" — would be worse than stopping and saying so.
            $this->command?->error('No continent with slug "europe". Seed the continents first.');

            return;
        }

        $slugs = [];

        foreach (self::COUNTRIES as $row) {
            $country = Country::firstOrNew(['slug' => $row['slug']]);
            $created = ! $country->exists;

            if ($created) {
                $country->name = $row['name'];
                $country->slug = $row['slug'];
                // Only on creation — see the class docblock.
                $country->active = true;
            }

            $country->fill([
                'continent_id' => $continent->id,
                'code'         => $row['code'],
                'position'     => $row['position'],
            ])->save();

            $slugs[] = $row['slug'];

            $this->command?->line(sprintf(
                '  %-8s %s (id %d, %s)',
                $row['slug'],
                $created ? 'created' : 'already present — updated in place',
                $country->id,
                $country->active ? 'active' : 'INACTIVE — switch it on in the admin',
            ));
        }

        $this->fetchFlags($slugs);
    }

    /**
     * Hand the new row to `countries:fetch-flags`.
     *
     * Scoped with `--only` so a seeder for one country can never re-download
     * eighty. No `--force`: a country that already carries an image keeps it.
     *
     * Never fatal. The row is the point; a flag is a file that can be fetched
     * later or uploaded in the admin, and a seeder that rolled the country back
     * because a CDN was unreachable would be the wrong trade.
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
                'Could not download the flag: ' . $e->getMessage()
                . ' — the country exists; run `php artisan countries:fetch-flags --only='
                . implode(',', $slugs) . '` when the box has network, or upload it in the admin.',
            );
        }
    }
}
