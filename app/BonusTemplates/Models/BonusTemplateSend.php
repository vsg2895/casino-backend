<?php

declare(strict_types=1);

namespace App\BonusTemplates\Models;

use App\Models\Site;
use App\Support\DayWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One address, one template: the claim, the log, and the opt-out credential.
 *
 * ── The claim ───────────────────────────────────────────────────────────────
 *
 * {@see claim()} INSERTS this row before the message is handed to a transport,
 * and `(bonus_template_id, email)` is unique. Winning the insert is what earns
 * the right to send. Every duplication route — two overlapping sweeps, a
 * re-queued job, a queue retry, several workers, the same person being both a
 * subscriber and a registered member — collapses onto that one constraint.
 *
 * A FAILED send keeps its row, marked `failed`. It is not deleted, so the
 * address is not silently handed back to the next sweep; the history screen
 * shows what went wrong and the operator decides. That differs from the
 * post-verification job, which releases its claim on failure — there the claim
 * lives on the subscriber row and releasing it is the only way to retry at
 * all, whereas here the queue's own retry re-enters {@see markSent()} on the
 * row this job already owns.
 */
class BonusTemplateSend extends Model
{
    public const string TYPE_NEWSLETTER = 'newsletter';

    public const string TYPE_USER = 'user';

    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_FAILED = 'failed';

    protected $fillable = [
        'bonus_template_id',
        'recipient_type',
        'recipient_id',
        'email',
        'branding_site_id',
        'source_site_id',
        'anchor_at',
        'due_at',
        'delay_days',
        'send_key',
        'status',
        'provider_message_id',
        'error',
        'sent_at',
    ];

    /**
     * The opt-out credential is a secret — never in any response or export.
     *
     * {@see \App\BonusTemplates\Http\Resources\BonusTemplateSendResource}
     * builds an explicit field list and so cannot leak it today; this is the
     * guard for the next thing that serialises a send row without one.
     */
    protected $hidden = ['unsubscribe_token'];

    protected function casts(): array
    {
        return [
            'anchor_at'  => 'datetime',
            'due_at'     => 'datetime',
            'delay_days' => 'integer',
            'sent_at'    => 'datetime',
        ];
    }

    /**
     * Addresses are compared normalised, everywhere.
     *
     * Done in a mutator rather than at each call site because the unique index
     * is what enforces once-only delivery: one caller writing " Ani@X.com "
     * where another writes "ani@x.com" would produce two rows that the index
     * considers different people, and the address would be mailed twice.
     */
    public function setEmailAttribute(mixed $value): void
    {
        $this->attributes['email'] = self::normalise((string) $value);
    }

    public static function normalise(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * THE IDEMPOTENCY KEY: one address, one delay, one email.
     *
     * Unique across the table, which is what makes the rule a constraint rather
     * than a convention. The campaign is deliberately NOT part of it — that is
     * the whole point. Several campaigns may compete for the same person at the
     * same delay, and exactly one of them may reach them; a key carrying the
     * campaign id would let a second one through the moment an operator paused
     * the first and activated another at the same delay.
     *
     * `sha1` rather than the raw pair because the pair is up to 255 characters
     * of address plus a number, and a unique index on that is both wide and
     * awkward to compare case-insensitively. The hash is computed over the
     * NORMALISED address, so it inherits the one definition of "the same
     * person" that {@see normalise()} gives everything else here.
     */
    public static function sendKeyFor(string $email, int $delayDays): string
    {
        return sha1(self::normalise($email) . ':' . $delayDays);
    }

    /**
     * Has this address already been mailed by this section at this delay?
     *
     * Reads `(email, delay_days)` rather than `send_key`, deliberately: rows
     * backfilled by the idempotency migration carry a key only where they were
     * the first row for their pair, so a duplicated piece of history has a NULL
     * key and would otherwise read as "never mailed". The pair is always there.
     */
    public static function alreadySentAtDelay(string $email, int $delayDays): bool
    {
        return static::query()
            ->where('email', self::normalise($email))
            ->where('delay_days', $delayDays)
            ->exists();
    }

    /**
     * Mint the opt-out credential on the way in.
     *
     * On `creating` rather than inside {@see claim()} so that EVERY path
     * produces one — the claim, a factory, a seeder, tinker. A send row with no
     * token can be mailed but never unsubscribed from, which is the one state
     * that must not exist.
     *
     * Not in `$fillable`: this is minted, never supplied by a caller, and an
     * attacker-chosen opt-out token would let one person silence another.
     */
    protected static function booted(): void
    {
        static::creating(function (self $row): void {
            if ((string) $row->unsubscribe_token === '') {
                $row->unsubscribe_token = self::newToken();
            }
        });
    }

    /** 64 hex chars — the width every unsubscribe token on this platform uses. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * The token, minting and persisting one if this row somehow has none.
     *
     * The safety net for rows written before the token column existed: without
     * it, a retry against such a row would build a message whose unsubscribe
     * link ends in nothing. Costs a write only for a row that is about to be
     * mailed and has no token.
     */
    public function ensureUnsubscribeToken(): string
    {
        if ((string) $this->unsubscribe_token === '') {
            $this->forceFill(['unsubscribe_token' => self::newToken()])->save();
        }

        return (string) $this->unsubscribe_token;
    }

    /**
     * Resolve the send a bonus opt-out token belongs to, or null.
     *
     * The row names both the address and the campaign, and the campaign names
     * the casino — which is the whole reason the bonus stream needed a token of
     * its own. See {@see \App\BonusTemplates\Models\BonusCasinoUnsubscribe}.
     */
    public static function findByUnsubscribeToken(string $token): ?self
    {
        if ($token === '') {
            return null;
        }

        return static::query()->where('unsubscribe_token', $token)->first();
    }

    /**
     * The campaign this row was sent for — INCLUDING a deleted one.
     *
     * `withTrashed()` for the same reason {@see casinoId()} uses it: campaigns
     * soft-delete, and this table is the permanent record of what actually went
     * out. Without it the relation inherits the SoftDeletes global scope, so
     * the moment a campaign is deleted every one of its history rows resolves
     * `template` to null and the Send history screen shows a blank campaign
     * name — the log of real deliveries reading as orphaned rows, which is
     * exactly when somebody is looking at it.
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(BonusTemplate::class, 'bonus_template_id')->withTrashed();
    }

    public function brandingSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'branding_site_id');
    }

    public function sourceSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'source_site_id');
    }

    /**
     * The casino this send advertised, even if the campaign has since been
     * deleted.
     *
     * `withTrashed()`, and that is the point: {@see BonusTemplate} soft-deletes,
     * so the plain relation returns null for a removed campaign. A reader
     * pressing unsubscribe in a message sent before the campaign was deleted
     * would then have hit an endpoint that recorded nothing and still answered
     * "ok" — an opt-out that silently did nothing, which is the one outcome
     * this whole path exists to prevent. They still want that brand's OTHER
     * campaigns stopped.
     */
    public function casinoId(): ?int
    {
        $casinoId = BonusTemplate::withTrashed()
            ->whereKey($this->bonus_template_id)
            ->value('casino_id');

        return $casinoId === null ? null : (int) $casinoId;
    }

    /** @param  Builder<self>  $query */
    public function scopeSent(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SENT);
    }

    /*
     * ── History filters ────────────────────────────────────────────────────
     *
     * Every one of these IGNORES input it does not understand rather than
     * rejecting it. This is a read-only audit listing reached from bookmarks
     * and back buttons, and a stale `status=sucess` should show the unfiltered
     * log, not a 422 the operator cannot act on.
     */

    /** @param  Builder<self>  $query */
    public function scopeSearch(Builder $query, mixed $term): Builder
    {
        $term = is_scalar($term) ? trim((string) $term) : '';

        if ($term === '') {
            return $query;
        }

        // Wildcards escaped, so a typed `%` cannot turn a prefix lookup into a
        // full scan of the table.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        return $query->where('email', 'like', $escaped . '%');
    }

    /** @param  Builder<self>  $query */
    public function scopeForTemplate(Builder $query, mixed $templateId): Builder
    {
        return is_numeric($templateId)
            ? $query->where('bonus_template_id', (int) $templateId)
            : $query;
    }

    /**
     * The site the recipient actually signed up to — not the brand on the
     * message. That one is `branding_site_id`, and for a network-wide campaign
     * it is the same value on every row, so filtering by it answers nothing.
     *
     * @param  Builder<self>  $query
     */
    public function scopeForSourceSite(Builder $query, mixed $siteId): Builder
    {
        return is_numeric($siteId)
            ? $query->where('source_site_id', (int) $siteId)
            : $query;
    }

    /** @param  Builder<self>  $query */
    public function scopeWithStatus(Builder $query, mixed $status): Builder
    {
        return is_string($status) && in_array($status, [self::STATUS_QUEUED, self::STATUS_SENT, self::STATUS_FAILED], true)
            ? $query->where('status', $status)
            : $query;
    }

    /** @param  Builder<self>  $query */
    public function scopeForRecipientType(Builder $query, mixed $type): Builder
    {
        return is_string($type) && in_array($type, [self::TYPE_NEWSLETTER, self::TYPE_USER], true)
            ? $query->where('recipient_type', $type)
            : $query;
    }

    /**
     * Inclusive from the start of the given moment IN THE OPERATOR'S ZONE.
     *
     * A whole day for a bare date, a whole minute when a time is given — the
     * screen's pickers send `YYYY-MM-DDTHH:mm`, because a campaign that sweeps
     * every few minutes produces far too many rows for a day to narrow.
     * {@see DayWindow} owns both rules.
     *
     * Filters on `created_at`, not `sent_at`: a queued or failed row has no
     * `sent_at`, and a filter that silently drops every row the operator is
     * looking for is worse than no filter. `created_at` is when the attempt was
     * made, which is the question being asked.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAttemptedFrom(Builder $query, mixed $date, ?string $timezone = null): Builder
    {
        $at = DayWindow::startUtc(self::dayString($date), $timezone);

        return $at === null ? $query : $query->where('created_at', '>=', $at);
    }

    /** @param  Builder<self>  $query */
    public function scopeAttemptedUntil(Builder $query, mixed $date, ?string $timezone = null): Builder
    {
        $at = DayWindow::endUtc(self::dayString($date), $timezone);

        return $at === null ? $query : $query->where('created_at', '<=', $at);
    }

    /**
     * Newest attempt first — the order the history screen reads in.
     *
     * By id, not by `created_at`: two rows written in the same second are
     * common (one sweep queues a batch at once) and a tie makes the paginator
     * repeat or skip rows between pages.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNewest(Builder $query): Builder
    {
        return $query->orderByDesc('id');
    }

    /**
     * A non-empty query-string value, or null.
     *
     * Deliberately NOT a format check any more. It used to insist on `Y-m-d`,
     * which silently dropped the `YYYY-MM-DDTHH:mm` the pickers now send —
     * the filter would have appeared to work while ignoring the bound. One
     * validator, {@see DayWindow}, which yields no bound for anything it cannot
     * read; two would be two chances to disagree.
     */
    private static function dayString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Take this address for this template, or lose the race.
     *
     * Returns the row on a win and NULL when somebody else already holds it.
     * The duplicate-key error is caught rather than pre-checked with an
     * `exists()`: a check followed by an insert has a window between them, and
     * that window is exactly where two workers running the same minute both
     * decide they may send.
     *
     * TWO unique indexes can refuse the insert now, and both mean "already
     * claimed" — `(bonus_template_id, email)`, this campaign's own claim, and
     * `send_key`, the section's one-per-address-per-delay key. The caller must
     * therefore not assume that losing the race means a row exists for THIS
     * campaign: it may belong to a sibling campaign at the same delay, which is
     * exactly the duplicate the key was added to stop.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function claim(array $attributes): ?self
    {
        try {
            return static::create($attributes + ['status' => self::STATUS_QUEUED]);
        } catch (QueryException $e) {
            // 23000 — integrity constraint violation. Anything else is a real
            // database problem and must not be swallowed as "already claimed".
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }

            return null;
        }
    }

    public function markSent(?string $messageId = null): void
    {
        $this->forceFill([
            'status'              => self::STATUS_SENT,
            'provider_message_id' => $messageId,
            'error'               => null,
            'sent_at'             => Carbon::now(),
        ])->save();
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            // Truncated: a provider stack trace in a TEXT column read by an
            // admin table is noise, and the useful part is always the head.
            'error'  => Str::limit($error, 500),
        ])->save();
    }
}
