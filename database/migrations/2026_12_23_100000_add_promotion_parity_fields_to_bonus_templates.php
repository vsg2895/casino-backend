<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bring the Bonus Template Builder up to the after-verification promotion's
 * field set.
 *
 * The two templates always rendered the same KIND of message — eyebrow,
 * heading, intro, banner, offer ticket, closing paragraph — but the bonus
 * builder stopped there. Everything below the fold (the disclaimer, the
 * responsible-gambling notice, the whole footer identity) and the entire
 * palette were READ from the branding site's `site_promotion_emails` row, so an
 * operator editing a campaign could not touch them: the Bonus Templates screen
 * had no Footer section and no Colours section at all.
 *
 * ── EVERY COLUMN HERE IS NULLABLE, AND THAT IS THE COMPATIBILITY STORY ──────
 *
 * Null does not mean "empty", it means INHERIT — the branding row's value, then
 * that feature's own design default. {@see
 * \App\BonusTemplates\Services\BonusTemplateEmailService::inherit()} is the one
 * place that chain lives.
 *
 * So a campaign written before this migration keeps rendering byte-for-byte as
 * it does today: all 33 columns are null, every one of them falls through to
 * the branding row, and that is exactly what the service read before. An
 * operator who never opens the new sections never changes a message. The moment
 * they type into one, that campaign owns that field and stops tracking the
 * brand — which is the point of asking for the field.
 *
 * A DEFAULT on the palette columns would have broken precisely that: every
 * existing campaign would have silently switched from its brand's colours to
 * the generic ones on the next send.
 *
 * ── Column types follow `verification_promotion_emails`, not guesswork ──────
 *
 * URLs are 2048 (the existing hero_url here, and every URL column in that
 * table); single-line copy is 255; anything an operator writes a paragraph into
 * is TEXT. `footer_links` and `hidden_blocks` are JSON, like `offer_terms`
 * beside them. The two font sizes are small unsigned ints with no default, so
 * "not set" stays distinguishable from "set to the default size" and the
 * renderer's own constant remains the single source of that number.
 *
 * No indexes. Not one of these is ever a predicate — the dispatcher selects on
 * (is_active, delay_days) and the recipient sweep never reads this table at
 * all. These columns are only ever read by id, to render one message.
 */
return new class extends Migration
{
    /**
     * Single-line copy, 255.
     *
     * @var list<string>
     */
    private const array STRING_COLUMNS = [
        'top_button_text',
        'header_brand_text',
        'confirmation_text',
        'reason_text',
        'age_disclaimer_text',
        'postal_address',
        'contact_email',
        'email_preferences_label',
        'copyright_text',
        'unsubscribe_label',
    ];

    /**
     * Links, 2048 — matching `hero_url` already on this table.
     *
     * @var list<string>
     */
    private const array URL_COLUMNS = [
        'top_button_url',
        'email_preferences_url',
    ];

    /**
     * Paragraphs. Each supports the house `**bold**` syntax, so an operator
     * writing three sentences must not hit a 255 ceiling mid-word.
     *
     * @var list<string>
     */
    private const array TEXT_COLUMNS = [
        'disclaimer_text',
        'responsible_notice_text',
        'footer_tagline',
        'affiliate_disclosure_text',
    ];

    /**
     * The palette, one column per painted surface.
     *
     * 32 chars rather than 7: the admin writes `#rrggbb`, but a value pasted
     * from a design tool can arrive as `rgba(…)` and truncating a colour
     * mid-channel produces a silently wrong one instead of a rejected one.
     *
     * @var list<string>
     */
    private const array COLOR_COLUMNS = [
        'background_color',
        'body_background_color',
        'header_color',
        'heading_color',
        'text_color',
        'secondary_text_color',
        'muted_text_color',
        'button_color',
        'accent_color',
        'footer_background_color',
        'footer_text_color',
        'footer_link_color',
        // Not part of the palette proper: the optional panel behind the intro
        // paragraph, where null genuinely means "no panel" rather than "some
        // default colour".
        'intro_text_background_color',
    ];

    public function up(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            // Anchored after the block it belongs with, so `DESCRIBE` reads in
            // the order the email renders.
            foreach (self::STRING_COLUMNS as $column) {
                if (! Schema::hasColumn('bonus_templates', $column)) {
                    $table->string($column)->nullable();
                }
            }

            foreach (self::URL_COLUMNS as $column) {
                if (! Schema::hasColumn('bonus_templates', $column)) {
                    $table->string($column, 2048)->nullable();
                }
            }

            foreach (self::TEXT_COLUMNS as $column) {
                if (! Schema::hasColumn('bonus_templates', $column)) {
                    $table->text($column)->nullable();
                }
            }

            foreach (self::COLOR_COLUMNS as $column) {
                if (! Schema::hasColumn('bonus_templates', $column)) {
                    $table->string($column, 32)->nullable();
                }
            }

            // Ordered [{label,url}] footer navigation, beside `offer_terms`.
            if (! Schema::hasColumn('bonus_templates', 'footer_links')) {
                $table->json('footer_links')->nullable();
            }

            /*
             * The subset of optional blocks currently switched OFF.
             *
             * Hiding never clears the field's own column, so restoring a block
             * is a toggle and not a retype — the same contract
             * `verification_promotion_emails.hidden_blocks` carries, and the
             * reason both are a list of names rather than a boolean per field.
             */
            if (! Schema::hasColumn('bonus_templates', 'hidden_blocks')) {
                $table->json('hidden_blocks')->nullable();
            }

            // No default: 0 and "unset" must stay distinguishable, so the
            // renderer's own constant is the only place the default size lives.
            if (! Schema::hasColumn('bonus_templates', 'intro_text_font_size')) {
                $table->unsignedSmallInteger('intro_text_font_size')->nullable();
            }

            if (! Schema::hasColumn('bonus_templates', 'button_text_font_size')) {
                $table->unsignedSmallInteger('button_text_font_size')->nullable();
            }
        });
    }

    public function down(): void
    {
        $columns = [
            ...self::STRING_COLUMNS,
            ...self::URL_COLUMNS,
            ...self::TEXT_COLUMNS,
            ...self::COLOR_COLUMNS,
            'footer_links',
            'hidden_blocks',
            'intro_text_font_size',
            'button_text_font_size',
        ];

        $present = array_values(array_filter(
            $columns,
            static fn (string $column): bool => Schema::hasColumn('bonus_templates', $column),
        ));

        if ($present === []) {
            return;
        }

        Schema::table('bonus_templates', function (Blueprint $table) use ($present): void {
            $table->dropColumn($present);
        });
    }
};
