<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Country;
use App\Models\FreeSpinsType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * WHO a promotion template is aimed at — the half that is identical in both
 * sections.
 *
 * `BonusTemplate` and `VerificationPromotionEmail` are otherwise unrelated
 * classes in different namespaces, with different tables, different branding
 * rules and different delay units. What they share is this: ONE selector picks
 * between them, so it has to ask both the same four questions in the same
 * words. This trait is those four questions.
 *
 * Everything here is a READ. Nothing writes, nothing queues, nothing decides
 * who gets an email — that is the selector's job, and keeping the predicates
 * here side-effect free is what lets it be tested without a mailer.
 *
 * ── THE TWO AXES ───────────────────────────────────────────────────────────
 *
 *   COUNTRY     either the template NAMES countries (the pivot) or it is the
 *               DEFAULT one. Exactly one of the two.
 *   FREE SPINS  either it is for people who signed up through a free-spin
 *               offer — of one kind, or of any kind — or for people who did not.
 *
 * The country axis always outranks the free-spin one, which is the selector's
 * rule and not this trait's: here they are simply two independent predicates.
 *
 * ── WHAT THE USING MODEL MUST PROVIDE ──────────────────────────────────────
 *
 * {@see self::countries()}, because the pivot table differs — the conventional
 * name for one of them is too long for MySQL's identifier limit, so neither can
 * be inferred. Everything else reads columns that are spelled identically on
 * both tables, on purpose: a `targets_default_country` on one and a
 * `default_country` on the other would mean two code paths for one rule.
 */
trait TargetsPromotionRecipients
{
    /**
     * The countries this template names.
     *
     * Includes the two PSEUDO-ROWS the `countries` table carries beside real
     * places — `europe` (every European country) and `worldwide` (every country
     * at all). Both are ordinary rows here and each is a TIER of its own in the
     * selector, so a template written for Germany still beats a Worldwide one
     * for a German reader.
     */
    abstract public function countries(): BelongsToMany;

    /** The ONE kind of free spins this template is aimed at, when it names one. */
    public function freeSpinsType(): BelongsTo
    {
        return $this->belongsTo(FreeSpinsType::class);
    }

    /**
     * Is this the fallback template — the one that matches when nothing more
     * specific does?
     *
     * A COLUMN, not "the pivot is empty". An empty pivot is also what a
     * half-saved template looks like, and the two must never be confused: a
     * default template is an explicit statement, an empty one is a mistake.
     */
    public function isDefaultCountry(): bool
    {
        return (bool) $this->default_country;
    }

    /**
     * The country ids this template names, as a plain list.
     *
     * Reads the LOADED relation when there is one and queries only otherwise —
     * the selector eager-loads every candidate's countries in one go, and
     * without this check each predicate would re-query per template per
     * recipient.
     *
     * @return list<int>
     */
    public function targetedCountryIds(): array
    {
        $countries = $this->relationLoaded('countries')
            ? $this->getRelation('countries')
            : $this->countries()->get(['countries.id']);

        return $countries->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * The SLUGS this template names — what the tier test actually compares.
     *
     * Slugs rather than ids because two of them are pseudo-rows whose meaning is
     * their slug: `europe` and `worldwide` are tiers, not places. Comparing ids
     * would mean the selector holding a lookup of which id those happen to be on
     * this database.
     *
     * @return list<string>
     */
    public function targetedCountrySlugs(): array
    {
        $countries = $this->relationLoaded('countries')
            ? $this->getRelation('countries')
            : $this->countries()->get(['countries.id', 'countries.slug']);

        return $countries->pluck('slug')->map(static fn ($s): string => (string) $s)->all();
    }

    /** Does this template name a specific country code? */
    public function targetsCountryCode(?string $code): bool
    {
        if ($code === null) {
            return false;
        }

        $countries = $this->relationLoaded('countries')
            ? $this->getRelation('countries')
            : $this->countries()->get(['countries.id', 'countries.code']);

        return $countries->contains(
            static fn ($country): bool => strtoupper((string) $country->code) === strtoupper($code),
        );
    }

    /** Does it name the Europe pseudo-row? */
    public function targetsEurope(): bool
    {
        return in_array(Country::EUROPE_SLUG, $this->targetedCountrySlugs(), true);
    }

    /** Does it name the Worldwide pseudo-row — "any country at all"? */
    public function targetsWorldwide(): bool
    {
        return in_array(Country::WORLDWIDE_SLUG, $this->targetedCountrySlugs(), true);
    }

    /**
     * Is this template for people who signed up through a free-spin offer?
     *
     * The flag alone. Which KIND is {@see self::matchesFreeSpinsType()}.
     */
    public function isForFreeSpinOffer(): bool
    {
        return (bool) $this->for_free_spin_offer;
    }

    /** Within free-spin templates, is this the "any kind" one? */
    public function targetsAllFreeSpinsTypes(): bool
    {
        return $this->isForFreeSpinOffer() && (bool) $this->all_free_spins_types;
    }

    /**
     * Does this template's free-spin targeting fit a recipient?
     *
     * `$signupTypeId` is the kind of spins the person was promised when they
     * subscribed, or NULL when they did not sign up through a free-spin offer
     * at all.
     *
     * ── THE RULE IS ASYMMETRIC, AND THAT IS THE WHOLE SUBTLETY ─────────────
     *
     *   an UNTICKED template reaches EVERYBODY — with or without a signup
     *   a template for ALL TYPES reaches only people WITH one
     *   a template for ONE TYPE reaches only people with THAT one
     *
     * The first line is the one that is easy to get wrong. The brief ranks a
     * person WITH a free-spin signup as: their exact type, else any type, else
     * an unticked template — so an unticked campaign is their FALLBACK, not a
     * campaign they are excluded from. Writing this as "unticked means no
     * signup" makes a Brazilian who signed up for 200 spins, where only 100 and
     * 50 campaigns exist, match nothing at all; the brief's own sixth case says
     * they should get the unticked Brazil campaign.
     *
     * The direction that IS exclusive is the other one: a ticked campaign never
     * reaches somebody with no signup. A spins message to a person who was
     * never offered spins is worse than no message.
     *
     * {@see self::freeSpinRank()} is what expresses the PREFERENCE between the
     * templates this admits; this method only says which are admissible.
     */
    public function matchesFreeSpinsType(?int $signupTypeId): bool
    {
        if (! $this->isForFreeSpinOffer()) {
            // The fallback for everybody, including people with a signup.
            return true;
        }

        if ($signupTypeId === null) {
            return false;
        }

        if ($this->targetsAllFreeSpinsTypes()) {
            return true;
        }

        return $this->free_spins_type_id !== null && (int) $this->free_spins_type_id === $signupTypeId;
    }

    /**
     * How specific this template's free-spin targeting is, lower being more
     * specific.
     *
     * The within-tier ordering the brief asks for, as a number the selector can
     * sort on:
     *
     *   0  this exact free-spin type
     *   1  any free-spin type
     *   2  not a free-spin template
     *
     * It is a RANK rather than three branches in the selector because the same
     * ordering is wanted in three places — the sort, the overlap check and the
     * admin's explanation of why one template won.
     */
    public function freeSpinRank(): int
    {
        if (! $this->isForFreeSpinOffer()) {
            return 2;
        }

        return $this->targetsAllFreeSpinsTypes() ? 1 : 0;
    }

    /**
     * The OTHER campaigns this one could be confused with — same section, same
     * delay, both switched on, and whatever else that section scopes by.
     *
     * The using model supplies it because the sections differ: bonus templates
     * also key on the recipient SITE SCOPE and the audience, and the
     * post-verification promotion has neither. What they share is "same
     * section, same delay, active, not me", and that much is asserted by every
     * implementation.
     *
     * @return \Illuminate\Database\Eloquent\Builder<static>
     */
    abstract public function overlapCandidates(): \Illuminate\Database\Eloquent\Builder;

    /**
     * The NAME of another campaign aimed at exactly the same people, or null.
     *
     * What the editor's warning prints. Two active campaigns in the same
     * section, with the same delay, the same scope, the same countries and the
     * same free-spin targeting are a coin toss decided by lowest id — the
     * selector is deterministic, so nothing misfires, but one of the two
     * SILENTLY NEVER SENDS and nothing else on the screen would reveal it.
     *
     * Deliberately returns the FIRST match rather than a count: the operator
     * has to change one of the two, and naming one is what makes that an
     * action. A list of four would be a report.
     *
     * Only compares ACTIVE campaigns. Two paused drafts with identical
     * targeting are an ordinary step on the way to editing one of them, and
     * warning about it would train people to ignore the warning.
     */
    public function overlappingCampaignName(): ?string
    {
        // A campaign that is off cannot be in anybody's way.
        if (! $this->isCampaignActive()) {
            return null;
        }

        $key = $this->targetingKey();

        foreach ($this->overlapCandidates()->with('countries:id')->get() as $other) {
            if ($other->targetingKey() === $key) {
                return (string) $other->name;
            }
        }

        return null;
    }

    /**
     * Is this campaign switched on?
     *
     * The two sections spell the column differently — `is_active` on bonus
     * templates, `active` on the post-verification promotion — and neither is
     * worth a migration to unify. This is the one place that knows.
     */
    private function isCampaignActive(): bool
    {
        return (bool) ($this->is_active ?? $this->active ?? false);
    }

    /**
     * Everything a SECOND template would have to match for the two to be
     * indistinguishable, as one comparable string.
     *
     * What the admin's overlap warning compares. Two active templates in the
     * same section, with the same delay, the same site scope, the same country
     * targeting and the same free-spin targeting are a coin toss decided by
     * lowest id — the selector is deterministic, but the operator has no way to
     * know which of the two is doing anything.
     *
     * Countries are SORTED before joining, so `[Germany, Norway]` and
     * `[Norway, Germany]` are one key rather than two.
     */
    public function targetingKey(): string
    {
        $countries = $this->targetedCountryIds();
        sort($countries);

        return implode('|', [
            $this->isDefaultCountry() ? 'default' : 'countries:' . implode(',', $countries),
            'spins:' . $this->freeSpinRank(),
            'type:' . ($this->free_spins_type_id ?? '-'),
        ]);
    }
}
