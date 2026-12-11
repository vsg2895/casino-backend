<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A bonus campaign picks a CASINO, not one of its offers.
 *
 * The builder listed every non-special offer, which meant choosing between
 * "Daily Cashback" and "Crypto Weekend Reload" on the same brand before
 * writing a word — while the thing a campaign is actually about is the casino
 * and the headline bonus it advertises (`casinos.bonuses`, the "60% + 260 FS"
 * field every casino carries).
 *
 * The existing choice is not lost: each campaign keeps the casino its offer
 * belonged to, which is the same brand it was already mailing. `bonus_id`
 * then goes, because leaving a dead column beside `casino_id` is an invitation
 * to write to it. `down()` restores the column but NOT which offer it held —
 * the offer id is gone the moment this runs, and pretending otherwise would be
 * worse than saying so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->foreignId('casino_id')
                ->nullable()
                ->after('site_id')
                ->constrained('casinos')
                // Same rule the offer had: the snapshot is what the email
                // renders from, so losing the source row must not destroy a
                // campaign that has already sent.
                ->nullOnDelete();
        });

        // A correlated subquery, not `update ... join`: the suite runs on
        // SQLite, which has no join syntax in UPDATE, and this form says the
        // same thing on both engines.
        DB::statement('
            update bonus_templates
            set casino_id = (
                select o.casino_id from special_offers o where o.id = bonus_templates.bonus_id
            )
            where bonus_id is not null
        ');

        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bonus_id');
        });
    }

    public function down(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->foreignId('bonus_id')
                ->nullable()
                ->after('site_id')
                ->constrained('special_offers')
                ->nullOnDelete();
        });

        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('casino_id');
        });
    }
};
