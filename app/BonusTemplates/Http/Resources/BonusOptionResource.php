<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Resources;

use App\BonusTemplates\Services\BonusImage;
use App\BonusTemplates\Services\BonusSnapshot;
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

            /*
             * The link the campaign will actually send: the CASINO's, not
             * this row's own `affiliate_url`. Resolved for the brand named in
             * `?site_id=`, exactly as the snapshot resolves it, so the field
             * table under the picker shows what a saved campaign would carry.
             * See {@see BonusSnapshot::linkFor()}.
             */
            'affiliate_url'        => BonusSnapshot::linkFor($this->resource, $request->integer('site_id') ?: null),

            /*
             * The artwork, absolute. The editor drops this into the banner
             * field the moment the bonus is picked — a bonus email whose
             * image is not the bonus's own is the thing an operator notices
             * last and a reader notices first.
             */
            'banner_image_url'     => BonusImage::fromSnapshot([
                'banner_image' => $this->banner_image,
                'image_path'   => $this->image_path,
            ]),

            'bonuses'              => $this->bonuses,
            'bonus_code'           => $this->bonus_code,
            'wagering_requirement' => $this->wagering_requirement,
            'min_deposit'          => $this->min_deposit,
            'max_cashout'          => $this->max_cashout,
            'expires_at'           => $this->expires_at?->toDateString(),
            'active'               => (bool) $this->active,
        ];
    }
}
