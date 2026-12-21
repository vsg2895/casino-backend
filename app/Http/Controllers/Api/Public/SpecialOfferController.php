<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\Services\SiteContentResolver;
use App\Http\Controllers\Controller;
use App\Http\Resources\SpecialOfferResource;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Support\OfferPageCopy;
use App\Support\SiteCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SpecialOfferController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        // Optional filters: ?category={slug} (offers whose casino is in that
        // category) and ?limit={n}. Both feed the cache key so each variant is
        // cached independently and busted together on any offer/casino change.
        $category = $request->string('category')->trim()->value() ?: null;
        $limit = $request->integer('limit');
        $limit = $limit > 0 ? min($limit, 50) : null;

        $cacheKey = 'special-offers:index:site:'.$site->id
            .':cat:'.($category ?? 'all')
            .':limit:'.($limit ?? 'all');

        $data = SiteCache::remember($site->id, ['special-offers'], $cacheKey, 3600, function () use ($site, $category, $limit) {
            // Listings are visibility-gated: switching an offer off removes its
            // card from the home page, the offers index and the casino page.
            $query = $this->baseQuery($site)
                ->where('special_offers.active', true)
                // Expiry is a COMPLIANCE gate, not a tidiness one: an offer past
                // its stated end date must not be presented as claimable
                // anywhere. Offers with no expiry are unaffected, so this
                // changes nothing until someone sets a date.
                ->claimable()
                // The casino's OWN switch, as /bonus and the casino page apply
                // it: a globally deactivated operator's offers must not stay
                // listed here once its casino page has gone. Listing only —
                // show() stays reachable by direct link, see its docblock.
                ->whereHas('casino', static fn ($q) => $q->where('casinos.active', true))
                ->orderBy('special_offers.sort_order');

            if ($category !== null) {
                $query->whereHas('casino.categories', function ($q) use ($category): void {
                    $q->where('categories.slug', $category);
                });
            }

            if ($limit !== null) {
                $query->limit($limit);
            }

            $offers = $query->get();

            // Per-site content overrides for every offer and its casino, one
            // query each — see SiteContentResolver.
            app(SiteContentResolver::class)->prime($site, $offers);

            return SpecialOfferResource::collection($offers)->resolve();
        });

        return response()->json(['data' => $data]);
    }

    /**
     * The admin's wording for the /special-offers LISTING page.
     *
     * Its own endpoint rather than a key inside the listing payload: that
     * response is an array of offers, several callers already destructure it,
     * and a listing with no offers at all still needs its empty-state line —
     * which an offers array cannot carry.
     *
     * NOT cached through SiteCache. It is three short strings read from rows
     * the admin edits directly, and the whole point of the screen is that a
     * save shows up; the Next.js side still holds it for an hour through ISR,
     * which the save's revalidation clears.
     *
     * Only overridden keys are present, so an untouched site gets `{}` and its
     * page keeps its own heading.
     */
    public function pageCopy(): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        // (object), so an untouched site answers `{}` and not `[]`: an empty PHP
        // array encodes as a JSON ARRAY, and the clients type this as a map.
        return response()->json(['data' => (object) OfferPageCopy::forListing($site)]);
    }

    /**
     * A single offer by slug — deliberately NOT visibility-gated.
     *
     * Visibility controls whether an offer is *promoted*, not whether it
     * exists. An admin who copies an offer's link must be able to open and
     * review the page while it is switched off, so hiding it must not turn the
     * URL into a 404. The offer stays unreachable by navigation: it is absent
     * from every listing, from the casino page and from the sitemap, and the
     * page marks itself noindex while hidden so a hidden offer can never be
     * indexed by a search engine.
     *
     * The site scoping still applies — an offer whose casino is not attached to
     * this site remains a 404 here, which is the tenancy boundary and is not
     * negotiable.
     */
    public function show(string $site, string $slug): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        $data = SiteCache::remember($site->id, ['special-offers'], 'special-offers:show:site:'.$site->id.':slug:'.$slug, 3600, function () use ($site, $slug) {
            $offer = $this->baseQuery($site)->where('special_offers.slug', $slug)->firstOrFail();
            app(SiteContentResolver::class)->prime($site, [$offer]);

            $payload = (new SpecialOfferResource($offer))->resolve();

            /*
             * The page's editable copy, resolved for THIS offer on THIS site:
             * the casino's own wording over the site's, with every token
             * substituted and the two alternating pairs already collapsed.
             *
             * ONLY KEYS SOMEBODY OVERRODE ARE PRESENT. An untouched string is
             * absent, and the page falls back to the sentence it already
             * ships — which is what lets 14 sites with 14 different voices
             * adopt this without being flattened onto one. See OfferPageCopy.
             *
             * Only on show(), deliberately. This copy renders on the detail
             * page alone, so putting it in SpecialOfferResource would repeat
             * it on every card of every listing.
             *
             * An admin's edit reaches this through OfferPageTextObserver,
             * which clears the site's `special-offers` caches — without it the
             * new wording would wait out this hour-long entry.
             */
            $payload['page_copy'] = OfferPageCopy::forOffer($site, $offer);

            return $payload;
        });

        /*
         * (object) HERE, OUTSIDE THE CACHE, and not inside the closure above.
         *
         * An empty PHP array encodes as a JSON array, so a site with nothing
         * overridden would answer `"page_copy": []` where the clients type a
         * map. Casting inside the closure would not fix it: SiteCache
         * normalises everything through json_decode($json, true) before
         * storing, so the object would come back as an array and a cache HIT
         * would serialise differently from a cache MISS — the exact class of
         * bug SiteCache's own docblock exists to warn about.
         */
        $data['page_copy'] = (object) ($data['page_copy'] ?? []);

        return response()->json(['data' => $data]);
    }

    /**
     * Offers belonging to a casino attached to (and active on) this site.
     *
     * Site scoping only — callers add the visibility filter when they are
     * building a listing.
     *
     * @return Builder<SpecialOffer>
     */
    private function baseQuery(Site $site)
    {
        return SpecialOffer::query()
            // `bonusCategory` because the card's call to action is decided by
            // the bonus type — see SpecialOfferResource. Eager-loaded so a page
            // of offers costs one extra query rather than one per row.
            ->with(['casino', 'bonusCategory'])
            ->casinoAttachedToSite($site->id);
    }
}
