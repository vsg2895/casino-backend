<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating a free-spin type.
 *
 * Two fields, and the only interesting one is uniqueness — see the message
 * below for why it is worth a sentence of its own rather than Laravel's
 * default.
 */
class StoreFreeSpinsTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /*
             * Unique, and enforced in the database too (see the migration).
             *
             * Two types called "100 free spins" are indistinguishable on every
             * screen that shows one — an operator picking from a dropdown with
             * two identical entries cannot know which offer or which template is
             * pointing at which. The rule is here so the admin gets a sentence
             * instead of an SQLSTATE; the index is there because the request is
             * not the only writer.
             */
            'name'        => ['required', 'string', 'max:120', Rule::unique('free_spins_types', 'name')],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Collapse the whitespace a name was typed with.
     *
     * "100  free spins" and "100 free spins " are the same type to a person and
     * two different rows to a unique index, so the trim has to happen before the
     * rule runs — a rule cannot change the value it checks. Inner runs are
     * collapsed for the same reason: the duplicate this constraint exists to
     * stop is a human retyping a name, and a human does not see double spaces.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge(['name' => preg_replace('/\s+/u', ' ', trim((string) $this->input('name')))]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.unique' => 'A free spins type with that name already exists. Rename that one, or pick a different name.',
        ];
    }
}
