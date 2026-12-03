<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\ReceiverTag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Makes a global address list taggable: {@see \App\Models\MailgunReceiver},
 * {@see \App\Models\SendgridReceiver} and {@see \App\Models\WarmupEmail}.
 *
 * The user of this trait MUST override {@see Model::getMorphClass()} to return
 * its short key from {@see ReceiverTag::TAGGABLES}. Nothing here can do it for
 * them, and the default — the fully-qualified class name — would write a
 * namespace into every link row.
 */
trait HasReceiverTags
{
    /**
     * Tag links go when the address goes.
     *
     * Eloquent boots a trait by calling boot{TraitName}, which is why this
     * lives here and not on CampaignReceiver — a boot method named after a
     * parent CLASS is never called, and the cleanup would have silently never
     * run.
     *
     * `deleted` is final on all three lists now: none of them soft-deletes. The
     * trait used to branch on SoftDeletes and bind `forceDeleted` instead, and
     * the branch is kept — as the `class_uses_recursive` check below — only so
     * that a list which ever gains the trait back cannot lose its tags on a
     * recoverable delete.
     *
     * A polymorphic link cannot carry a foreign key — it points at three
     * tables — so this is the cascade. It is also PER ROW, because that is what
     * a model event is: a bulk delete fires none of these, and goes through
     * {@see deleteReceiverTagLinksFor()} instead.
     */
    protected static function bootHasReceiverTags(): void
    {
        $cleanup = static function (Model $model): void {
            $model->deleteReceiverTagLinks();
        };

        if (in_array(SoftDeletes::class, class_uses_recursive(static::class), true)) {
            static::forceDeleted($cleanup);

            return;
        }

        static::deleted($cleanup);
    }

    public function tags(): MorphToMany
    {
        return $this->morphToMany(ReceiverTag::class, 'taggable', 'receiver_taggables')
            ->withTimestamps();
    }

    /**
     * Narrow to addresses carrying ANY of the given tags.
     *
     * ANY, not ALL. An operator picking "black-friday" and "vip" means "mail
     * both groups", which is what a multi-select reads as everywhere else in
     * this admin. ALL would make a two-tag selection almost always empty and
     * would be a trap rather than a feature.
     *
     * AN EMPTY SELECTION IS NOT A FILTER. It returns the query untouched —
     * the whole list, exactly as before tags existed. This is the single
     * promise that keeps every schedule written before this feature behaving
     * identically, and it is why the check is `=== []` and not a falsy test on
     * a count.
     *
     * EXISTS rather than a join: a join through a many-to-many multiplies rows
     * when an address carries two of the chosen tags, which would then be
     * offered to the campaign twice and counted twice. It also keeps the
     * keyset pagination in ScheduleRecipientService honest, which depends on
     * one row per address.
     *
     * @param  Builder<Model>  $query
     * @param  list<int>  $tagIds
     * @return Builder<Model>
     */
    public function scopeTaggedWithAny(Builder $query, array $tagIds): Builder
    {
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds))));

        if ($tagIds === []) {
            return $query;
        }

        $model = $query->getModel();

        return $query->whereExists(self::tagLinkExists($model->getTable(), $model->getMorphClass(), $tagIds));
    }

    /**
     * The audience a schedule's tag picker describes: any of these tags, and
     * optionally the addresses that carry NO tag at all.
     *
     * "Untagged" is a real audience and not the absence of one. An operator
     * who imports a batch under one tag and then wants to mail EVERYONE ELSE
     * has no way to say so with tag ids alone — every address that predates
     * tagging is untagged, and there is no tag that means "the rest".
     *
     * The two parts are OR'd, because that is already what this control means:
     * "any of them". Untagged plus `black-friday` is the untagged list plus
     * that batch, and untagged alone is the untagged list. NEITHER selected is
     * still the whole list — the compatibility guarantee every schedule
     * written before tags existed depends on.
     *
     * @param  Builder<Model>  $query
     * @param  list<int>  $tagIds
     * @return Builder<Model>
     */
    public function scopeInTagSelection(Builder $query, array $tagIds, bool $includeUntagged = false): Builder
    {
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds))));

        if (! $includeUntagged) {
            // Including the empty case, which adds no clause at all.
            return $query->taggedWithAny($tagIds);
        }

        $model = $query->getModel();
        $table = $model->getTable();
        $morphKey = $model->getMorphClass();

        if ($tagIds === []) {
            return $query->whereNotExists(self::tagLinkExists($table, $morphKey, null));
        }

        return $query->where(static function (Builder $q) use ($tagIds, $table, $morphKey): void {
            $q->whereExists(self::tagLinkExists($table, $morphKey, $tagIds))
                ->orWhereNotExists(self::tagLinkExists($table, $morphKey, null));
        });
    }

    /**
     * One correlated subquery over `receiver_taggables`, so the "has one of
     * these tags" and "has no tag" tests can never disagree about what a link
     * for this list is. `$tagIds` null means ANY link.
     *
     * @param  list<int>|null  $tagIds
     * @return \Closure(\Illuminate\Database\Query\Builder): void
     */
    private static function tagLinkExists(string $table, string $morphKey, ?array $tagIds): \Closure
    {
        return static function ($sub) use ($tagIds, $table, $morphKey): void {
            $sub->selectRaw('1')
                ->from('receiver_taggables')
                ->whereColumn('receiver_taggables.taggable_id', $table . '.id')
                ->where('receiver_taggables.taggable_type', $morphKey);

            if ($tagIds !== null) {
                $sub->whereIn('receiver_taggables.receiver_tag_id', $tagIds);
            }
        };
    }

    /**
     * Attach tags to many addresses at once, skipping links that already
     * exist.
     *
     * Written with insertOrIgnore against the unique key rather than the
     * relation's attach(): an import tags a batch of up to a thousand
     * addresses, and attach() would mean a round-trip each. Re-importing the
     * same file is then free rather than an error.
     *
     * @param  list<int>  $ids  primary keys of THIS list
     * @param  list<int>  $tagIds
     * @return int  links written
     */
    public static function tagMany(array $ids, array $tagIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $tagIds = array_values(array_unique(array_filter(array_map('intval', $tagIds))));

        if ($ids === [] || $tagIds === []) {
            return 0;
        }

        $morphKey = (new static())->getMorphClass();
        $now = now();
        $rows = [];

        foreach ($ids as $id) {
            foreach ($tagIds as $tagId) {
                $rows[] = [
                    'receiver_tag_id' => $tagId,
                    'taggable_type'   => $morphKey,
                    'taggable_id'     => $id,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];
            }
        }

        $written = 0;

        // Chunked: a 1000-address batch against three tags is 3000 rows, which
        // is past the point where one INSERT is kind to the packet limit.
        foreach (array_chunk($rows, 1000) as $chunk) {
            $written += DB::table('receiver_taggables')->insertOrIgnore($chunk);
        }

        return $written;
    }

    /**
     * Drop this address's links when it is deleted.
     *
     * A polymorphic link cannot carry a foreign key, so there is no ON DELETE
     * CASCADE to rely on. Called from the model's own `deleted` hook.
     */
    public function deleteReceiverTagLinks(): void
    {
        DB::table('receiver_taggables')
            ->where('taggable_type', $this->getMorphClass())
            ->where('taggable_id', $this->getKey())
            ->delete();
    }

    /**
     * The same cascade for a whole chunk of ids.
     *
     * A query-builder delete writes no models, so it fires no `deleted` event
     * and the hook above never runs — which is exactly how a bulk delete from
     * the admin, or a purge of a 100k list, would leave every one of its tag
     * links behind. {@see \App\Services\CampaignReceiverPurger} calls this
     * after each chunk of rows is gone.
     *
     * @param  list<int>  $ids  primary keys of THIS list
     * @return int  links removed
     */
    public static function deleteReceiverTagLinksFor(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === []) {
            return 0;
        }

        $removed = 0;

        // Chunked for the same reason tagMany() is: an id list in the thousands
        // is past the point where one statement is kind to the packet limit.
        foreach (array_chunk($ids, 1000) as $chunk) {
            $removed += DB::table('receiver_taggables')
                ->where('taggable_type', (new static())->getMorphClass())
                ->whereIn('taggable_id', $chunk)
                ->delete();
        }

        return $removed;
    }
}
