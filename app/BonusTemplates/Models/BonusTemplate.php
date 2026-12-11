<?php

declare(strict_types=1);

namespace App\BonusTemplates\Models;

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
    use SoftDeletes;

    public const string AUDIENCE_NEWSLETTER = 'newsletter';

    public const string AUDIENCE_USERS = 'users';

    public const string AUDIENCE_BOTH = 'both';

    /** @var list<string> */
    public const array AUDIENCES = [self::AUDIENCE_NEWSLETTER, self::AUDIENCE_USERS, self::AUDIENCE_BOTH];

    public const string SCOPE_ALL = 'all_sites';

    public const string SCOPE_SELECTED = 'selected_sites';

    /** @var list<string> */
    public const array SCOPES = [self::SCOPE_ALL, self::SCOPE_SELECTED];

    /** A delay of 0 would race the verify email itself. */
    public const int MIN_DELAY_DAYS = 1;

    /**
     * The message blocks, in the order the email renders them.
     *
     * The same structure the post-verification promotion uses, and declared
     * once here because four places need the identical list: the Form
     * Request, the controller's column filter, the draft the preview renders
     * and the API Resource. An empty block is simply not rendered — there is
     * no separate "hidden" flag to keep in step with the text.
     *
     * @var list<string>
     */
    public const array MESSAGE_FIELDS = [
        'subject',
        'preheader',
        'eyebrow_text',
        'heading',
        'intro_text',
        'hero_image_url',
        'hero_url',
        'cta_button_text',
        'cta_button_url',
        'highlight_text',
        'offer_terms',
        'secondary_text',
    ];

    /** Blocks that honour the house `**bold**` syntax when rendered. */
    public const array RICH_FIELDS = ['intro_text', 'secondary_text'];

    /** The ticket is a row of columns in a 600px email, not a table. */
    public const int MAX_OFFER_TERMS = 6;

    protected $fillable = [
        'name',
        'site_id',
        'casino_id',
        'bonus_snapshot',
        'subject',
        'preheader',
        'from_name',
        'from_email',
        'eyebrow_text',
        'heading',
        'intro_text',
        'hero_image_url',
        'hero_url',
        'cta_button_text',
        'cta_button_url',
        'highlight_text',
        'offer_terms',
        'secondary_text',
        'audience',
        'recipient_scope',
        'delay_days',
        'include_existing',
        'is_active',
        'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'bonus_snapshot'   => 'array',
            'offer_terms'      => 'array',
            'delay_days'       => 'integer',
            'include_existing' => 'boolean',
            'is_active'        => 'boolean',
            'activated_at'     => 'datetime',
        ];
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
         * A missing bonus is NOT a blocker. Every `{{bonus_*}}` placeholder
         * resolves to an empty string, so a template whose offer was deleted
         * still renders — and a campaign mid-flight must not be stopped from
         * resuming because the offer was tidied up behind it. The editor warns
         * instead.
         */
        if ($this->recipient_scope === self::SCOPE_SELECTED && $this->recipientSites()->count() === 0) {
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
     * @return list<int>|null
     */
    public function recipientSiteIds(): ?array
    {
        if ($this->recipient_scope !== self::SCOPE_SELECTED) {
            return null;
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
