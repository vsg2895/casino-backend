<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Concerns;

use App\Models\BonusCategory;
use App\Models\SpecialOffer;
use Illuminate\Validation\Rule;

/**
 * The "Is Free Spin Offer" pair, and the three rules that keep it coherent.
 *
 * Shared by the store and update requests because the rules are identical and
 * the only thing that differs is where the CURRENT state comes from — a create
 * has none, an update has the offer being edited.
 *
 * ── THE THREE RULES ────────────────────────────────────────────────────────
 *
 *   1. The pair only means anything on an offer in the SPECIAL OFFERS bonus
 *      category. Anywhere else both are cleared.
 *   2. Checked REQUIRES a type. That is the one 422 here.
 *   3. Unchecked FORBIDS a type, and clears it rather than refusing.
 *
 * ── WHY TWO OF THEM CLEAR AND ONE REFUSES ──────────────────────────────────
 *
 * Because they are different kinds of mistake.
 *
 * "Checked but no type" is an INCOMPLETE answer from an editor who meant to
 * give one: the form shows the select the moment the box is ticked, so an empty
 * one is something they can see and fix. Silently storing the flag without a
 * type would produce the one state the application says cannot exist — an offer
 * that matches every free-spin template instead of its own.
 *
 * "Unchecked with a type", or "a type on an offer that is no longer a special
 * offer", is not an answer at all: it is a leftover from what the offer USED to
 * be, posted by a form that still had the old value in it or by an API client
 * that did not know the field was conditional. Refusing those would turn
 * recategorising an offer into a validation error about a field the editor
 * cannot even see any more. Clearing is what they meant.
 *
 * ── WHY THE CLEARING IS IN prepareForValidation() ──────────────────────────
 *
 * Because `required_if` has to run against the CLEANED payload. If the clearing
 * happened after validation, an offer moving out of the Special Offers category
 * with the box still ticked would 422 on a missing type for a field that is
 * about to be thrown away. Normalising first means the rules only ever see
 * states the application considers legal.
 *
 * ── UNCATEGORISED OFFERS ARE NOT SPECIAL OFFERS, HERE ──────────────────────
 *
 * {@see SpecialOffer::isSpecialOffer()} counts an offer with NO category as one,
 * because the public listing shows it. This trait does not: the brief says the
 * checkbox is shown "only when the Bonus category is Special Offers", which is a
 * statement about what the dropdown holds. An offer left uncategorised therefore
 * carries no free-spin data, and a subscriber from its page is targeted as
 * somebody without a free-spin subscription.
 */
trait ValidatesFreeSpinOffer
{
    /**
     * The two field rules. Merged into the request's own `rules()`.
     *
     * `free_spins_type_id` is `nullable` AND conditionally required: by the time
     * the rules run, prepareForValidation() has already nulled it wherever it
     * does not belong, so "required when the box is ticked" is the only
     * condition left to express.
     *
     * @return array<string, mixed>
     */
    protected function freeSpinRules(): array
    {
        return [
            'is_free_spin_offer' => ['sometimes', 'boolean'],
            'free_spins_type_id' => [
                'nullable',
                'integer',
                Rule::exists('free_spins_types', 'id'),
                Rule::requiredIf(fn (): bool => $this->boolean('is_free_spin_offer')),
            ],
        ];
    }

    /** @return array<string, string> */
    protected function freeSpinMessages(): array
    {
        return [
            'free_spins_type_id.required' => 'Pick which free spins this offer gives, or untick "Is Free Spin Offer".',
            'free_spins_type_id.exists'   => 'That free spins type no longer exists. Pick another one.',
        ];
    }

    /**
     * Clear the pair wherever it does not belong, BEFORE the rules see it.
     *
     * @param  SpecialOffer|null  $offer  the row being edited, or null on create
     */
    protected function normaliseFreeSpinInput(?SpecialOffer $offer = null): void
    {
        /*
         * The category the offer will HAVE after this request, which is not
         * necessarily the one in the payload.
         *
         * An update may omit `bonus_category_id` entirely — a partial save from
         * another screen, or an API client sending one field — and then the
         * effective category is the one already on the row. Reading only the
         * payload would treat every such request as "uncategorised" and wipe a
         * perfectly good free-spin type off an offer nobody recategorised.
         */
        $categoryId = $this->has('bonus_category_id')
            ? ($this->input('bonus_category_id') === null ? null : (int) $this->input('bonus_category_id'))
            : ($offer?->bonus_category_id === null ? null : (int) $offer->bonus_category_id);

        if (! $this->isFreeSpinCategory($categoryId)) {
            /*
             * Not a Special Offers offer, so neither field means anything.
             * Both are written EXPLICITLY rather than removed from the payload:
             * on an update, an absent key leaves the old value on the row, and
             * the whole point here is to clear what recategorising left behind.
             */
            $this->merge([
                'is_free_spin_offer' => false,
                'free_spins_type_id' => null,
            ]);

            return;
        }

        /*
         * In the right category. Whether the box is ticked is the payload's
         * answer when it gives one, and the row's existing state when it does
         * not — same reasoning as the category above.
         */
        $isFreeSpin = $this->has('is_free_spin_offer')
            ? $this->boolean('is_free_spin_offer')
            : (bool) ($offer?->is_free_spin_offer ?? false);

        if (! $isFreeSpin) {
            $this->merge([
                'is_free_spin_offer' => false,
                'free_spins_type_id' => null,
            ]);

            return;
        }

        // Ticked. Normalise the flag to a real boolean so the `requiredIf`
        // closure and what gets stored agree.
        $this->merge(['is_free_spin_offer' => true]);

        /*
         * And carry the EXISTING type through when the payload does not mention
         * it — the third place the same "payload, else row" rule applies.
         *
         * Without this, a partial update that touches only the title would
         * resolve the flag to true from the row, find no type in the payload and
         * 422 on `required_if` — refusing to rename an offer because of a field
         * the request never claimed to be changing. Found by
         * test_a_partial_update_does_not_wipe_the_pair on 2026-12-28.
         *
         * `has()`, not `filled()`: an EXPLICIT null is an editor clearing the
         * select, and must reach the rules as the 422 it is. Only an absent key
         * inherits.
         */
        if (! $this->has('free_spins_type_id') && $offer?->free_spins_type_id !== null) {
            $this->merge(['free_spins_type_id' => (int) $offer->free_spins_type_id]);
        }
    }

    /**
     * Is this the Special Offers category?
     *
     * By SLUG, never by display name — an operator may rename the category at
     * any time, and a check on "Special Offers" the string would silently stop
     * matching the row it was about. {@see SpecialOffer::SPECIAL_OFFERS_SLUG} is
     * the one definition, shared with the public listing.
     *
     * A null id is not it (see the trait docblock), and so is an id naming no
     * category at all — the `exists` rule will reject that separately, and
     * meanwhile treating it as "not a special offer" keeps this method from
     * having an opinion about a category that does not exist.
     */
    private function isFreeSpinCategory(?int $categoryId): bool
    {
        if ($categoryId === null) {
            return false;
        }

        return BonusCategory::query()
            ->whereKey($categoryId)
            ->where('slug', SpecialOffer::SPECIAL_OFFERS_SLUG)
            ->exists();
    }
}
