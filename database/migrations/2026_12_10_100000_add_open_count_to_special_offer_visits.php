<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many opens one visit row stands for.
 *
 * THE DEDUP WINDOW HID A NUMBER. Two hits from the same address on the same
 * offer inside 30 minutes are one row, on purpose — that is what stops a
 * reload and a back-button return from being counted as two visitors. But the
 * second hit then left no trace at all: the row was overwritten in place and
 * the admin showed one visit whether the link had been opened once or forty
 * times. This column is that second hit's trace.
 *
 * DEFAULT 1, NOT 0: the row only exists because the link was opened. Existing
 * rows are therefore correct at the default and the migration backfills
 * nothing — their repeats were never recorded and cannot be invented now.
 *
 * Deliberately NOT a second table. An opens log would let us say WHEN each
 * repeat happened, but the question the screen asks is "how many", the rows
 * are already the platform's highest-volume write, and the table is pruned at
 * 30 days — a per-hit row would multiply that write cost for a number a
 * counter answers. `updated_at` carries the last open for free.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->unsignedInteger('open_count')->default(1)->after('unique_ip_count');
        });
    }

    public function down(): void
    {
        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->dropColumn('open_count');
        });
    }
};
