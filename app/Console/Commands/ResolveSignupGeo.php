<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ResolveSignupGeo as ResolveSignupGeoJob;
use App\Models\Contracts\SignupGeoLocatable;
use App\Models\ForumUser;
use App\Models\Newsletter;
use App\Services\IpInfo\IpInfoService;
use App\Support\EagerCursor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Eloquent\Builder;

/**
 * Fills in the country for signups that have an address and no verdict yet.
 *
 *   php artisan signups:resolve-geo                  → everything outstanding
 *   php artisan signups:resolve-geo --subscribers    → newsletter rows only
 *   php artisan signups:resolve-geo --members        → forum registrations only
 *   php artisan signups:resolve-geo --limit=500      → cap the run
 *   php artisan signups:resolve-geo --sync           → resolve inline, no queue
 *
 * ── Why a command exists at all ─────────────────────────────────────────────
 *
 * Because the signup path queues a lookup and the queue can be the thing that
 * is wrong. Three situations leave rows with an address and a NULL
 * `…geo_resolved_at`, and all three are ordinary:
 *
 *   1. `IPINFO_TOKEN` was not set when the signup happened. The job sees a
 *      disabled driver and returns without stamping, on purpose — so the row
 *      stays claimable the day a token is added.
 *   2. The queue was down, or `ResolveSignupGeo` exhausted its three attempts
 *      against a provider outage.
 *   3. `forum_users` rows that predate the geo columns entirely.
 *
 * ── About those pre-existing member rows ────────────────────────────────────
 *
 * Their `registration_ip` is whatever Laravel saw, which behind Cloudflare is
 * one of OUR hops rather than the member — see the forum_users geo migration.
 * Resolving one is honest (it reports where the recorded address is) but it is
 * not where that person registered from, and `registration_ip_source` is NULL
 * on every one of them so the screen says as much. `--since` is there to skip
 * them: `--since=2026-12-19` resolves only rows written after the capture was
 * fixed, which is usually what is wanted.
 *
 * Nothing here re-resolves a row that already has a verdict. Re-resolving is a
 * deliberate act that clears `…geo_resolved_at` first, and this command is not
 * it: a blanket refresh over a list of 50k subscribers is 50k billed lookups.
 */
class ResolveSignupGeo extends Command
{
    protected $signature = 'signups:resolve-geo
        {--subscribers : Only newsletter subscribers}
        {--members : Only forum registrations}
        {--since= : Only rows created on or after this date (Y-m-d)}
        {--limit=0 : Stop after this many rows (0 = no cap)}
        {--sync : Resolve inline instead of queueing, so the run reports results}
        {--retry-written-off : REPAIR mode — rows already marked attempted that got no country}';

    protected $description = 'Resolve the country for newsletter and forum signups that have an IP but no geography';

    public function handle(): int
    {
        $service = IpInfoService::make();

        if (! $service->isEnabled()) {
            // A hard stop rather than a warning. Queueing thousands of jobs
            // that each discover the driver is off would fill the `low` queue
            // with work that cannot succeed, and the operator would read the
            // dispatch count as progress.
            $this->error('No IP intelligence provider is configured.');
            $this->line('Set IP_INFO_DRIVER=ipinfo and IPINFO_TOKEN, then run this again.');

            return self::FAILURE;
        }

        $both = ! $this->option('subscribers') && ! $this->option('members');
        $limit = max(0, (int) $this->option('limit'));
        $budget = $limit === 0 ? PHP_INT_MAX : $limit;

        $done = 0;

        foreach ($this->selected($both) as $label => $query) {
            if ($budget <= 0) {
                break;
            }

            $handled = $this->walk($label, $query, $budget, $service);
            $budget -= $handled;
            $done += $handled;
        }

        $this->info($done === 0 ? 'Nothing outstanding.' : "{$done} row(s) handled.");

        return self::SUCCESS;
    }

    /**
     * The queries this run covers, newest first.
     *
     * Newest first because the recent rows are the ones an operator is looking
     * at, and a capped run should fill the top of the screen rather than the
     * bottom of the archive.
     *
     * @return array<string, Builder<Newsletter>|Builder<ForumUser>>
     */
    private function selected(bool $both): array
    {
        $since = $this->option('since');
        $out = [];

        /*
         * REPAIR MODE widens the selection to rows already stamped as
         * attempted that carry no country — the ones a refused lookup wrote
         * off before IpInfoUnavailable existed.
         *
         * Opt-in, never the default, for two reasons. Every row is a billed
         * lookup. And on a healthy system most of those rows are addresses the
         * provider genuinely cannot place, so a blanket repair re-buys a pile
         * of answers that will come back empty again.
         */
        $repair = (bool) $this->option('retry-written-off');

        if ($both || $this->option('subscribers')) {
            $out['subscribers'] = Newsletter::withTrashed()
                ->when($repair, fn (Builder $q) => $q->writtenOffSignupGeo(), fn (Builder $q) => $q->awaitingSignupGeo())
                ->when($since, fn (Builder $q) => $q->whereDate('created_at', '>=', $since))
                ->orderByDesc('id');
        }

        if ($both || $this->option('members')) {
            $out['members'] = ForumUser::withTrashed()
                ->when($repair, fn (Builder $q) => $q->writtenOffSignupGeo(), fn (Builder $q) => $q->awaitingSignupGeo())
                ->when($since, fn (Builder $q) => $q->whereDate('created_at', '>=', $since))
                ->orderByDesc('id');
        }

        return $out;
    }

    /**
     * @param  Builder<Newsletter>|Builder<ForumUser>  $query
     * @return int How many rows this walk handled.
     */
    private function walk(string $label, Builder $query, int $budget, IpInfoService $service): int
    {
        $sync = (bool) $this->option('sync');
        $repair = (bool) $this->option('retry-written-off');
        $handled = 0;
        $placed = 0;

        // EagerCursor, not cursor(): one row in memory at a time, so the run
        // scales with a 50k-row list, and no relation is silently re-queried
        // per row if one is ever added to these models.
        foreach (EagerCursor::of($query) as $row) {
            if ($handled >= $budget) {
                break;
            }

            /** @var SignupGeoLocatable $row */
            if ($row->signupGeoIp() === null) {
                continue;
            }

            $handled++;

            /*
             * In REPAIR mode the stamp and the cached answer both have to go
             * BEFORE anything else runs.
             *
             * The stamp is what makes the job and applySignupGeo() treat the
             * row as finished. The cache is the subtler half: a refused lookup
             * was stored as a MISS under `ipinfo:{address}` for seven days, so
             * clearing only the stamp would send the work back to a cache that
             * still answers "no country" — and the row would be stamped a
             * second time while the run reported success.
             */
            if ($repair) {
                Cache::forget('ipinfo:'.$row->signupGeoIp());
                $row->clearSignupGeoStamp();
            }

            if (! $sync) {
                ResolveSignupGeoJob::for($row);

                continue;
            }

            $geo = $service->lookup((string) $row->signupGeoIp());

            $row->applySignupGeo($geo === null ? null : [
                'country_code' => $geo['country_code'],
                'country'      => $geo['country'],
                'region'       => $geo['region'],
                'city'         => $geo['city'],
            ]);

            if ($geo !== null) {
                $placed++;
            }
        }

        if ($handled > 0) {
            $this->line($sync
                ? "{$label}: {$handled} resolved, {$placed} placed."
                : "{$label}: {$handled} queued.");
        }

        return $handled;
    }
}
