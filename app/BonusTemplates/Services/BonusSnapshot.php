<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\Models\Casino;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Freezes a CASINO's bonus onto a template, and turns it into placeholders.
 *
 * ── Why a casino and not one of its offers ──────────────────────────────────
 *
 * A campaign is about a brand and the headline bonus it advertises — the
 * `casinos.bonuses` field, "60% + 260 FS" — not one row of its offer list.
 * Choosing between "Daily Cashback" and "Crypto Weekend Reload" before
 * writing a word was a decision the builder invented. Every casino carries
 * exactly one of these lines, so the picker lists casinos.
 *
 * The `{{bonus_*}}` names did not change, so copy already written against
 * them keeps working: `{{bonus_title}}` is the casino's name, `{{bonus_amount}}`
 * its bonus line, with `{{casino_name}}` and `{{casino_bonus}}` as aliases for
 * copy written from here on. The offer-only fields — code, wagering, min
 * deposit, max cashout, expiry, terms — have no casino equivalent and resolve
 * to EMPTY, which is the rule this class already applied to a field an offer
 * did not carry.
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
     * Where each snapshot field comes from on a casino.
     *
     * Six of {@see FIELDS} are absent on purpose — `bonus_code`,
     * `wagering_requirement`, `min_deposit`, `max_cashout`, `expires_at` and
     * `terms_url` are terms of ONE offer, and a casino's headline bonus has
     * none. They stay in the snapshot as empty strings, so a template written
     * against `{{bonus_code}}` renders a blank instead of leaking the
     * placeholder into an inbox.
     *
     * @var array<string, string>
     */
    private const array FROM_CASINO = [
        'title'         => 'name',
        'bonuses'       => 'bonuses',
        'affiliate_url' => 'affiliate_url',
        'description'   => 'description',
        'image_path'    => 'image_path',
        'banner_image'  => 'banner_image',
    ];

    /**
     * Casinos the builder may choose from: the ACTIVE ones.
     *
     * No attachment filter. A campaign's branding site and its recipients are
     * two different things here, so a casino not attached to the branding site
     * is still one this network can advertise — refusing it would be the
     * builder deciding something nobody asked it to.
     *
     * @param  Builder<Casino>  $query
     * @return Builder<Casino>
     */
    public static function selectable(Builder $query): Builder
    {
        return $query->where('casinos.active', true);
    }

    /**
     * Freeze an offer. Every key in {@see FIELDS} is present, as a string,
     * possibly empty — so a consumer never has to distinguish "absent" from
     * "blank", and a field added to `special_offers` later cannot change the
     * shape of a snapshot taken today.
     *
     * `$brandingSiteId` is the campaign's branding site, and it is what
     * decides the offer link — see {@see linkFor()}.
     *
     * @return array<string, string>
     */
    public static function take(?Casino $casino, ?int $brandingSiteId = null): array
    {
        $snapshot = [];

        foreach (self::FIELDS as $field) {
            $column = self::FROM_CASINO[$field] ?? null;
            $value = $column === null ? null : $casino?->{$column};

            $snapshot[$field] = $value === null ? '' : trim((string) $value);
        }

        if ($casino !== null) {
            $snapshot['affiliate_url'] = self::linkFor($casino, $brandingSiteId);
        }

        return $snapshot;
    }

    /**
     * Re-resolve ONLY the offer link on a snapshot that is otherwise frozen.
     *
     * For the one case that moves it without touching the bonus: changing a
     * campaign's branding site. The link belongs to the brand, so leaving it
     * alone would send one brand's email with another brand's affiliate URL —
     * while re-taking the whole snapshot would quietly pull in offer edits the
     * freeze exists to keep out.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, string>
     */
    public static function relink(array $snapshot, ?Casino $casino, ?int $brandingSiteId): array
    {
        $out = [];

        foreach (self::FIELDS as $field) {
            $out[$field] = trim((string) ($snapshot[$field] ?? ''));
        }

        if ($casino !== null) {
            $out['affiliate_url'] = self::linkFor($casino, $brandingSiteId);
        }

        return $out;
    }

    /**
     * Where `{{bonus_url}}` points: the casino, resolved for this brand.
     *
     * The same order a public page uses — this brand's `casino_site`
     * override, so the email is attributed like the rest of the brand, then
     * the casino's own `affiliate_url`. It used to have a third step, the
     * OFFER's own URL, and dropping it is the point of this change: that
     * column is a per-offer landing page holding whatever the offer was
     * imported with, and in the row that prompted all of this it was a review
     * page on a third-party site, so a BitStarz bonus mailed a link that was
     * not BitStarz.
     */
    public static function linkFor(Casino $casino, ?int $brandingSiteId): string
    {
        $override = $brandingSiteId === null ? null : self::brandOverride($casino, $brandingSiteId);

        return $override ?? trim((string) $casino->affiliate_url);
    }

    /**
     * One brand's affiliate URL for a casino, or null when it has none.
     *
     * Read from the loaded relation when the caller eager-loaded it — the
     * campaign listing does, because it re-takes a snapshot per row to decide
     * the "offer has changed" badge, and a query per row would be an N+1 on a
     * screen that shows fifty.
     */
    private static function brandOverride(Casino $casino, int $brandingSiteId): ?string
    {
        $url = $casino->relationLoaded('sites')
            ? $casino->sites->firstWhere('id', $brandingSiteId)?->pivot?->affiliate_url
            : DB::table('casino_site')
                ->where('casino_id', $casino->id)
                ->where('site_id', $brandingSiteId)
                ->value('affiliate_url');

        $url = trim((string) ($url ?? ''));

        return $url === '' ? null : $url;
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

        /*
         * Aliases for the two fields a CASINO actually carries, so copy
         * written from here on can say what it means. The `{{bonus_*}}` names
         * above stay for every template already written against them.
         */
        $out['casino_name'] = $out['bonus_title'];
        $out['casino_bonus'] = $out['bonus_bonuses'];

        return $out;
    }
}
