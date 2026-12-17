<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

use App\BonusTemplates\Http\Requests\Concerns\ValidatesMessageBlocks;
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
    use ValidatesMessageBlocks;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'site_id'   => ['required', 'integer', 'exists:sites,id'],
            // Not restricted to the ACTIVE casinos here: a preview renders
            // whatever is on screen, and the save requests are what refuse a
            // hidden one. A preview must never be the stricter of the two.
            'casino_id' => ['nullable', 'integer', 'exists:casinos,id'],
            'subject'   => ['nullable', 'string', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:255'],
            // Not `email`: the pane renders while the address is being typed.
            'from_email' => ['nullable', 'string', 'max:255'],

            // The same blocks the save takes, minus the banner's `url` rule:
            // a pane that stops rendering halfway through a pasted address
            // would be a worse preview than one showing a broken image.
            ...array_merge($this->messageBlockRules(), [
                'hero_image_url' => ['nullable', 'string', 'max:2048'],
                // Same reason as `from_email` above: the pane keeps rendering
                // while the footer address is being typed.
                'contact_email'  => ['nullable', 'string', 'max:255'],
            ]),
            'audience'  => ['nullable', Rule::in(BonusTemplate::AUDIENCES)],
        ];
    }
}
