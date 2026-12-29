<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\{SendVerificationPromotionJob, SendRegistrationPromotionJob};
use App\Models\VerificationPromotionEmail;
use App\Services\Promotions\SelectionLog;
use App\Services\Promotions\TemplateSelector;
use App\Services\Promotions\VerificationCandidateFilter;
use App\Services\Promotions\VerificationRecipientFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Finds people who are now due a post-verification promotion and queues one job
 * each.
 *
 * WHY A SWEEP rather than a delayed job dispatched from the verify endpoint:
 * the eligibility rule depends on a setting the admin can change at any time,
 * and a job delayed by the OLD value would fire at the wrong moment. A sweep
 * also survives what a delayed job does not — a dropped queue, a worker restart,
 * a subscriber who verifies long after the delay has already elapsed — and it
 * keeps the verify request itself doing nothing but a flag update. This mirrors
 * `promotions:dispatch-due`, which schedules campaigns the same way.
 *
 * THE TIMING RULE. Eligibility is
 *
 *     verified_at + delay_minutes <= now
 *
 * i.e. measured from when the person CLICKED THE VERIFY LINK, not from when
 * they subscribed or registered. Someone who subscribes at 10:00 and verifies at
 * 10:50, with a 60-minute delay, is due at 11:50 — the clock starts at the
 * click. `<=`, never an exact match: a cron that ran late must still find
 * everybody it missed.
 *
 * A NULL verified_at is never eligible. That covers people who have not
 * confirmed, and also every row that predates the column.
 *
 * ── ONE PASS PER DELAY, AND A CHOICE WITHIN IT ─────────────────────────────
 *
 * The section used to hold exactly one template, so the sweep was a single
 * query. It now holds a list, and several of them may share a delay — a German
 * one, a Europe one, a default one — of which exactly one may reach a given
 * person. So campaigns are grouped by delay, the PEOPLE due at that delay are
 * found once, and for each person the group is narrowed to the campaigns that
 * may reach them at all ({@see VerificationCandidateFilter}) before the shared
 * selector ({@see TemplateSelector}) decides which one should. The same
 * selector serves Bonus Templates; there is one implementation of the rule.
 *
 * Both audiences are swept TOGETHER rather than one after the other, which is
 * what lets an address on both lists be merged into one recipient — the brief
 * requires one email in that case, carrying the subscriber's free-spin data.
 * The old command swept them separately and relied on the send job's
 * cross-audience gate to discard the second one.
 *
 * Claiming is NOT done here. This command only selects candidates; each job
 * claims its address atomically against a unique key on (address, delay), so
 * two overlapping runs cannot double-send.
 */
class DispatchVerificationPromotions extends Command
{
    protected $signature = 'promotions:dispatch-verification
                            {--limit= : Maximum recipients to queue per delay this run (default: config)}';

    protected $description = 'Queue post-verification promotions for newly eligible subscribers and members';

    public function handle(VerificationRecipientFinder $finder, TemplateSelector $selector): int
    {
        $now = Carbon::now();
        $limit = (int) ($this->option('limit') ?? config('promotions.verification_dispatch_limit', 1000));

        $templates = VerificationPromotionEmail::query()
            ->active()
            // The country pivot, once for the whole run: the selector asks every
            // candidate which countries it names, and a lazy load there would be
            // one query per candidate per person.
            ->with('countries:id,slug,code')
            ->orderBy('id')
            ->get();

        if ($templates->isEmpty()) {
            // Said out loud: "the sweep ran and nothing is switched on" and "the
            // sweep never ran at all" look identical from the outside otherwise,
            // and they have completely different causes.
            $this->info('No active post-verification promotions — nothing to do.');

            return self::SUCCESS;
        }

        /*
         * Grouped on the EFFECTIVE delay. A stored negative or null is clamped
         * to 0 everywhere else — the cut-off, the due time, the idempotency key
         * — so grouping on the raw value would put two campaigns that behave
         * identically into two groups and let both reach the same person.
         */
        $groups = $templates->groupBy(
            static fn (VerificationPromotionEmail $t): int => max(0, (int) $t->delay_minutes),
        );

        foreach ($groups as $delay => $group) {
            $this->sweepDelay($finder, $selector, $group, (int) $delay, $limit, $now);
        }

        return self::SUCCESS;
    }

    /**
     * One delay group: find the people, choose a campaign each, queue the sends.
     *
     * @param  Collection<int, VerificationPromotionEmail>  $group
     */
    private function sweepDelay(
        VerificationRecipientFinder $finder,
        TemplateSelector $selector,
        Collection $group,
        int $delay,
        int $limit,
        Carbon $now,
    ): void {
        $names = $group->pluck('name')->implode(', ');
        $due = $finder->dueForDelay($delay, $limit, $now);

        if ($due === []) {
            $this->info("delay {$delay}m ({$names}): nobody is eligible right now.");

            return;
        }

        $filter = VerificationCandidateFilter::forBatch($group, $due);

        $queued = 0;
        $unmatched = 0;

        foreach ($due as $recipient) {
            $result = $selector->select($filter->candidatesFor($recipient), $recipient->person);

            if (! $result->matchedAny()) {
                // A real outcome, not a failure: somebody in a country no
                // campaign names is not owed an email. Recorded so "why did this
                // address get nothing" is answerable from the log alone.
                SelectionLog::decision(
                    SelectionLog::SECTION_AFTER_VERIFICATION,
                    $delay,
                    $recipient->person,
                    $result,
                    SelectionLog::STATUS_SKIPPED,
                );

                $unmatched++;

                continue;
            }

            /** @var VerificationPromotionEmail $template */
            $template = $result->template;

            /*
             * ONE JOB, FOR THE ROW THAT BEST REPRESENTS THIS PERSON.
             *
             * The subscriber row wins when both exist: subscribing is the
             * explicit opt-in and it is the row the free-spin snapshot belongs
             * to, so it is also the row whose data chose this campaign. The
             * member job is dispatched only for somebody who is not on a
             * newsletter list at all — which is why this section no longer
             * needs two sweeps that discover each other's work afterwards.
             */
            $row = $recipient->rowFor(true, true);

            if ($row === null) {
                continue;
            }

            if ($row->type === VerificationRecipientFinder::TYPE_NEWSLETTER) {
                SendVerificationPromotionJob::dispatch($row->id, (int) $template->id, $delay);
            } else {
                SendRegistrationPromotionJob::dispatch($row->id, (int) $template->id, $delay);
            }

            SelectionLog::decision(
                SelectionLog::SECTION_AFTER_VERIFICATION,
                $delay,
                $recipient->person,
                $result,
                SelectionLog::STATUS_QUEUED,
                ['recipient_type' => $row->type, 'recipient_id' => $row->id],
            );

            $queued++;
        }

        $tail = $unmatched === 0 ? '' : ", {$unmatched} matched no campaign";

        $this->info("delay {$delay}m ({$names}): queued {$queued} promotion(s){$tail}.");
    }
}
