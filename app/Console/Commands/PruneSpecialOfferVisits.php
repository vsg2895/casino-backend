<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SpecialOfferVisit;
use App\Models\SpecialOfferVisitIp;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Retires visitor tracking rows behind "Special Offers Visitors Ip Info".
 *
 *   php artisan special-offer-visits:prune              → older than 30 days
 *   php artisan special-offer-visits:prune --days=90    → a longer window
 *   php artisan special-offer-visits:prune --dry-run    → report, delete nothing
 *   php artisan special-offer-visits:prune --force      → no confirmation prompt
 *
 * ── Why this table needs a retention window ─────────────────────────────────
 *
 * It is the fastest-growing table in the schema and the only one written by
 * VISITORS rather than by operators: one row per view of every Special Offer
 * page across every site, plus one to several `special_offer_visit_ips` rows
 * each. Nothing bounded it.
 *
 * And the rows are IP addresses, geography and user agents — personal data by
 * any reading. Keeping them past the point where anyone looks at them is a
 * liability rather than an asset, which is the same argument that already gives
 * `email-validation:prune` and `histories:prune` their windows.
 *
 * ── Why thirty days ─────────────────────────────────────────────────────────
 *
 * Because that is the horizon the screen itself has. Its stat tiles are today,
 * 7 days, 30 days and "total"; nothing in the admin asks a question about the
 * 31st day except that one running total, which is a number, not a record. A
 * visit older than the longest window the UI offers is storage and exposure
 * with no reader.
 *
 * ── What it deletes ─────────────────────────────────────────────────────────
 *
 * The addresses first, then the visits. `special_offer_visit_ips` has
 * ON DELETE CASCADE, so the database would remove them anyway — they are
 * deleted explicitly because the run should be able to REPORT how many address
 * rows went (they outnumber the visits several to one, and they are the rows
 * that actually hold the personal data), and because a cascade that silently
 * does not fire — SQLite with foreign keys off, say — would leave orphans
 * nothing ever looks at again.
 *
 * Chunked by id: a single DELETE across a month of a tracking table would hold
 * one long transaction over rows the public endpoint is still inserting into.
 */
class PruneSpecialOfferVisits extends Command
{
    protected $signature = 'special-offer-visits:prune
        {--days=30 : Delete visits older than this many days}
        {--dry-run : Report what would be deleted and delete nothing}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Delete Special Offer visitor tracking rows older than the retention window';

    /** Visits removed per round-trip. */
    private const int CHUNK = 500;

    public function handle(): int
    {
        $days = (int) $this->option('days');

        if ($days < 1) {
            $this->error('--days must be at least 1. Use --dry-run to see what a window would remove.');

            return self::INVALID;
        }

        $cutoff = Carbon::now()->subDays($days);
        $visits = $this->query($cutoff)->count();

        if ($visits === 0) {
            $this->info("Nothing to prune — no visits recorded before {$cutoff->toDateTimeString()}.");

            return self::SUCCESS;
        }

        $addresses = $this->addressQuery($cutoff)->count();

        if ((bool) $this->option('dry-run')) {
            $this->info('Dry run — nothing was deleted.');
            $this->line(sprintf('  Would delete: %d visit(s) and %d address row(s)', $visits, $addresses));
            $this->line(sprintf('  Recorded before: %s', $cutoff->toDateTimeString()));
            $this->line(sprintf('  Remaining after a real run: %d visit(s)', SpecialOfferVisit::count() - $visits));

            return self::SUCCESS;
        }

        if (! $this->confirmPrune($visits, $addresses, $cutoff)) {
            return self::INVALID;
        }

        [$deletedVisits, $deletedAddresses] = $this->deleteInChunks($cutoff, $visits);

        $this->newLine();
        $this->info(sprintf('Deleted %d visit(s) and %d address row(s).', $deletedVisits, $deletedAddresses));

        // The nightly run is unattended, so the summary has to survive in the
        // log: "is the sweep keeping up" is otherwise unanswerable afterwards.
        Log::info('Special Offer visits pruned', [
            'days'      => $days,
            'cutoff'    => $cutoff->toDateTimeString(),
            'visits'    => $deletedVisits,
            'addresses' => $deletedAddresses,
            'remaining' => SpecialOfferVisit::count(),
        ]);

        return self::SUCCESS;
    }

    /**
     * The visits to delete.
     *
     * Served by so_visits_created_at_idx — added in the same change, because
     * without it this predicate reads the whole table every night.
     *
     * @return Builder<SpecialOfferVisit>
     */
    private function query(Carbon $cutoff): Builder
    {
        return SpecialOfferVisit::query()->where('created_at', '<', $cutoff);
    }

    /**
     * Their address rows, by subquery rather than by pulling ids — the set is
     * only ever counted or deleted, never read.
     *
     * @return Builder<SpecialOfferVisitIp>
     */
    private function addressQuery(Carbon $cutoff): Builder
    {
        return SpecialOfferVisitIp::query()->whereIn(
            'special_offer_visit_id',
            $this->query($cutoff)->select('special_offer_visits.id'),
        );
    }

    /** Show the blast radius and get a yes, unless --force was passed. */
    private function confirmPrune(int $visits, int $addresses, Carbon $cutoff): bool
    {
        $this->warn(sprintf(
            'About to delete %d visit(s) and %d address row(s) recorded before %s.',
            $visits,
            $addresses,
            $cutoff->toDateString(),
        ));
        $this->comment('This is an audit record of real visitors and cannot be reconstructed afterwards.');

        if ($this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Refusing to delete without confirmation. Pass --force when running non-interactively.');

            return false;
        }

        if (! $this->confirm('Proceed?', false)) {
            $this->info('Aborted; nothing was deleted.');

            return false;
        }

        return true;
    }

    /**
     * Delete in id-ordered chunks, addresses before their visit.
     *
     * Each pass re-runs the same query against rows that are now gone, so the
     * set shrinks until it is empty.
     *
     * @return array{0: int, 1: int}  visits deleted, address rows deleted
     */
    private function deleteInChunks(Carbon $cutoff, int $total): array
    {
        $progress = $this->output->createProgressBar($total);
        $progress->start();

        $visits = 0;
        $addresses = 0;

        while (true) {
            $ids = $this->query($cutoff)->orderBy('id')->limit(self::CHUNK)->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $addresses += SpecialOfferVisitIp::query()->whereIn('special_offer_visit_id', $ids)->delete();
            $removed = SpecialOfferVisit::query()->whereKey($ids)->delete();

            // A pass that matches rows but removes none would spin forever.
            if ($removed === 0) {
                $progress->finish();
                $this->newLine();
                $this->error('Delete affected no rows; stopping to avoid an endless loop.');

                return [$visits, $addresses];
            }

            $visits += $removed;
            $progress->advance($removed);
        }

        $progress->finish();

        return [$visits, $addresses];
    }
}
