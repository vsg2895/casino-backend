<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One address's outcome for one scheduled send — the Schedule tab of Email
 * History, and the record the schedule cooldown reads.
 *
 * Written for EVERY audience (newsletters, both Custom Receivers lists,
 * warmup). The newsletter audience also keeps writing `promotion_email_histories`,
 * whose 24-hour dedup it shares with the after-verification promotion; this
 * table is what knows the schedule, the list and the email config.
 *
 * The cooldown is per SITE and TEMPLATE, not per schedule: two schedules of one
 * site send the same promotion email, so an address one of them reached is
 * resting for the other too.
 */
class ScheduleSendHistory extends Model
{
    public const string STATUS_SENT = 'sent';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_SKIPPED = 'skipped';

    /** @var list<string> */
    public const array STATUSES = [self::STATUS_SENT, self::STATUS_FAILED, self::STATUS_SKIPPED];

    /** Diagnostic head of a transport error; full API responses can be huge. */
    private const int MAX_ERROR_LENGTH = 500;

    /** Fallback for the cooldown tolerance, matching promotion history. */
    private const int DEFAULT_JITTER_MINUTES = 180;

    public $timestamps = false;

    protected $fillable = [
        'email_schedule_id', 'schedule_name', 'site_id', 'audience', 'recipient_id',
        'email', 'template', 'provider', 'credential_id', 'credential_label',
        'from_address', 'status', 'error', 'sent_at', 'sent_date',
    ];

    protected function casts(): array
    {
        return [
            'recipient_id'  => 'integer',
            'credential_id' => 'integer',
            'sent_at'       => 'datetime',
            'sent_date'     => 'date',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(EmailSchedule::class, 'email_schedule_id');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Start of the cooldown: a `sent` row after this moment rests the address.
     *
     * Same tolerance as the promotion dedup ({@see PromotionEmailHistory::dedupCutoff()}),
     * for the same reason: a daily run takes time, so yesterday's 03:40 delivery
     * must not still block today's 03:00 run of a one-day cooldown. Clamped to
     * stay inside one day, so no configuration can switch the cooldown off.
     */
    public static function cooldownCutoff(int $days, ?CarbonInterface $now = null): Carbon
    {
        $jitter = max(0, min((int) config('promotions.dedup_jitter_minutes', self::DEFAULT_JITTER_MINUTES), 1439));

        return ($now ? Carbon::instance($now) : Carbon::now())
            ->copy()
            ->subDays(max(1, $days))
            ->addMinutes($jitter);
    }

    /**
     * THE definition of "this address is resting": it received this site's
     * template successfully after the cutoff. Applied to $query as a subquery
     * body, correlated on $emailColumn — or, with null, for a caller that
     * constrains the address itself.
     *
     * Shared by the audience selection (count, preview, export, send) and the
     * send-time re-check, so what an admin previews is what is mailed.
     */
    public static function scopeResting(
        QueryBuilder $query,
        int $siteId,
        string $template,
        int $days,
        ?string $emailColumn = null,
        ?CarbonInterface $now = null,
    ): void {
        $cutoff = self::cooldownCutoff($days, $now);

        $query->from((new self())->getTable())
            ->where('site_id', $siteId)
            ->where('template', $template)
            ->where('status', self::STATUS_SENT)
            ->where('sent_at', '>', $cutoff);

        if ($emailColumn !== null) {
            $query->whereColumn('schedule_send_histories.email', $emailColumn);
        }
    }

    /**
     * Which of $emails are resting — one query, for the send-time re-check.
     *
     * @param  list<string>  $emails
     * @return list<string>
     */
    public static function restingAmong(int $siteId, string $template, int $days, array $emails, ?CarbonInterface $now = null): array
    {
        if ($emails === []) {
            return [];
        }

        return static::query()
            ->tap(fn (Builder $q) => self::scopeResting($q->getQuery(), $siteId, $template, $days, null, $now))
            ->whereIn('email', $emails)
            ->distinct()
            ->pluck('email')
            ->all();
    }

    /**
     * The TAGGABLE audiences, as audience key => `receiver_taggables` morph key.
     *
     * Derived from {@see EmailSchedule::modelForAudience()} rather than written
     * out, so a fourth list is one entry in that match and nothing here: the
     * audience already knows its model and the model already knows its morph
     * key. `newsletters` resolves to null and is therefore absent — subscribers
     * belong to a site and are not taggable at all.
     *
     * @return array<string, string>
     */
    public static function taggableAudiences(): array
    {
        $map = [];

        foreach (EmailSchedule::AUDIENCES as $audience) {
            $model = EmailSchedule::modelForAudience($audience);

            if ($model !== null) {
                $map[$audience] = (new $model())->getMorphClass();
            }
        }

        return $map;
    }

    /**
     * Narrow the history to the rows whose RECIPIENT carries one of these tags,
     * optionally plus the rows whose recipient carries none.
     *
     * The same sentence the three list screens and the schedule form already
     * read — any of these tags, OR'd with "No tags", and an empty selection is
     * not a filter — so an operator who filters a campaign by `black-friday`
     * can ask this screen what that campaign actually did. The semantics are
     * deliberately identical to {@see \App\Models\Concerns\HasReceiverTags::scopeInTagSelection()};
     * only the shape of the question differs, because a history row is not
     * itself taggable.
     *
     * TAGS ARE RESOLVED LIVE, NOT SNAPSHOTTED. Everything else a row reports is
     * frozen at send time (`schedule_name`, `credential_label`, `template`),
     * but a tag is not: this reads `receiver_taggables` as it stands now,
     * through `recipient_id`. So an address untagged after the send reads as
     * untagged here, and a DELETED address — whose links are cascaded away by
     * HasReceiverTags — reads as untagged too. That is the deliberate trade:
     * a live join answers for the whole existing history, where a snapshot
     * column could only ever answer for rows written after it was added.
     *
     * Per audience rather than one CASE over the morph key, so each branch is
     * an index-only probe of `receiver_taggables_lookup_idx`
     * (taggable_type, taggable_id, receiver_tag_id).
     *
     * @param  Builder<ScheduleSendHistory>  $query
     * @param  list<int>  $tagIds
     * @return Builder<ScheduleSendHistory>
     */
    public function scopeInRecipientTagSelection(Builder $query, array $tagIds, bool $includeUntagged = false): Builder
    {
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds))));

        if ($tagIds === [] && ! $includeUntagged) {
            return $query;
        }

        return $query->where(function (Builder $outer) use ($tagIds, $includeUntagged): void {
            if ($tagIds !== []) {
                $outer->orWhere(static fn (Builder $q) => self::whereRecipientTagged($q, $tagIds));
            }

            if ($includeUntagged) {
                $outer->orWhere(static fn (Builder $q) => self::whereRecipientUntagged($q));
            }
        });
    }

    /**
     * "Its recipient carries one of these tags", as an OR over the taggable
     * audiences. A newsletter row matches no branch and is therefore excluded,
     * which is correct: it was never offered a tag to carry.
     *
     * @param  Builder<ScheduleSendHistory>  $query
     * @param  list<int>  $tagIds
     */
    private static function whereRecipientTagged(Builder $query, array $tagIds): void
    {
        foreach (self::taggableAudiences() as $audience => $morphKey) {
            $query->orWhere(static function (Builder $q) use ($audience, $morphKey, $tagIds): void {
                $q->where('audience', $audience)
                    ->whereExists(self::tagLinkExists($morphKey, $tagIds));
            });
        }
    }

    /**
     * "Its recipient carries no tag at all."
     *
     * Three things read as untagged and all three are honest: an address on a
     * taggable list with no link, a NEWSLETTER row (never taggable — hence the
     * last branch, which also catches an audience this version does not know),
     * and a row whose `recipient_id` is null or whose address has since been
     * deleted, because in both cases no link exists to find.
     *
     * @param  Builder<ScheduleSendHistory>  $query
     */
    private static function whereRecipientUntagged(Builder $query): void
    {
        $map = self::taggableAudiences();

        foreach ($map as $audience => $morphKey) {
            $query->orWhere(static function (Builder $q) use ($audience, $morphKey): void {
                $q->where('audience', $audience)
                    ->whereNotExists(self::tagLinkExists($morphKey, null));
            });
        }

        $query->orWhereNotIn('audience', array_keys($map));
    }

    /**
     * One correlated subquery over `receiver_taggables`, correlated on
     * `recipient_id`. `$tagIds` null means ANY link — so "has one of these
     * tags" and "has no tag" can never disagree about what a link is.
     *
     * @param  list<int>|null  $tagIds
     * @return \Closure(\Illuminate\Database\Query\Builder): void
     */
    private static function tagLinkExists(string $morphKey, ?array $tagIds): \Closure
    {
        return static function (QueryBuilder $sub) use ($morphKey, $tagIds): void {
            $sub->selectRaw('1')
                ->from('receiver_taggables')
                ->whereColumn('receiver_taggables.taggable_id', 'schedule_send_histories.recipient_id')
                ->where('receiver_taggables.taggable_type', $morphKey);

            if ($tagIds !== null) {
                $sub->whereIn('receiver_taggables.receiver_tag_id', $tagIds);
            }
        };
    }

    /**
     * Resolve each row's recipient tags for display, in ONE query per page.
     *
     * Set as a plain `recipient_tags` attribute rather than through a relation:
     * `recipient_id` points into one of three tables chosen by `audience`, and
     * there is no Eloquent relation that can follow a key whose target table is
     * another column. One grouped query per page beats twenty.
     *
     * Live, with the caveat spelled out on {@see scopeInRecipientTagSelection()}
     * — and consistent with it, so the Tags column always shows exactly what
     * the Tags filter matched on.
     *
     * @param  iterable<ScheduleSendHistory>  $rows
     */
    public static function attachRecipientTags(iterable $rows): void
    {
        $map = self::taggableAudiences();

        /** @var array<string, list<int>> $byMorphKey */
        $byMorphKey = [];
        $targets = [];

        foreach ($rows as $row) {
            $morphKey = $map[(string) $row->audience] ?? null;
            $recipientId = (int) ($row->recipient_id ?? 0);

            // Newsletter rows, and rows a pre-`recipient_id` batch wrote, have
            // nothing to look up. They are given an empty list rather than left
            // without the attribute, so the Resource never has to guess.
            $row->setAttribute('recipient_tags', []);

            if ($morphKey === null || $recipientId === 0) {
                continue;
            }

            $byMorphKey[$morphKey][] = $recipientId;
            $targets[$morphKey . ':' . $recipientId][] = $row;
        }

        if ($byMorphKey === []) {
            return;
        }

        $links = DB::table('receiver_taggables')
            ->join('receiver_tags', 'receiver_tags.id', '=', 'receiver_taggables.receiver_tag_id')
            ->select([
                'receiver_taggables.taggable_type',
                'receiver_taggables.taggable_id',
                'receiver_tags.id as tag_id',
                'receiver_tags.name as tag_name',
                'receiver_tags.slug as tag_slug',
            ])
            ->where(static function ($q) use ($byMorphKey): void {
                foreach ($byMorphKey as $morphKey => $ids) {
                    $q->orWhere(static function ($branch) use ($morphKey, $ids): void {
                        $branch->where('receiver_taggables.taggable_type', $morphKey)
                            ->whereIn('receiver_taggables.taggable_id', array_values(array_unique($ids)));
                    });
                }
            })
            // Alphabetical, so two rows carrying the same tags read the same.
            ->orderBy('receiver_tags.name')
            ->get();

        foreach ($links as $link) {
            $key = $link->taggable_type . ':' . (int) $link->taggable_id;

            foreach ($targets[$key] ?? [] as $row) {
                $row->setAttribute('recipient_tags', [
                    ...$row->getAttribute('recipient_tags'),
                    ['id' => (int) $link->tag_id, 'name' => (string) $link->tag_name, 'slug' => (string) $link->tag_slug],
                ]);
            }
        }
    }

    /**
     * Write a batch's outcomes in ONE statement.
     *
     * An upsert against the daily unique key, so a retried job or a second
     * worker can never record a second `sent` for the same address, site,
     * template and day. On conflict only `error` is refreshed — `sent_at`
     * anchors the cooldown and must not drift.
     *
     * @param  list<array<string, mixed>>  $rows  Columns of this table, minus sent_at / sent_date.
     */
    public static function record(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $now = Carbon::now();

        $rows = array_map(static fn (array $row): array => [
            ...$row,
            'error'     => ($row['status'] ?? null) === self::STATUS_FAILED ? self::truncate($row['error'] ?? null) : null,
            'sent_at'   => $now,
            'sent_date' => $now->toDateString(),
        ], $rows);

        static::query()->upsert(
            $rows,
            ['site_id', 'template', 'email', 'sent_date', 'status'],
            ['error'],
        );
    }

    private static function truncate(mixed $error): ?string
    {
        $error = trim((string) $error);

        return $error === '' ? null : mb_strimwidth($error, 0, self::MAX_ERROR_LENGTH, '…');
    }
}
