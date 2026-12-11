<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes every opt-out store readable by one admin screen.
 *
 * Opt-outs live in FIVE places, one per list, and that stays true — each list
 * gates its own sends, so duplicating the state would only let the copies
 * drift. What was missing is the ability to READ them together:
 * {@see \App\Services\UnsubscribeFeed} unions them, ordered by when the person
 * opted out. Two tables could not take part on equal terms:
 *
 *  - `unione_receivers` recorded the DECISION (`status = unsubscribed`) but not
 *    WHEN, so its rows had no position in a time-ordered feed. The column is
 *    backfilled from `updated_at` for rows already opted out — approximate for
 *    history, exact from here on, and the only honest value available.
 *  - `warmup_emails` had no index on `unsubscribed_at`, so filtering the list
 *    down to its opt-outs meant a full scan. The receiver lists already carry
 *    the equivalent index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unione_receivers', function (Blueprint $table): void {
            $table->timestamp('unsubscribed_at')->nullable()->after('last_status');
            $table->index(['unsubscribed_at', 'id'], 'unione_receivers_unsubscribed_idx');
        });

        // Approximate, and deliberately so: `updated_at` is the last time
        // anything about the row changed, which for a row sitting at
        // `unsubscribed` is almost always the webhook that put it there.
        DB::table('unione_receivers')
            ->where('status', 'unsubscribed')
            ->whereNull('unsubscribed_at')
            ->update(['unsubscribed_at' => DB::raw('updated_at')]);

        Schema::table('warmup_emails', function (Blueprint $table): void {
            $table->index(['unsubscribed_at', 'id'], 'warmup_emails_unsubscribed_idx');
        });
    }

    public function down(): void
    {
        Schema::table('warmup_emails', function (Blueprint $table): void {
            $table->dropIndex('warmup_emails_unsubscribed_idx');
        });

        Schema::table('unione_receivers', function (Blueprint $table): void {
            $table->dropIndex('unione_receivers_unsubscribed_idx');
            $table->dropColumn('unsubscribed_at');
        });
    }
};
