<?php

declare(strict_types=1);

namespace App\BonusTemplates\Console;

use App\BonusTemplates\Jobs\SendBonusTemplateJob;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusCandidateFilter;
use App\BonusTemplates\Services\RecipientFinder;
use App\Services\Promotions\SelectionLog;
use App\Services\Promotions\TemplateSelector;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Queues every bonus template send that has come due.
 *
 * A SWEEP, not a delayed job dispatched at verification time — the same
 * reasoning as `promotions:dispatch-verification`, and for the same reasons:
 * the delay is a setting an operator can change at any moment, a template can
 * be created long after a subscriber verified, and a sweep survives a dropped
 * queue or a worker restart where a job delayed by four days does not.
 *
 * ── ONE PASS PER DELAY, NOT ONE PASS PER CAMPAIGN ──────────────────────────
 *
 * Campaigns are grouped by their delay and each group is swept once, because
 * the brief's rule is a rule ABOUT A PERSON: of all the campaigns that could
 * reach them at this point in their life cycle, exactly one may. Asked campaign
 * by campaign — which is how this command used to work — a German reader due a
 * Germany campaign, a Europe campaign and a default campaign is "due" all three
 * and receives three emails, and there is no point in the loop at which
 * anything could choose between them.
 *
 * So: find the PEOPLE due at this delay, then for each person narrow the
 * group's campaigns to the ones that may reach them at all
 * ({@see BonusCandidateFilter}) and ask the shared selector which one should
 * ({@see TemplateSelector}). The decision and its reasoning are logged whatever
 * the outcome, including "nothing matched", which is a real answer here.
 *
 * Claiming is NOT done here. This only selects; each job claims its address
 * atomically against a unique key on (address, delay), so overlapping runs and
 * parallel workers cannot double-send.
 *
 *   php artisan bonus-templates:dispatch
 *   php artisan bonus-templates:dispatch --template=3 --dry-run
 */
class DispatchBonusTemplates extends Command
{
    /** Per delay group, per run. Keeps one large delay from starving the rest. */
    private const int DEFAULT_LIMIT = 500;

    protected $signature = 'bonus-templates:dispatch
                            {--template= : Only this template id}
                            {--limit= : Recipients to queue per delay this run}
                            {--dry-run : Report who would be queued and queue nobody}';

    protected $description = 'Queue bonus template emails for recipients whose delay has elapsed';

    public function handle(RecipientFinder $finder, TemplateSelector $selector): int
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
            // The pivot and the type, eager-loaded once for the whole run: the
            // selector asks every candidate which countries it names, and the
            // sweep asks every candidate for its site scope.
            ->with(['countries:id,slug,code', 'recipientSites:id'])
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

        /*
         * Grouped on the EFFECTIVE delay, not the stored one. A stored 0 is
         * clamped to MIN_DELAY_DAYS everywhere else (the sweep's ceiling, the
         * due-time calculation, the idempotency key), so grouping on the raw
         * value would put two campaigns that behave identically into two groups
         * and let both reach the same person.
         */
        $groups = $templates->groupBy(
            static fn (BonusTemplate $t): int => max(BonusTemplate::MIN_DELAY_DAYS, (int) $t->delay_days),
        );

        foreach ($groups as $delay => $group) {
            $queued += $this->sweepDelay($finder, $selector, $group, (int) $delay, $limit, $now, $dryRun);
        }

        if ($dryRun) {
            $this->warn("Dry run — {$queued} job(s) would have been queued. Nothing was.");
        }

        return self::SUCCESS;
    }

    /**
     * One delay group: find the people, choose a campaign each, queue the sends.
     *
     * @param  Collection<int, BonusTemplate>  $group
     */
    private function sweepDelay(
        RecipientFinder $finder,
        TemplateSelector $selector,
        Collection $group,
        int $delay,
        int $limit,
        Carbon $now,
        bool $dryRun,
    ): int {
        $names = $group->pluck('name')->implode(', ');
        $due = $finder->dueForDelay($group, $delay, $limit, $now);

        if ($due === []) {
            $this->line("delay {$delay}d ({$names}): nobody due.");

            return 0;
        }

        // Both exclusion sets for the whole batch, in two queries — see the
        // class docblock there for why this is not done per candidate.
        $filter = BonusCandidateFilter::forBatch($group, $due);

        $queued = 0;
        $unmatched = 0;

        foreach ($due as $recipient) {
            $result = $selector->select($filter->candidatesFor($recipient), $recipient->person);

            if (! $result->matchedAny()) {
                // A real outcome, not a failure: somebody in a country no
                // campaign names, or with a free-spin signup nobody wrote a
                // campaign for, is simply not owed an email. Recorded so the
                // question "why did this address get nothing" is answerable.
                SelectionLog::decision(
                    SelectionLog::SECTION_BONUS,
                    $delay,
                    $recipient->person,
                    $result,
                    SelectionLog::STATUS_SKIPPED,
                );

                $unmatched++;

                continue;
            }

            /** @var BonusTemplate $template */
            $template = $result->template;

            $row = $recipient->rowFor($template->sendsToNewsletters(), $template->sendsToUsers());

            if ($row === null) {
                // Unreachable: the filter only keeps campaigns with a row to
                // deliver against. Guarded because the alternative is a
                // TypeError in a scheduled command nobody is watching.
                continue;
            }

            if (! $dryRun) {
                SendBonusTemplateJob::dispatch(
                    (int) $template->id,
                    $row->type,
                    $row->id,
                    $recipient->person->email,
                    $row->siteId,
                    $recipient->earliestAnchor()?->toDateTimeString(),
                    $delay,
                );
            }

            SelectionLog::decision(
                SelectionLog::SECTION_BONUS,
                $delay,
                $recipient->person,
                $result,
                $dryRun ? SelectionLog::STATUS_SKIPPED : SelectionLog::STATUS_QUEUED,
                ['recipient_type' => $row->type, 'recipient_id' => $row->id, 'dry_run' => $dryRun],
            );

            $queued++;
        }

        $verb = $dryRun ? 'would queue' : 'queued';
        $tail = $unmatched === 0 ? '' : ", {$unmatched} matched no campaign";

        $this->info("delay {$delay}d ({$names}): {$verb} {$queued} recipient(s){$tail}.");

        return $queued;
    }
}
