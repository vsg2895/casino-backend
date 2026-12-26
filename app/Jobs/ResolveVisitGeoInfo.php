<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\{SpecialOfferVisit, SpecialOfferVisitIp};
use App\Services\IpInfo\IpInfoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};

/**
 * Attaches geography to every public address of one visit.
 *
 * ON `low`, because nobody is waiting: the visitor has already been served the
 * page and the admin reads this table minutes or days later. Putting it on
 * `high` would let a burst of bonus-page traffic delay welcome and verify
 * email, which are the two things in this platform a human IS waiting for.
 *
 * NEVER FAILS THE VISIT. Every provider error is swallowed inside
 * IpInfoService, and this job treats "no geography" as an ordinary outcome: a
 * row with addresses and no country is a correct record of what we know, and
 * is far better than no row at all.
 */
class ResolveVisitGeoInfo implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const string ON_QUEUE = 'low';

    /**
     * Three attempts with a widening gap: a provider blip is worth retrying,
     * a quota wall is not worth retrying forever.
     */
    public int $tries = 3;

    /** @return list<int> */
    public array $backoff = [60, 300];

    /**
     * Well below the `low` queue's retry_after (1200s on redis). A visit holds
     * a handful of addresses and each lookup is capped at 5s, so this is an
     * upper bound with a wide margin, not an expected duration.
     */
    public int $timeout = 120;

    public function __construct(public readonly int $visitId)
    {
        $this->onQueue(self::ON_QUEUE);
    }

    public function handle(): void
    {
        $service = IpInfoService::make();

        $visit = SpecialOfferVisit::with('ips')->find($this->visitId);

        if ($visit === null) {
            return;
        }

        // Nothing configured: the addresses are already stored, so there is no
        // work to do and no reason to burn two retries discovering that.
        if (! $service->isEnabled()) {
            $visit->refreshDerivedFlags();

            return;
        }

        foreach ($visit->ips as $row) {
            $this->resolveRow($service, $row);
        }

        // After the writes, not before: the flags are a function of the geo
        // the rows now carry (a hosting-range verdict sets vpn_suspected).
        $visit->refresh()->refreshDerivedFlags();
    }

    private function resolveRow(IpInfoService $service, SpecialOfferVisitIp $row): void
    {
        // Private ranges and mDNS names are unresolvable by construction, and
        // asking about one is a billed request guaranteed to return nothing.
        if ($row->is_private || $row->is_mdns) {
            return;
        }

        // Already attempted. Re-resolving is an explicit admin action, which
        // clears geo_resolved_at first; without this guard a retry of the job
        // would pay for every address again.
        if ($row->geo_resolved_at !== null) {
            return;
        }

        /*
         * IpInfoUnavailable is deliberately NOT caught here.
         *
         * It means the provider never answered — quota, 5xx, timeout — and the
         * row must stay UNSTAMPED, because `geo_resolved_at` is what stops a
         * retry. Letting it out fails the job, which the queue then retries on
         * this class's own backoff (60s, then 300s). Swallowing it here is
         * what used to turn a one-minute provider blip into "this visit has no
         * country", permanently and with nothing on screen to explain it.
         *
         * If all three attempts fail the job lands in failed_jobs with the
         * status in its message, and the row is still unstamped — so a later
         * re-resolve picks it up instead of finding it already written off.
         */
        $geo = $service->lookup($row->ip);

        if ($geo === null) {
            // A REAL miss: the provider answered and cannot place this address.
            // Stamping is right — it will not become placeable tomorrow, and
            // every later job would otherwise re-buy the same dead address.
            $row->forceFill(['geo_resolved_at' => now()])->save();

            return;
        }

        /*
         * The privacy flags are merged into the SAME write as everything else,
         * and only when the provider actually said something. A free ipinfo
         * plan omits the `privacy` object entirely, and writing `false` there
         * would have the admin assert "not a VPN" on the strength of data it
         * never received — so they stay filtered. They used to be filtered in a
         * separate loop that issued one more UPDATE per flag, which is up to
         * four writes of one row where the row is written once.
         */
        $privacyFlags = array_filter([
            'is_proxy'   => $geo['is_proxy'],
            'is_vpn'     => $geo['is_vpn'],
            'is_hosting' => $geo['is_hosting'],
        ], static fn ($v): bool => $v !== null);

        $row->forceFill(array_filter([
            'country_code' => $geo['country_code'],
            'country'      => $geo['country'],
            'region'       => $geo['region'],
            'city'         => $geo['city'],
            'latitude'     => $geo['latitude'],
            'longitude'    => $geo['longitude'],
            'timezone'     => $geo['timezone'],
            'isp'          => $geo['isp'],
            'org'          => $geo['org'],
            'asn'          => $geo['asn'],
        ], static fn ($v): bool => $v !== null) + $privacyFlags + [
            'geo_raw'         => $geo['raw'],
            'geo_resolved_at' => now(),
        ])->save();
    }
}
