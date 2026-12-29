<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use Illuminate\Support\Carbon;

/**
 * ONE PERSON who is due, with every row they occupy.
 *
 * ── WHY BOTH ROWS ARE KEPT, AND NOT FOLDED ─────────────────────────────────
 *
 * The same address can be a newsletter subscriber AND a registered member, and
 * the brief requires ONE email in that case. The obvious implementation — keep
 * the first row seen and drop the rest — was what the bonus sweep did, and it
 * quietly throws away the two facts the choice depends on:
 *
 *   the FREE-SPIN SNAPSHOT exists only on the subscriber row, so folding to
 *   the member would make somebody who signed up for 100 spins look like
 *   somebody who never signed up for any;
 *
 *   the CHOSEN COUNTRY may be on either row, and the brief prefers a chosen
 *   country over a detected one WHICHEVER row it is on.
 *
 * {@see PromotionRecipient::merged()} resolves both, which it can only do if
 * both rows survive to that point. So they do, and `$person` is the merged
 * answer.
 *
 * ── AND WHY THE ROWS ARE STILL NEEDED AFTERWARDS ───────────────────────────
 *
 * Because a campaign has an AUDIENCE. A members-only campaign chosen for a
 * person who is on both lists must be delivered against the member row, and a
 * subscribers-only one against the subscriber row — and each row carries its
 * own site, which is what the campaign's recipient scope is matched against.
 * One folded row could not answer either question.
 */
final readonly class DueRecipient
{
    public function __construct(
        /** The merged person: address, effective country, free-spin signup. */
        public PromotionRecipient $person,
        public ?DueRow $newsletter,
        public ?DueRow $member,
    ) {}

    /**
     * The row a campaign with this audience should be delivered against.
     *
     * The subscriber row wins when the campaign accepts both, because
     * subscribing is the explicit opt-in and it is the row the free-spin
     * snapshot belongs to.
     */
    public function rowFor(bool $acceptsNewsletters, bool $acceptsMembers): ?DueRow
    {
        if ($acceptsNewsletters && $this->newsletter !== null) {
            return $this->newsletter;
        }

        if ($acceptsMembers && $this->member !== null) {
            return $this->member;
        }

        return null;
    }

    /**
     * The EARLIEST verification this person has.
     *
     * The brief anchors an address that exists in several places to its
     * earliest verification, so somebody who registered in March and
     * subscribed in October is due on the March clock. Carried as the anchor
     * whichever row ends up carrying the send.
     */
    public function earliestAnchor(): ?Carbon
    {
        $times = array_filter([
            $this->newsletter?->anchorAt,
            $this->member?->anchorAt,
        ]);

        if ($times === []) {
            return null;
        }

        return Carbon::parse(min($times));
    }
}
