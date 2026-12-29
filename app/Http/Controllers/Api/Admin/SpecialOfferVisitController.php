<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\SpecialOfferVisitResource;
use App\Jobs\ResolveVisitGeoInfo;
use App\Models\SpecialOfferVisit;
use App\Support\SchemaGuard;
use App\Models\SpecialOfferVisitIp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "Special Offers Visitors Ip Info" — the read side.
 *
 * READ-ONLY BY DESIGN. There is no update and no destroy: this is an audit
 * record, and a screen that can edit what an address was recorded as is worth
 * less than no screen. The one write is re-resolving geography, which replaces
 * a provider's answer and never the observation.
 *
 * Simple-paginated with a separate /count, which is this project's rule for
 * every admin listing — see backend/CLAUDE.md. Both share filtered(), so the
 * number in the badge and the rows in the table can never describe different
 * sets.
 */
class SpecialOfferVisitController extends Controller
{
    private const int PER_PAGE = 50;

    /**
     * How many countries the breakdown returns.
     *
     * Was ten, raised on 2026-12-29 when the owner asked for the real figure
     * per country rather than a top ten. Fifty is a cap rather than a target:
     * it keeps one stats call bounded while being more countries than this
     * network has ever seen traffic from in a thirty-day window, and the
     * screen folds the tail behind a toggle so the strip stays readable.
     */
    private const int TOP_COUNTRIES = 50;

    public function index(Request $request): AnonymousResourceCollection
    {
        $visits = $this->filtered($request)
            /*
             * Added HERE and not inside filtered(), because filtered() is
             * shared with count() and stats(). Those two aggregate the set;
             * giving them two correlated subselects per row would make them
             * pay for a number they never read.
             */
            ->withIpOfferOpens()
            ->with([
                'site:id,name,slug',
                'specialOffer:id,title,slug,casino_id',
                'specialOffer.casino:id,name',
                'ips',
            ])
            ->latest('special_offer_visits.created_at')
            ->simplePaginate($request->integer('per_page') ?: self::PER_PAGE)
            ->withQueryString();

        return SpecialOfferVisitResource::collection($visits);
    }

    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->filtered($request)->count()]);
    }

    public function show(SpecialOfferVisit $specialOfferVisit): SpecialOfferVisitResource
    {
        // Route-model binding fetched the row without the aggregates, so the
        // detail dialog would otherwise fall back to this row's own count and
        // disagree with the Opens column that opened it.
        $specialOfferVisit = SpecialOfferVisit::withIpOfferOpens()
            ->whereKey($specialOfferVisit->getKey())
            ->firstOrFail();

        $specialOfferVisit->load([
            'site:id,name,slug',
            'specialOffer:id,title,slug,casino_id',
            'specialOffer.casino:id,name',
            'ips',
        ]);

        return new SpecialOfferVisitResource($specialOfferVisit);
    }

    /**
     * Headline numbers for the stat tiles.
     *
     * Counted with their own queries rather than derived from the page: the
     * admin conventions are explicit that anything quoting a number must show
     * the count itself, never the paginator's estimate.
     */
    public function stats(Request $request): JsonResponse
    {
        $base = fn (): Builder => $this->filtered($request);

        $today = self::onToday(clone $base())->count();
        $week  = (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(7))->count();
        $month = (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(30))->count();
        $total = $base()->count();
        $vpn   = (clone $base())->where('vpn_suspected', true)->count();

        /*
         * DISTINCT VISITORS PER WINDOW — one address per visit, the PRIMARY.
         *
         * Counted on the visit rows, NOT on `special_offer_visit_ips`. That
         * table holds every address a single visit exposed — the transport
         * peer, whatever the proxy headers claimed, and both browser probes —
         * so counting distinct addresses there made one person look like three
         * or four, and the tile could report MORE "unique" than there were
         * visits. Reading "3 visits, 5 unique" as anything but a bug is
         * impossible, and it was not: it was four names for one visitor.
         *
         * `primary_ip` is the one address the resolver settled on for a visit,
         * which is the identity the rest of this screen is built on — the
         * Opens and Clicks columns group by it, and the dedup window that
         * folds a reload back into an existing row keys on it. Counting it
         * here makes the tile agree with the table underneath it, and makes
         * the number mean what the word says: how many different addresses
         * opened these pages. It can no longer exceed the visit count.
         *
         * A reload or a return from the SAME address is therefore one, which
         * is the whole point: the big figure counts page opens, this one
         * counts people.
         *
         * NULLs are ignored by COUNT(DISTINCT), which is correct and not an
         * oversight: a visit whose address could not be resolved has no
         * identity to count, and lumping all the unknown ones together as one
         * visitor would invent a person. It is the same rule the resource
         * applies when it refuses to group a row with no `primary_ip`.
         *
         * `so_visits_dedup_idx` already leads on `primary_ip`, so this needs
         * no new index.
         *
         * Each window is its own query on purpose: an address first seen 40
         * days ago and seen again today belongs in BOTH the 30-day count and
         * today's, so the four numbers do not sum to the total and must not be
         * derived from one another.
         */
        $uniqueIn = static fn (callable $narrow): int => (int) $narrow()
            ->distinct()
            ->count('special_offer_visits.primary_ip');

        $uniqueToday = $uniqueIn(fn (): Builder => self::onToday(clone $base()));
        $unique7d    = $uniqueIn(fn (): Builder => (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(7)));
        $unique30d   = $uniqueIn(fn (): Builder => (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(30)));
        $uniqueIps   = $uniqueIn(fn (): Builder => clone $base());

        /*
         * PAGE OPENS, which is NOT the visit count beside it.
         *
         * A second hit on the same offer from the same address within thirty
         * minutes reuses the existing row and increments `open_count`
         * (SpecialOfferVisitRecorder::DEDUP_MINUTES), so a ROW is a session and
         * the visit tiles count sessions. Every reload, every back-button
         * return and every second look within the window was therefore
         * invisible on this screen — which is exactly the gap the owner
         * reported as "it shows less than people really open".
         *
         * Summed rather than counted, for the same reason the claim clicks
         * are: the question is how many opens happened, not how many rows hold
         * at least one.
         *
         * `open_count` is NOT NULL with a default of 1, so COALESCE is a guard
         * for the empty set rather than for a row, and `opens >= visits`
         * always holds.
         */
        $opensIn = static fn (callable $narrow): int => (int) $narrow()->sum('open_count');

        $opensToday = $opensIn(fn (): Builder => self::onToday(clone $base()));
        $opens7d    = $opensIn(fn (): Builder => (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(7)));
        $opens30d   = $opensIn(fn (): Builder => (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(30)));
        $opensTotal = $opensIn(fn (): Builder => clone $base());

        /*
         * CLICKS ON CLAIM, summed rather than counted: one visit row can hold
         * several clicks, so COUNT would answer "how many visits clicked" and
         * SUM answers "how many clicks happened". Both are useful, so both are
         * published — `clicked_visits` is the one the conversion rate uses,
         * because a visitor who tapped four times is still one conversion.
         */
        /*
         * Guarded on the column, because the container is rebuilt BEFORE
         * `migrate` runs. Unguarded, every one of these would throw "Unknown
         * column 'claim_clicks'" in the seconds between the two and take the
         * whole statistics strip — visits, uniques, countries and all — down
         * with it. Zero until the migration lands is the honest reading: no
         * clicks have been recorded yet, because there was nowhere to put one.
         */
        $hasClicks = SchemaGuard::hasColumn('special_offer_visits', 'claim_clicks');

        $clicksIn = static fn (callable $narrow): int => $hasClicks ? (int) $narrow()->sum('claim_clicks') : 0;

        $clicksToday = $clicksIn(fn (): Builder => self::onToday(clone $base()));
        $clicks7d    = $clicksIn(fn (): Builder => (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(7)));
        $clicks30d   = $clicksIn(fn (): Builder => (clone $base())->where('special_offer_visits.created_at', '>=', now()->subDays(30)));
        $clicksTotal = $clicksIn(fn (): Builder => clone $base());

        $clickedVisits = $hasClicks ? (clone $base())->where('claim_clicks', '>', 0)->count() : 0;

        /*
         * PRESSES THAT CAME FROM A LIST, not from the offer's own page.
         *
         * A row with `open_count` 0 is a session in which the offer page was
         * never opened — somebody pressed Claim on a card on the home page,
         * on `/special-offers`, on a bonus type's page or on a casino's page.
         * Those presses used to be invisible entirely, and they are the bulk
         * of what an affiliate programme counts and this screen did not.
         *
         * Published SEPARATELY rather than only folded into the totals,
         * because the two answer different questions: "how many people read
         * the offer and then went" against "how many went straight from a
         * list". The totals above already include both.
         */
        $listingClicks = $hasClicks
            ? (int) (clone $base())->where('open_count', 0)->sum('claim_clicks')
            : 0;

        $topCountries = $this->countries($base);
        $unknownCountry = $this->countriesUnresolved($base);
        $devices = $this->devices($base);

        return response()->json([
            'visits_today'     => $today,
            'visits_7d'        => $week,
            'visits_30d'       => $month,
            'visits_total'     => $total,
            // PAGE OPENS, always >= the visit count above: a reload inside the
            // 30-minute window reuses the row instead of adding one.
            'opens_today'      => $opensToday,
            'opens_7d'         => $opens7d,
            'opens_30d'        => $opens30d,
            'opens_total'      => $opensTotal,
            // `unique_ips` stays the all-time figure it always was, so an admin
            // build made before the per-window tiles keeps working unchanged.
            'unique_ips'       => $uniqueIps,
            'unique_ips_today' => $uniqueToday,
            'unique_ips_7d'    => $unique7d,
            'unique_ips_30d'   => $unique30d,
            'unique_ips_total' => $uniqueIps,
            'claim_clicks_today' => $clicksToday,
            'claim_clicks_7d'    => $clicks7d,
            'claim_clicks_30d'   => $clicks30d,
            'claim_clicks_total' => $clicksTotal,
            'clicked_visits'     => $clickedVisits,
            'listing_clicks'     => $listingClicks,
            /*
             * Visits that clicked, over visits recorded — the funnel, in one
             * number. Counted on VISITS, not on clicks, so a double tap cannot
             * push it over 100%.
             *
             * ONE DECIMAL, not an integer. A real conversion here is a fraction
             * of a percent — 16 clicked visits in 5,297 is 0.3% — and
             * `(int) round()` turned every one of them into a flat "0%" printed
             * beside a non-zero count, which reads as a broken tile rather than
             * as a small number. `vpn_percent` carries the same decimal for the
             * same reason: narrowing that flag to the visitor's own address
             * (see SpecialOfferVisit::refreshDerivedFlags) moves it into the
             * same sub-1% range, and shipping the identical rounding bug next
             * to the one just fixed would be worse than leaving both.
             */
            'click_rate_percent' => $total > 0 ? round($clickedVisits / $total * 100, 1) : 0.0,
            'vpn_suspected'    => $vpn,
            // Percent of the FILTERED set, not of all time — the tiles must
            // describe the same rows the table below them shows.
            'vpn_percent'      => $total > 0 ? round($vpn / $total * 100, 1) : 0.0,
            'top_countries'    => $topCountries,
            /*
             * The visits the breakdown above CANNOT place, reported rather than
             * dropped. Without it the country figures silently fail to add up
             * to the total and nobody can tell whether that is missing traffic
             * or unresolved geography.
             */
            'countries_unresolved' => $unknownCountry,
            /*
             * WHAT THEY BROWSED ON. Three real values plus the NULL bucket,
             * so the four rows sum to the visit total and the screen can show
             * a share without a second request.
             */
            'devices'              => $devices,
        ]);
    }

    /**
     * Re-run geography for the given visits.
     *
     * Clears `geo_resolved_at` first, because the job skips an address that
     * has already been attempted — without this the dispatch would be a
     * no-op and the button would appear broken.
     */
    public function resolveGeo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $ids = SpecialOfferVisit::whereIn('id', $validated['ids'])->pluck('id');

        SpecialOfferVisitIp::whereIn('special_offer_visit_id', $ids)
            ->update(['geo_resolved_at' => null]);

        foreach ($ids as $id) {
            ResolveVisitGeoInfo::dispatch($id);
        }

        return response()->json(['queued' => $ids->count()]);
    }

    /**
     * ONE ROW PER REAL VISITOR, not per visit.
     *
     * ── WHY THIS EXISTS ────────────────────────────────────────────────────
     *
     * The table beside it lists VISITS: a person who opened three offers over
     * two weeks is three rows, and the screen could say how many addresses
     * there were in total but never WHO they were. The owner asked for "my
     * real unique clients", which is this: one line per distinct address, with
     * everything that address ever did folded onto it.
     *
     * ── WHAT A "VISITOR" IS HERE, STATED PLAINLY ───────────────────────────
     *
     * It is `primary_ip` — the address the site's own server reported about
     * the browser (`X-Visitor-IP`), which is the identity every other number
     * on this screen already uses: the dedup window keys on it, the unique
     * tiles count it, and the country breakdown resolves it.
     *
     * It is NOT a person, and the screen must not pretend otherwise:
     *
     *  - a household or an office behind one NAT is ONE row;
     *  - a phone moving between wifi and mobile data is TWO;
     *  - a visit whose address could not be resolved has no identity at all
     *    and is EXCLUDED, exactly as COUNT(DISTINCT) excludes it from the
     *    unique tiles. Lumping every unknown together would invent a client.
     *
     * That is the best this data supports, and it is the same compromise the
     * rest of the screen already makes — so the figures agree with each other,
     * which matters more here than a cleverer identity that agreed with
     * nothing.
     *
     * Filtered through the SAME filtered() builder as the visits table, so
     * every control above the table narrows this view identically.
     */
    public function visitors(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page') ?: self::PER_PAGE, 1), 200);
        $page    = max($request->integer('page') ?: 1, 1);

        /*
         * One row more than the page, so "is there a next page" is answered
         * without a second COUNT over a grouped query. The extra row is
         * dropped before the response is built — this is the same trick the
         * other hand-built admin endpoints use.
         */
        /*
         * NOT forPage(): it derives the offset from the SAME number it uses as
         * the limit, so asking for one extra row also skips one extra row per
         * page — page 2 of a 2-row page started at row 3 and the last page came
         * back empty. The offset is the page size; only the limit is +1.
         */
        $rows = $this->visitorQuery($request)
            ->offset(($page - 1) * $perPage)
            ->limit($perPage + 1)
            ->get();

        $hasMore = $rows->count() > $perPage;
        $rows    = $rows->take($perPage);

        return response()->json([
            'data' => $rows->map(static fn (object $row): array => [
                'ip'            => (string) $row->ip,
                'country_code'  => $row->country_code === null ? null : (string) $row->country_code,
                'country'       => $row->country === null ? null : (string) $row->country,
                'device_type'   => $row->device_type === null ? null : (string) $row->device_type,
                'visits'        => (int) $row->visits,
                'opens'         => (int) $row->opens,
                'claim_clicks'  => (int) $row->claim_clicks,
                'offers'        => (int) $row->offers,
                'sites'         => (int) $row->sites,
                'vpn_suspected' => (bool) $row->vpn_suspected,
                'first_seen_at' => $row->first_seen_at === null ? null : (string) $row->first_seen_at,
                'last_seen_at'  => $row->last_seen_at === null ? null : (string) $row->last_seen_at,
            ])->values()->all(),
            'meta' => ['has_more' => $hasMore, 'per_page' => $perPage, 'current_page' => $page],
        ]);
    }

    /**
     * How many distinct visitors the current filters describe.
     *
     * A COUNT(DISTINCT primary_ip) rather than a count of the grouped query:
     * the two are the same number by construction, and this one is served by
     * `so_visits_dedup_idx`, which leads on that column.
     */
    public function visitorsCount(Request $request): JsonResponse
    {
        $total = (int) $this->filtered($request)
            ->whereNotNull('special_offer_visits.primary_ip')
            ->distinct()
            ->count('special_offer_visits.primary_ip');

        return response()->json(['total' => $total]);
    }

    /**
     * The grouped builder behind both methods above.
     *
     * `MIN()` over `country_code`, `country` and `device_type` is a
     * DETERMINISTIC PICK, not an average: one address almost always resolves
     * to one country, and the rare visitor who switched browser on the same
     * connection gets whichever of their devices sorts first rather than a
     * value that changes between two runs over unchanged data. The alternative
     * — a correlated "most recent" subquery per row — costs far more than the
     * question is worth on a screen that already shows the visits underneath.
     *
     * The geography join is a LEFT join on purpose: a visitor whose lookup has
     * not run yet still belongs in the list, with an empty country, rather
     * than disappearing from their own operator's client list.
     *
     * @return QueryBuilder
     */
    private function visitorQuery(Request $request): QueryBuilder
    {
        return $this->filtered($request)
            ->toBase()
            ->whereNotNull('special_offer_visits.primary_ip')
            ->leftJoinSub(self::primaryGeo(), 'primary_geo', function (JoinClause $join): void {
                $join->on('primary_geo.special_offer_visit_id', '=', 'special_offer_visits.id')
                    ->on('primary_geo.ip', '=', 'special_offer_visits.primary_ip');
            })
            ->groupBy('special_offer_visits.primary_ip')
            ->selectRaw(
                'special_offer_visits.primary_ip as ip,'
                . ' MIN(primary_geo.country_code) as country_code,'
                . ' MIN(primary_geo.country) as country,'
                . ' MIN(special_offer_visits.device_type) as device_type,'
                . ' COUNT(*) as visits,'
                . ' COALESCE(SUM(special_offer_visits.open_count), 0) as opens,'
                . ' COALESCE(SUM(special_offer_visits.claim_clicks), 0) as claim_clicks,'
                . ' COUNT(DISTINCT special_offer_visits.special_offer_id) as offers,'
                . ' COUNT(DISTINCT special_offer_visits.site_id) as sites,'
                . ' MAX(special_offer_visits.vpn_suspected) as vpn_suspected,'
                . ' MIN(special_offer_visits.created_at) as first_seen_at,'
                . ' MAX(special_offer_visits.created_at) as last_seen_at',
            )
            // Busiest client first — the one an operator wants to see. Visits
            // break a tie, then the address itself, so the order is total and
            // a page boundary cannot show the same row twice.
            ->orderByDesc('opens')
            ->orderByDesc('visits')
            ->orderBy('special_offer_visits.primary_ip');
    }

    /**
     * Desktop / mobile / tablet / unknown, over the filtered set.
     *
     * The NULL bucket is REPORTED, never folded into desktop: a visit with no
     * user-agent is usually something automated that got past the bot check,
     * and a screen that quietly files those as desktops is lying about the
     * split the owner is reading it for.
     *
     * @param  callable(): Builder  $base
     * @return list<array{device_type: string, visits: int, opens: int, visitors: int}>
     */
    private function devices(callable $base): array
    {
        $rows = $base()->toBase()
            ->groupBy('special_offer_visits.device_type')
            ->selectRaw(
                'special_offer_visits.device_type as device_type,'
                . ' COUNT(*) as visits,'
                . ' COALESCE(SUM(special_offer_visits.open_count), 0) as opens,'
                . ' COUNT(DISTINCT special_offer_visits.primary_ip) as visitors',
            )
            ->orderByDesc('visits')
            ->get();

        return $rows->map(static fn (object $row): array => [
            'device_type' => $row->device_type === null ? 'unknown' : (string) $row->device_type,
            'visits'      => (int) $row->visits,
            'opens'       => (int) $row->opens,
            'visitors'    => (int) $row->visitors,
        ])->values()->all();
    }

    /**
     * ONE COUNTRY PER VISIT: the country of the address the visit is anchored
     * to, and nothing else.
     *
     * ── WHAT THIS REPLACED, AND WHY IT HAD TO ──────────────────────────────
     *
     * This used to group `special_offer_visit_ips` by country and count
     * distinct visits in each. A visit holds SEVERAL address rows — the
     * transport peer, every proxy header, both browser probes — and they
     * resolve to DIFFERENT countries, so one visit was counted once in each of
     * them. The breakdown therefore summed to far more than the visit total
     * (measured on production, 2026-12-29: the top ten alone summed to 8,541
     * against 5,297 visits), and the largest entry was not an audience at all:
     * `remote_addr` is recorded on every single visit and on this platform it
     * is Cloudflare or the load balancer, so the hosting country appeared
     * EXACTLY as many times as there were visits. The owner read that as "the
     * United States is our biggest market". It was our own servers.
     *
     * Now every visit contributes to exactly one country — the one its
     * `primary_ip` resolves to, which is `X-Visitor-IP`, the address the
     * site's own server states about the browser that called it. The figures
     * add up, and a country means the people in it.
     *
     * ── THREE NUMBERS, BECAUSE THEY ANSWER THREE QUESTIONS ─────────────────
     *
     *   visitors  distinct `primary_ip` — HOW MANY PEOPLE, which is what was
     *             asked for, and what the list is ordered by;
     *   visits    sessions, the figure the tiles above show;
     *   opens     SUM(open_count) — how many times the pages were opened,
     *             always the largest of the three.
     *
     * A person whose address changes country between visits is counted in
     * both, and there is no honest way around that: an address is the only
     * identity this screen has.
     *
     * @param  callable(): Builder  $base
     * @return list<array{country_code: string, country: string|null, visitors: int, visits: int, opens: int}>
     */
    private function countries(callable $base): array
    {
        return $base()->toBase()
            ->joinSub(self::primaryGeo(), 'primary_geo', function (JoinClause $join): void {
                $join->on('primary_geo.special_offer_visit_id', '=', 'special_offer_visits.id')
                    ->on('primary_geo.ip', '=', 'special_offer_visits.primary_ip');
            })
            ->groupBy('primary_geo.country_code')
            ->selectRaw(
                'primary_geo.country_code as country_code,'
                . ' MIN(primary_geo.country) as country,'
                . ' COUNT(DISTINCT special_offer_visits.primary_ip) as visitors,'
                . ' COUNT(*) as visits,'
                . ' COALESCE(SUM(special_offer_visits.open_count), 0) as opens',
            )
            // People first, which is the question. Visits break a tie so the
            // order is stable between two runs over unchanged data.
            ->orderByDesc('visitors')
            ->orderByDesc('visits')
            ->limit(self::TOP_COUNTRIES)
            ->get()
            ->map(static fn (object $row): array => [
                'country_code' => (string) $row->country_code,
                'country'      => $row->country === null ? null : (string) $row->country,
                'visitors'     => (int) $row->visitors,
                'visits'       => (int) $row->visits,
                'opens'        => (int) $row->opens,
            ])
            ->all();
    }

    /**
     * The visits the breakdown cannot place, as the same three numbers.
     *
     * Reported rather than dropped. Geography is resolved by a queued job
     * against a paid provider, so an exhausted quota, a provider outage or a
     * visit recorded minutes ago all leave `country_code` null — and without
     * this row the country figures would simply fail to add up to the total,
     * with nothing to say whether that is missing traffic or missing lookups.
     *
     * A visit with no `primary_ip` at all lands here too, which is correct: it
     * has no address, so it has no country.
     *
     * @param  callable(): Builder  $base
     * @return array{visitors: int, visits: int, opens: int}
     */
    private function countriesUnresolved(callable $base): array
    {
        $row = $base()->toBase()
            ->whereNotExists(function (QueryBuilder $sub): void {
                $sub->from('special_offer_visit_ips')
                    ->whereColumn('special_offer_visit_ips.special_offer_visit_id', 'special_offer_visits.id')
                    ->whereColumn('special_offer_visit_ips.ip', 'special_offer_visits.primary_ip')
                    ->whereNotNull('special_offer_visit_ips.country_code');
            })
            ->selectRaw(
                'COUNT(*) as visits,'
                . ' COUNT(DISTINCT special_offer_visits.primary_ip) as visitors,'
                . ' COALESCE(SUM(special_offer_visits.open_count), 0) as opens',
            )
            ->first();

        return [
            'visitors' => (int) ($row->visitors ?? 0),
            'visits'   => (int) ($row->visits ?? 0),
            'opens'    => (int) ($row->opens ?? 0),
        ];
    }

    /**
     * The geography of each visit's own address, one row per (visit, address).
     *
     * Grouped, and that is load-bearing rather than tidy: the unique key on
     * `special_offer_visit_ips` is (visit, ip, TYPE), so the same address seen
     * both as `site_reported` and in an X-Forwarded-For chain is two rows.
     * Joined ungrouped, that visit would be counted twice in its own country.
     *
     * `MIN()` over the two is a deterministic pick, not a judgement: they are
     * the same address, so the provider returned the same answer for both.
     *
     * Served by `so_visit_ips_unique`, which leads on exactly this pair.
     */
    private static function primaryGeo(): QueryBuilder
    {
        return DB::table('special_offer_visit_ips')
            ->selectRaw(
                'special_offer_visit_id, ip,'
                . ' MIN(country_code) as country_code,'
                . ' MIN(country) as country',
            )
            ->whereNotNull('country_code')
            ->groupBy('special_offer_visit_id', 'ip');
    }

    /**
     * Narrow a visits query to today, as a half-open instant range.
     *
     * `whereDate('created_at', today())` asks MySQL for `DATE(created_at)`,
     * which is a function on the column and therefore cannot be served by
     * `so_visits_created_at_idx`. The bounds below select exactly the same
     * rows — the application runs in UTC and the column stores UTC — and leave
     * the index usable. Three statistics on this screen narrow to today, so
     * the rewrite lives in one place rather than three.
     *
     * @param  Builder<SpecialOfferVisit>  $query
     * @return Builder<SpecialOfferVisit>
     */
    private static function onToday(Builder $query): Builder
    {
        return $query->where('special_offer_visits.created_at', '>=', today())
            ->where('special_offer_visits.created_at', '<', today()->addDay());
    }

    /**
     * ONE builder for the listing, the count and the stats.
     *
     * @return Builder<SpecialOfferVisit>
     */
    private function filtered(Request $request): Builder
    {
        $query = SpecialOfferVisit::query();

        /*
         * The date filter is expressed as INSTANTS, not as `whereDate()`.
         *
         * `DATE(created_at)` is a function on the column, so MySQL cannot use
         * `so_visits_created_at_idx` for it — and the migration that added that
         * index calls this "the fastest-growing table in the schema". Every
         * filtered page of this screen was therefore a full scan.
         *
         * Only a REAL bare calendar date is rewritten, and then the rewrite is
         * exact: `DATE(c) >= 'Y-m-d'` is `c >= 'Y-m-d 00:00:00'`, and
         * `DATE(c) <= 'Y-m-d'` is `c < 'Y-m-d'+1 day`. The upper bound is
         * half-open rather than `23:59:59` on purpose — a literal last second
         * would quietly start excluding rows the day anybody gives this column
         * fractional seconds, and nobody would look here for it.
         *
         * Anything else keeps the old comparison, because neither parameter is
         * validated and `whereDate()` coerces a stranger value in a way a
         * hand-built bound would not reproduce — a filter that used to match
         * everything must not start matching nothing.
         *
         * Two details in the guard are load-bearing:
         *
         *  - the `D` modifier. Without it PCRE's `$` also matches BEFORE a
         *    trailing newline, so `?date_from=2026-12-26%0A` would pass the
         *    guard and then be concatenated into `'2026-12-26\n 00:00:00'` —
         *    a bound MySQL and SQLite each misread in their own way, which is
         *    the one thing this branch exists to avoid;
         *  - `checkdate()`. The pattern alone accepts `2026-13-45`, and that
         *    string must not reach `Carbon::parse()`, which would throw where
         *    the old filter simply matched nothing.
         */
        $isCalendarDate = static function (mixed $value): bool {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
                return false;
            }

            [$year, $month, $day] = array_map(intval(...), explode('-', $value));

            return checkdate($month, $day, $year);
        };

        if ($from = $request->query('date_from')) {
            $isCalendarDate($from)
                ? $query->where('special_offer_visits.created_at', '>=', $from . ' 00:00:00')
                : $query->whereDate('special_offer_visits.created_at', '>=', $from);
        }

        if ($to = $request->query('date_to')) {
            $isCalendarDate($to)
                ? $query->where('special_offer_visits.created_at', '<', Carbon::parse($to)->addDay())
                : $query->whereDate('special_offer_visits.created_at', '<=', $to);
        }

        if ($offerId = $request->integer('special_offer_id')) {
            $query->where('special_offer_id', $offerId);
        }

        if ($siteId = $request->integer('site_id')) {
            $query->where('site_id', $siteId);
        }

        if ($casinoId = $request->integer('casino_id')) {
            $query->whereHas('specialOffer', static fn (Builder $o): Builder => $o->where('casino_id', $casinoId));
        }

        /*
         * DESKTOP / MOBILE / TABLET.
         *
         * `device_type` is written at record time by UserAgentParser and is
         * one of exactly three words, or NULL when the browser sent no
         * user-agent at all. `unknown` selects that NULL bucket, so the four
         * options the screen offers partition the set and the numbers add up
         * to the unfiltered total.
         *
         * Anything else is IGNORED rather than matched: a stray value in the
         * query string must leave the screen showing everything, not nothing.
         */
        $device = strtolower(trim((string) $request->query('device_type', '')));

        if ($device === 'unknown') {
            $query->whereNull('device_type');
        } elseif (in_array($device, ['desktop', 'mobile', 'tablet'], true)) {
            $query->where('device_type', $device);
        }

        if ($request->boolean('mismatch_only')) {
            $query->where('ip_mismatch', true);
        }

        if ($request->boolean('vpn_only')) {
            $query->where('vpn_suspected', true);
        }

        /*
         * HOW MANY OPENS IT TAKES TO QUALIFY.
         *
         * Two inputs, ONE predicate. `repeat_only` is the checkbox for the
         * common case and is nothing but `min_opens = 2`, so the two are
         * resolved to a single threshold here rather than applied as two
         * WHEREs — stacking them would add the correlated subquery twice to
         * say something the larger of the two already says.
         *
         * Applied in filtered(), not on the listing alone, so the badge, the
         * tiles and the rows all describe the same set — the whole reason
         * this project funnels every admin screen through one builder.
         *
         * A non-numeric or absent `min_opens` is 0 through integer(), and
         * anything below 2 is a no-op inside the scope.
         */
        $minOpens = max(
            $request->integer('min_opens'),
            $request->boolean('repeat_only') ? 2 : 0,
        );

        if ($minOpens >= 2) {
            $query->minOpens($minOpens);
        }

        /*
         * THE FOUR ADDRESS FILTERS DESCRIBE **ONE** ADDRESS, NOT FOUR.
         *
         * Country, Seen as, IP contains and Has IPv6 are all predicates on a
         * row of `special_offer_visit_ips`, and a visit has SEVERAL of those —
         * the address Laravel saw (`remote_addr`), the one the site stated
         * (`site_reported`), and the client's own probe. Asked as four
         * separate whereHas clauses they meant "this visit has SOME address in
         * GB, and SOME address of type site_reported, and SOME address
         * containing 203.0.113" — three different rows, happily.
         *
         * That made "Seen as" almost inert in combination: every visit carries
         * a `remote_addr` row and a `site_reported` row, so adding the filter
         * to any other one changed nothing. Measured before this change:
         * `ip_type=remote_addr` alone matched 16 of 16 visits, and
         * `ip + ip_type` matched exactly what `ip` matched alone.
         *
         * One whereHas instead, so every predicate lands on the SAME address.
         * "Seen as: site_reported + Country: GB" now asks the question this
         * screen exists for — is the address the SITE reported in GB — rather
         * than "is anything about this visit British".
         *
         * Each filter on its own behaves exactly as before: one predicate in
         * the same subquery is the same query it always was.
         *
         * Searching `primary_ip` instead of this table would miss an address
         * that only ever appeared in an X-Forwarded-For chain or as a client
         * probe — exactly the addresses an operator searches for.
         */
        $country = trim((string) $request->query('country_code', ''));
        $type    = trim((string) $request->query('ip_type', ''));
        $search  = trim((string) $request->query('ip', ''));
        $ipv6    = $request->boolean('has_ipv6');

        if ($country !== '' || $type !== '' || $search !== '' || $ipv6) {
            $query->whereHas('ips', static function (Builder $ip) use ($country, $type, $search, $ipv6): Builder {
                if ($country !== '') {
                    $ip->where('country_code', strtoupper($country));
                }

                if ($type !== '') {
                    $ip->where('type', $type);
                }

                if ($search !== '') {
                    $ip->where('ip', 'like', "%{$search}%");
                }

                if ($ipv6) {
                    $ip->where('ip_version', 6);
                }

                return $ip;
            });
        }

        return $query;
    }
}
