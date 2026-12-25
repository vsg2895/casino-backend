<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use Illuminate\Database\Eloquent\Builder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCasinoRequest;
use App\Http\Requests\Admin\UpdateCasinoRequest;
use App\Http\Resources\{CasinoCollection, CasinoResource};
use App\Models\Casino;
use App\Services\Search\SearchIndexer;
use App\Services\SlugRedirectService;
use App\Support\CsvExport;
use App\Support\EagerCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CasinoController extends Controller
{
    public function __construct(private readonly SearchIndexer $indexer) {}

    /** Rows per page when the admin asks for none. */
    private const PER_PAGE = 15;

    /** Ceiling on `?per_page`, so one request cannot ask for the whole table. */
    private const MAX_PER_PAGE = 100;

    /**
     * `per_page` is honoured because the admin table offers a rows-per-page
     * control. It was fixed at 15 and the parameter ignored, which made the
     * control a lie: picking 50 asked for 50, received 15, and left the
     * paginator computing page numbers from a size the response never used.
     */
    public function index(Request $request): CasinoCollection
    {
        $perPage = $request->integer('per_page') ?: self::PER_PAGE;
        $perPage = min(max($perPage, 1), self::MAX_PER_PAGE);

        // simplePaginate, not paginate: the screen sizes its paginator from
        // count() below, so a COUNT here would be the same one run twice.
        return new CasinoCollection(
            $this->filtered($request)->with('categories')->latest()->simplePaginate($perPage)
        );
    }

    /**
     * The listing's filters, shared with count() so the total always matches.
     *
     * `missing_for_site={site id}`: casinos that site publishes but has written
     * no content of its own for yet.
     *
     * @return Builder<Casino>
     */
    private function filtered(Request $request): Builder
    {
        $siteId = $request->integer('missing_for_site');

        return Casino::query()->when($siteId > 0, static fn (Builder $q) => $q
            ->attachedToSite($siteId)
            ->whereDoesntHave('siteContents', static fn (Builder $c) => $c->where('site_id', $siteId)));
    }

    /**
     * Total casinos, as a dedicated COUNT.
     *
     * Kept off the listing request on purpose: the listing eager-loads
     * categories and orders by created_at, and neither has any bearing on the
     * total. This is a bare COUNT against the primary table (soft-deleted rows
     * excluded by the model's global scope), so it stays cheap as the catalogue
     * grows.
     */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->filtered($request)->count()]);
    }

    /**
     * Every casino and the countries it is attached to, as a CSV.
     *
     * ── ONE ROW PER CASINO, NOT ONE PER PAIR ───────────────────────────────
     *
     * The question this file answers is "which countries does each casino
     * cover", and that is read down a list of casinos. A row per
     * (casino, country) pair answers the mirror question and turns 80 casinos
     * into thousands of rows, which is a worse default for the common case.
     * The count column is there so the file still sorts and filters by
     * coverage without being reshaped.
     *
     * ── IT FOLLOWS THE SCREEN'S FILTER ─────────────────────────────────────
     *
     * Through the same `filtered()` the listing and the count use, so
     * exporting while "Missing custom content for site X" is selected gives
     * exactly the casinos on screen. An export that silently ignored the
     * filter would be a different set of rows under the same button.
     *
     * ── WORLDWIDE IS A COUNTRY ROW, AND IT IS EXCLUSIVE ────────────────────
     *
     * {@see \App\Models\Country::collapseWorldwide()} drops every other
     * selection when Worldwide is chosen, so such a casino exports as the
     * single word "Worldwide" rather than as 251 names. Nothing special is
     * done here — that is simply what is attached.
     *
     * ── EVERY ATTACHED COUNTRY, INCLUDING INACTIVE ONES ────────────────────
     *
     * Unlike the public surfaces, which filter to `active` because an inactive
     * country's page 404s. This is the admin's own record of what it attached,
     * and hiding a row here would make the file disagree with the edit screen
     * that produced it.
     *
     * Casinos with NO countries are exported with an empty cell rather than
     * skipped, so the file doubles as the work list — the same decision the
     * operator-profile export makes about casinos with no profile.
     *
     * Streamed through EagerCursor, because a plain `cursor()` silently drops
     * `with()` and would run one countries query per casino.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request)
            ->with(['countries' => static fn ($q) => $q->orderBy('name')])
            ->orderBy('name');

        $rows = EagerCursor::of($query)->map(static function (Casino $casino): array {
            $names = $casino->countries->pluck('name')->all();

            return [
                $casino->name,
                // The count first, so a spreadsheet can sort on it without
                // parsing the list beside it.
                (string) count($names),
                implode(', ', $names),
            ];
        });

        return CsvExport::download(
            'casino-countries.csv',
            ['Casino', 'Countries', 'Country list'],
            $rows,
        );
    }

    public function store(StoreCasinoRequest $request): CasinoResource
    {
        $data = $request->validated();
        $categoryIds = $data['category_ids'] ?? null;
        $countryIds = $data['country_ids'] ?? null;
        unset($data['category_ids'], $data['country_ids']);

        $casino = Casino::create($data);

        if ($categoryIds !== null) {
            $casino->categories()->sync($categoryIds);
        }

        // Worldwide is exclusive — see Casino::syncCountries().
        $casino->syncCountries($countryIds);

        // The categories pivot is synced AFTER the model save, so the observer's
        // `saved` hook fired before these rows existed and could not see them.
        // A category's search visibility is derived from its casinos, so this
        // call is what adds or removes the whole category from a site.
        $this->indexer->syncCasino($casino);

        return new CasinoResource($casino->load(['categories', 'countries', 'sites', 'specialOffers.bonusCategory']));
    }

    public function show(Casino $casino): CasinoResource
    {
        return new CasinoResource($casino->load(['categories', 'countries', 'sites', 'specialOffers.bonusCategory']));
    }

    public function update(
        UpdateCasinoRequest $request,
        Casino $casino,
        SlugRedirectService $redirects,
    ): CasinoResource {
        $data = $request->validated();
        $categoryIds = $data['category_ids'] ?? null;
        $countryIds = $data['country_ids'] ?? null;
        unset($data['category_ids'], $data['country_ids']);

        /*
         * Captured BEFORE the write.
         *
         * A casino's slug never moves on its own — renaming the casino leaves
         * it alone (Casino::getSlugOptions()). It moves only when an admin
         * types a new one, and then every address built from the old one stops
         * resolving at once: the detail page, its bonuses page and the /go
         * click-out, on every site the casino is attached to. Links in email
         * already delivered cannot be corrected, so the old paths are kept
         * alive with a 301 instead.
         */
        $previousSlug = (string) $casino->slug;
        $previousSiteIds = $casino->sites()->pluck('sites.id')->map(static fn ($id): int => (int) $id)->all();

        $casino->update($data);

        $redirects->record(
            SlugRedirectService::CASINO_PATHS,
            $previousSlug,
            (string) $casino->slug,
            [...$previousSiteIds, ...$casino->sites()->pluck('sites.id')->map(static fn ($id): int => (int) $id)->all()],
        );

        if ($categoryIds !== null) {
            $casino->categories()->sync($categoryIds);
        }

        // Worldwide is exclusive — see Casino::syncCountries().
        $casino->syncCountries($countryIds);

        // CasinoObserver::saved() handles cache invalidation and revalidation.

        // The categories pivot is synced AFTER the model save, so the observer's
        // `saved` hook fired before these rows existed and could not see them.
        // A category's search visibility is derived from its casinos, so this
        // call is what adds or removes the whole category from a site.
        $this->indexer->syncCasino($casino);

        return new CasinoResource($casino->fresh(['categories', 'countries', 'sites', 'specialOffers.bonusCategory']));
    }

    public function destroy(Casino $casino): JsonResponse
    {
        $casino->delete();

        // CasinoObserver::deleted() handles cache invalidation and revalidation.

        return response()->json(null, 204);
    }
}
