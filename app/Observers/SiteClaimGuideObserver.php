<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\InvalidateCasinoCache;
use App\Models\SiteClaimGuide;

/**
 * The claim block is baked into every offer page's cached payload, so editing
 * it has to clear that site's offer caches — otherwise the new wording appears
 * up to an hour later, at whatever moment each page's ISR window happens to
 * expire, which reads as "the save did not work".
 *
 * ONE SITE ONLY. The block is per domain, so the other 31 sites' caches are
 * untouched; `InvalidateCasinoCache` clears the Laravel SiteCache and then
 * revalidates that site's Next.js tags.
 *
 * `special-offers` alone, not the casino or bonus tags: the block renders on
 * the offer detail page and nowhere else.
 *
 * Deleted matters as much as saved — removing the row restores the defaults,
 * which is just as much a change to what visitors read.
 */
class SiteClaimGuideObserver
{
    public function saved(SiteClaimGuide $guide): void
    {
        $this->invalidate($guide);
    }

    public function deleted(SiteClaimGuide $guide): void
    {
        $this->invalidate($guide);
    }

    private function invalidate(SiteClaimGuide $guide): void
    {
        InvalidateCasinoCache::dispatch([(int) $guide->site_id], ['special-offers']);
    }
}
