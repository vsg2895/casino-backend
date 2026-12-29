<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\ResolveVisitGeoInfo;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Models\SpecialOfferVisit;
use App\Models\SpecialOfferVisitIp;
use App\Support\DeviceProfile;
use App\Support\SchemaGuard;
use App\Support\UserAgentParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Writes the visit rows. The controllers above this are two thin shells.
 *
 * TWO PHASES, and the split is the design rather than an optimisation. Phase 1
 * runs from the request and always succeeds; phase 2 adds what the page could
 * find out about its own connection and is allowed to never arrive. Anything
 * that depended on phase 2 completing would lose the majority of visits to ad
 * blockers, closed tabs and timeouts.
 */
final class SpecialOfferVisitRecorder
{
    /**
     * How long two hits from the same address on the same offer count as one
     * visit.
     *
     * A LITERAL, not config: raising it merges genuinely separate visits and
     * lowering it inflates every count, and either silently changes what the
     * numbers in the admin mean. Thirty minutes is the ordinary analytics
     * session window — long enough to cover a reload or a back-button return,
     * short enough that a revisit after lunch is its own row.
     *
     * Merged is not lost: each hit folded into an existing row still
     * increments its `open_count`, so the admin can show how many times one
     * address opened one offer without the window being widened or dropped.
     */
    private const int DEDUP_MINUTES = 30;

    public function __construct(private readonly VisitorIpResolver $ips) {}

    /**
     * Phase 1. Returns null when the visit must not be recorded at all —
     * today that means a bot, and nothing else.
     *
     * ── WHY THERE IS NO LONGER AN OFFER-TYPE GATE (2026-12-29) ─────────────
     *
     * This used to refuse any offer `SpecialOffer::isSpecialOffer()` said no
     * to — an offer filed under Free Spins, Cashback, No Deposit or any other
     * bonus type — and answer 204 without a log line. The reasoning was that
     * the screen is called "Special Offers Visitors Ip Info", so it should
     * hold special offers.
     *
     * That reasoning did not survive contact with the catalogue. EVERY offer
     * has a page at `/special-offers/{slug}` on every site: the route is
     * deliberately dynamic and the public endpoint behind it
     * (SpecialOfferController::baseQuery) applies no category scope at all, so
     * a Free Spins offer renders exactly the same page, with exactly the same
     * Claim button, as one filed under Special Offers. The gate therefore did
     * not describe a different kind of page — it silently discarded most of
     * the traffic to the same kind of page. On the catalogue it was measured
     * against, 24 of 29 offers (83%) were dropped this way, which is the bulk
     * of the gap the owner reported between this screen and what the affiliate
     * programme reports back.
     *
     * The bot gate below stays: a crawler is not a visitor, on any page.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(Request $request, SpecialOffer $offer, Site $site, array $payload): ?SpecialOfferVisit
    {
        $userAgent = $request->userAgent();

        $agent = UserAgentParser::parse($userAgent);

        if ($agent['is_bot']) {
            return null;
        }

        $resolved = $this->ips->resolve($request);

        return DB::transaction(function () use ($resolved, $offer, $site, $payload, $userAgent, $agent, $request): SpecialOfferVisit {
            $reused = $this->findRecentVisit($resolved['primary'], $offer->id);

            $visit = $reused ?? new SpecialOfferVisit([
                'visit_uuid' => $payload['visit_uuid'],
                'open_count' => 1,
            ]);

            $visit->fill([
                'special_offer_id' => $offer->id,
                'site_id'          => $site->id,
                'primary_ip'       => $resolved['primary'],
                'headers_raw'      => $resolved['headers_raw'],
                'user_agent'       => $userAgent,
                'referer'          => $payload['referer'] ?? $request->header('Referer'),
                'page_url'         => $payload['page_url'] ?? null,
                'accept_language'  => $request->header('Accept-Language'),
                'browser_timezone' => $payload['timezone'] ?? null,
                'screen_size'      => $payload['screen'] ?? null,
                'platform'         => $payload['platform'] ?? null,
                'device_type'      => $agent['device_type'],
                'browser'          => $agent['browser'],
                'os'               => $agent['os'],
                'consent'          => $payload['consent'] ?? null,
            ])->save();

            /*
             * WHAT THE VISITOR IS BROWSING ON, as the browser itself reports
             * it, stored exactly the way the newsletter and the forum store
             * it — see Newsletter::recordSignupDevice().
             *
             * NOT part of the fill() above, and that is the whole point. On a
             * repeat open the row is REUSED, and a visit that carried no
             * device block — JavaScript off, a page cached before this
             * shipped, a direct API call — would then blank a profile we had
             * already recorded. "We learned nothing this time" is not evidence
             * that the earlier observation was wrong, so a null is ignored
             * and a profile only ever replaces a profile.
             *
             * SchemaGuard, so the API may be deployed before its migration has
             * run: a missing column skips the write instead of throwing, and
             * the visit is still recorded in full.
             */
            $client = is_array($payload['device'] ?? null) ? $payload['device'] : null;
            $profile = DeviceProfile::from($client, $userAgent);

            /*
             * A REPEAT OPEN MAY ONLY UPGRADE WHAT IS ON FILE, never downgrade
             * it. This is subtler than "ignore a null profile", and it bit in
             * testing: with no client block DeviceProfile still returns a
             * profile built from the User-Agent ALONE, which is non-null and
             * would happily overwrite a client-hint profile — turning a
             * recorded "Windows 11" back into the UA's frozen "Windows NT
             * 10.0". Same browser, same session, strictly worse record.
             *
             * So a reused row is rewritten only when this request actually
             * carried the browser's own report, or when it has nothing on file
             * yet. A first open writes whatever can be built, because a
             * UA-only guess still beats an empty column.
             */
            $mayWrite = $client !== null || $reused === null || $visit->device === null;

            if ($profile !== null && $mayWrite && SchemaGuard::hasColumn('special_offer_visits', 'device')) {
                $visit->forceFill(['device' => $profile])->save();
            }

            /*
             * THE REPEAT OPEN, counted and nothing more.
             *
             * The dedup decision above is untouched: the same row is still
             * reused and no second row appears. What changes is that the
             * second open stops being invisible. increment() is one atomic
             * `open_count = open_count + 1` statement, so two concurrent hits
             * on the same row cannot both read 3 and both write 4 — which a
             * read-modify-write through fill() would allow, and which would
             * under-count exactly the visitor who clicks fastest. It also
             * bumps `updated_at`, which is therefore the LAST open, while
             * `created_at` stays the first.
             *
             * Only phase 1 counts. The phase-2 beacon retries by design and
             * is not an open.
             */
            if ($reused !== null) {
                $visit->increment('open_count');
            }

            $this->storeRows($visit, $resolved['rows']);

            // Cloudflare's country, written straight onto the primary row so
            // the admin has a country immediately — before any queue runs, and
            // even when no paid provider is configured at all.
            if ($resolved['country_hint'] !== null && $resolved['primary'] !== null) {
                SpecialOfferVisitIp::where('special_offer_visit_id', $visit->id)
                    ->where('ip', $resolved['primary'])
                    ->whereNull('country_code')
                    ->update(['country_code' => $resolved['country_hint']]);
            }

            $visit->refresh()->refreshDerivedFlags();

            return $visit;
        });
    }

    /**
     * Phase 2. Idempotent: beacons retry, and a repeat must not duplicate rows
     * or re-trigger a round of paid lookups.
     *
     * @param  array<string, mixed>  $payload
     */
    public function addClientIps(SpecialOfferVisit $visit, array $payload): SpecialOfferVisit
    {
        $rows = [];

        foreach (['client_ipv4' => 4, 'client_ipv6' => 6] as $key => $expectedVersion) {
            $value = $payload[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $classified = SpecialOfferVisitIp::classify($value);

            // The family must match the probe that produced it. An "IPv4
            // endpoint" returning an IPv6 address means the value did not come
            // from where the client says it did, so it is not stored.
            if ($classified === null || $classified['ip_version'] !== $expectedVersion) {
                continue;
            }

            $rows[] = $classified + ['type' => $key, 'source' => 'client_reported'];
        }

        if ($rows !== []) {
            DB::transaction(function () use ($visit, $rows): void {
                $this->storeRows($visit, $rows);
            });

            $visit->refresh()->refreshDerivedFlags();
            ResolveVisitGeoInfo::dispatch($visit->id);
        }

        return $visit;
    }

    /**
     * Queue geography for a visit.
     *
     * NO LONGER GATED ON CONSENT (2026-11-27, at the site owner's direction).
     * It used to return early unless the visitor had answered "all", which
     * meant a tracked visit with no country — the record without the part that
     * makes it useful. The lawful basis stated in the Privacy Policy is now
     * legitimate interest rather than consent, and the answer the visitor gave
     * is still stored on the row either way.
     *
     * A visitor sending Global Privacy Control never reaches here at all: the
     * tracker declines to report them in the first place.
     */
    public function dispatchGeo(SpecialOfferVisit $visit): void
    {
        ResolveVisitGeoInfo::dispatch($visit->id);
    }

    /**
     * An existing visit for the same address and offer inside the window.
     *
     * Null primary_ip never dedups: "we could not establish an address" is not
     * an identity, and matching on it would collapse every unidentifiable
     * visitor in the window into a single row.
     */
    private function findRecentVisit(?string $primaryIp, int $offerId): ?SpecialOfferVisit
    {
        if ($primaryIp === null) {
            return null;
        }

        return SpecialOfferVisit::where('primary_ip', $primaryIp)
            ->where('special_offer_id', $offerId)
            ->where('created_at', '>=', now()->subMinutes(self::DEDUP_MINUTES))
            ->latest('id')
            ->first();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function storeRows(SpecialOfferVisit $visit, array $rows): void
    {
        foreach ($rows as $row) {
            // The table's unique key is (visit, ip, type), so a repeat of the
            // same claim updates in place instead of raising. The geo columns
            // are NOT in the update set — a re-post must never wipe a resolved
            // country back to null.
            SpecialOfferVisitIp::updateOrCreate(
                [
                    'special_offer_visit_id' => $visit->id,
                    'ip'                     => $row['ip'],
                    'type'                   => $row['type'],
                ],
                [
                    'ip_version' => $row['ip_version'],
                    'is_private' => $row['is_private'],
                    'is_mdns'    => $row['is_mdns'],
                    'source'     => $row['source'],
                ]
            );
        }
    }
}
