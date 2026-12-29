<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an offer as a free-spin offer, and says which kind.
 *
 * ── WHAT THE PAIR MEANS ────────────────────────────────────────────────────
 *
 * `is_free_spin_offer` is the switch; `free_spins_type_id` is the answer it
 * demands. Checked means the offer gives free spins and MUST name a type;
 * unchecked means it does not and the type is NULL. Nothing else is a legal
 * state, and the Form Request enforces that on every write — see
 * StoreSpecialOfferRequest.
 *
 * Both are only meaningful on an offer in the **Special Offers** bonus
 * category, identified by its SLUG (`special-offers`) and never by its display
 * name, which an operator may rename at any time. The admin shows the switch
 * only there and the backend clears the pair when the category moves away from
 * it — a flag left behind on a recategorised offer would keep targeting email at
 * people who are no longer being offered spins.
 *
 * ── WHY IT IS NOT A BOOLEAN ALONE ──────────────────────────────────────────
 *
 * Because the point is not "does this give spins" but "WHICH spins", and the
 * whole targeting chain compares types: the offer's type is snapshot onto a
 * subscriber who signs up from its page, and a template is aimed at that type.
 * A boolean would make every free-spin offer interchangeable, which is exactly
 * the distinction the brief is asking for.
 *
 * The switch is still its own column rather than being inferred from a non-null
 * type, because the two answer different questions and an operator can turn the
 * offer off without losing which type it was — and because `type IS NOT NULL` as
 * a flag silently makes "free-spin offer with no type yet" unrepresentable
 * during an edit.
 *
 * ── restrictOnDelete, NOT nullOnDelete ─────────────────────────────────────
 *
 * Deliberately stricter than `special_offers.bonus_category_id`, which is
 * nullOnDelete so that deleting a heading does not delete what was filed under
 * it. Here, nulling the type would leave `is_free_spin_offer = 1` with no type —
 * the one state the application says cannot exist — and the offer would start
 * matching every free-spin template instead of its own. So the type cannot be
 * deleted while an offer names it; {@see \App\Models\FreeSpinsType} turns that
 * into a sentence instead of an SQLSTATE.
 *
 * ── THE INDEX ──────────────────────────────────────────────────────────────
 *
 * `(bonus_category_id, is_free_spin_offer)` serves the one query this pair
 * creates: "the free-spin offers in the Special Offers category", which is what
 * the admin's filter and any audit of the targeting data asks. Leading with the
 * category because that is the selective column — the flag has two values.
 *
 * No index on `free_spins_type_id` beyond the foreign key's own: it is read per
 * offer, by id, through a row already in hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('special_offers', function (Blueprint $table): void {
            $table->boolean('is_free_spin_offer')->default(false)->after('bonus_code');

            $table->foreignId('free_spins_type_id')
                ->nullable()
                ->after('is_free_spin_offer')
                ->constrained('free_spins_types')
                ->restrictOnDelete();

            $table->index(['bonus_category_id', 'is_free_spin_offer'], 'special_offers_free_spin_idx');
        });
    }

    public function down(): void
    {
        Schema::table('special_offers', function (Blueprint $table): void {
            $table->dropIndex('special_offers_free_spin_idx');
            $table->dropConstrainedForeignId('free_spins_type_id');
            $table->dropColumn('is_free_spin_offer');
        });
    }
};
