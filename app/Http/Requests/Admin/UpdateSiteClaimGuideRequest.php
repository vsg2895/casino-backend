<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\SiteClaimGuide;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The claim block's nine fields for one site.
 *
 * EVERY FIELD IS OPTIONAL AND NULLABLE, and that is the feature rather than
 * laxness: an empty field means "use the default", so the form can be saved
 * with one sentence changed and eight left alone.
 *
 * Blank is normalised to NULL in {@see prepareForValidation()}, so a field an
 * operator cleared and a field they never touched are stored identically and
 * `valueFor()` has one emptiness test to make instead of two.
 */
class UpdateSiteClaimGuideRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $rules = [];

        foreach (array_keys(SiteClaimGuide::DEFAULTS) as $column) {
            // Titles sit inside a fixed-width card and break its layout long
            // before the column would reject them; bodies are a sentence or
            // two. Both limits are presentational, not storage.
            $rules[$column] = str_ends_with($column, '_body')
                ? ['nullable', 'string', 'max:500']
                : ['nullable', 'string', 'max:120'];
        }

        return $rules;
    }

    protected function prepareForValidation(): void
    {
        $clean = [];

        foreach (array_keys(SiteClaimGuide::DEFAULTS) as $column) {
            if (! $this->has($column)) {
                continue;
            }

            $value = trim((string) $this->input($column, ''));
            $clean[$column] = $value === '' ? null : $value;
        }

        $this->merge($clean);
    }
}
