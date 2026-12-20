<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Resources;

use App\BonusTemplates\Services\BonusImage;
use App\BonusTemplates\Services\BonusSnapshot;
use App\Models\Casino;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A casino as the builder's picker needs it.
 *
 * Carries what the `{{bonus_*}}` placeholders will resolve to, not just a
 * label: picking a brand should show the operator what their copy will
 * actually say, and a dropdown of names alone makes that a guess.
 *
 * @mixin Casino
 */
class CasinoOptionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'   => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,

            // THE bonus line — `casinos.bonuses`, "60% + 260 FS" — which is
            // what a campaign advertises and what `{{bonus_amount}}` becomes.
            'bonuses' => $this->bonuses,

            /*
             * The link the campaign will actually send, resolved for the brand
             * named in `?site_id=` exactly as the snapshot resolves it: this
             * site's `casino_site` override first, then the casino's own.
             */
            'affiliate_url' => BonusSnapshot::linkFor($this->resource, $request->integer('site_id') ?: null),

            /*
             * The artwork, absolute. The editor drops it into the banner
             * field the moment the casino is picked — a bonus email whose
             * image is not the brand's own is the thing an operator notices
             * last and a reader notices first.
             */
            'banner_image_url' => BonusImage::fromSnapshot([
                'banner_image' => $this->banner_image,
                'image_path'   => $this->image_path,
            ]),

            /*
             * The SQUARE mark, for the multi-casino layout's logo tile — the
             * opposite preference to the banner above, and deliberately so: a
             * 600-wide banner letterboxed into a 72px tile is a sliver, and a
             * square logo stretched across the top of an email is a blur.
             */
            'logo_image_url' => BonusImage::url($this->image_path) !== ''
                ? BonusImage::url($this->image_path)
                : BonusImage::url($this->banner_image),

            'active' => (bool) $this->active,
        ];
    }
}
