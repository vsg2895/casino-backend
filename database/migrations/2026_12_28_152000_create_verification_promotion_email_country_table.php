<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which countries a post-verification promotion template is aimed at.
 *
 * The twin of `bonus_template_country`, same shape and same rules — read that
 * migration for the argument: why it is a pivot and not a string, why the
 * `europe` and `worldwide` pseudo-rows are selectable and are tiers of their
 * own, why {@see \App\Models\Country::collapseWorldwide()} is deliberately NOT
 * applied to a template's list, and why the pair is the primary key.
 *
 * ── EVERY IDENTIFIER HERE IS NAMED BY HAND ─────────────────────────────────
 *
 * Because the model's name is long. The Laravel convention would call this
 * table `country_verification_promotion_email` and then name its foreign key
 * `country_verification_promotion_email_verification_promotion_email_id_foreign`
 * — 73 characters, and MySQL's identifier limit is 64. The migration created
 * the table and then failed on the first ALTER, which is the worst possible
 * place to stop (2026-12-28).
 *
 * So the table is named for what it holds rather than by convention, and both
 * foreign keys and the primary key carry short explicit names. The relation on
 * the model therefore has to state this table name — it cannot be inferred.
 *
 * ── cascadeOnDelete BOTH WAYS ──────────────────────────────────────────────
 *
 * A deleted template takes its targeting with it, and a deleted country stops
 * being targetable. Neither leaves a row pointing at nothing — unlike a
 * free-spin type, where the reference IS the fact and deletion is refused.
 *
 * `verification_promotion_emails` does NOT soft-delete, so this cascade is
 * final rather than deferred until a force-delete, which is the one difference
 * from the bonus-template twin.
 */
return new class extends Migration
{
    /** Short enough that every derived identifier fits MySQL's 64 characters. */
    private const string TABLE = 'verification_promotion_countries';

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('verification_promotion_email_id');
            $table->unsignedBigInteger('country_id');

            $table->primary(['verification_promotion_email_id', 'country_id'], 'vpc_primary');

            $table->foreign('verification_promotion_email_id', 'vpc_template_fk')
                ->references('id')->on('verification_promotion_emails')
                ->cascadeOnDelete();

            $table->foreign('country_id', 'vpc_country_fk')
                ->references('id')->on('countries')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
