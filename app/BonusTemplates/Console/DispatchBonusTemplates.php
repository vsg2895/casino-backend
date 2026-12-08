<?php

declare(strict_types=1);

namespace App\BonusTemplates\Console;

use App\BonusTemplates\Jobs\SendBonusTemplateJob;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\RecipientFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Queues every bonus template send that has come due.
 *
 * A SWEEP, not a delayed job dispatched at verification time — the same
 * reasoning as `promotions:dispatch-verification`, and for the same reasons:
 * the delay is a setting an operator can change at any moment, a template can
 * be created long after a subscriber verified, and a sweep survives a dropped
 * queue or a worker restart where a job delayed by four days does not.
 *
 * Claiming is NOT done here. This only selects candidates; each job claims its
 * address atomically, so overlapping runs cannot double-send.
 *
 *   php artisan bonus-templates:dispatch
 *   php artisan bonus-templates:dispatch --template=3 --dry-run
 */
class DispatchBonusTemplates extends Command
{
    /** Per template, per run. Keeps one large campaign from starving the rest. */
    private const int DEFAULT_LIMIT = 500;

    protected $signature = 'bonus-templates:dispatch
                            {--template= : Only this template id}
                            {--limit= : Recipients to queue per template this run}
                            {--dry-run : Report who would be queued and queue nobody}';

    protected $description = 'Queue bonus template emails for recipients whose delay has elapsed';

    public function handle(RecipientFinder $finder): int
    {
        $limit = (int) ($this->option('limit') ?? self::DEFAULT_LIMIT);
        $dryRun = (bool) $this->option('dry-run');
        $now = Carbon::now();

        $only = $this->option('template') === null ? null : (int) $this->option('template');

        /*
         * A DRY RUN OF ONE NAMED TEMPLATE MAY BE PAUSED.
         *
         * "Check who this would reach before I switch it on" is the whole
         * reason an operator reaches for --dry-run, and `active()` would make
         * that impossible — the only campaign they want to inspect is the one
         * that is not running yet.
         *
         * Narrow deliberately: only with --dry-run, which queues nothing, AND
         * only for a template named by id. A real run, or a sweep over
         * everything, still sees active templates alone, so a paused campaign
         * can never actually send.
         */
        $inspectingOne = $dryRun && $only !== null;

        $templates = BonusTemplate::query()
            ->unless($inspectingOne, fn ($q) => $q->active())
            ->when($only !== null, fn ($q) => $q->whereKey($only))
            ->orderBy('id')
            ->get();

        if ($templates->isEmpty()) {
            // Said out loud: "the sweep ran and there is nothing active" and
            // "the sweep never ran" look identical from the outside otherwise.
            $this->info($inspectingOne ? 'No such bonus template.' : 'No active bonus templates.');

            return self::SUCCESS;
        }

        /*
         * The one number a pre-activation dry run gets wrong, stated rather
         * than left to be discovered.
         *
         * eligibilityFloor() is `activated_at`, and that is NULL until the
         * campaign is first activated — so with the backlog switch OFF there is
         * no floor yet and this run reports the entire history of the list.
         * After activation the floor is "now" and almost all of them drop out.
         */
        $unstamped = $templates->first(
            static fn (BonusTemplate $t): bool => ! $t->include_existing && $t->activated_at === null,
        );

        if ($inspectingOne && $unstamped !== null) {
            $this->warn(
                'This campaign has never been activated, so it has no backfill line yet. '
                . 'With "include the existing backlog" off, the real send will skip everyone '
                . 'who is already past the delay — so the count below is an upper bound, not '
                . 'what activating it now would mail.',
            );
        }

        $queued = 0;

        foreach ($templates as $template) {
            $due = $finder->due($template, $limit, $now);

            if ($due === []) {
                $this->line("#{$template->id} {$template->name}: nobody due.");

                continue;
            }

            foreach ($due as $row) {
                if (! $dryRun) {
                    SendBonusTemplateJob::dispatch(
                        (int) $template->id,
                        $row['recipient_type'],
                        $row['recipient_id'],
                        $row['email'],
                        $row['site_id'],
                        $row['anchor_at'],
                    );
                }

                $queued++;
            }

            $verb = $dryRun ? 'would queue' : 'queued';
            $this->info("#{$template->id} {$template->name}: {$verb} " . count($due) . ' recipient(s).');
        }

        if ($dryRun) {
            $this->warn("Dry run — {$queued} job(s) would have been queued. Nothing was.");
        }

        return self::SUCCESS;
    }
}
