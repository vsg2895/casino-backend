<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests\Concerns;

use App\BonusTemplates\Models\BonusTemplate;
use Illuminate\Validation\Rule;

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

            /*
             * The "See more" button. Same shape as the pair above — a short
             * label and a plain-string destination — and deliberately NOT the
             * `url` rule, for the reason stated there: these links carry
             * tracking macros and `{{site_url}}` placeholders that `url`
             * rejects.
             *
             * Neither half is `required_with` the other. Half a pair is how an
             * operator leaves the editor mid-thought, and refusing the save
             * would lose the rest of their edits; the renderer simply draws
             * nothing until both are present.
             */
            'see_more_button_text' => ['nullable', 'string', 'max:80'],
            'see_more_button_url'  => ['nullable', 'string', 'max:2048'],

            'highlight_text'      => ['nullable', 'string', 'max:120'],
            'offer_terms'         => ['nullable', 'array', 'max:' . BonusTemplate::MAX_OFFER_TERMS],
            'offer_terms.*.label' => ['required_with:offer_terms', 'string', 'max:40'],
            'offer_terms.*.value' => ['required_with:offer_terms', 'string', 'max:40'],

            'secondary_text' => ['nullable', 'string', 'max:65000'],

            // ── The multi-casino layout ─────────────────────────────────────
            //
            // Validated HERE, in the shared trait, for the reason the class
            // note gives: the preview pane posts the same body the save does,
            // and a pane that refuses to render a row the save would accept is
            // worse than no pane.
            //
            // Nothing here is required. A row is dropped by
            // {@see \App\BonusTemplates\Services\BonusRows} when it has nothing
            // to say, so a half-typed row costs a 422 at no point.
            'layout'     => ['nullable', Rule::in(BonusTemplate::LAYOUTS)],
            'bonus_rows' => ['nullable', 'array', 'max:' . BonusTemplate::MAX_BONUS_ROWS],

            // The casino is not restricted to the ACTIVE ones by a rule: the
            // resolver looks a row's casino up in the selectable set and leaves
            // the operator's own name, logo and link when it finds nothing, so
            // a switched-off casino degrades the row instead of refusing the
            // save of eleven others beside it.
            'bonus_rows.*.casino_id'   => ['nullable', 'integer', 'exists:casinos,id'],
            'bonus_rows.*.casino_name' => ['nullable', 'string', 'max:120'],
            'bonus_rows.*.logo_url'    => ['nullable', 'string', 'max:2048'],
            'bonus_rows.*.button_text' => ['nullable', 'string', 'max:40'],
            // A plain string, never the `url` rule — affiliate targets carry
            // tracking macros and `{{placeholders}}` that `url` rejects.
            'bonus_rows.*.button_url'  => ['nullable', 'string', 'max:2048'],

            'bonus_rows.*.lines'        => ['nullable', 'array', 'max:' . BonusTemplate::MAX_ROW_LINES],
            // Short enough to sit beside a 72px logo without wrapping three
            // times, and long enough for "Valid for up to €10.000".
            'bonus_rows.*.lines.*.text' => ['nullable', 'string', 'max:120'],
            // An emoji is several bytes and up to four code points with a
            // variation selector and a zero-width joiner, so this is generous
            // on purpose.
            'bonus_rows.*.lines.*.icon' => ['nullable', 'string', 'max:16'],

            'row_button_text' => ['nullable', 'string', 'max:40'],

            // ── Parity with the after-verification promotion ────────────────
            // Every rule below mirrors that template's own, for the reason in
            // the class note: copy moved between the two features must not be
            // rejected on arrival.

            'confirmation_text' => ['nullable', 'string', 'max:200'],

            // The second button, under the banner. Same split as the CTA pair:
            // the label is short copy, the destination is a plain string
            // because affiliate links carry macros `url` would reject.
            'top_button_text' => ['nullable', 'string', 'max:80'],
            'top_button_url'  => ['nullable', 'string', 'max:2048'],

            'disclaimer_text'         => ['nullable', 'string', 'max:65000'],
            'responsible_notice_text' => ['nullable', 'string', 'max:65000'],

            // ── Footer ──────────────────────────────────────────────────────
            'footer_tagline'           => ['nullable', 'string', 'max:65000'],
            'footer_links'             => ['nullable', 'array', 'max:' . BonusTemplate::MAX_FOOTER_LINKS],
            'footer_links.*.label'     => ['required_with:footer_links', 'string', 'max:40'],
            'footer_links.*.url'       => ['required_with:footer_links', 'string', 'max:2048'],
            'affiliate_disclosure_text' => ['nullable', 'string', 'max:65000'],
            'reason_text'              => ['nullable', 'string', 'max:255'],
            'age_disclaimer_text'      => ['nullable', 'string', 'max:255'],
            'postal_address'           => ['nullable', 'string', 'max:255'],

            /*
             * A REAL address, because the footer renders it as `mailto:` and a
             * malformed one produces a link that silently opens an empty
             * compose window. Nullable: empty means inherit the branding
             * site's, which is what every campaign did before this field
             * existed.
             */
            'contact_email' => ['nullable', 'string', 'email', 'max:255'],

            'email_preferences_label' => ['nullable', 'string', 'max:60'],
            'email_preferences_url'   => ['nullable', 'string', 'max:2048'],
            'copyright_text'          => ['nullable', 'string', 'max:255'],
            'unsubscribe_label'       => ['nullable', 'string', 'max:60'],

            // ── Typography ──────────────────────────────────────────────────
            // Bounded, not free: body copy under 12px is unreadable on a phone
            // and a button label over 24px wraps inside a 280px pill.
            'intro_text_font_size' => [
                'nullable', 'integer',
                'min:' . BonusTemplate::INTRO_TEXT_MIN_SIZE,
                'max:' . BonusTemplate::INTRO_TEXT_MAX_SIZE,
            ],
            'button_text_font_size' => [
                'nullable', 'integer',
                'min:' . BonusTemplate::BUTTON_TEXT_MIN_SIZE,
                'max:' . BonusTemplate::BUTTON_TEXT_MAX_SIZE,
            ],

            // ── Palette ─────────────────────────────────────────────────────
            // Null means INHERIT the branding site's colour, so none of these
            // is required and none carries a default here.
            ...$this->colorRules(),

            /*
             * Which optional blocks are switched off.
             *
             * Constrained to the declared list rather than accepted as free
             * strings: an unknown name would be stored, ignored by the
             * renderer, and reappear in the editor as a toggle for a field
             * nobody can find.
             */
            'hidden_blocks'   => ['nullable', 'array'],
            'hidden_blocks.*' => ['string', Rule::in(BonusTemplate::OPTIONAL_BLOCKS)],
        ];
    }

    /**
     * One rule per palette column, plus the optional intro panel.
     *
     * Generated from the model's own list so a colour added there cannot be
     * saved without a rule — the failure mode otherwise is silent: the column
     * exists, the editor sends it, validation drops it, and the picker springs
     * back to the inherited colour on the next load.
     *
     * @return array<string, mixed>
     */
    private function colorRules(): array
    {
        $rules = [];

        // `row_tile_color` and the two "See more" colours ride along although
        // they have no branding counterpart: they are still colours the
        // operator picks, and the one place the format is enforced should be
        // the one place.
        foreach ([
            ...BonusTemplate::COLOR_FIELDS,
            'intro_text_background_color',
            'row_tile_color',
            'see_more_button_color',
            'see_more_button_text_color',
        ] as $field) {
            // `#rgb`, `#rrggbb` or `#rrggbbaa` — the three forms the admin's
            // colour input can produce. Anything else is a paste from a design
            // tool and is rejected loudly rather than rendered as broken CSS.
            $rules[$field] = ['nullable', 'string', 'max:32', 'regex:/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/'];
        }

        return $rules;
    }
}
