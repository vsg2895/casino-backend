<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ResolveVisitGeoInfo;
use App\Models\SpecialOfferVisitIp;
use App\Services\IpInfo\IpInfoService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Re-resolve offer-visit addresses that were WRITTEN OFF without a country.
 *
 * ── WHAT THIS IS FOR ───────────────────────────────────────────────────────
 *
 * `geo_resolved_at` means "a lookup has been attempted", and it is a hard stop:
 * {@see ResolveVisitGeoInfo} skips any row that carries one, so an address is
 * never re-bought. That is right when the provider ANSWERED and could not
 * place the address.
 *
 * It was wrong, until {@see \App\Services\IpInfo\IpInfoUnavailable} existed,
 * for an address the provider never answered about: a quota wall, a 5xx or a
 * five-second timeout stamped the row exactly like a real miss, and the visit
 * kept a blank Location for ever. The same address could resolve on Monday and
 * show nothing on Thursday, with nothing on screen to explain the difference.
 *
 * The code no longer creates such rows. This command is how the ones already
 * on record are recovered: it clears the stamp on rows that carry one and NO
 * country, and resolves them again.
 *
 * ── IT IS NOT A REFRESH, AND THE DISTINCTION IS THE COST ───────────────────
 *
 * It only ever touches rows with a stamp and no country. A row that HAS a
 * country is left alone, and so is a row never attempted — the ordinary job
 * owns that one. A blanket re-resolve over this table would be one billed
 * lookup per address and this is the platform's highest-volume table, which is
 * why there is no option to do it.
 *
 * `--limit` is therefore a budget, not a page size, and `--since` keeps a
 * recovery run to the window the operator is actually looking at.
 */
class ResolveVisitGeo extends Command
{
    protected $signature = 'visits:resolve-geo
        {--since= : Only visits created on or after this date (Y-m-d)}
        {--limit=0 : Stop after this many addresses (0 = no cap)}
        {--sync : Resolve inline instead of queueing, so the run reports results}
        {--dry-run : Count what would be resolved and change nothing}';

    protected $description = 'Re-resolve offer-visit addresses that were marked attempted but got no country';

    public function handle(): int
    {
        $service = IpInfoService::make();

        if (! $service->isEnabled()) {
            // A hard stop rather than a warning, for the same reason the
            // signup command stops: queueing work that cannot succeed fills
            // the `low` queue and reads as progress.
            $this->error('No IP intelligence provider is configured.');
            $this->line('Set IP_INFO_DRIVER=ipinfo and IPINFO_TOKEN, then run this again.');

            return self::FAILURE;
        }

        $limit = max(0, (int) $this->option('limit'));
        $query = $this->writtenOff();
        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('Nothing was written off — every attempted address either has a country or is genuinely unplaceable.');

            return self::SUCCESS;
        }

        $this->line("{$total} address(es) carry an attempt stamp and no country.");

        if ($this->option('dry-run')) {
            $this->comment('Dry run: nothing was changed and no lookup was bought.');

            return self::SUCCESS;
        }

        // The VISITS to re-run, not the rows: the job resolves every address
        // of a visit and refreshes its derived flags afterwards, so driving it
        // per row would do that work several times over for one visit.
        $visitIds = (clone $query)
            ->when($limit > 0, fn (Builder $q) => $q->limit($limit))
            ->orderByDesc('id')
            ->pluck('special_offer_visit_id')
            ->unique()
            ->values();

        /*
         * THE CACHE GOES FIRST, and forgetting it is not optional.
         *
         * A refused lookup was stored as a MISS under `ipinfo:{address}` for
         * seven days. Clearing the stamp without clearing that would send the
         * job back to a cache that still answers "no country", so it would
         * stamp the row a second time and the run would report success having
         * recovered nothing — the worst shape a repair can take.
         *
         * Only the addresses this run is about, and only this key: the cache
         * is shared with the signup lookups, which are keyed the same way, so
         * clearing those addresses helps them too and clearing anything wider
         * would throw away answers that were paid for.
         */
        $addresses = SpecialOfferVisitIp::query()
            ->whereIn('special_offer_visit_id', $visitIds)
            ->whereNotNull('geo_resolved_at')
            ->whereNull('country_code')
            ->pluck('ip')
            ->unique();

        foreach ($addresses as $address) {
            Cache::forget("ipinfo:{$address}");
        }

        // Cleared SECOND and in one statement. The stamp is what makes the job
        // skip the row, so a job dispatched before this lands would find
        // nothing to do and report success.
        $cleared = SpecialOfferVisitIp::query()
            ->whereIn('special_offer_visit_id', $visitIds)
            ->whereNotNull('geo_resolved_at')
            ->whereNull('country_code')
            ->update(['geo_resolved_at' => null]);

        $this->line("Forgot {$addresses->count()} cached answer(s) and cleared {$cleared} stamp(s) across {$visitIds->count()} visit(s).");

        foreach ($visitIds as $visitId) {
            if ($this->option('sync')) {
                // Inline, so a provider that is still refusing fails the run
                // visibly instead of filling failed_jobs quietly.
                (new ResolveVisitGeoInfo((int) $visitId))->handle();
            } else {
                ResolveVisitGeoInfo::dispatch((int) $visitId);
            }
        }

        $this->info($this->option('sync')
            ? "Resolved {$visitIds->count()} visit(s)."
            : "Queued {$visitIds->count()} visit(s) on the low queue.");

        return self::SUCCESS;
    }

    /**
     * Addresses stamped as attempted that carry no country.
     *
     * `country_code` and not `country`: the code is what every surface falls
     * back to and what the flag is drawn from, so a row with a code and no
     * name is still placed and must not be re-bought.
     *
     * @return Builder<SpecialOfferVisitIp>
     */
    private function writtenOff(): Builder
    {
        $since = $this->option('since');

        return SpecialOfferVisitIp::query()
            ->whereNotNull('geo_resolved_at')
            ->whereNull('country_code')
            // Private ranges and mDNS names were never resolvable and were
            // skipped rather than attempted, but a row from before that guard
            // would be re-bought for nothing.
            ->where('is_private', false)
            ->where('is_mdns', false)
            ->when($since, fn (Builder $q) => $q->whereHas(
                'visit',
                fn (Builder $v) => $v->whereDate('created_at', '>=', $since),
            ));
    }
}
