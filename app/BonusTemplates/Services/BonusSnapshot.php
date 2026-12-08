<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\Models\SpecialOffer;
use Illuminate\Database\Eloquent\Builder;

/**
 * Freezes a bonus's fields onto a template, and turns them into placeholders.
 *
 * ── Why a snapshot ──────────────────────────────────────────────────────────
 *
 * An operator editing the offer a month later must not rewrite copy that has
 * already gone out, nor silently change what the rest of the list is about to
 * receive. The editor's "Refresh from bonus" button is the deliberate way to
 * take the new values.
 *
 * ── EMPTY MEANS EMPTY ───────────────────────────────────────────────────────
 *
 * A field the bonus does not carry renders as an empty string. No "N/A", no
 * "—", no invented default: the brief is explicit that a missing value is
 * left blank for a person to fill in, and a placeholder that quietly
 * substitutes filler text is how "Min deposit: TBC" reaches a real inbox.
 */
final class BonusSnapshot
{
    /**
     * The fields taken, in the order they read in the editor.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'title',
        'bonuses',
        'bonus_code',
        'wagering_requirement',
        'min_deposit',
        'max_cashout',
        'expires_at',
        'terms_url',
        'affiliate_url',
        'description',
        'image_path',
        'banner_image',
    ];

    /**
     * Bonuses the builder may choose from: everything EXCEPT special offers.
     *
     * THE SUBTLETY. `SpecialOffer::isSpecialOffer()` counts an UNCATEGORISED
     * offer as a special offer — deliberately, and the admin's own helper text
     * promises it. So excluding special offers is not
     * `where('slug', '!=', 'special-offers')`; that leaves every uncategorised
     * offer in the list. This is the exact inverse of
     * `SpecialOffer::scopeSpecialOffers()`: it must have a category, and that
     * category must not be the special-offers one.
     *
     * @param  Builder<SpecialOffer>  $query
     * @return Builder<SpecialOffer>
     */
    public static function selectable(Builder $query): Builder
    {
        return $query
            ->whereNotNull('special_offers.bonus_category_id')
            ->whereHas('bonusCategory', static fn (Builder $c): Builder => $c->where(
                'bonus_categories.slug',
                '!=',
                SpecialOffer::SPECIAL_OFFERS_SLUG,
            ));
    }

    /**
     * Freeze an offer. Every key in {@see FIELDS} is present, as a string,
     * possibly empty — so a consumer never has to distinguish "absent" from
     * "blank", and a field added to `special_offers` later cannot change the
     * shape of a snapshot taken today.
     *
     * @return array<string, string>
     */
    public static function take(?SpecialOffer $bonus): array
    {
        $snapshot = [];

        foreach (self::FIELDS as $field) {
            $value = $bonus?->{$field};

            $snapshot[$field] = match (true) {
                $value === null   => '',
                $field === 'expires_at' => $bonus?->expires_at?->toDateString() ?? '',
                default           => trim((string) $value),
            };
        }

        return $snapshot;
    }

    /**
     * The snapshot as `{{bonus_*}}` placeholders.
     *
     * Always the full set, so a template written against `{{bonus_code}}`
     * renders an empty string rather than the raw placeholder when the offer
     * has no code. A leaked `{{bonus_code}}` in a live email is worse than a
     * blank.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, string>
     */
    public static function placeholders(?array $snapshot): array
    {
        $out = [];

        foreach (self::FIELDS as $field) {
            $out['bonus_' . $field] = trim((string) ($snapshot[$field] ?? ''));
        }

        /*
         * Aliases, for the names the prefix produces badly.
         *
         * `bonus_` + `bonus_code` is `bonus_bonus_code`, which nobody would
         * ever type — so `{{bonus_code}}` has to be an alias or it leaks into
         * the message as raw text. `bonus_` + `bonuses` is `bonus_bonuses`,
         * which is just as bad. Both were found by a test that asserted no
         * `{{` survives rendering.
         */
        $out['bonus_code'] = $out['bonus_bonus_code'];
        $out['bonus_amount'] = $out['bonus_bonuses'];
        $out['bonus_wagering'] = $out['bonus_wagering_requirement'];
        $out['bonus_url'] = $out['bonus_affiliate_url'];
        $out['bonus_expiry'] = $out['bonus_expires_at'];
        $out['bonus_terms'] = $out['bonus_terms_url'];

        return $out;
    }
}
