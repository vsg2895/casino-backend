<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests\Concerns;

use App\BonusTemplates\Models\BonusTemplate;

/**
 * Rules for the message blocks, written ONCE.
 *
 * The save request and the preview request validate the same copy, and the
 * preview must never be the stricter of the two — a pane that refuses to
 * render while a URL is half typed is worse than no pane. So the shape lives
 * here and only the required-ness differs, which is the rule the module
 * already follows for subject and sender.
 *
 * Lengths mirror the promotion templates' own, so copy pasted from one
 * feature into the other cannot be rejected or truncated on the way.
 */
trait ValidatesMessageBlocks
{
    /** @return array<string, mixed> */
    protected function messageBlockRules(): array
    {
        return [
            'preheader'   => ['nullable', 'string', 'max:250'],
            'eyebrow_text' => ['nullable', 'string', 'max:120'],
            'heading'     => ['nullable', 'string', 'max:150'],
            'intro_text'  => ['nullable', 'string', 'max:65000'],

            // The banner. A real URL, because this one is an <img src> and a
            // placeholder in it renders as a broken image rather than as a
            // link somebody can still click.
            'hero_image_url' => ['nullable', 'string', 'max:2048', 'url'],

            /*
             * Destinations are plain strings, never the `url` rule: affiliate
             * targets carry tracking macros and `{{site_url}}` placeholders
             * that `url` rejects. Empty falls back to the bonus's own link.
             */
            'hero_url'        => ['nullable', 'string', 'max:2048'],
            'cta_button_text' => ['nullable', 'string', 'max:80'],
            'cta_button_url'  => ['nullable', 'string', 'max:2048'],

            'highlight_text'      => ['nullable', 'string', 'max:120'],
            'offer_terms'         => ['nullable', 'array', 'max:' . BonusTemplate::MAX_OFFER_TERMS],
            'offer_terms.*.label' => ['required_with:offer_terms', 'string', 'max:40'],
            'offer_terms.*.value' => ['required_with:offer_terms', 'string', 'max:40'],

            'secondary_text' => ['nullable', 'string', 'max:65000'],
        ];
    }
}
