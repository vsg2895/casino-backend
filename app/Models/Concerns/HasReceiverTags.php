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
     * Tag links go when the address really goes.
     *
     * Eloquent boots a trait by calling boot{TraitName}, which is why this
     * lives here and not on CampaignReceiver — a boot method named after a
     * parent CLASS is never called, and the cleanup would have silently never
     * run.
     *
     * Which event depends on the list. The receiver lists soft-delete, and a
     * soft-deleted row is still there: restoring it must restore it whole, so
     * only a FORCE delete drops the links. Warmup does not soft-delete, so
     * `deleted` is final there.
     *
     * A polymorphic link cannot carry a foreign key — it points at three
     * tables — so this is the cascade.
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

        $table = $query->getModel()->getTable();
        $morphKey = $query->getModel()->getMorphClass();

        return $query->whereExists(static function ($sub) use ($tagIds, $table, $morphKey): void {
            $sub->selectRaw('1')
                ->from('receiver_taggables')
                ->whereColumn('receiver_taggables.taggable_id', $table . '.id')
                ->where('receiver_taggables.taggable_type', $morphKey)
                ->whereIn('receiver_taggables.receiver_tag_id', $tagIds);
        });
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
     * Drop this address's links when it is hard-deleted.
     *
     * A polymorphic link cannot carry a foreign key, so there is no ON DELETE
     * CASCADE to rely on. Call from the model's own `deleted` hook. Soft
     * deletes deliberately keep their tags: the row is still there, and
     * restoring it should restore it whole.
     */
    public function deleteReceiverTagLinks(): void
    {
        DB::table('receiver_taggables')
            ->where('taggable_type', $this->getMorphClass())
            ->where('taggable_id', $this->getKey())
            ->delete();
    }
}
