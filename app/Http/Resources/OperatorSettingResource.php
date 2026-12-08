<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OperatorSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The parent brand, for the admin's Operator screen.
 *
 * @mixin OperatorSetting
 */
class OperatorSettingResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            // The stored values, so the form edits what is actually in the row
            // rather than a coalesced view of it. An empty address must come
            // back empty, or the admin could never tell it is still unset.
            'operator_name'         => (string) $this->operator_name,
            'operator_domain'       => (string) $this->operator_domain,
            'operator_address'      => (string) ($this->operator_address ?? ''),
            'operator_line_enabled' => (bool) $this->operator_line_enabled,

            // RESOLVED values beside them, so the screen can show exactly what
            // a template will render without re-implementing the coalescing.
            // `operator_line_sample` uses a stand-in site name because the line
            // is per-site and this screen edits the network default.
            'resolved' => [
                'operator_name'        => $this->resource->name(),
                'operator_domain'      => $this->resource->domain(),
                'operator_address'     => $this->resource->address(),
                'verify_url_sample'    => $this->resource->verifyUrl(str_repeat('0', 64)),
                'operator_line_sample' => trim('Example Site is operated by ' . $this->resource->name() . '.'),
            ],

            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
