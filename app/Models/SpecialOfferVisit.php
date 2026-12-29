<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SchemaGuard;
use Illuminate\Database\Eloquent\{Model, Builder};
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\{HasMany, BelongsTo};
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One visit to one Special Offer page.
 *
 * Recorded in two phases. Phase 1 is written from the request itself and is
 * the row that always exists; phase 2 adds what the page could establish about
 * its own connection afterwards. The split is deliberate: client-side
 * collection fails constantly — blockers, timeouts, a visitor who closes the
 * tab — and none of that may cost us the visit.
 *
 * WHAT THIS IS NOT: it is not an identity record. Every address here is either
 * what a proxy told us or what a page claimed, both of which can be wrong, and
 * `vpn_suspected` is a commercial classifier's opinion about an address range.
 * The admin screen labels them that way and so should any code reading this.
 *
 * ONE VISIT IS NOT ONE PAGE OPEN. A second hit on the same offer from the same
 * address within thirty minutes reuses this row and increments `open_count`
 * (see SpecialOfferVisitRecorder::DEDUP_MINUTES), so a row is a SESSION. The
 * admin reports both: the visit count is traffic, `SUM(open_count)` is how
 * many times the pages were actually opened, and the second is always the
 * larger of the two.
 */
class SpecialOfferVisit extends Model
{
    use HasFactory;

    protected $fillable = [
        'special_offer_id',
        'site_id',
        'visit_uuid',
        'primary_ip',
        'headers_raw',
        'user_agent',
        'referer',
        'page_url',
        'accept_language',
        'browser_timezone',
        'screen_size',
        'platform',
        'device_type',
        'browser',
        'os',
        'device',
        'ip_mismatch',
        'vpn_suspected',
        'unique_ip_count',
        'open_count',
        'claim_clicks',
        'last_claim_click_at',
        'consent',
    ];

    protected function casts(): array
    {
        return [
            'headers_raw'         => 'array',
            // Owned by App\Support\DeviceProfile, like the newsletter's
            // `signup_device`: the browser's own report, already normalised.
            'device'              => 'array',
            'ip_mismatch'         => 'boolean',
            'vpn_suspected'       => 'boolean',
            'unique_ip_count'     => 'integer',
            'open_count'          => 'integer',
            'claim_clicks'        => 'integer',
            'last_claim_click_at' => 'datetime',
        ];
    }

    public function specialOffer(): BelongsTo
    {
        return $this->belongsTo(SpecialOffer::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function ips(): HasMany
    {
        return $this->hasMany(SpecialOfferVisitIp::class);
    }

    /** Public addresses only — the ones a geo lookup can say anything about. */
    public function publicIps(): HasMany
    {
        return $this->ips()->where('is_private', false)->where('is_mdns', false);
    }

    /**
     * Recompute the three derived flags from the rows that now exist.
     *
     * Called after EVERY insert rather than once at the end, because addresses
     * arrive from three places at different times: the request, the phase-2
     * beacon and the geo job. There is no moment at which the set is known to
     * be complete, so the flags are always a function of what is stored now.
     *
     * `ip_mismatch` compares only PUBLIC addresses, and only ones that could
     * plausibly be the same endpoint. A visitor legitimately has one IPv4 and
     * one IPv6 address at the same time, so disagreement between the two
     * families means nothing; the flag is about two different addresses within
     * one family, which is what a proxy in the path actually looks like.
     *
     * ── `vpn_suspected` IS ABOUT THE VISITOR'S OWN ADDRESS ─────────────────
     *
     * It reads the flags on the PRIMARY address and nothing else, and that is
     * a correction made on 2026-12-29 after the screen reported 95% of all
     * traffic as VPN. It used to be `$mismatch || $flagged`, where `$flagged`
     * was "ANY public address on this visit is a proxy, a VPN or a hosting
     * range" — and every visit carries several addresses that are not the
     * visitor's:
     *
     *   `remote_addr` is always recorded (VisitorIpResolver::resolve), and on
     *   this platform that is Cloudflare's edge or the load balancer;
     *   `cf_connecting_ip` and the X-Forwarded-For chain are the Next.js
     *   server, because the API is reached at its public hostname.
     *
     * Those are hosting ranges BY DEFINITION, so `is_hosting` was true on
     * essentially every visit and the figure described our own infrastructure
     * rather than anybody's browsing. `$mismatch` was no better as an input:
     * the visitor's address and our server's address are two different IPv4
     * addresses on the same visit, so it too was true almost always.
     *
     * `primary_ip` is the address the resolver settled on — `X-Visitor-IP`
     * first, which the site's own server states about the browser that called
     * it — so its verdict is a verdict about the VISITOR. That is the question
     * this flag exists to answer.
     *
     * `ip_mismatch` is UNCHANGED and is still stored, still filterable and
     * still shown: "the addresses on this visit disagree" is a real signal
     * about the path. It is simply not the same claim as "this person is
     * behind a VPN", and merging the two made both unreadable.
     *
     * A visit with no primary address, or whose primary address has no row,
     * is NOT suspected: we have no verdict about them, and an unknown must not
     * be reported as a positive.
     */
    public function refreshDerivedFlags(): void
    {
        $ips = $this->ips()->get();

        $public = $ips->filter(static fn (SpecialOfferVisitIp $row): bool => ! $row->is_private && ! $row->is_mdns);

        $byFamily = $public->groupBy(static fn (SpecialOfferVisitIp $row): int => $row->ip_version ?? 0);

        $mismatch = $byFamily->contains(
            static fn ($rows): bool => $rows->pluck('ip')->unique()->count() > 1
        );

        // The visitor's own address, not "any address this visit exposed".
        $primary = $this->primary_ip === null
            ? null
            : $public->firstWhere('ip', $this->primary_ip);

        $flagged = $primary !== null
            && ((bool) $primary->is_proxy || (bool) $primary->is_vpn || (bool) $primary->is_hosting);

        $this->forceFill([
            'unique_ip_count' => $ips->pluck('ip')->unique()->count(),
            'ip_mismatch'     => $mismatch,
            'vpn_suspected'   => $flagged,
        ])->save();
    }

    /**
     * The address the geo of the whole visit is reported from: whatever is in
     * `primary_ip`, as resolved by the request.
     */
    public function primaryIpRow(): ?SpecialOfferVisitIp
    {
        if ($this->primary_ip === null) {
            return null;
        }

        return $this->ips->firstWhere('ip', $this->primary_ip);
    }

    /**
     * Whether the browser's own timezone disagrees with the one its address
     * geolocates to — shown in the admin as a soft signal beside the IP flags.
     * Null when either side is unknown, which is not the same as "they agree".
     */
    public function timezoneMismatch(): ?bool
    {
        $ipTimezone = $this->primaryIpRow()?->timezone;

        if ($this->browser_timezone === null || $ipTimezone === null) {
            return null;
        }

        return $this->browser_timezone !== $ipTimezone;
    }

    /**
     * Add "how often has THIS address opened THIS offer" to every row.
     *
     * TWO NUMBERS, because the dedup window makes them different questions
     * and showing only one of them misleads:
     *
     *   ip_offer_opens  — every open, repeats inside the 30-minute window
     *                     included. This is the number an operator means by
     *                     "how many times did that IP open the link".
     *   ip_offer_visits — how many ROWS those opens are spread across, i.e.
     *                     how many separate sessions. Four opens in one row is
     *                     someone reloading; four opens in four rows is
     *                     someone coming back on four different days.
     *
     * Correlated subselects rather than a GROUP BY join: the listing is
     * simple-paginated at 50 rows and each subquery is a range scan on
     * so_visits_dedup_idx, whose leading columns are exactly
     * (primary_ip, special_offer_id). A join would have to aggregate the whole
     * table to answer for one page.
     *
     * A row with no primary_ip gets 0 from both, because the join condition
     * is NULL = NULL. That is correct rather than unfortunate: "we could not
     * establish an address" is not an identity and must never be grouped with
     * other unidentifiable visitors. The Resource reports such a row's own
     * open_count instead.
     *
     * @param  Builder<SpecialOfferVisit>  $query
     * @return Builder<SpecialOfferVisit>
     */
    public function scopeWithIpOfferOpens(Builder $query): Builder
    {
        $query = $query
            ->select('special_offer_visits.*')
            ->addSelect([
                'ip_offer_opens'  => self::sameIpAndOffer('COALESCE(SUM(same_ip_offer.open_count), 0)'),
                'ip_offer_visits' => self::sameIpAndOffer('COUNT(*)'),
            ]);

        /*
         * How often THIS ADDRESS pressed Claim on THIS offer — a third
         * aggregate over the same correlated lookup as the two above, so a row
         * can read "opened 4 times, clicked twice" about one visitor rather
         * than about one of their visits.
         *
         * Guarded, because the column arrives in a migration that runs AFTER
         * the container is rebuilt. Without this the listing would throw
         * "Unknown column 'claim_clicks'" in the seconds between the two, and
         * a 500 on the whole screen is a bad trade for a number that can read
         * 0 until the migration lands.
         */
        if (SchemaGuard::hasColumn('special_offer_visits', 'claim_clicks')) {
            $query->addSelect([
                'ip_offer_clicks' => self::sameIpAndOffer('COALESCE(SUM(same_ip_offer.claim_clicks), 0)'),
            ]);
        }

        return $query;
    }

    /**
     * Only the rows whose address opened this offer at least `$minimum` times.
     *
     * TWO CONDITIONS, because a repeat hides in two different places and a
     * filter that knows only one of them lies:
     *
     *   open_count >= n  — the repeats the 30-minute window folded into this
     *                      very row. These have no second row to find, so a
     *                      filter looking for siblings would miss exactly the
     *                      visitor who reloaded, which is the commonest
     *                      repeat there is.
     *   SUM(...) >= n    — repeats spread over several rows, i.e. someone who
     *                      came back later.
     *
     * OR, not AND: either one on its own meets the threshold. For a row that
     * HAS an address the first test is redundant — the sum includes the row's
     * own count — so what the OR really buys is the NULL case below.
     *
     * The subquery is the same correlated lookup withIpOfferOpens() uses and
     * is served by so_visits_dedup_idx. It is written as a WHERE rather than
     * a HAVING on the aggregate so that count() and stats() can apply it too
     * — all three go through the controller's one filtered() builder, and a
     * filter that only reached the listing would make the badge describe a
     * different set from the rows under it.
     *
     * A row with no primary_ip is judged on its own open_count alone: the
     * subquery's NULL = NULL is false, which is correct, because unknown
     * addresses are not one visitor.
     *
     * A threshold below 2 is a no-op and says so by returning the query
     * untouched: every row has at least one open, so `>= 1` would add two
     * correlated subqueries to filter nothing out.
     *
     * @param  Builder<SpecialOfferVisit>  $query
     * @return Builder<SpecialOfferVisit>
     */
    public function scopeMinOpens(Builder $query, int $minimum): Builder
    {
        if ($minimum < 2) {
            return $query;
        }

        return $query->where(static function (Builder $inner) use ($minimum): void {
            $inner
                ->where('special_offer_visits.open_count', '>=', $minimum)
                ->orWhere(self::sameIpAndOffer('COALESCE(SUM(same_ip_offer.open_count), 0)'), '>=', $minimum);
        });
    }

    /**
     * "Repeat visitors" — the threshold everyone actually wants, named.
     *
     * An alias rather than its own implementation: a repeat visitor IS
     * someone with at least two opens, and two copies of that predicate would
     * eventually disagree.
     *
     * @param  Builder<SpecialOfferVisit>  $query
     * @return Builder<SpecialOfferVisit>
     */
    public function scopeRepeatOpensOnly(Builder $query): Builder
    {
        return $query->minOpens(2);
    }

    /**
     * The correlated lookup both of the above are built from: every row with
     * the same address AND the same offer as the row being read.
     */
    private static function sameIpAndOffer(string $aggregate): QueryBuilder
    {
        return DB::table('special_offer_visits as same_ip_offer')
            ->selectRaw($aggregate)
            ->whereColumn('same_ip_offer.special_offer_id', 'special_offer_visits.special_offer_id')
            ->whereColumn('same_ip_offer.primary_ip', 'special_offer_visits.primary_ip');
    }

    public function scopeForSite(Builder $query, int $siteId): Builder
    {
        return $query->where('site_id', $siteId);
    }
}
