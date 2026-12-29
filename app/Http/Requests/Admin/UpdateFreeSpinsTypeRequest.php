<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Editing a free-spin type.
 *
 * The same two fields as {@see StoreFreeSpinsTypeRequest} with two differences,
 * and both of them matter:
 *
 *   `sometimes` on `name`, so a PATCH that only changes the description does
 *   not have to resend the name — and, more importantly, so an absent name is
 *   never read as an attempt to blank it.
 *
 *   `ignore()` on the unique rule, so saving a type without touching its name
 *   does not collide with itself. Without it, every edit of an existing type
 *   would fail validation on its own name.
 */
class UpdateFreeSpinsTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:120',
                Rule::unique('free_spins_types', 'name')->ignore($this->route('freeSpinsType')),
            ],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** {@see StoreFreeSpinsTypeRequest::prepareForValidation()} for why. */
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
