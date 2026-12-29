<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WHO a bonus template is aimed at: a country tier, and a free-spin tier.
 *
 * The same four columns land on `verification_promotion_emails` in a sibling
 * migration, because ONE selector serves both sections and it has to ask both
 * the same questions. Read this docblock for both.
 *
 * ── THE COUNTRY HALF ───────────────────────────────────────────────────────
 *
 * A template either NAMES COUNTRIES (through the `bonus_template_country`
 * pivot) or is the DEFAULT one (`default_country = 1`). Exactly one of the two,
 * never both and never neither — the Form Request enforces that, because a
 * template that is both would be matched twice at different tiers and one that
 * is neither can never match anybody.
 *
 * `default_country` is a COLUMN rather than "the pivot is empty", and that
 * distinction is the whole reason it exists: an empty pivot is also what a
 * half-saved template looks like, and the two must not be confused. A default
 * template is an explicit statement — "send this when nothing more specific
 * matches" — and an empty one is a mistake.
 *
 * DEFAULT 1 on purpose. Every template that exists when this migration runs
 * becomes a Default-country template, which is exactly what it was before:
 * it matched everybody, and after this it still matches everybody that nothing
 * more specific claims. No campaign changes audience behind an operator's back.
 *
 * ── THE FREE-SPIN HALF ─────────────────────────────────────────────────────
 *
 *   for_free_spin_offer = 0   this template is for people who did NOT sign up
 *                             through a free-spin offer
 *   for_free_spin_offer = 1   it is for people who DID, and then:
 *       all_free_spins_types = 1   any kind of spins
 *       free_spins_type_id         one specific kind
 *
 * Exactly one of those last two, and only while the flag is on. Again the Form
 * Request enforces it, and again DEFAULT 0 means every existing template keeps
 * its present meaning: it is for people without a free-spin signup, which is
 * everybody today, because nothing recorded one until three migrations ago.
 *
 * `all_free_spins_types` is a flag rather than "type is null", for the reason
 * `default_country` is a column: a null type is ALSO what an unfinished
 * template has, and "any kind" is a decision an operator made.
 *
 * ── restrictOnDelete ON THE TYPE ───────────────────────────────────────────
 *
 * Same rule the offer and the subscriber snapshot follow: nulling the type
 * would leave `for_free_spin_offer = 1` with no type and no "all" flag — the
 * one state the application says cannot exist — and the template would start
 * matching nobody while looking active. A type in use by a template cannot be
 * deleted; {@see \App\Models\FreeSpinsType::deletionBlocker()} says so in words.
 *
 * ── THE INDEX ──────────────────────────────────────────────────────────────
 *
 * `(is_active, delay_days, id)` is the selector's own query: candidates are the
 * ACTIVE templates of this section with the SAME DELAY, resolved by LOWEST ID
 * on a tie. All three columns, in that order, so the whole candidate set is
 * read from the index in the order the tie-break wants — no filesort, and no
 * trip to the row for the ordering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->boolean('default_country')->default(true)->after('recipient_scope');
            $table->boolean('for_free_spin_offer')->default(false)->after('default_country');
            $table->boolean('all_free_spins_types')->default(false)->after('for_free_spin_offer');

            $table->foreignId('free_spins_type_id')
                ->nullable()
                ->after('all_free_spins_types')
                ->constrained('free_spins_types')
                ->restrictOnDelete();

            $table->index(['is_active', 'delay_days', 'id'], 'bonus_templates_selector_idx');
        });
    }

    public function down(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropIndex('bonus_templates_selector_idx');
            $table->dropConstrainedForeignId('free_spins_type_id');
            $table->dropColumn(['all_free_spins_types', 'for_free_spin_offer', 'default_country']);
        });
    }
};
