<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Reading a tag picker off a query string — `?tag_ids[]=&untagged=1`.
 *
 * Used by every admin screen that lists one of the three GLOBAL address lists:
 * both Custom Receivers lists ({@see \App\Http\Controllers\Api\Admin\ReceiverListController})
 * and warmup ({@see \App\Http\Controllers\Api\Admin\WarmupEmailController}).
 *
 * Email History → Schedules
 * ({@see \App\Http\Controllers\Api\Admin\ScheduleSendHistoryController}) uses
 * {@see tagIdsFromRequest()} alone, for exactly the reason below, and then
 * narrows with {@see \App\Models\ScheduleSendHistory::scopeInRecipientTagSelection()}:
 * a history row is not taggable itself, it points at an address that is.
 *
 * It exists as one trait rather than a copy per controller because these
 * screens are where an operator CHECKS a selection before pointing a schedule
 * at it. Two parsers that disagreed about, say, a comma-separated list would
 * show two different audiences for one URL, and the disagreement would surface
 * as a campaign that mailed the wrong number of people.
 *
 * The narrowing itself belongs to the model: {@see \App\Models\Concerns\HasReceiverTags::scopeInTagSelection()},
 * the same scope the schedule resolver uses.
 */
trait FiltersByReceiverTags
{
    /**
     * Apply the picker's selection: any of these tags, optionally plus the
     * addresses carrying none.
     *
     * NOTHING SELECTED ADDS NO CLAUSE — the whole list, exactly as these
     * screens behaved before tags existed.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @return Builder<\Illuminate\Database\Eloquent\Model>
     */
    protected function applyTagFilter(Builder $query, Request $request): Builder
    {
        return $query->inTagSelection($this->tagIdsFromRequest($request), $request->boolean('untagged'));
    }

    /**
     * The tag ids in the query string, as a clean list of positive integers.
     *
     * Accepts `tag_ids[]=1&tag_ids[]=2` (what the admin sends) and a
     * comma-separated `tag_ids=1,2` (what a hand-written link tends to be).
     * Junk is dropped rather than 422-ing a listing — a stale link shows more
     * rows than intended, never an error page, which is how every other filter
     * on these screens behaves.
     *
     * Positive only. The admin's "No tags" option travels as its own flag and
     * never as an id, so a negative here is junk — and passed through it would
     * match nothing and read as an empty list rather than a bad filter.
     *
     * @return list<int>
     */
    protected function tagIdsFromRequest(Request $request): array
    {
        $raw = $request->query('tag_ids');

        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return [];
        }

        $ids = array_map(static fn (mixed $id): int => (int) (is_scalar($id) ? $id : 0), $raw);

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }
}
