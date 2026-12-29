<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\Concerns\TargetsPromotionRecipients;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * WHICH campaign one person gets — the one implementation, for both sections.
 *
 * Bonus templates and the post-verification promotion are different tables,
 * different delays and different branding. The rule for choosing between
 * campaigns is identical, and it lives here and nowhere else: two copies of it
 * would answer differently the first time one was changed, and the symptom
 * would be somebody receiving the wrong email with nothing in any log to say
 * why.
 *
 * ── THE RULE ───────────────────────────────────────────────────────────────
 *
 * Candidates are the ACTIVE campaigns of one section sharing ONE DELAY — the
 * caller selects those; this class does not query. Among them:
 *
 *   TIER, in order, and country ALWAYS outranks free spins:
 *
 *     1. a campaign naming the person's exact country
 *     2. Europe, if that country is European
 *     3. Worldwide, if that country is known at all
 *     4. the Default campaigns
 *
 *   WITHIN a tier, by how specifically it matches their free-spin signup:
 *
 *     person WITH a free-spin signup:  this exact type → any type → unticked
 *     person WITHOUT one:              unticked only
 *
 * The first match wins. A tier with no eligible campaign falls through to the
 * next — a Germany campaign that is only for 100-spin signups does NOT keep a
 * German without spins from reaching the Default one.
 *
 * Ties are broken by LOWEST ID, so the same person always gets the same
 * campaign. That matters more than which campaign it is: a selector that could
 * answer differently on two runs would send the same person two different
 * emails on a retry.
 *
 * ── WHERE WORLDWIDE SITS, AND WHY ──────────────────────────────────────────
 *
 * Between Europe and Default, which is the owner's instruction of 2026-12-28
 * expressed as a tier. "Worldwide" is an EXPLICIT country choice — an operator
 * ticking it has said "this campaign is for any country" — so it must beat the
 * Default campaigns, which are the fallback for people nobody claimed. It must
 * NOT beat an exact or a Europe match, because a wildcard is broader rather
 * than stronger: a campaign written for Germany still wins a German reader.
 *
 * AN UNKNOWN COUNTRY GOES STRAIGHT TO DEFAULT, skipping Worldwide. "Any
 * country" is still a statement about countries, and somebody we could not
 * place is not in one. The brief says unknown goes directly to the Default
 * tier, and Default is where "we do not know" belongs.
 *
 * ── SIDE-EFFECT FREE ───────────────────────────────────────────────────────
 *
 * No queries, no writes, no clock, no mailer. It reads campaigns it was handed
 * and returns a decision. That is what lets the twelve cases in the brief be
 * tested as statements about the RULE rather than about Eloquent — and it is
 * why the same class can serve a sweep, a preview and a diagnosis.
 */
final class TemplateSelector
{
    /**
     * The campaign this person gets, with the reasoning.
     *
     * @param  iterable<Model>  $candidates  active campaigns of ONE section with
     *                                       ONE delay, each using
     *                                       {@see TargetsPromotionRecipients}
     */
    public function select(iterable $candidates, PromotionRecipient $recipient): SelectionResult
    {
        $pool = Collection::make($candidates)
            // LOWEST ID FIRST, here rather than trusting the caller's ordering:
            // the tie-break is part of the rule, and a sweep that forgot an
            // orderBy would make the choice depend on the storage engine.
            ->sortBy(static fn (Model $t): int => (int) $t->getKey())
            ->values();

        if ($pool->isEmpty()) {
            return SelectionResult::none('no active campaign shares this delay');
        }

        foreach ($this->tiers($recipient) as [$tier, $matchesTier]) {
            $inTier = $pool->filter($matchesTier);

            if ($inTier->isEmpty()) {
                continue;
            }

            $chosen = $this->mostSpecific($inTier, $recipient);

            if ($chosen !== null) {
                return SelectionResult::matched(
                    $chosen,
                    $tier,
                    $chosen->freeSpinRank(),
                    $this->explain($tier, $chosen, $recipient),
                );
            }
        }

        return SelectionResult::none($this->explainNothing($recipient));
    }

    /**
     * The tiers this person is eligible for, in order, each with its test.
     *
     * Built per recipient rather than as a fixed list, because which tiers
     * EXIST depends on them: a person with no country has only the Default one,
     * and a non-European never reaches the Europe tier however many campaigns
     * name it.
     *
     * @return list<array{0: string, 1: callable(Model): bool}>
     */
    private function tiers(PromotionRecipient $recipient): array
    {
        $country = $recipient->country;
        $tiers = [];

        if ($country->isKnown()) {
            $tiers[] = [
                SelectionResult::TIER_COUNTRY,
                static fn (Model $t): bool => ! $t->isDefaultCountry() && $t->targetsCountryCode($country->code),
            ];

            if ($country->isEuropean()) {
                $tiers[] = [
                    SelectionResult::TIER_EUROPE,
                    static fn (Model $t): bool => ! $t->isDefaultCountry() && $t->targetsEurope(),
                ];
            }

            // Worldwide is reachable only with a KNOWN country — see the class
            // docblock. It sits inside this branch for exactly that reason.
            $tiers[] = [
                SelectionResult::TIER_WORLDWIDE,
                static fn (Model $t): bool => ! $t->isDefaultCountry() && $t->targetsWorldwide(),
            ];
        }

        $tiers[] = [
            SelectionResult::TIER_DEFAULT,
            static fn (Model $t): bool => $t->isDefaultCountry(),
        ];

        return $tiers;
    }

    /**
     * Within one tier: the campaign whose free-spin targeting fits most closely.
     *
     * {@see TargetsPromotionRecipients::matchesFreeSpinsType()} decides WHETHER
     * a campaign may reach this person at all, and `freeSpinRank()` decides how
     * specifically — this exact type (0), any type (1), not a free-spin
     * campaign (2).
     *
     * The filter is ASYMMETRIC and that is the subtlety — see
     * matchesFreeSpinsType(). Somebody with NO signup can only reach an
     * unticked campaign, because a spins message to a person who was never
     * offered spins is worse than no message. Somebody WITH one can reach any
     * of the three, and an unticked campaign is their fallback: a Brazilian who
     * signed up for 200 spins, where only 100 and 50 campaigns exist, gets the
     * unticked Brazil campaign rather than nothing.
     *
     * `sortBy` is a STABLE sort in Laravel, and the pool arrives in id order, so
     * equal ranks keep the lowest id. The tie-break is not re-stated here.
     *
     * @param  Collection<int, Model>  $tier
     */
    private function mostSpecific(Collection $tier, PromotionRecipient $recipient): ?Model
    {
        return $tier
            ->filter(static fn (Model $t): bool => $t->matchesFreeSpinsType($recipient->freeSpinsTypeId))
            ->sortBy(static fn (Model $t): int => $t->freeSpinRank())
            ->first();
    }

    /** One sentence saying how this campaign was reached. */
    private function explain(string $tier, Model $template, PromotionRecipient $recipient): string
    {
        $where = match ($tier) {
            SelectionResult::TIER_COUNTRY => 'names ' . ($recipient->country->name() ?? $recipient->country->code),
            SelectionResult::TIER_EUROPE => 'names Europe, and they are in ' . ($recipient->country->name() ?? 'Europe'),
            SelectionResult::TIER_WORLDWIDE => 'names Worldwide',
            default => 'is the default campaign',
        };

        $spins = match ($template->freeSpinRank()) {
            0 => ' and is for their exact free spins type',
            1 => ' and is for any free spins signup',
            default => ' and is for people with no free spin signup',
        };

        return 'it ' . $where . $spins;
    }

    /**
     * Why nothing matched — the half of the log that gets read at 2am.
     *
     * Separated into the two causes that have different fixes: a free-spin
     * signup nobody wrote a campaign for, versus no Default campaign at all.
     */
    private function explainNothing(PromotionRecipient $recipient): string
    {
        $country = $recipient->country->name() ?? 'an unknown country';

        if ($recipient->hasFreeSpinSignup()) {
            return 'no active campaign covers ' . $country
                . ' for their free spins type, and none covers them without one either';
        }

        return 'no active campaign covers ' . $country . ' for somebody with no free spin signup';
    }
}
