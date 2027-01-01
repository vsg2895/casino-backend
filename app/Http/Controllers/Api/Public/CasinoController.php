<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\CasinoWithAttachmentResource;
use App\Models\Author;
use App\Models\Casino;
use App\Models\FacetConfig;
use App\Models\Site;
use App\Support\SchemaGuard;
use App\Services\CasinoFacetService;
use App\Services\SiteContentResolver;
use App\Support\SiteCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CasinoController extends Controller
{
    /**
     * Relations rendered on the public site for every casino.
     *
     * The special-offer relations are constrained to VISIBLE offers here rather
     * than on the relation itself, because the admin loads the same relations
     * and must keep seeing hidden offers in order to edit them. Switching an
     * offer's visibility off therefore removes its card from the casino page
     * (and from a casino's featured slot) while leaving the offer intact and
     * still reachable by direct URL.
     *
     * @return array<string, \Closure|string>
     */
    private static function relations(): array
    {
        // Visible AND not past its expiry date. Both gates, because an
        // offer embedded on a casino page is presented as claimable exactly the
        // way one in the offers listing is.
        $visibleOnly = static fn ($query) => $query->where('active', true)->claimable();

        return [
            'categories',
            // Active countries only, in the same order the /countries hub uses.
            // An inactive country must never be linked from here: its own detail
            // route resolves with ->where('active', true)->firstOrFail(), so a
            // link to one would be a 404 pointed at from every casino that
            // happens to be attached to it.
            ...Casino::publicCountriesEagerLoad(),
            // One-to-one, so no filter closure — an absent profile simply
            // leaves the relation null and the resource omits the key.
            'detail',
            'featuredSpecialOffer' => $visibleOnly,
            'specialOffers' => $visibleOnly,
            // Both offer relations carry the bonus type, because the resource
            // reads it to tell the front end which call to action to render.
            'featuredSpecialOffer.bonusCategory',
            'specialOffers.bonusCategory',
        ];
    }

    public function index(Request $request, CasinoFacetService $facets): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        // Optional facet filters. NO parameters means byte-identical behaviour
        // to before this feature existed, which is what keeps the other five
        // sites unaffected.
        $selected = [];

        foreach (FacetConfig::FACETS as $facet) {
            $value = trim((string) $request->query($facet, ''));

            if ($value !== '') {
                // Bounded so a hostile query string cannot become a huge LIKE.
                $selected[$facet] = mb_substr($value, 0, 80);
            }
        }

        // Each filter combination is cached separately and all of them are
        // busted together by the `casinos` tag on any casino change.
        $cacheKey = 'casinos:index:site:'.$site->id
            .':f:'.($selected === [] ? 'none' : md5(json_encode($selected)));

        $data = SiteCache::remember($site->id, ['casinos'], $cacheKey, 3600, function () use ($site, $selected, $facets) {
            $query = $this->baseQuery($site);

            if ($selected !== []) {
                $facets->apply($query, $selected);
            }

            $casinos = $query->orderBy('pivot.position')->get()->load(self::relations());

            // This site's content overrides for every casino and nested offer,
            // in one query each rather than one per card.
            app(SiteContentResolver::class)->prime($site, $casinos);

            return CasinoWithAttachmentResource::collection($casinos)->resolve();
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'total' => count($data),
                'selected' => (object) $selected,
            ],
        ]);
    }

    /**
     * The filters this site should render, with their available values.
     *
     * A separate endpoint from the listing: the facet set changes only when
     * content changes, so the front end fetches it once for the page rather than
     * re-receiving the whole set inside every filtered response.
     */
    public function facets(Request $request, CasinoFacetService $facets): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        /*
         * `?category=<slug>` scopes the VALUES to one category.
         *
         * Without it this endpoint answers for the whole site, which is right
         * for the unfiltered catalogue and wrong inside a category: it would
         * offer "NOK (4)" on a category page holding no Norwegian-banking
         * casino, and the visitor who clicked it would get an empty page. That
         * is the one failure CasinoFacetService exists to prevent, and the scope
         * is how the promise survives one level deeper. The Category facet is
         * dropped from the answer when a category is named — the page offers the
         * categories as its own control.
         *
         * An unknown slug yields no casinos, so no facet has values, so the
         * answer is an empty list — a page with no filters rather than an error.
         */
        $category = trim((string) $request->query('category', ''));
        $category = $category === '' ? null : mb_substr($category, 0, 120);

        $data = SiteCache::remember(
            $site->id,
            ['casinos'],
            'casinos:facets:site:'.$site->id.':cat:'.($category ?? 'all'),
            3600,
            fn () => $facets->available($site, $category),
        );

        return response()->json(['data' => $data]);
    }

    public function show(string $site, string $slug): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        $data = SiteCache::remember($site->id, ['casinos'], 'casinos:show:site:'.$site->id.':slug:'.$slug, 3600, function () use ($site, $slug) {
            $hasBylines = SchemaGuard::hasColumn('casino_site', 'author_id');

            $casino = $this->baseQuery($site)
                ->when($hasBylines, fn ($q) => $q->addSelect(['pivot.author_id', 'pivot.reviewed_by_id', 'pivot.last_reviewed_at']))
                ->where('casinos.slug', $slug)
                ->firstOrFail()
                ->load(self::relations());

            // Before the byline migration has run there is no byline to find,
            // and the page renders without one rather than failing.
            if ($hasBylines) {
                $this->attachByline($casino, $site);
            }

            // This site's own description / meta (SEO audit H6) and those of
            // the offers shown on the page — see SiteContentResolver.
            app(SiteContentResolver::class)->prime($site, [$casino]);

            return (new CasinoWithAttachmentResource($casino))->resolve();
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Resolve this site's byline for the casino, from its attachment row.
     *
     * Casinos are shared by every site; who wrote and checked the review is
     * not, so the ids live on `casino_site`. Only visible authors of THIS site
     * are loaded — the site scope is re-applied here rather than trusted from
     * the write-time validation.
     */
    private function attachByline(Casino $casino, Site $site): void
    {
        $ids = array_filter([(int) $casino->getAttribute('author_id'), (int) $casino->getAttribute('reviewed_by_id')]);

        $authors = $ids === []
            ? collect()
            : Author::query()->forSite($site->id)->visible()->whereIn('id', $ids)->get()->keyBy('id');

        $casino->setRelation('bylineAuthor', $authors->get((int) $casino->getAttribute('author_id')));
        $casino->setRelation('bylineReviewer', $authors->get((int) $casino->getAttribute('reviewed_by_id')));
    }

    /** @return Builder<Casino> */
    private function baseQuery(Site $site)
    {
        return Casino::query()
            ->join('casino_site as pivot', 'casinos.id', '=', 'pivot.casino_id')
            ->where('pivot.site_id', $site->id)
            ->where('pivot.active', true)
            ->where('casinos.active', true)
            ->select([
                'casinos.*',
                'pivot.affiliate_url',
                'pivot.position',
                'pivot.featured',
            ]);
    }
}
