<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The targeting rules, shared by both promotion sections.
 *
 * Bonus templates and the post-verification promotion are edited by two
 * unrelated Form Requests in two namespaces, and ONE selector picks between the
 * templates they produce. So the states they may produce have to be the same
 * states, or the selector would meet shapes it has no rule for.
 *
 * ── THE TWO EXCLUSIVE PAIRS ────────────────────────────────────────────────
 *
 *   COUNTRY     `default_country` XOR a non-empty country list
 *   FREE SPINS  while `for_free_spin_offer` is on:
 *               `all_free_spins_types` XOR `free_spins_type_id`
 *
 * XOR, not "at least one" and not "at most one", and both halves of that matter:
 *
 *   NEITHER is a template that can never match anybody. It looks active on the
 *   list screen and quietly does nothing, which is the single hardest kind of
 *   campaign failure to notice — the symptom is an absence.
 *
 *   BOTH is a template matched at two different tiers. The selector is
 *   deterministic, so it would not misfire; it would simply mean the operator's
 *   stated country list is ignored half the time, with nothing saying so.
 *
 * ── WHY THESE ARE 422s AND NOT SILENT CORRECTIONS ──────────────────────────
 *
 * Unlike the offer form's free-spin pair — which CLEARS a leftover rather than
 * refusing it — every state here is something the editor can see on screen and
 * meant to set. There is no "stale tab" story: the country list and the Default
 * switch are two controls in one panel, and a request arriving with both is a
 * client that has decided something incoherent, not one that forgot to update.
 *
 * The one exception is the cleanup in {@see self::normaliseTargetingInput()},
 * which zeroes the free-spin fields when the feature is OFF. That IS a leftover
 * — the fields are hidden then — and clearing it is what stops a template
 * carrying a type it does not use.
 */
trait ValidatesPromotionTargeting
{
    /**
     * @param  string  $presence  'required' on create, 'sometimes' on update —
     *                            the same switch the host request uses for its
     *                            own fields.
     * @return array<string, mixed>
     */
    protected function targetingRules(string $presence = 'sometimes'): array
    {
        return [
            /*
             * `sometimes` even on a CREATE, deliberately, and not the host
             * request's presence switch.
             *
             * The column defaults to true, so a create that says nothing about
             * targeting produces a Default-country campaign — which is exactly
             * what every campaign was before targeting existed. Making it
             * required would turn every API client, seeder and existing test
             * that creates a template into a 422 over a field that has a
             * perfectly good default, and would buy nothing: the XOR check
             * below already refuses the only incoherent combinations.
             *
             * $presence is accepted and used by the fields that genuinely have
             * no sensible default.
             */
            'default_country' => ['sometimes', 'boolean'],

            /*
             * The countries this template names, as ids from the `countries`
             * grid — which carries the `europe` and `worldwide` pseudo-rows
             * beside the real places, so both are ordinary values here and each
             * is a tier of its own in the selector.
             *
             * `present` rather than `required` when sent: an EMPTY array is a
             * meaningful value (it is what a Default-country template posts),
             * and `required` rejects an empty array.
             */
            'country_ids'   => ['sometimes', 'array', 'max:300'],
            'country_ids.*' => ['integer', Rule::exists('countries', 'id')],

            'for_free_spin_offer'  => ['sometimes', 'boolean'],
            'all_free_spins_types' => ['sometimes', 'boolean'],
            'free_spins_type_id'   => ['nullable', 'integer', Rule::exists('free_spins_types', 'id')],
        ];
    }

    /**
     * Clear what the hidden half of the form cannot have meant.
     *
     * Runs in prepareForValidation(), so the cross-field checks below see a
     * payload with no leftovers in it. Only ONE thing is cleaned, and only in
     * one direction: with `for_free_spin_offer` off, neither free-spin field is
     * on screen, so a type or an "all types" flag arriving with it is a value
     * the editor could not have set and must not be stored.
     *
     * The COUNTRY pair is deliberately NOT cleaned — both of its controls are
     * visible at once, so an incoherent payload there is a decision, and a 422
     * is the honest answer.
     */
    protected function normaliseTargetingInput(): void
    {
        if (! $this->has('for_free_spin_offer')) {
            return;
        }

        if (! $this->boolean('for_free_spin_offer')) {
            $this->merge([
                'for_free_spin_offer'  => false,
                'all_free_spins_types' => false,
                'free_spins_type_id'   => null,
            ]);
        }
    }

    /**
     * The two exclusive pairs, checked after the field rules have passed.
     *
     * Attached by the host request's withValidator(). Written as an after-hook
     * rather than as `required_without` / `prohibited_if` rules because each
     * condition spans two fields in both directions, and expressing XOR in
     * Laravel's rule strings takes four rules that then report the same mistake
     * twice under two different field names.
     *
     * ── WHAT "EFFECTIVE" MEANS HERE ────────────────────────────────────────
     *
     * An update may omit a field, and then the value that will be stored is the
     * one already on the row. So the check reads the payload where it has one
     * and the record otherwise — the same rule the offer form's free-spin
     * cleanup follows. Without it, saving a template's subject line alone would
     * be judged against "no countries, not default" and refused.
     *
     * @param  array{default_country?: bool, country_ids?: list<int>, for_free_spin_offer?: bool, all_free_spins_types?: bool, free_spins_type_id?: int|null}  $current
     *         the record's stored targeting; on a CREATE, the column defaults —
     *         see {@see self::createDefaults()}. Never [], or a create that
     *         mentions no targeting would be judged against "not default, no
     *         countries" and refused.
     */
    /**
     * What the database would store for a campaign that states no targeting.
     *
     * The column defaults, in one place, so the create path and the migration
     * cannot drift: default country, no free-spin targeting. A campaign created
     * this way behaves exactly as every campaign did before targeting existed.
     *
     * @return array<string, mixed>
     */
    protected function targetingCreateDefaults(): array
    {
        return [
            'default_country'      => true,
            'country_ids'          => [],
            'for_free_spin_offer'  => false,
            'all_free_spins_types' => false,
            'free_spins_type_id'   => null,
        ];
    }

    protected function validateTargeting(Validator $validator, array $current = []): void
    {
        $current = [...$this->targetingCreateDefaults(), ...$current];

        $isDefault = $this->has('default_country')
            ? $this->boolean('default_country')
            : (bool) ($current['default_country'] ?? false);

        /*
         * The country list this request will LEAVE BEHIND, which is not always
         * the one stored.
         *
         * A request that explicitly switches Default country ON is about to
         * have its country list cleared by the controller — that is what
         * syncTargetCountries() does, and it has to, or a sequence of
         * individually valid saves could park the row in the state this check
         * refuses. So the stored list is consulted only when this request is NOT
         * switching Default on.
         *
         * Without that, switching a country campaign back to Default by posting
         * `default_country: true` alone was refused as "both at once" — a
         * refusal of a request whose outcome would have been perfectly coherent.
         * Found by test_switching_default_country_on_clears_the_country_list,
         * 2026-12-28.
         *
         * A request that sends BOTH `default_country: true` and a non-empty
         * list is still refused, and should be: that one is incoherent on its
         * face rather than merely under-specified.
         */
        $switchingToDefault = $this->has('default_country') && $this->boolean('default_country');

        $countryIds = match (true) {
            $this->has('country_ids') => array_values(array_filter(
                (array) $this->input('country_ids'),
                static fn ($id): bool => $id !== null,
            )),
            $switchingToDefault => [],
            default => (array) ($current['country_ids'] ?? []),
        };

        if ($isDefault && $countryIds !== []) {
            $validator->errors()->add(
                'default_country',
                'A campaign is either the default one or aimed at specific countries, not both. '
                . 'Clear the country list, or switch Default country off.',
            );
        }

        if (! $isDefault && $countryIds === []) {
            $validator->errors()->add(
                'country_ids',
                'Pick at least one country, or switch Default country on. '
                . 'A campaign with neither can never reach anybody.',
            );
        }

        $forFreeSpins = $this->has('for_free_spin_offer')
            ? $this->boolean('for_free_spin_offer')
            : (bool) ($current['for_free_spin_offer'] ?? false);

        if (! $forFreeSpins) {
            // Nothing more to check: normaliseTargetingInput() has already
            // cleared the pair, and a template that is not for free-spin
            // signups has no second choice to make.
            return;
        }

        $allTypes = $this->has('all_free_spins_types')
            ? $this->boolean('all_free_spins_types')
            : (bool) ($current['all_free_spins_types'] ?? false);

        $typeId = $this->has('free_spins_type_id')
            ? $this->input('free_spins_type_id')
            : ($current['free_spins_type_id'] ?? null);

        if ($allTypes && $typeId !== null) {
            $validator->errors()->add(
                'free_spins_type_id',
                'Aim this campaign at one free spins type or at all of them, not both.',
            );
        }

        if (! $allTypes && $typeId === null) {
            $validator->errors()->add(
                'free_spins_type_id',
                'Pick which free spins this campaign is for, or choose all free spins types.',
            );
        }
    }
}
