<?php

declare(strict_types=1);

namespace App\BonusTemplates\Models;

use App\Models\Concerns\TargetsPromotionRecipients;
use App\Models\Country;
use App\Models\Site;
use App\Models\Casino;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * One Bonus Template Builder campaign.
 *
 * BRANDING AND RECIPIENTS ARE SEPARATE, and that separation is the feature.
 * {@see site()} decides whose name is on the message; {@see recipientSiteIds()}
 * decides who receives it, and by default that is every site in the network.
 *
 * @property-read Site $site
 */
class BonusTemplate extends Model
{
    // WHO this campaign is aimed at — countries and free spins. Shared verbatim
    // with VerificationPromotionEmail, because one selector picks between them
    // and has to ask both the same questions.
    use TargetsPromotionRecipients;
    use SoftDeletes;

    public const string AUDIENCE_NEWSLETTER = 'newsletter';

    public const string AUDIENCE_USERS = 'users';

    /**
     * RETIRED — no longer offered, and still honoured where it is already set.
     *
     * Removed from the editor on 2026-12-28 at the owner's instruction: a
     * campaign is now written for ONE list, and somebody who wants both makes
     * two templates. The reason is targeting — a template carries countries and
     * a free-spin type, and the two lists answer those questions from different
     * columns, so one template covering both had to be a compromise between
     * them.
     *
     * The constant, {@see self::sendsToNewsletters()} and
     * {@see self::sendsToUsers()} all keep handling it, and so does the sweep.
     * A template already saved as `both` in production therefore keeps mailing
     * exactly who it was mailing — nothing stops, nothing doubles, and no
     * migration rewrites a live campaign's audience behind an operator's back.
     * It simply cannot be CHOSEN any more: {@see self::selectableAudiences()}
     * is what the form and the validation offer.
     */
    public const string AUDIENCE_BOTH = 'both';

    /** @var list<string> */
    public const array AUDIENCES = [self::AUDIENCE_NEWSLETTER, self::AUDIENCE_USERS, self::AUDIENCE_BOTH];

    /**
     * What an operator may CHOOSE, as opposed to what the table may CONTAIN.
     *
     * The two differ by exactly one value — see {@see self::AUDIENCE_BOTH}.
     * Validation is built from this list plus, for an edit, whatever the row
     * already holds; that grandfathering is what lets an existing `both`
     * campaign be renamed or recoloured without the save being refused over a
     * field nobody touched.
     *
     * @var list<string>
     */
    public const array SELECTABLE_AUDIENCES = [self::AUDIENCE_NEWSLETTER, self::AUDIENCE_USERS];

    /**
     * The values this particular record may be saved with.
     *
     * The selectable ones, plus its own current value when that is a retired
     * one. A NEW template (no audience yet) gets the selectable list alone.
     *
     * @return list<string>
     */
    public function selectableAudiences(): array
    {
        $current = (string) $this->audience;

        return $current !== '' && ! in_array($current, self::SELECTABLE_AUDIENCES, true)
            ? [...self::SELECTABLE_AUDIENCES, $current]
            : self::SELECTABLE_AUDIENCES;
    }

    public const string SCOPE_ALL = 'all_sites';

    public const string SCOPE_SELECTED = 'selected_sites';

    /** @var list<string> */
    public const array SCOPES = [self::SCOPE_ALL, self::SCOPE_SELECTED];

    /** A delay of 0 would race the verify email itself. */
    public const int MIN_DELAY_DAYS = 1;

    /**
     * ONE casino, advertised through the `{{bonus_*}}` placeholders — the
     * original shape, and the default for every campaign that existed before
     * {@see LAYOUT_MULTI} was added.
     */
    public const string LAYOUT_SINGLE = 'single';

    /**
     * SEVERAL casinos, as a list of rows under the copy — a logo, the lines of
     * terms an editor wrote, and a button, per casino.
     *
     * The schedule is identical: same brand, same audience, same delay after
     * verification, same once-ever claim. Only the middle of the message
     * differs, which is why this is a column and not a second feature.
     */
    public const string LAYOUT_MULTI = 'multi';

    /** @var list<string> */
    public const array LAYOUTS = [self::LAYOUT_SINGLE, self::LAYOUT_MULTI];

    /**
     * How many offers one message may carry, and how many lines each may have.
     *
     * Bounded because this is a 600px email, not a page: past a dozen offers
     * nobody scrolls, and past five lines the ticket is taller than the logo
     * beside it and the row stops reading as one thing.
     */
    public const int MAX_BONUS_ROWS = 12;

    public const int MAX_ROW_LINES = 5;

    /**
     * What a row's button says when neither the row nor the campaign names a
     * label.
     *
     * A button with no words is a dead control, so this one default IS
     * invented — and it is the only one in the feature. Everything else that
     * is missing renders as nothing at all.
     */
    public const string DEFAULT_ROW_BUTTON_TEXT = 'Play here';

    /**
     * The message blocks, in the order the email renders them.
     *
     * The same structure the post-verification promotion uses, and declared
     * once here because four places need the identical list: the Form
     * Request, the controller's column filter, the draft the preview renders
     * and the API Resource. An empty block is simply not rendered — but empty
     * is NOT the only way to hide one; see {@see OPTIONAL_BLOCKS}, which keeps
     * the text while switching the block off.
     *
     * Everything from `top_button_text` down was added for parity with the
     * after-verification promotion editor, which had all of it and this did
     * not. {@see \App\BonusTemplates\Services\BonusTemplateEmailService} reads
     * a null here as INHERIT from the branding site, never as empty.
     *
     * @var list<string>
     */
    public const array MESSAGE_FIELDS = [
        'subject',
        'preheader',
        'confirmation_text',
        'eyebrow_text',
        'heading',
        'intro_text',
        'hero_image_url',
        'hero_url',
        'top_button_text',
        'top_button_url',
        'cta_button_text',
        'cta_button_url',
        /*
         * The "See more" pair — the only button here that is NOT about the
         * offer, and the only one drawn by BOTH layouts. It points wherever
         * the operator sends it, and renders only when both halves are
         * filled: a "See more" falling back to the offer's own URL would be a
         * second button to the same page. See the migration.
         */
        'see_more_button_text',
        'see_more_button_url',
        /*
         * Its colours. NOT in COLOR_FIELDS: those fall through to the branding
         * site's promotion row, which has no "See more" button to fall through
         * to. Null here is the design default, never an inherited value — the
         * same arrangement `row_tile_color` has, and they are validated
         * together for that reason.
         *
         * `see_more_button_color` null means NO FILL (the outlined button the
         * feature shipped with), not "some default colour".
         */
        'see_more_button_color',
        'see_more_button_text_color',
        'highlight_text',
        'offer_terms',
        'secondary_text',
        'disclaimer_text',
        'responsible_notice_text',
        /*
         * The multi-casino layout's two presentation fields. Here rather than
         * beside `bonus_rows` because these ARE message copy and chrome — the
         * rows themselves are frozen content and are written like
         * `bonus_snapshot`, never filled from a form.
         *
         * Harmless under the single layout, which draws neither.
         */
        'row_button_text',
        'row_tile_color',
        // Footer
        'footer_tagline',
        'footer_links',
        'affiliate_disclosure_text',
        'reason_text',
        'age_disclaimer_text',
        'postal_address',
        'contact_email',
        'email_preferences_label',
        'email_preferences_url',
        'copyright_text',
        'unsubscribe_label',
        // Typography
        'intro_text_font_size',
        'button_text_font_size',
        // Palette + the optional intro panel
        ...self::COLOR_FIELDS,
        'intro_text_background_color',
        // Which optional blocks are switched off
        'hidden_blocks',
    ];

    /** Blocks that honour the house `**bold**` syntax when rendered. */
    public const array RICH_FIELDS = [
        'intro_text',
        'secondary_text',
        'disclaimer_text',
        'responsible_notice_text',
        'footer_tagline',
        'affiliate_disclosure_text',
    ];

    /**
     * The palette, one entry per painted surface.
     *
     * `header_color` is deliberately ABSENT: this template has no header band
     * (see the Blade), so a picker for it would paint nothing — which reads as
     * a broken control rather than as a design decision.
     *
     * Deliberately the SAME KEYS as `SitePromotionEmail::COLOR_DEFAULTS`, which
     * is what makes inheritance a plain array lookup rather than a mapping
     * table: a null column here is filled from the branding row's column of the
     * same name, and only then from that feature's own default. No defaults are
     * repeated in this file — there is one set of them, and it belongs to the
     * feature that owns the design.
     *
     * @var list<string>
     */
    public const array COLOR_FIELDS = [
        'background_color',
        'body_background_color',
        'heading_color',
        'text_color',
        'secondary_text_color',
        'muted_text_color',
        'button_color',
        'accent_color',
        'footer_background_color',
        'footer_text_color',
        'footer_link_color',
    ];

    /**
     * Every block an operator may switch off while keeping its text.
     *
     * THE ONE PLACE a block is declared optional, mirroring
     * {@see \App\Models\VerificationPromotionEmail::OPTIONAL_BLOCKS}. Hiding
     * writes the field's NAME into `hidden_blocks`; the column keeps its copy,
     * so restoring a block is a toggle and never a retype.
     *
     * The opt-out link is absent on purpose and must stay absent: this is
     * marketing mail, and whether the reader can leave is not a layout choice.
     *
     * @var list<string>
     */
    public const array OPTIONAL_BLOCKS = [
        'preheader',
        'confirmation_text',
        'eyebrow_text',
        'heading',
        'intro_text',
        'hero_image_url',
        'hero_url',
        'top_button_text',
        'top_button_url',
        'highlight_text',
        'offer_terms',
        'cta_button_text',
        'cta_button_url',
        'see_more_button_text',
        'see_more_button_url',
        'secondary_text',
        'disclaimer_text',
        'responsible_notice_text',
        'footer_tagline',
        'footer_links',
        'affiliate_disclosure_text',
        'reason_text',
        'age_disclaimer_text',
        'postal_address',
        'contact_email',
        'email_preferences_label',
        'email_preferences_url',
        'copyright_text',
    ];

    /**
     * Intro paragraph sizing, in px — the same range the after-verification
     * promotion uses, read by the Form Request, the renderer's fallback and the
     * admin's number input alike.
     */
    public const int INTRO_TEXT_DEFAULT_SIZE = 16;

    public const int INTRO_TEXT_MIN_SIZE = 12;

    public const int INTRO_TEXT_MAX_SIZE = 32;

    /** Button label sizing, in px. One value for every button in the message. */
    public const int BUTTON_TEXT_DEFAULT_SIZE = 16;

    public const int BUTTON_TEXT_MIN_SIZE = 12;

    public const int BUTTON_TEXT_MAX_SIZE = 24;

    /** The ticket is a row of columns in a 600px email, not a table. */
    public const int MAX_FOOTER_LINKS = 6;

    /** The ticket is a row of columns in a 600px email, not a table. */
    public const int MAX_OFFER_TERMS = 6;

    protected $fillable = [
        'name',
        // Which middle the renderer draws. Not a message block: it decides the
        // VIEW, and the editor picks it once when the campaign is created.
        'layout',
        'site_id',
        'casino_id',
        'bonus_snapshot',
        /*
         * The offer list of a `multi` campaign — frozen, exactly like
         * `bonus_snapshot` beside it, and written only by
         * {@see \App\BonusTemplates\Services\BonusRows::resolve()}. The
         * controller's own column whitelist does not carry it, so a request
         * cannot post rows straight into the row.
         */
        'bonus_rows',
        'from_name',
        'from_email',
        // Every editable block, typography value, colour and the hidden-block
        // list — ONE list, so a field added above is fillable here with no
        // second edit. `fill()` silently discards anything not named, and that
        // is exactly how a new block reaches the preview and never the row.
        ...self::MESSAGE_FIELDS,
        'audience',
        'recipient_scope',
        'delay_days',
        'include_existing',
        'is_active',
        'activated_at',
        /*
         * TARGETING. The countries themselves are a pivot and are synced by the
         * controller, not mass-assigned; these four are the columns beside it.
         *
         * `default_country` and the country list are mutually exclusive, and so
         * are `all_free_spins_types` and `free_spins_type_id` — the Form Request
         * enforces both pairs, because a template that is somehow neither can
         * never match anybody and one that is both would be matched twice at
         * different tiers.
         */
        'default_country',
        'for_free_spin_offer',
        'all_free_spins_types',
        'free_spins_type_id',
    ];

    protected function casts(): array
    {
        return [
            'bonus_snapshot'         => 'array',
            'bonus_rows'             => 'array',
            'offer_terms'            => 'array',
            'footer_links'           => 'array',
            'hidden_blocks'          => 'array',
            'delay_days'             => 'integer',
            // Nullable on purpose: null is "not set", which the renderer fills
            // from its own constant. Casting to integer would turn it into 0
            // and the two would stop being distinguishable.
            'intro_text_font_size'   => 'integer',
            'button_text_font_size'  => 'integer',
            'include_existing'       => 'boolean',
            'is_active'              => 'boolean',
            'default_country'        => 'boolean',
            'for_free_spin_offer'    => 'boolean',
            'all_free_spins_types'   => 'boolean',
            'free_spins_type_id'     => 'integer',
            'activated_at'           => 'datetime',
        ];
    }

    /**
     * Visibility flag per optional block, for the renderer.
     *
     * Everything not explicitly hidden is visible, which is what makes the new
     * column safe to deploy: a campaign written before it has no `hidden_blocks`
     * at all and therefore renders exactly as it did. The same default covers
     * the live preview, which builds an UNSAVED model where the attribute is
     * simply absent.
     *
     * Unknown keys in the stored list are ignored rather than trusted, so a name
     * left behind by a renamed field can never blank out a block that still
     * exists.
     *
     * @return array<string, bool>
     */
    public function visibleBlocks(): array
    {
        $hidden = array_flip(array_filter(
            (array) ($this->hidden_blocks ?? []),
            static fn (mixed $key): bool => is_string($key),
        ));

        $flags = [];

        foreach (self::OPTIONAL_BLOCKS as $block) {
            $flags[$block] = ! isset($hidden[$block]);
        }

        return $flags;
    }

    /**
     * Does this campaign carry a LIST of casinos rather than one?
     *
     * Read as "multi, or anything that is not multi" rather than against both
     * constants: a row written before the column existed has no layout at all,
     * and that row is a single-casino campaign.
     */
    public function isMulti(): bool
    {
        return $this->layout === self::LAYOUT_MULTI;
    }

    /**
     * The offer rows, as stored — always a list, each entry an array.
     *
     * Guarded rather than trusted: the column is JSON, and a hand-edited row
     * that is a string or a number must not reach the renderer as one.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        if (! $this->isMulti()) {
            return [];
        }

        return array_values(array_filter(
            (array) ($this->bonus_rows ?? []),
            static fn (mixed $row): bool => is_array($row),
        ));
    }

    /**
     * {@see TargetsPromotionRecipients::overlapCandidates()} for this section.
     *
     * Same delay, both switched on, not me — and two more this section has that
     * the post-verification one does not:
     *
     *   AUDIENCE, because a newsletter campaign and a members campaign reach
     *   two different populations and can carry identical targeting without
     *   either getting in the other's way.
     *
     *   RECIPIENT SCOPE, for the same reason: `all_sites` and `selected_sites`
     *   are different audiences even when everything else matches. The
     *   SELECTED SITES themselves are deliberately NOT compared — two
     *   campaigns scoped to overlapping-but-unequal site lists are a genuine
     *   overlap for the sites they share, and warning only on an exact match
     *   would miss it. Comparing scope alone over-warns slightly, which is the
     *   right direction for a warning.
     */
    public function overlapCandidates(): \Illuminate\Database\Eloquent\Builder
    {
        return static::query()
            ->where('is_active', true)
            ->where('delay_days', $this->delay_days)
            ->where('audience', $this->audience)
            ->where('recipient_scope', $this->recipient_scope)
            ->whereKeyNot($this->getKey())
            ->orderBy('id');
    }

    /**
     * {@see TargetsPromotionRecipients::countries()} for this section.
     *
     * The pivot table is named conventionally here — `bonus_template_country` —
     * unlike its post-verification twin, whose conventional name would overflow
     * MySQL's 64-character identifier limit. Stated explicitly all the same, so
     * the two relations read identically and neither depends on a convention
     * the other cannot follow.
     */
    public function countries(): BelongsToMany
    {
        return $this->belongsToMany(Country::class, 'bonus_template_country')
            // Ordered, so the admin lists them the way the Countries grid does
            // and two templates with the same set render identically.
            ->orderBy('countries.position')
            ->orderBy('countries.name');
    }

    /** The BRANDING site — from name, from address, links, footer. Not recipients. */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** The casino this campaign advertises, and whose bonus line it carries. */
    public function casino(): BelongsTo
    {
        return $this->belongsTo(Casino::class);
    }

    /** Only consulted while `recipient_scope` is `selected_sites`. */
    public function recipientSites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'bonus_template_recipient_sites')->withTimestamps();
    }

    public function sends(): HasMany
    {
        return $this->hasMany(BonusTemplateSend::class);
    }

    /*
     * Three constrained copies of {@see sends()}, for `withCount`.
     *
     * The list screen needs sent / failed / queued per template. As relations
     * they are three subqueries on ONE listing query; as accessors they would
     * be three queries per row, which is the N+1 the convention warns about and
     * is invisible until the operator has a dozen campaigns.
     */
    public function sentSends(): HasMany
    {
        return $this->sends()->where('status', BonusTemplateSend::STATUS_SENT);
    }

    public function failedSends(): HasMany
    {
        return $this->sends()->where('status', BonusTemplateSend::STATUS_FAILED);
    }

    public function queuedSends(): HasMany
    {
        return $this->sends()->where('status', BonusTemplateSend::STATUS_QUEUED);
    }

    /**
     * Everything that stops this template being switched on, as reasons.
     *
     * An empty list means it is ready. Returned as prose rather than a boolean
     * because "cannot activate" with no reason is the kind of dead end that
     * makes an operator email support — and each of these is one field away
     * from fixed.
     *
     * @return list<string>
     */
    public function activationBlockers(): array
    {
        $blockers = [];

        foreach (['subject' => 'a subject', 'from_name' => 'a from name', 'from_email' => 'a from address'] as $field => $label) {
            if (trim((string) $this->{$field}) === '') {
                $blockers[] = 'It needs ' . $label . '.';
            }
        }

        // Something to say. Either block alone is a message — a heading over a
        // banner and a ticket is a perfectly good offer email — but a campaign
        // with neither would send chrome around nothing.
        if (trim((string) $this->heading) === '' && trim((string) $this->intro_text) === '') {
            $blockers[] = 'It needs a heading or some intro text.';
        }

        if ($this->site === null) {
            $blockers[] = 'Its branding site no longer exists.';
        }

        /*
         * A multi-casino campaign with no offers in it.
         *
         * This one IS a blocker where a missing bonus is not: the single
         * layout still renders a heading, a banner and a ticket with empty
         * placeholders, but the whole middle of this layout is the list — an
         * empty list is chrome wrapped around nothing, and nobody would see
         * that in the campaign list until the first send went out.
         */
        if ($this->isMulti() && $this->rows() === []) {
            $blockers[] = 'It is a multi-bonus campaign but has no offers in it yet.';
        }

        /*
         * A missing bonus is NOT a blocker. Every `{{bonus_*}}` placeholder
         * resolves to an empty string, so a template whose offer was deleted
         * still renders — and a campaign mid-flight must not be stopped from
         * resuming because the offer was tidied up behind it. The editor warns
         * instead.
         */
        if ($this->recipient_scope === self::SCOPE_SELECTED && $this->recipientSites()->doesntExist()) {
            $blockers[] = 'Its scope is “selected sites” but no sites are selected, so it would reach nobody.';
        }

        return $blockers;
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The sites whose audiences this template reaches, or NULL for "every site,
     * including ones registered after this template was written".
     *
     * Null rather than a snapshot of today's site ids on purpose: `all_sites`
     * has to keep meaning all sites as the network grows, which it cannot do
     * if the list is resolved once and stored.
     *
     * READS THE EAGER-LOADED RELATION when there is one, and that is not a
     * micro-optimisation: the sweep asks this question once per candidate
     * campaign per person, so a fresh pivot query here is a batch of 500 people
     * against four campaigns turning into 2,000 queries in a scheduled command.
     * `relationLoaded()` rather than `loadMissing()` — loading it lazily would
     * be the same N+1 wearing a different name, and outside production the
     * platform logs a lazy load as a warning precisely so it is noticed.
     *
     * @return list<int>|null
     */
    public function recipientSiteIds(): ?array
    {
        if ($this->recipient_scope !== self::SCOPE_SELECTED) {
            return null;
        }

        if ($this->relationLoaded('recipientSites')) {
            return $this->recipientSites
                ->map(static fn (Site $site): int => (int) $site->id)
                ->values()
                ->all();
        }

        return $this->recipientSites()->pluck('sites.id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function sendsToNewsletters(): bool
    {
        return in_array($this->audience, [self::AUDIENCE_NEWSLETTER, self::AUDIENCE_BOTH], true);
    }

    public function sendsToUsers(): bool
    {
        return in_array($this->audience, [self::AUDIENCE_USERS, self::AUDIENCE_BOTH], true);
    }

    /**
     * When a recipient anchored at `$anchor` becomes due.
     *
     * `addDays()` and not `addHours($days * 24)`: the brief asks for the TIME
     * OF DAY to be preserved, and across a DST boundary those two differ by an
     * hour. Timestamps are stored and compared in UTC, where they agree — but
     * the intent is "same clock time, N days later", so the calendar method is
     * the one that stays correct if that ever changes.
     */
    public function dueAtFor(CarbonInterface|Carbon $anchor): Carbon
    {
        return Carbon::parse($anchor)->addDays(max(self::MIN_DELAY_DAYS, (int) $this->delay_days));
    }

    /**
     * The earliest due time this template will act on, or null for "any".
     *
     * THE BACKFILL LINE. With `include_existing` off, a recipient whose due
     * time already passed before the template was switched on is skipped — so
     * activating a campaign mails the people who become due from now on, not
     * the entire history of the list in one minute.
     *
     * A template with no `activated_at` (never activated, or activated before
     * this column was written) has no floor and behaves as backfill-on. That
     * cannot happen through {@see activate()}, which always stamps it.
     */
    public function eligibilityFloor(): ?Carbon
    {
        if ($this->include_existing) {
            return null;
        }

        return $this->activated_at;
    }

    /**
     * Switch the campaign on and re-stamp the backfill line.
     *
     * Re-stamped on EVERY activation, not only the first: pausing is a
     * deliberate act, and resuming should not drag in everybody who became due
     * while the template was off.
     */
    public function activate(): void
    {
        $this->forceFill(['is_active' => true, 'activated_at' => Carbon::now()])->save();
    }

    public function pause(): void
    {
        $this->forceFill(['is_active' => false])->save();
    }
}
