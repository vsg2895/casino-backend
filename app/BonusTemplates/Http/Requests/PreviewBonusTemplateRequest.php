<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

use App\BonusTemplates\Models\BonusTemplate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The live preview of a template the operator is still typing.
 *
 * Every copy field is nullable, unlike the save requests: the pane has to
 * render a half-written draft, and a preview that 422s because the subject is
 * momentarily empty is a preview that flickers an error at every keystroke.
 *
 * `site_id` is the exception — it is required, because the branding site is
 * what supplies the palette, the footer and the links, and there is nothing
 * sensible to render without one.
 */
class PreviewBonusTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'site_id'   => ['required', 'integer', 'exists:sites,id'],
            // Not restricted to the selectable set here: a preview renders
            // whatever is on screen, and the save requests are what refuse a
            // special offer. A preview must never be the stricter of the two.
            'bonus_id'  => ['nullable', 'integer', 'exists:special_offers,id'],
            'subject'   => ['nullable', 'string', 'max:255'],
            'preheader' => ['nullable', 'string', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:255'],
            // Not `email`: the pane renders while the address is being typed.
            'from_email' => ['nullable', 'string', 'max:255'],
            'body'      => ['nullable', 'string', 'max:65000'],
            'audience'  => ['nullable', Rule::in(BonusTemplate::AUDIENCES)],
        ];
    }
}
