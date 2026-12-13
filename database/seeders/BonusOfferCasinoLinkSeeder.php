<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Casino;
use App\Models\SpecialOffer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Points every CATEGORISED bonus at the casino that owns it.
 *
 * ── The problem ─────────────────────────────────────────────────────────────
 *
 * `special_offers.affiliate_url` is whatever the offer was imported with. On
 * production that is frequently a third party's page — the row that prompted
 * this had CasinoRocket's "Monday Free Spin Drop" pointing at
 * `https://irishluck.ie/casino-rocket`, a review on somebody else's affiliate
 * site, while the casino's own link is `https://medialinkrocket.com/…`. Every
 * Claim button on that bonus sent a reader, and the commission, elsewhere.
 *
 * Now that EVERY bonus type carries a Claim button on the public sites, those
 * links are no longer a curiosity on a page nobody clicks: they are the
 * primary action on the card.
 *
 * ── What it changes, and what it leaves alone ───────────────────────────────
 *
 * Only offers that HAVE a bonus category and whose category is not the
 * catch-all "special-offers" one — the same set the Bonus area calls a bonus
 * type. Two kinds of row are deliberately skipped:
 *
 *  - **special offers** (and uncategorised ones, which count as special offers
 *    — see {@see SpecialOffer::isSpecialOffer()}): these are the operator's
 *    own promotions, where a per-offer landing page is the point;
 *  - any offer whose casino has **no link of its own**, because replacing a
 *    working third-party URL with an empty string would remove the button
 *    rather than correct it.
 *
 * An offer already pointing at its casino's link is left untouched and
 * reported as unchanged, so a second run is free.
 *
 *   php artisan db:seed --class=BonusOfferCasinoLinkSeeder --force
 *
 * Add `--pretend` to Laravel? No: that logs queries without running them,
 * which says nothing useful here. This seeder prints every change it is about
 * to make, and `BONUS_LINK_DRY_RUN=1` in the environment makes it print them
 * and write nothing:
 *
 *   BONUS_LINK_DRY_RUN=1 php artisan db:seed --class=BonusOfferCasinoLinkSeeder --force
 */
class BonusOfferCasinoLinkSeeder extends Seeder
{
    public function run(): void
    {
        $dryRun = (bool) env('BONUS_LINK_DRY_RUN', false);

        /*
         * Offers of a real bonus TYPE, with their casino.
         *
         * `whereHas` rather than a slug comparison on the offer: an offer with
         * no category counts as a special offer here, and a naive
         * `slug != 'special-offers'` would sweep every one of them in.
         */
        $query = SpecialOffer::query()
            ->whereNotNull('special_offers.bonus_category_id')
            ->whereHas('bonusCategory', static fn ($c) => $c->where(
                'bonus_categories.slug',
                '!=',
                SpecialOffer::SPECIAL_OFFERS_SLUG,
            ))
            ->with(['casino:id,name,affiliate_url', 'bonusCategory:id,name,slug'])
            ->orderBy('id');

        $changed = $skipped = $unchanged = 0;

        foreach ($query->cursor() as $offer) {
            $casino = $offer->casino;
            $target = trim((string) $casino?->affiliate_url);

            if (! $casino instanceof Casino || $target === '') {
                // Nothing to point at. The existing URL stays: an empty link
                // is a missing button, which is worse than a wrong one.
                $skipped++;
                $this->command?->line(sprintf(
                    '  <fg=yellow>skip</> #%d %s — %s has no link of its own',
                    $offer->id,
                    $offer->title,
                    $casino?->name ?? 'its casino',
                ));

                continue;
            }

            if (trim((string) $offer->affiliate_url) === $target) {
                $unchanged++;

                continue;
            }

            $this->command?->line(sprintf('  #%d %s (%s)', $offer->id, $offer->title, $casino->name));
            $this->command?->line('    <fg=red>- ' . $offer->affiliate_url . '</>');
            $this->command?->line('    <fg=green>+ ' . $target . '</>');

            if (! $dryRun) {
                /*
                 * A bare UPDATE, not `$offer->save()`. The model has an
                 * observer that flushes the site cache and queues a
                 * revalidation per affected site, and firing it a few hundred
                 * times would queue a few hundred jobs to do one thing. The
                 * caches are flushed once at the end instead.
                 */
                DB::table('special_offers')
                    ->where('id', $offer->id)
                    ->update(['affiliate_url' => $target, 'updated_at' => now()]);
            }

            $changed++;
        }

        $this->command?->info(sprintf(
            '%d bonus(es) re-pointed at their casino, %d already correct, %d skipped (casino has no link).',
            $changed,
            $unchanged,
            $skipped,
        ));

        if ($dryRun) {
            $this->command?->warn('DRY RUN — nothing was written. Re-run without BONUS_LINK_DRY_RUN to apply.');

            return;
        }

        if ($changed > 0) {
            // The public sites cache every offer payload, so without this the
            // old links keep being served until each cache entry expires.
            $this->command?->call('cache:clear');
            $this->command?->info('Cache cleared. The sites pick the new links up on their next revalidation.');
        }
    }
}
