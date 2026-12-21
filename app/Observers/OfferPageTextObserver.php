<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\InvalidateCasinoCache;
use App\Models\OfferPageText;

/**
 * Page copy is baked into every offer page's cached payload, so editing it has
 * to clear that site's offer caches — otherwise the new wording appears up to
 * an hour later, at whatever moment each page's ISR window happens to expire,
 * which reads as "the save did not work".
 *
 * ONE SITE ONLY, even for a casino-scoped row: the casino's wording applies on
 * this domain and nowhere else, so the other 31 sites keep their caches.
 *
 * `special-offers` alone — this copy renders on the offer detail page and
 * nowhere else. Deleted matters as much as saved: removing a row restores the
 * site's own text, which is equally a change to what visitors read.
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
        InvalidateCasinoCache::dispatch([(int) $text->site_id], ['special-offers']);
    }
}
