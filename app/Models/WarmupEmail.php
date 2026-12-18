<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\{HasReceiverTags, HasUnsubscribeToken};
use App\Models\Contracts\TokenAddressable;
use App\Support\DayWindow;
use Illuminate\Database\Eloquent\{Model, Builder};
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One address on the email-warmup list.
 *
 * Warmup traffic exists to build the reputation of the SENDING mailbox, so the
 * list is global rather than per-site. A send renders one of the site email
 * templates for a chosen site, but the address itself belongs to no site — which
 * site's template it received is recorded on {@see WarmupSendRecipient}.
 *
 * TWO COLUMNS DRIVE SELECTION, and they do different jobs:
 *
 *  - `created_at`   ordering. A limited run takes the MOST RECENTLY ADDED
 *                   addresses first, because a freshly imported batch is what
 *                   the operator wants warmed next.
 *  - `last_sent_at` the cooldown filter. An address contacted inside the
 *                   configured window is skipped, which is what stops the newest
 *                   addresses absorbing every run. NULL = never contacted, and
 *                   is always eligible.
 *
 * `last_sent_at` is the denormalised mirror of the newest SUCCESSFUL
 * {@see WarmupSendRecipient} row for this address; both are written together by
 * {@see \App\Jobs\SendWarmupBatchJob}. Selection reads the column rather than the
 * log because it is one indexed value on the row already being scanned.
 */
class WarmupEmail extends Model implements TokenAddressable
{
    use HasReceiverTags;
    use HasUnsubscribeToken;

    protected $fillable = ['email'];

    /**
     * What a tag link stores for this list.
     *
     * Short stable key rather than the class name — see
     * {@see \App\Models\ReceiverTag::TAGGABLES}. This model is in no other
     * polymorphic relation.
     */
    public function getMorphClass(): string
    {
        return 'warmup_email';
    }


    protected function casts(): array
    {
        return [
            'last_sent_at'    => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /** A bearer credential, exactly as on the receiver lists and newsletters. */
    protected $hidden = ['unsubscribe_token'];

    /**
     * Public route prefix of this list's opt-out links.
     *
     * Its own path rather than the receivers' one: the token lookup is per
     * table, and a warmup opt-out must not be written to the Custom Receivers
     * suppression list — these are seed mailboxes, a separate pool from the
     * people on those lists.
     */
    public static function unsubscribePath(): string
    {
        return 'warmup-unsubscribe';
    }

    /** The list stores no name, so a message to it is greeted impersonally. */
    public function recipientName(): ?string
    {
        return null;
    }

    /** Every recorded delivery attempt for this address, newest first. */
    public function recipients(): HasMany
    {
        return $this->hasMany(WarmupSendRecipient::class);
    }

    /** Case-insensitive prefix search, matching the admin history search. */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        // Escape LIKE wildcards so user input cannot turn into a %..% scan.
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

        return $query->where('email', 'like', $escaped . '%');
    }

    /**
     * Selection order: most recently added first.
     *
     * `id` is the tiebreaker, and not optional: an import writes thousands of
     * rows with an identical `created_at`, and without it a chunked read could
     * repeat or skip addresses. Served by `warmup_emails_recency_index`.
     */
    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Sendable: never unsubscribed.
     *
     * New in 2026-12 with the list's own opt-out link. Every selection path
     * composes it — the warmup run, the schedule audience and the counts beside
     * them — because an address that opted out and still appears in a count is
     * a number the operator cannot act on. Named and shaped exactly like
     * {@see CampaignReceiver::scopeSendable()}.
     */
    public function scopeSendable(Builder $query): Builder
    {
        return $query->whereNull('unsubscribed_at');
    }

    /**
     * Only addresses not successfully contacted within the last $days days.
     *
     * NULL `last_sent_at` (never contacted) always qualifies — MySQL would drop
     * those rows from a plain `<=` comparison, which would make a fresh import
     * ineligible for its own first send.
     *
     * A null/zero $days means "no cooldown": every address qualifies. That is the
     * whole-list send, and it is expressed here rather than by the caller
     * branching, so every path shares one definition of eligibility.
     */
    public function scopeNotContactedWithin(Builder $query, ?int $days): Builder
    {
        if ($days === null || $days < 1) {
            return $query;
        }

        $cutoff = Carbon::now()->subDays($days);

        return $query->where(function (Builder $q) use ($cutoff): void {
            $q->whereNull('last_sent_at')->orWhere('last_sent_at', '<=', $cutoff);
        });
    }

    /**
     * Rows whose `last_sent_at` falls on or after a moment the operator picked.
     *
     * `$from` is a calendar day in the OPERATOR'S zone, optionally with a time
     * ({@see DayWindow} for why the zone decides where their day starts, and
     * why a given time bounds that whole minute rather than its first instant).
     * Null, blank or unparseable applies no bound — these filters are reached
     * from bookmarks and a stale query string must show an unfiltered listing,
     * never an empty one.
     *
     * NEVER-SENT ROWS ARE EXCLUDED, and that is not an oversight: MySQL drops
     * NULL from every comparison, and here that is the right answer. Asking
     * "sent since Monday" about an address that was never sent to has no true
     * answer, and {@see scopeNeverSent()} is how you ask for those instead.
     * Contrast {@see scopeNotContactedWithin()}, where NULL must qualify
     * because a fresh import has to be eligible for its own first send.
     */
    public function scopeLastSentFrom(Builder $query, mixed $from, ?string $timezone = null): Builder
    {
        $at = DayWindow::startUtc(self::momentString($from), $timezone);

        return $at === null ? $query : $query->where('last_sent_at', '>=', $at);
    }

    /** The other half of the window; same rules as {@see scopeLastSentFrom()}. */
    public function scopeLastSentUntil(Builder $query, mixed $to, ?string $timezone = null): Builder
    {
        $at = DayWindow::endUtc(self::momentString($to), $timezone);

        return $at === null ? $query : $query->where('last_sent_at', '<=', $at);
    }

    /**
     * Narrow by whether the address has EVER been sent to.
     *
     * `never` is the one the warmup screen exists for: a list is imported in
     * bulk and the question that matters is which addresses the rotation has
     * not reached yet. Reading that off the Last sent column by eye does not
     * work past the first page, and sorting by it puts the NULLs at whichever
     * end MySQL feels like.
     *
     * `sent` is its complement, for checking a run actually landed. Anything
     * else — including an absent parameter — narrows nothing.
     */
    public function scopeSentState(Builder $query, ?string $state): Builder
    {
        return match (trim((string) $state)) {
            'never' => $query->whereNull('last_sent_at'),
            'sent'  => $query->whereNotNull('last_sent_at'),
            default => $query,
        };
    }

    /**
     * A query-string value as a trimmed string, or null when there is nothing
     * to filter by.
     *
     * Non-scalar is rejected rather than cast: `?last_sent_from[]=x` arrives as
     * an array, and `(string) []` is a PHP error, not an empty filter.
     */
    private static function momentString(mixed $value): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }

    /**
     * Stamp the addresses just contacted, so the cooldown starts running.
     *
     * One UPDATE for the whole batch rather than a save() per address. Called
     * ONLY with addresses that were actually delivered to — a failed send must
     * not start a cooldown, or a permanently broken address would be retried
     * once every N days forever instead of on the next run.
     *
     * @param  list<string>  $emails
     */
    public static function markContacted(array $emails, ?Carbon $at = null): int
    {
        if ($emails === []) {
            return 0;
        }

        $now = $at ?? Carbon::now();

        return static::query()
            ->whereIn('email', $emails)
            ->update(['last_sent_at' => $now, 'updated_at' => $now]);
    }
}
