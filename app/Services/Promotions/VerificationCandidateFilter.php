<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\VerificationPromotionEmail;
use App\Models\VerificationPromotionSend;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WHICH of this delay's post-verification campaigns may reach a given person.
 *
 * The gate in front of {@see TemplateSelector}, and the sibling of
 * {@see \App\BonusTemplates\Services\BonusCandidateFilter}. It is much shorter
 * than that one, and the difference is the feature, not an omission: this
 * section's campaigns have no audience and no site scope. One template serves
 * subscribers and registered members from every site, with fixed branding — so
 * the only two things that can disqualify a campaign for a person before
 * targeting is considered are:
 *
 *   1. its ACTIVATION FLOOR. The brief: a campaign may only be considered if
 *      the person's DUE TIME is at or after the moment it was switched on.
 *      Without it, activating a campaign mails everybody who ever verified.
 *   2. whether IT has already mailed this address. The one-per-delay key
 *      cannot see this — raising a campaign's delay moves everybody it has
 *      already reached into a group they hold no key in, and they would all be
 *      mailed a second time by the same campaign. This is the guarantee the
 *      single claim column used to give and that must not be lost.
 *
 * Condition 2 is a database question, so it is asked ONCE for the whole batch
 * rather than per campaign per person; see {@see forBatch()}.
 */
final class VerificationCandidateFilter
{
    /**
     * @param  Collection<int, VerificationPromotionEmail>  $group
     * @param  array<string, true>  $alreadySent  "email|template_id"
     */
    private function __construct(
        private readonly Collection $group,
        private readonly array $alreadySent,
    ) {}

    /**
     * @param  Collection<int, VerificationPromotionEmail>  $group
     * @param  list<DueRecipient>  $batch
     */
    public static function forBatch(Collection $group, array $batch): self
    {
        $emails = array_values(array_unique(array_map(
            static fn (DueRecipient $r): string => $r->person->email,
            $batch,
        )));

        if ($emails === [] || $group->isEmpty()) {
            return new self($group, []);
        }

        $rows = DB::table('verification_promotion_sends')
            ->select('email', 'template_id')
            ->whereIn('template_id', $group->pluck('id')->all())
            ->whereIn('status', [
                VerificationPromotionSend::STATUS_QUEUED,
                VerificationPromotionSend::STATUS_SUCCESS,
            ])
            // Addresses are stored as supplied on this table, so the comparison
            // is made on the normalised form of both sides. `whereIn` with the
            // raw column would miss `Foo@Bar.com`.
            ->whereRaw('LOWER(TRIM(email)) IN (' . implode(',', array_fill(0, count($emails), '?')) . ')', $emails)
            ->get();

        $sent = [];

        foreach ($rows as $row) {
            $sent[mb_strtolower(trim((string) $row->email)) . '|' . (int) $row->template_id] = true;
        }

        return new self($group, $sent);
    }

    /**
     * The campaigns that may reach this person, in id order.
     *
     * @return Collection<int, VerificationPromotionEmail>
     */
    public function candidatesFor(DueRecipient $recipient): Collection
    {
        $anchor = $recipient->earliestAnchor();
        $email = $recipient->person->email;

        return $this->group
            ->filter(function (VerificationPromotionEmail $template) use ($anchor, $email): bool {
                if (isset($this->alreadySent[$email . '|' . (int) $template->id])) {
                    return false;
                }

                $floor = $template->eligibilityFloor();

                if ($floor === null) {
                    return true;
                }

                /*
                 * No anchor and a floor cannot be compared, so the campaign does
                 * not apply. Unreachable through the sweep, which requires a
                 * verification timestamp, and stated rather than assumed —
                 * the alternative is a null comparison that reads as "eligible".
                 */
                return $anchor !== null
                    && $anchor->copy()->addMinutes(max(0, (int) $template->delay_minutes))->gte($floor);
            })
            ->values();
    }
}
