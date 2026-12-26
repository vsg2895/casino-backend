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
use Illuminate\Support\Carbon;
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

        $topCountries = SpecialOfferVisitIp::query()
            ->whereIn('special_offer_visit_id', (clone $base())->select('special_offer_visits.id'))
            ->whereNotNull('country_code')
            ->selectRaw('country_code, COUNT(DISTINCT special_offer_visit_id) as visits')
            ->groupBy('country_code')
            ->orderByDesc('visits')
            ->limit(10)
            ->get()
            ->map(static fn ($row): array => [
                'country_code' => $row->country_code,
                'visits'       => (int) $row->visits,
            ]);

        return response()->json([
            'visits_today'     => $today,
            'visits_7d'        => $week,
            'visits_30d'       => $month,
            'visits_total'     => $total,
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
            // Visits that clicked, over visits recorded — the funnel, in one
            // number. Counted on VISITS, not on clicks, so a double tap cannot
            // push it over 100%.
            'click_rate_percent' => $total > 0 ? (int) round($clickedVisits / $total * 100) : 0,
            'vpn_suspected'    => $vpn,
            // Integer percent of the FILTERED set, not of all time — the tiles
            // must describe the same rows the table below them shows.
            'vpn_percent'      => $total > 0 ? (int) round($vpn / $total * 100) : 0,
            'top_countries'    => $topCountries,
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
