<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\InvalidateCasinoCache;
use App\Models\OfferPageText;
use App\Support\OfferPageCopy;

/**
 * Page copy is baked into cached payloads, so editing it has to clear that
 * site's caches — otherwise the new wording appears up to an hour later, at
 * whatever moment each page's ISR window happens to expire, which reads as
 * "the save did not work".
 *
 * ONE SITE ONLY, even for a casino-scoped row: the casino's wording applies on
 * this domain and nowhere else, so the other sites keep their caches.
 *
 * Deleted matters as much as saved: removing a row restores the site's own
 * text, which is equally a change to what visitors read.
 */
class OfferPageTextObserver
{
    public function saved(OfferPageText $text): void
    {
        $this->invalidate($text);
    }

    public function deleted(OfferPageText $text): void
    {
        $this->invalidate($text);
    }

    private function invalidate(OfferPageText $text): void
    {
        /*
         * The tag follows the surface the key actually renders on.
         *
         * `special-offers` is the offer pages and their listing;
         * `site-copy` is the header, newsletter bar and footer, which hang off
         * the root layout and so belong to no feature.
         *
         * Being precise here costs nothing and is not what makes the save show
         * up — each site's /api/revalidate adds `site:<slug>` to whatever it is
         * sent, and every public fetch carries that tag, so the whole site
         * refreshes either way. The tag is what the logs and any future
         * narrower revalidation will read, and a chrome edit filed under
         * `special-offers` would mislead both.
         */
        $tag = OfferPageCopy::isChromeKey((string) $text->key) ? 'site-copy' : 'special-offers';

        InvalidateCasinoCache::dispatch([(int) $text->site_id], [$tag]);
    }
}
