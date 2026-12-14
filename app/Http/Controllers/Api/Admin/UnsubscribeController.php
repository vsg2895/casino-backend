<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkClearUnsubscribesRequest;
use App\Http\Resources\UnsubscribeResource;
use App\Services\UnsubscribeFeed;
use App\Support\CsvExport;
use App\Support\UnsubscribeEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The admin's one view of who has opted out, across EVERY list.
 *
 * It reads {@see UnsubscribeFeed}, which unions the five stores rather than
 * copying them into one — that class carries the reasoning. What matters here:
 * a row is identified by `source:id`, because the id alone belongs to one
 * store and repeats across the others.
 *
 * Clearing a row un-does an opt-out, so the address can be mailed again. That
 * is a decision with consequences for a real person, which is why the bulk
 * endpoint reports exactly how many rows it touched and why "clear everything
 * matching" has to name the filters it matched on.
 */
class UnsubscribeController extends Controller
{
    public function __construct(private readonly UnsubscribeFeed $feed) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $sites = $this->feed->siteMap();

        $page = $this->feed->query($this->filters($request))
            ->simplePaginate(50)
            ->withQueryString()
            ->through(static fn (object $row): UnsubscribeEntry => UnsubscribeEntry::fromRow($row, $sites));

        return UnsubscribeResource::collection($page);
    }

    /**
     * Total matching the current filters, as a dedicated COUNT.
     *
     * Kept off the listing request so the paginated query never carries the
     * weight of counting — the screen calls both at once and sizes its
     * paginator from this one.
     */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->feed->count($this->filters($request))]);
    }

    public function export(Request $request): StreamedResponse
    {
        $sites = $this->feed->siteMap();

        // No EagerCursor here: the feed is a UNION of plain tables, so there is
        // no relation to eager-load. Sites come from the map read once above.
        $rows = $this->feed->query($this->filters($request))
            ->cursor()
            ->map(static function (object $row) use ($sites): array {
                $entry = UnsubscribeEntry::fromRow($row, $sites);

                return [
                    $entry->email,
                    $entry->type,
                    $entry->site?->name ?? '',
                    $entry->unsubscribedAt?->format('d/m/Y, g:i A') ?? '',
                ];
            });

        return CsvExport::download(
            'unsubscribes.csv',
            ['Email address', 'List or template', 'Site', 'Unsubscribed at'],
            $rows,
        );
    }

    /**
     * Clear one opt-out — the address may receive that list's mail again.
     *
     * `$key` is `source:id`. A BARE NUMBER still means a subscriber opt-out,
     * which is what this route meant before the feed existed; the admin and
     * every documented caller send the long form.
     */
    public function destroy(string $key): JsonResponse
    {
        [$source, $id] = $this->splitKey($key);

        if ($source === null) {
            return response()->json(['message' => 'Unknown unsubscribe.'], 404);
        }

        $this->feed->clear($source, $id);

        return response()->json(null, 204);
    }

    /**
     * Clear many at once: the rows an operator ticked, or everything the
     * current filters match.
     *
     * `all` exists because the realistic cleanup is "this site's promotion
     * opt-outs, all 4,000 of them", which nobody is going to tick. It re-runs
     * the SAME filters the screen displayed rather than trusting a count sent
     * by the client, so the rows cleared are the rows that match now.
     */
    public function bulkDestroy(BulkClearUnsubscribesRequest $request): JsonResponse
    {
        $grouped = $request->boolean('all')
            ? $this->feed->idsMatching($this->filters($request))
            : $this->group($request->array('keys'));

        return response()->json(['cleared' => $this->feed->clearMany($grouped)]);
    }

    /**
     * THE single definition of "which opt-outs is the operator looking at" —
     * the listing, the count, the export and "clear all matching" all build on
     * it, so the four can never disagree.
     *
     * @return array{site_id: int|null, type: string|null, search: string|null}
     */
    private function filters(Request $request): array
    {
        return [
            'site_id' => $request->integer('site_id') ?: null,
            'type'    => $this->validType($request),
            'search'  => $this->searchTerm($request),
        ];
    }

    /**
     * Sanitised search term, or null when blank.
     *
     * LIKE wildcards are escaped: an address containing `_` (common) otherwise
     * matched any single character, and a stray `%` turned the filter into
     * "match everything" — so searching for a specific opt-out silently
     * returned rows that were not it.
     */
    private function searchTerm(Request $request): ?string
    {
        // input(), not query(): "clear all matching" sends the same filters in
        // a POST body, and query() would silently read none of them — which on
        // that endpoint means clearing MORE than the operator asked for.
        $term = trim((string) $request->input('search'));

        if ($term === '') {
            return null;
        }

        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }

    /** The requested filter only when it names a template, a list, or the receiver group. */
    private function validType(Request $request): ?string
    {
        $type = (string) $request->input('type');

        return in_array($type, UnsubscribeFeed::TYPES, true) || $type === UnsubscribeFeed::FILTER_RECEIVERS
            ? $type
            : null;
    }

    /**
     * Group `source:id` keys by store, so each store is cleared in one
     * statement however many rows were ticked.
     *
     * @param  array<int, mixed>  $keys
     * @return array<string, list<int>>
     */
    private function group(array $keys): array
    {
        $grouped = [];

        foreach ($keys as $key) {
            [$source, $id] = $this->splitKey((string) $key);

            if ($source !== null) {
                $grouped[$source][] = $id;
            }
        }

        return $grouped;
    }

    /**
     * Split `source:id`, rejecting a source this platform does not have.
     *
     * @return array{0: string|null, 1: int}
     */
    private function splitKey(string $key): array
    {
        if (ctype_digit($key)) {
            return [UnsubscribeFeed::SOURCE_SUBSCRIBER, (int) $key];
        }

        [$source, $id] = array_pad(explode(':', $key, 2), 2, '');

        $known = [
            UnsubscribeFeed::SOURCE_SUBSCRIBER,
            UnsubscribeFeed::SOURCE_BONUS_CASINO,
            UnsubscribeFeed::SOURCE_WARMUP,
            UnsubscribeFeed::SOURCE_MAILGUN,
            UnsubscribeFeed::SOURCE_SENDGRID,
            UnsubscribeFeed::SOURCE_UNIONE,
        ];

        return in_array($source, $known, true) && ctype_digit($id)
            ? [$source, (int) $id]
            : [null, 0];
    }
}
