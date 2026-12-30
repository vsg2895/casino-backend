<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Resources;

use App\BigBrightDay\Models\BbdEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One event, as the public site reads it.
 *
 * `has_structured_data` is computed HERE rather than left to the site to work
 * out, because the rule — schema.org needs a location, so no confirmed venue
 * means no `Event` block — is a statement about the DATA and belongs where the
 * data is. A site deciding it for itself is a site that will get it wrong the
 * day somebody copies the template.
 *
 * @mixin BbdEvent
 */
class BbdEventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'title'       => $this->title,
            'slug'        => $this->slug,
            'type'        => $this->type,
            'description' => $this->description,
            // ISO-8601 with the offset, so the site formats in the reader's
            // own locale and schema.org gets a valid `startDate`.
            'starts_at'   => $this->starts_at->toIso8601String(),
            'venue'       => $this->venue,
            'image_url'   => $this->image_path === null
                ? null
                : rtrim((string) config('app.url'), '/') . '/storage/' . ltrim($this->image_path, '/'),
            'status'      => $this->status,
            'cancelled'   => $this->status === BbdEvent::STATUS_CANCELLED,
            'announced_at' => $this->announced_at?->toIso8601String(),
            'has_structured_data' => $this->hasStructuredData(),
        ];
    }
}
