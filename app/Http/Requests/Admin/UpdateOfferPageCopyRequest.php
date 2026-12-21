<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\OfferPageCopy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One scope's worth of offer-page copy: `{ texts: { key: value|null, … } }`.
 *
 * PARTIAL BY DESIGN. Only the keys present are touched, so a screen that shows
 * one group can save it without resending the rest, and two operators editing
 * different sections cannot wipe each other's work.
 *
 * A key present with a blank value means CLEAR IT — the controller deletes the
 * row, because a row means "overridden" and an empty string would be a second
 * way to say "not overridden".
 */
class UpdateOfferPageCopyRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'texts'   => ['required', 'array'],
            // The key set is closed: an unknown key would be stored forever and
            // read by nothing.
            'texts.*' => ['nullable', 'string', 'max:600'],
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $v): void {
            /** @var array<string, mixed> $texts */
            $texts = (array) $this->input('texts', []);

            foreach (array_keys($texts) as $key) {
                if (! OfferPageCopy::isKey((string) $key)) {
                    $v->errors()->add('texts.'.$key, "Unknown page-copy key [{$key}].");
                }
            }
        });
    }

    /**
     * The submitted keys, trimmed, with blank normalised to null.
     *
     * @return array<string, string|null>
     */
    public function texts(): array
    {
        $out = [];

        foreach ((array) $this->validated()['texts'] as $key => $value) {
            $trimmed = trim((string) ($value ?? ''));
            $out[(string) $key] = $trimmed === '' ? null : $trimmed;
        }

        return $out;
    }
}
