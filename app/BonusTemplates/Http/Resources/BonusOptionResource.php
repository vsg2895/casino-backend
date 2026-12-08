<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Resources;

use App\Models\SpecialOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A bonus as the builder's picker needs it.
 *
 * Carries the fields the `{{bonus_*}}` placeholders resolve to, not just a
 * label: picking an offer should show the operator what their copy will
 * actually say, and a dropdown of titles alone makes that a guess.
 *
 * @mixin SpecialOffer
 */
class BonusOptionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'    => $this->id,
            'title' => $this->title,
            'slug'  => $this->slug,

            // The bonus type. Never the special-offers category — those are
            // filtered out before this resource sees a row.
            'bonus_category' => $this->whenLoaded(
                'bonusCategory',
                fn (): ?array => $this->bonusCategory === null ? null : [
                    'id'   => $this->bonusCategory->id,
                    'name' => $this->bonusCategory->name,
                    'slug' => $this->bonusCategory->slug,
                ],
            ),

            'casino' => $this->whenLoaded(
                'casino',
                fn (): ?array => $this->casino === null ? null : [
                    'id'   => $this->casino->id,
                    'name' => $this->casino->name,
                ],
            ),

            'bonuses'              => $this->bonuses,
            'bonus_code'           => $this->bonus_code,
            'wagering_requirement' => $this->wagering_requirement,
            'min_deposit'          => $this->min_deposit,
            'max_cashout'          => $this->max_cashout,
            'expires_at'           => $this->expires_at?->toDateString(),
            'affiliate_url'        => $this->affiliate_url,
            'active'               => (bool) $this->active,
        ];
    }
}
