<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * "Clear these opt-outs" — either a ticked set of rows, or everything the
 * current filters match.
 *
 * The two modes are mutually exclusive on purpose. A request carrying both
 * would be ambiguous in the dangerous direction: `all` ignores the list and
 * would clear far more than the operator ticked, so it is rejected rather than
 * resolved by precedence.
 */
class BulkClearUnsubscribesRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // `source:id`, or a bare id for a subscriber opt-out. Capped
            // because this is one request body, not a job: the screen sends a
            // page of rows, and "clear everything" is what `all` is for.
            'keys'   => ['array', 'max:500'],
            'keys.*' => ['string', 'max:64'],
            'all'    => ['boolean'],

            // Only read when `all` is true, and then only through the
            // controller's own filter parsing — declared so an unknown value
            // is rejected here rather than silently widening a mass clear.
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'type'    => ['nullable', 'string', 'max:40'],
            'search'  => ['nullable', 'string', 'max:180'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $hasKeys = $this->array('keys') !== [];

            if ($this->boolean('all') && $hasKeys) {
                $validator->errors()->add('all', 'Send either the rows to clear or "all", not both.');
            }

            if (! $this->boolean('all') && ! $hasKeys) {
                $validator->errors()->add('keys', 'Select at least one opt-out to clear.');
            }
        });
    }
}
