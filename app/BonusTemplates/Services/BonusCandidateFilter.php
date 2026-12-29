<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\Services\Promotions\DueRecipient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WHICH of this delay's campaigns may reach a given person at all.
 *
 * The gate in front of {@see \App\Services\Promotions\TemplateSelector}, and the
 * division of labour between them is deliberate: the selector answers "of the
 * campaigns that MAY reach this person, which one SHOULD", by country tier and
 * free-spin specificity, and it does so with no queries and no clock. This class
 * answers the other half — everything that disqualifies a campaign for this
 * person before targeting is even considered:
 *
 *   1. its AUDIENCE. A members-only campaign cannot reach somebody who is only
 *      on a newsletter list.
 *   2. its SITE SCOPE, matched against the row it would actually be delivered
 *      against — which for a person on both lists depends on the audience.
 *   3. its ACTIVATION FLOOR. The brief: a campaign may only be considered if
 *      the person's DUE TIME is at or after the moment it was switched on. This
 *      is what stops activating a campaign from mailing the whole back
 *      catalogue.
 *   4. its CASINO'S OPT-OUT. "No more 21bit offers" stops every 21bit campaign
 *      and leaves the rest alone.
 *   5. whether IT has already mailed this address. The one-per-delay key
 *      cannot see this: raising a campaign's delay moves everybody it has
 *      already reached into a group they hold no key in, and without this they
 *      would all be mailed again by the same campaign.
 *
 * ── WHY IT IS BUILT PER BATCH ──────────────────────────────────────────────
 *
 * Conditions 4 and 5 are database questions, and asked per campaign per person
 * they are a textbook N+1: a batch of 500 people against a group of four
 * campaigns is 4,000 queries. {@see forBatch()} asks both ONCE for the whole
 * batch and keeps the answers in two sets, so the per-person filter is pure
 * array work.
 */
final class BonusCandidateFilter
{
    /**
     * @param  Collection<int, BonusTemplate>  $group
     * @param  array<string, true>  $optedOut   "email|casino_id"
     * @param  array<string, true>  $alreadySent "email|template_id"
     */
    private function __construct(
        private readonly Collection $group,
        private readonly array $optedOut,
        private readonly array $alreadySent,
    ) {}

    /**
     * Load the two exclusion sets for one batch of people.
     *
     * @param  Collection<int, BonusTemplate>  $group
     * @param  list<DueRecipient>  $batch
     */
    public static function forBatch(Collection $group, array $batch): self
    {
        $emails = array_values(array_unique(array_map(
            static fn (DueRecipient $r): string => $r->person->email,
            $batch,
        )));

        if ($emails === [] || $group->isEmpty()) {
            return new self($group, [], []);
        }

        return new self($group, self::casinoOptOuts($group, $emails), self::sends($group, $emails));
    }

    /**
     * The campaigns that may reach this person, in id order.
     *
     * @return Collection<int, BonusTemplate>
     */
    public function candidatesFor(DueRecipient $recipient): Collection
    {
        $anchor = $recipient->earliestAnchor();

        return $this->group
            ->filter(fn (BonusTemplate $template): bool => $this->allows($template, $recipient, $anchor))
            ->values();
    }

    private function allows(BonusTemplate $template, DueRecipient $recipient, ?Carbon $anchor): bool
    {
        $row = $recipient->rowFor($template->sendsToNewsletters(), $template->sendsToUsers());

        if ($row === null) {
            return false;
        }

        $scope = $template->recipientSiteIds();

        if ($scope !== null && ! in_array($row->siteId, $scope, true)) {
            return false;
        }

        $email = $recipient->person->email;

        if ($template->casino_id !== null && isset($this->optedOut[$email . '|' . (int) $template->casino_id])) {
            return false;
        }

        if (isset($this->alreadySent[$email . '|' . (int) $template->id])) {
            return false;
        }

        $floor = $template->eligibilityFloor();

        if ($floor === null) {
            return true;
        }

        /*
         * A campaign with a floor and a person with no anchor at all cannot be
         * compared, so the campaign does not apply. Unreachable through the
         * sweep — the stream requires a verification timestamp — and stated
         * rather than assumed, because the alternative is a silent `null` date
         * comparison that reads as "eligible".
         */
        return $anchor !== null && $template->dueAtFor($anchor)->gte($floor);
    }

    /**
     * Addresses that have opted out of a campaign's casino.
     *
     * @param  Collection<int, BonusTemplate>  $group
     * @param  list<string>  $emails
     * @return array<string, true>
     */
    private static function casinoOptOuts(Collection $group, array $emails): array
    {
        $casinoIds = $group
            ->pluck('casino_id')
            ->filter()
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($casinoIds === []) {
            return [];
        }

        // `bonus_casino_unsubscribes.email` is written normalised by the
        // endpoint that records it, so a plain comparison is correct here.
        $rows = DB::table('bonus_casino_unsubscribes')
            ->select('email', 'casino_id')
            ->whereIn('casino_id', $casinoIds)
            ->whereIn('email', $emails)
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[BonusTemplateSend::normalise((string) $row->email) . '|' . (int) $row->casino_id] = true;
        }

        return $out;
    }

    /**
     * (address, campaign) pairs this group has already sent.
     *
     * @param  Collection<int, BonusTemplate>  $group
     * @param  list<string>  $emails
     * @return array<string, true>
     */
    private static function sends(Collection $group, array $emails): array
    {
        $rows = DB::table('bonus_template_sends')
            ->select('email', 'bonus_template_id')
            ->whereIn('bonus_template_id', $group->pluck('id')->all())
            ->whereIn('email', $emails)
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $out[BonusTemplateSend::normalise((string) $row->email) . '|' . (int) $row->bonus_template_id] = true;
        }

        return $out;
    }
}
