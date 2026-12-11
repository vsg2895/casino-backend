<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Site;
use App\Services\UnsubscribeFeed;
use Illuminate\Support\Carbon;

/**
 * One row of {@see UnsubscribeFeed} — an opt-out, whichever list recorded it.
 *
 * A value object rather than a model, because the feed is a UNION across five
 * tables and no single model can stand for all of them. It exists so
 * {@see \App\Http\Resources\UnsubscribeResource} has typed properties to read
 * instead of array keys off a raw `stdClass`.
 *
 * `$id` is the id IN ITS OWN STORE and is therefore NOT unique across the feed:
 * `unsubscribes` row 7 and warmup address 7 are different people. {@see $key}
 * is what identifies a row to the client, and what a clear request names.
 */
final readonly class UnsubscribeEntry
{
    public function __construct(
        public string $source,
        public int $id,
        public string $email,
        public string $type,
        public ?Site $site,
        public ?Carbon $unsubscribedAt,
    ) {}

    /**
     * Build from a feed row, naming its site from a map read once per page.
     *
     * @param  array<int, Site>  $sites
     */
    public static function fromRow(object $row, array $sites): self
    {
        $siteId = $row->site_id === null ? null : (int) $row->site_id;

        return new self(
            source: (string) $row->source,
            id: (int) $row->source_id,
            email: (string) $row->email,
            type: (string) $row->type,
            site: $siteId === null ? null : ($sites[$siteId] ?? null),
            unsubscribedAt: $row->unsubscribed_at === null ? null : Carbon::parse($row->unsubscribed_at),
        );
    }

    /** Unique across the whole feed: what the admin table keys rows by. */
    public function key(): string
    {
        return $this->source . ':' . $this->id;
    }
}
