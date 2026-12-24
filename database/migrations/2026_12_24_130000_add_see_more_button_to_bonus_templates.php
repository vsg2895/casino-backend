<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An optional "See more" button, for BOTH layouts.
 *
 * WHAT IT IS FOR. Every button this template already has points at the OFFER:
 * the top button under the banner, the CTA above the ticket, and — in the
 * multi layout — one per row. There was no way to send a reader anywhere else,
 * so a campaign could not say "and here is the rest of what we have". This is
 * that button: a label and a destination the operator chooses, and nothing
 * about it is derived from the casino.
 *
 * ── WHY IT IS THE FIRST BUTTON WITH NO FALLBACK LINK ───────────────────────
 *
 * `top_button_url` and `cta_button_url` both fall back to the offer's own URL
 * when left empty, because those buttons are ABOUT the offer and one with no
 * destination would be a dead control. This one is the opposite: a "See more"
 * that lands on the same page as "Claim your bonus" is not a second
 * destination, it is a duplicate of the first. So the pair renders only when
 * the operator has filled BOTH halves, and an empty link hides the button
 * rather than inheriting one. {@see \App\BonusTemplates\Services\BonusTemplateEmailService}
 *
 * ── BOTH LAYOUTS, UNLIKE THE OTHER TWO BUTTONS ─────────────────────────────
 *
 * The single layout's top button and CTA are hidden in the multi layout: there
 * the offers are the rows, and a global button above them would be a seventh
 * offer in a message about six. "See more" has the opposite relationship to the
 * list — it sits BELOW it and points away from all of them — so it is drawn by
 * both Blades, and the editor shows it for both.
 *
 * ── NULLABLE, NO DEFAULT ───────────────────────────────────────────────────
 *
 * Both columns are null on every existing campaign, which is "not set", which
 * renders nothing. No message changes on its next send. A DEFAULT label here
 * would have put a new button into every campaign already written — the one
 * mistake this feature cannot make, because these messages go to real
 * subscribers without anybody opening the editor again.
 *
 * ── THE URL IS `TEXT`, NOT varchar(2048), AND IT HAS TO BE ────────────────
 *
 * Every other URL column here is varchar(2048) and this one cannot be: the
 * table's varchar columns already occupy 62,388 of InnoDB's 65,535-byte ROW
 * limit, which is a budget shared by every varchar in the row regardless of
 * what is stored. Another 2048 (×4 for utf8mb4 = 8,192 bytes) overflows it, and
 * MySQL refuses the ALTER with "Row size too large".
 *
 * TEXT is stored off-row and contributes only a pointer to that budget, so it
 * fits. Nothing else changes: the Form Request still caps the value at 2048
 * characters, so the field behaves exactly like its neighbours.
 *
 * WHOEVER ADDS THE NEXT FIELD HERE should know the table has roughly 2 KB of
 * varchar headroom left — about two more single-line columns. The one after
 * that must be TEXT as well, or it will fail the same way.
 *
 * The label stays varchar(255), like every other single-line block, because it
 * fits and because short copy belongs in-row.
 *
 * No index — like every other block, this is read by id to render one message
 * and is never a predicate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->string('see_more_button_text')->nullable()->after('cta_button_url');
            // TEXT, not string(2048) — see the row-size note above.
            $table->text('see_more_button_url')->nullable()->after('see_more_button_text');
        });
    }

    public function down(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropColumn(['see_more_button_text', 'see_more_button_url']);
        });
    }
};
