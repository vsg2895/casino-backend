<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The same four targeting columns `bonus_templates` gained, on the
 * post-verification promotion.
 *
 * Deliberately identical in name, type and default, because ONE selector serves
 * both sections and it reads these columns through one interface. A difference
 * here — a `targets_default_country` on one table and a `default_country` on the
 * other — would mean two code paths for one rule, and the two would drift.
 *
 * {@see 2026_12_28_140000_add_targeting_to_bonus_templates_table} carries the
 * full argument for each column: why `default_country` is a column rather than
 * "the pivot is empty", why `all_free_spins_types` is a flag rather than "the
 * type is null", and why the type is restrictOnDelete.
 *
 * The defaults matter the same way: 1 for `default_country` and 0 for
 * `for_free_spin_offer` mean the template running today becomes a
 * Default-country, no-free-spins template — which matches everybody, which is
 * exactly what it did before. The migration changes no campaign's audience.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_promotion_emails', function (Blueprint $table): void {
            $table->boolean('default_country')->default(true)->after('include_existing');
            $table->boolean('for_free_spin_offer')->default(false)->after('default_country');
            $table->boolean('all_free_spins_types')->default(false)->after('for_free_spin_offer');

            $table->foreignId('free_spins_type_id')
                ->nullable()
                ->after('all_free_spins_types')
                ->constrained('free_spins_types')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('verification_promotion_emails', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('free_spins_type_id');
            $table->dropColumn(['all_free_spins_types', 'for_free_spin_offer', 'default_country']);
        });
    }
};
