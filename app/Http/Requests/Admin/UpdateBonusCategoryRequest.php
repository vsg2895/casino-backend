<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\TypedSlug;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBonusCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name'        => ['sometimes', 'string', 'max:120'],
            /*
             * The public address, editable on purpose.
             *
             * A slug is minted once, from the name, and never regenerated:
             * renaming a category must not move a URL that is already indexed,
             * linked, or sitting in an email that has been sent (see
             * BonusCategory::booted()). This field is the only thing that can
             * move it — which is why it is editable, and why what an editor
             * types here is kept as typed.
             *
             * Sending it EMPTY is the documented "rebuild it from the current
             * name" gesture: the model's saving hook builds a fresh slug
             * whenever the column is blank. That is what the admin's "Build the
             * link from the name" checkbox posts. Either way the
             * controller leaves a 301 behind (SlugRedirectService).
             *
             * Normalised in prepareForValidation() by TypedSlug::normalise(),
             * which lowercases and makes the string URL-safe but LEAVES THE
             * SEPARATORS ALONE: type `no_deposit_offers` and that is what is
             * stored.
             */
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                /*
                 * Hyphens AND underscores, both as typed. The rule accepts
                 * exactly what TypedSlug::normalise() emits, so it can never
                 * reject its own normaliser's output.
                 */
                'regex:/^[a-z0-9]+(?:[-_]+[a-z0-9]+)*$/',
                // `bonusCategory` — the parameter name routes/api.php spells out
                // for this resource, NOT the snake_case one apiResource would
                // derive. Getting it wrong returns null, ignore(null) ignores
                // nothing, and a category then collides with its own slug on
                // every save that does not change it.
                Rule::unique('bonus_categories', 'slug')->ignore($this->route('bonusCategory')),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            /*
             * The stored PATH from the SVG upload endpoint, not a file.
             *
             * The icon goes up on its own request, is sanitised there and
             * written to the public disk; this field only records where it
             * landed. Explicit null clears it, which is how an editor removes
             * an icon without deleting the type.
             */
            'icon_path'   => ['nullable', 'string', 'max:255'],
            'position'    => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'active'      => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Let an editor type words and still get a valid address.
     *
     * A field left empty stays empty — that is the "rebuild it from the name"
     * gesture, not an error.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('slug')) {
            return;
        }

        $slug = TypedSlug::normalise((string) $this->input('slug'));

        $this->merge(['slug' => $slug === '' ? null : $slug]);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.unique' => 'Another bonus category already uses that link. Pick a different one.',
            'slug.regex'  => 'A link may only contain lowercase letters, numbers, hyphens and underscores.',
        ];
    }
}
