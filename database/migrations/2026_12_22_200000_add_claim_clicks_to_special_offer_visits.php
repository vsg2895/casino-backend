<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this visit went on to press Claim, and how often.
 *
 * THE GAP THIS CLOSES. Until now a row said only that an offer page was
 * OPENED. Opening is cheap — a visitor who read the terms and left looks
 * exactly like one who took the bonus, so the screen could rank offers by
 * traffic but never by whether that traffic converted. This column is the
 * second half of the funnel.
 *
 * DEFAULT 0, NOT 1 — the opposite of `open_count` and for the same reason.
 * A row exists because the page was opened, so its open count starts at one;
 * nothing can be assumed about a click, and every row that predates this
 * migration genuinely has no click on record. Zero is the truth for them, and
 * a backfill would be an invention.
 *
 * `last_claim_click_at` rather than a log table, matching the decision made
 * for `open_count`: these rows are the platform's highest-volume write and are
 * pruned at 30 days, so a row per click would multiply that cost to answer a
 * question a counter and a timestamp already answer. It is nullable because
 * "never clicked" has to be distinguishable from "clicked at an unknown time",
 * which a zero-date would not do.
 *
 * NOT an index. The counter is read in aggregate over a window that
 * `created_at` already indexes, and this table is written far more often than
 * it is queried — a third index would be paid on every visit to speed up a
 * screen one person opens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->unsignedInteger('claim_clicks')->default(0)->after('open_count');
            $table->timestamp('last_claim_click_at')->nullable()->after('claim_clicks');
        });
    }

    public function down(): void
    {
        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->dropColumn(['claim_clicks', 'last_claim_click_at']);
        });
    }
};
