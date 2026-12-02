<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\ReceiverTag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creating or renaming a tag.
 *
 * Uniqueness is judged on the SLUG, never the name: "Black Friday" and
 * "black friday" are one tag, and letting both exist would quietly split an
 * audience in half at send time.
 */
class StoreReceiverTagRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Route is already behind auth:sanctum.
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $tag = $this->route('receiver_tag');

        return [
            'name'        => ['required', 'string', 'max:' . ReceiverTag::MAX_NAME_LENGTH],
            'slug'        => [
                'nullable',
                'string',
                'max:' . ReceiverTag::MAX_NAME_LENGTH,
                Rule::unique('receiver_tags', 'slug')->ignore($tag instanceof ReceiverTag ? $tag->id : null),
            ],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.unique' => 'A tag with that name already exists. Use it rather than making a second one.',
            'name.required' => 'Give the tag a name.',
        ];
    }

    /**
     * The slug is derived here rather than left to the model, so the unique
     * rule above has something to check. Without this the rule would only ever
     * see the slug an API client happened to send.
     */
    protected function prepareForValidation(): void
    {
        $slug = is_string($this->slug) ? trim($this->slug) : '';

        $this->merge([
            'slug' => $slug === '' ? ReceiverTag::slugFor((string) $this->name) : ReceiverTag::slugFor($slug),
        ]);
    }
}
