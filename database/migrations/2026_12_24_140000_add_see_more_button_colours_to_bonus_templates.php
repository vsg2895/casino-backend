<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colours for the "See more" button.
 *
 * The button shipped with its label and link editable and its colours fixed to
 * the palette's `accent_color`, drawn as an outline. These two columns make the
 * appearance an operator's choice as well, without disturbing the campaigns
 * already written.
 *
 * ── WHY TWO COLUMNS AND NOT ONE ────────────────────────────────────────────
 *
 *   see_more_button_text_color — the LABEL, and the outline around it. They are
 *     one value because on an outlined button they are one visual thing: a
 *     border in a different colour from the word inside it reads as a mistake.
 *
 *   see_more_button_color — the FILL behind the label. Null is not a colour
 *     here, it means NO FILL, which is the outlined button the feature shipped
 *     with. Setting it turns the same button solid; the label colour then wants
 *     to be something that reads on it, which is why the two are separate
 *     controls rather than one "colour".
 *
 * So: nothing set = today's outlined accent button, byte for byte. Label colour
 * alone = an outlined button in another colour. Both = a solid button.
 *
 * ── NOT IN THE INHERITED PALETTE, ON PURPOSE ───────────────────────────────
 *
 * `BonusTemplate::COLOR_FIELDS` are the colours that fall through to the
 * branding site's promotion row when null, because that row has a column of the
 * same name. These two have no counterpart there — the site templates have no
 * "See more" button — so a null here can only mean "use the design default",
 * never "ask the brand". Same shape as `row_tile_color`, which rides beside the
 * palette for the same reason and is validated with it.
 *
 * varchar(32), matching every other colour column in this table: `#rgb`,
 * `#rrggbb` and `#rrggbbaa` are what the admin's colour input can produce, and
 * the Form Request rejects anything else. 2 × 32 characters is ~256 bytes of
 * the table's remaining row budget, which the previous migration measured at
 * roughly 2 KB — these fit, and the note there still stands for whatever comes
 * next.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->string('see_more_button_color', 32)->nullable()->after('see_more_button_url');
            $table->string('see_more_button_text_color', 32)->nullable()->after('see_more_button_color');
        });
    }

    public function down(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropColumn(['see_more_button_color', 'see_more_button_text_color']);
        });
    }
};
