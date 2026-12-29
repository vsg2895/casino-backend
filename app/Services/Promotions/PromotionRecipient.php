<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\ForumUser;
use App\Models\Newsletter;
use App\Support\EffectiveCountry;

/**
 * ONE PERSON, reduced to the two facts a campaign is chosen by.
 *
 * Where the country came from and which offer they signed up through are
 * decided elsewhere — on the row, at subscribe time. By the time the selector
 * sees somebody they are a country and a free-spin type, and nothing else about
 * them can change which campaign they get.
 *
 * ── WHY A VALUE OBJECT AND NOT "JUST PASS THE MODEL" ───────────────────────
 *
 * Because the same person can arrive as a `Newsletter`, as a `ForumUser`, or as
 * BOTH — the two tables share an address space and the brief requires one email
 * in that case. A selector taking a model would need a branch per table and a
 * third branch for the merge, in a class whose whole job is to be the one place
 * the rule lives.
 *
 * It also makes the selector testable without a database, which matters: the
 * twelve cases in the brief are statements about the RULE, not about Eloquent.
 *
 * ── THE MERGE IS THE INTERESTING PART ──────────────────────────────────────
 *
 * {@see self::merged()} implements two sentences of the brief that pull in
 * different directions — "use the newsletter's free spin data" and "for
 * country, prefer any selected country over an IP country". The first is a
 * preference between TABLES, the second between KINDS OF ANSWER, and they are
 * resolved separately. See that method.
 */
final readonly class PromotionRecipient
{
    private function __construct(
        /** Normalised: lower-cased and trimmed, as every dedupe key is. */
        public string $email,
        public EffectiveCountry $country,
        /**
         * The KIND of free spins this person was promised when they subscribed,
         * or null when they did not sign up through a free-spin offer.
         *
         * Null is the overwhelmingly common case and is NOT a missing value: it
         * means "no free-spin signup", which only an unticked campaign may
         * reach. A campaign for free-spin signups must never fall back to
         * mailing somebody who was never offered spins.
         */
        public ?int $freeSpinsTypeId,
    ) {}

    /** A subscriber. */
    public static function fromNewsletter(Newsletter $newsletter): self
    {
        return new self(
            self::normaliseEmail((string) $newsletter->email),
            EffectiveCountry::for($newsletter),
            // BOTH halves, or neither — a type without the flag is a leftover,
            // and a flag without a type would match every free-spin campaign
            // instead of one.
            $newsletter->signup_is_free_spin_offer && $newsletter->signup_free_spins_type_id !== null
                ? (int) $newsletter->signup_free_spins_type_id
                : null,
        );
    }

    /**
     * A registered member.
     *
     * Always `null` free spins: the snapshot is taken at SUBSCRIBE time, from
     * the offer page a newsletter signup came from, and registering an account
     * has no such moment. A member therefore matches only unticked campaigns —
     * unless the same address is also on a newsletter list, which is what
     * {@see self::merged()} is for.
     */
    public static function fromMember(ForumUser $member): self
    {
        return new self(
            self::normaliseEmail((string) $member->email),
            EffectiveCountry::for($member),
            null,
        );
    }

    /** Built by hand — for tests, and for a caller that already has the facts. */
    public static function of(string $email, EffectiveCountry $country, ?int $freeSpinsTypeId = null): self
    {
        return new self(self::normaliseEmail($email), $country, $freeSpinsTypeId);
    }

    /**
     * One person who exists on BOTH lists.
     *
     * The brief gives two rules and they are about different things:
     *
     *   "use the newsletter's free spin data" — a preference between TABLES.
     *     Only a newsletter carries a free-spin snapshot at all, so this is
     *     really "do not lose it because the member row has none". Taken
     *     verbatim: the subscriber's value wins, including when it is null.
     *
     *   "prefer any selected country over an IP country" — a preference between
     *     KINDS OF ANSWER, across both rows. A member who CHOSE Norway beats a
     *     subscriber whose address merely resolved to Germany, even though the
     *     subscription is the stronger opt-in. That is the whole point of asking
     *     on a form.
     *
     * {@see EffectiveCountry::best()} resolves the second, and its argument
     * order breaks the tie: the newsletter goes first, because subscribing is
     * the explicit opt-in and two equally-ranked answers should be attributed
     * to it.
     *
     * The ADDRESS is the newsletter's, which matters only in spelling — both
     * are normalised the same way, so they are the same key either way.
     */
    public static function merged(self $newsletter, self $member): self
    {
        return new self(
            $newsletter->email,
            EffectiveCountry::best($newsletter->country, $member->country),
            $newsletter->freeSpinsTypeId,
        );
    }

    /** Did this person sign up through a free-spin offer? */
    public function hasFreeSpinSignup(): bool
    {
        return $this->freeSpinsTypeId !== null;
    }

    /**
     * The address as every dedupe key spells it.
     *
     * One definition, because the unique indexes, the exclusion queries and the
     * in-batch folding must all agree about whether two addresses are one
     * person. `mb_strtolower`, not `strtolower`: an address with a non-ASCII
     * local part is rare and lower-casing half of it would be worse than not
     * trying.
     */
    private static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
