<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SpecialOfferVisit;
use App\Models\SpecialOfferVisitIp;
use App\Services\IpInfo\IpInfoService;
use App\Services\IpInfo\IpInfoUnavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Explain why a visit or a signup shows no country (read-only).
 *
 * ── WHY A COMMAND AND NOT A QUERY IN A RUNBOOK ─────────────────────────────
 *
 * "No country" has at least five causes and they are indistinguishable on
 * screen — the cell is the same dash for all of them:
 *
 *   1. no provider configured (IP_INFO_DRIVER / IPINFO_TOKEN);
 *   2. the `low` queue is not being worked, so the job never ran;
 *   3. the job ran, the provider refused, and the row was WRITTEN OFF — the
 *      defect IpInfoUnavailable fixes, which needs `visits:resolve-geo`;
 *   4. the address is genuinely unplaceable, which is not a fault at all;
 *   5. the provider is refusing right now.
 *
 * Each needs a different action, and three of them are invisible without
 * looking at `geo_resolved_at`, the cache and the provider together. This
 * reads all three and says which one it is.
 *
 * ── IT BUYS NOTHING UNLESS ASKED ───────────────────────────────────────────
 *
 * Safe on production by default: it reads rows, the cache and the config. Only
 * `--live` makes a real lookup, which is one billed request and is the only
 * way to tell "the provider is refusing" from "the provider was refusing when
 * this row was written".
 */
class DiagnoseGeo extends Command
{
    protected $signature = 'geo:diagnose
        {--ip= : Inspect one address end to end}
        {--live : Actually call the provider (ONE billed request)}';

    protected $description = 'Explain why visits or signups show no country (read-only unless --live)';

    public function handle(): int
    {
        $service = IpInfoService::make();

        $this->components->twoColumnDetail('<fg=gray>driver</>', (string) config('ipinfo.driver', 'null'));
        $this->components->twoColumnDetail(
            '<fg=gray>token</>',
            config('ipinfo.ipinfo.token') ? '<fg=green>set</>' : '<fg=red>EMPTY</>',
        );
        $this->components->twoColumnDetail(
            '<fg=gray>provider usable</>',
            $service->isEnabled() ? '<fg=green>yes</>' : '<fg=red>NO</>',
        );
        $this->newLine();

        if (! $service->isEnabled()) {
            $this->error('Cause 1: no provider is configured, so nothing can ever be resolved.');
            $this->line('Set IP_INFO_DRIVER=ipinfo and IPINFO_TOKEN, then run visits:resolve-geo.');

            return self::SUCCESS;
        }

        return $this->option('ip') === null
            ? $this->overview()
            : $this->oneAddress($service, (string) $this->option('ip'));
    }

    /** The shape of the problem across the table. */
    private function overview(): int
    {
        $public = SpecialOfferVisitIp::query()->where('is_private', false)->where('is_mdns', false);

        $pending = (clone $public)->whereNull('geo_resolved_at')->count();
        $writtenOff = (clone $public)->whereNotNull('geo_resolved_at')->whereNull('country_code')->count();
        $placed = (clone $public)->whereNotNull('country_code')->count();

        $this->components->twoColumnDetail('addresses with a country', '<fg=green>'.$placed.'</>');
        $this->components->twoColumnDetail('never attempted (job pending)', (string) $pending);
        $this->components->twoColumnDetail('attempted, no country', '<fg=yellow>'.$writtenOff.'</>');
        $this->newLine();

        if ($pending > 0) {
            $this->warn("Cause 2: {$pending} address(es) have never been attempted.");
            $this->line('The job is queued but not run. Check a worker is consuming the `low` queue:');
            $this->line('  php artisan queue:work --queue=high,low');
            $this->line('Nothing else is needed — those rows resolve themselves once it runs.');
            $this->newLine();
        }

        if ($writtenOff > 0) {
            $this->warn("Cause 3 or 4: {$writtenOff} address(es) were attempted and got no country.");
            $this->line('Either the provider refused (the defect IpInfoUnavailable fixes) or those');
            $this->line('addresses are genuinely unplaceable. Re-resolve the recent ones:');
            $this->line('  php artisan visits:resolve-geo --dry-run');
            $this->line('  php artisan visits:resolve-geo --since='.now()->subDays(7)->toDateString());
            $this->newLine();
        }

        if ($pending === 0 && $writtenOff === 0) {
            $this->info('Nothing outstanding: every public address has been resolved.');
        }

        $this->recent();

        return self::SUCCESS;
    }

    /** The last few visits, so "is it happening NOW" is answerable. */
    private function recent(): void
    {
        $rows = SpecialOfferVisit::query()
            ->with(['ips' => static fn ($q) => $q->orderBy('id')])
            ->latest('id')
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $this->line('<fg=gray>The five most recent visits:</>');

        foreach ($rows as $visit) {
            $primary = $visit->primaryIpRow();
            $state = match (true) {
                $primary === null                   => '<fg=gray>no primary address</>',
                $primary->country_code !== null     => '<fg=green>'.$primary->country_code.'</>',
                $primary->geo_resolved_at !== null  => '<fg=yellow>attempted, nothing</>',
                default                             => '<fg=red>never attempted</>',
            };

            $this->components->twoColumnDetail(
                $visit->created_at?->format('Y-m-d H:i').'  '.($visit->primary_ip ?? '—'),
                $state,
            );
        }
    }

    /** One address: its rows, the cache, and optionally the provider itself. */
    private function oneAddress(IpInfoService $service, string $ip): int
    {
        $this->line("<fg=gray>Address:</> {$ip}");
        $this->newLine();

        $rows = SpecialOfferVisitIp::query()->where('ip', $ip)->orderByDesc('id')->limit(10)->get();

        $this->components->twoColumnDetail('rows in special_offer_visit_ips', (string) $rows->count());

        foreach ($rows as $row) {
            $this->components->twoColumnDetail(
                '  row #'.$row->id.' ('.$row->type.')',
                $row->country_code
                    ?? ($row->geo_resolved_at !== null
                        ? '<fg=yellow>attempted '.$row->geo_resolved_at->format('Y-m-d H:i').', nothing</>'
                        : '<fg=red>never attempted</>'),
            );
        }

        $this->newLine();

        /*
         * THE CACHE IS THE PART NOBODY THINKS TO LOOK AT, and before
         * IpInfoUnavailable it was the whole story: a refused lookup was stored
         * as `false` for seven days under this exact key, so every visit from
         * this address in that window came out blank with no sign of why.
         */
        $key = "ipinfo:{$ip}";
        $cached = Cache::get($key, '__absent__');

        $this->components->twoColumnDetail('cache key', $key);
        $this->components->twoColumnDetail('cache holds', match (true) {
            $cached === '__absent__' => '<fg=gray>nothing (next lookup will ask the provider)</>',
            $cached === false        => '<fg=yellow>a MISS — this address answers "no country" until it expires</>',
            default                  => '<fg=green>'.($cached['country_code'] ?? '?').'</>',
        });

        if ($cached === false) {
            $this->newLine();
            $this->line('Clear it and let the next lookup ask again:');
            $this->line("  php artisan tinker --execute 'Cache::forget(\"{$key}\");'");
        }

        if (! $this->option('live')) {
            $this->newLine();
            $this->line('<fg=gray>Pass --live to ask the provider directly (one billed request).</>');

            return self::SUCCESS;
        }

        $this->newLine();
        Cache::forget($key);

        try {
            $geo = $service->lookup($ip);
            $this->components->twoColumnDetail(
                'live lookup',
                $geo === null
                    ? '<fg=yellow>the provider answered and cannot place it (cause 4 — not a fault)</>'
                    : '<fg=green>'.($geo['country'] ?? $geo['country_code'] ?? '?').' / '.($geo['city'] ?? '—').'</>',
            );
        } catch (IpInfoUnavailable $e) {
            $this->components->twoColumnDetail('live lookup', '<fg=red>REFUSED, status '.($e->status ?? 'none').'</>');
            $this->newLine();
            $this->error('Cause 5: the provider is refusing right now.');
            $this->line($e->status === 429
                ? 'That is a quota wall — the ipinfo plan is spent. Nothing in this codebase can resolve a country until it is topped up.'
                : 'Check the token is still valid and the provider is reachable from this host.');
        }

        return self::SUCCESS;
    }
}
