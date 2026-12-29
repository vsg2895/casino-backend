<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\FreeSpinsType */
class FreeSpinsTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'          => (int) $this->id,
            'name'        => $this->name,
            'description' => $this->description,
            /*
             * What is pointing at this type, so the list can say "in use by 3
             * special offers" and grey the delete button BEFORE somebody presses
             * it and gets a refusal.
             *
             * An ARRAY of label => count rather than one total: "in use" is not
             * actionable, "3 special offers and 1 bonus template" tells an
             * operator where to go. Empty means free to delete.
             *
             * Read straight off the model and memoised there, so each row costs
             * at most four counts once. The screen lists a handful of types, so
             * that is cheaper than threading a precomputed map through the
             * controller — and it cannot go stale, which a map built before a
             * delete attempt could.
             */
            'references'  => $this->referenceCounts(),
            'created_at'  => $this->created_at?->toISOString(),
            'updated_at'  => $this->updated_at?->toISOString(),
        ];
    }
}
