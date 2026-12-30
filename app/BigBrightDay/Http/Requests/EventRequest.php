<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Requests;

use App\BigBrightDay\Models\BbdEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating or editing an event in the admin.
 *
 * ── THE SLUG IS NOT A FIELD ────────────────────────────────────────────────
 *
 * It is derived from the title once, by `BbdEvent::uniqueSlug()`, and never
 * changes afterwards. It is in the public path AND in every link this company
 * has already emailed, so an editable slug is a way to break a link somebody
 * is holding — the same rule `sites.slug` follows.
 *
 * ── A PAST DATE IS ALLOWED ON AN EDIT AND REFUSED ON A CREATE ──────────────
 *
 * Creating an event that has already happened is a typo. Editing one is
 * ordinary: an event last month still has a record, and fixing its
 * description must not be refused because the date has passed.
 */
class EventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $isCreate = $this->isMethod('POST');

        return [
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'type'  => ['required', 'string', Rule::in((array) config('bigbrightday.interests'))],
            'description' => ['nullable', 'string', 'max:4000'],

            'starts_at' => array_values(array_filter([
                'required',
                'date',
                $isCreate ? 'after:now' : null,
            ])),

            // "venue to be confirmed" is a real state the design names, so an
            // empty venue is a value rather than a missing field.
            'venue'      => ['nullable', 'string', 'max:200'],
            'image_path' => ['nullable', 'string', 'max:255'],

            'status' => ['required', Rule::in(BbdEvent::STATUSES)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'starts_at.after' => 'A new event has to start in the future. To record one that already happened, create it and then edit the date.',
            'type.in'         => 'Pick one of the event types the subscribe form offers, or nobody can have asked about it.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'title' => trim((string) $this->input('title')),
            'venue' => ($v = trim((string) $this->input('venue'))) === '' ? null : $v,
        ]);
    }
}
