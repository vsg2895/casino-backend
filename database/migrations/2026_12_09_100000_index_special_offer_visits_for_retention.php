<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the two queries the visitor-tracking tables actually run most —
 * and one index that was paying for itself twice.
 *
 * `special_offer_visits` is the fastest-growing table in the schema: a row per
 * view of every Special Offer page across 31 sites, plus one to several rows in
 * `special_offer_visit_ips` for each. Until now nothing indexed `created_at`,
 * and EVERY composite leads with another column (`special_offer_id`, `site_id`,
 * `primary_ip`). A B-tree is only usable from its leftmost column, so the two
 * commonest accesses both scanned the whole table:
 *
 *   - the nightly retention sweep, `WHERE created_at < ?`
 *     ({@see \App\Console\Commands\PruneSpecialOfferVisits});
 *   - the admin listing's default order, `ORDER BY created_at DESC LIMIT 50`,
 *     which is what the screen opens on, plus the "today / 7d / 30d" tiles.
 *
 * Both are cheap today on a young table and get linearly worse every week,
 * which is exactly the kind of thing that is invisible until it is urgent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->index('created_at', 'so_visits_created_at_idx');

            /*
             * The only filter on this table with its own stat tile, so it is
             * asked for twice per screen: once to count and once to list, both
             * ending in `ORDER BY created_at DESC`. `ip_mismatch` deliberately
             * gets no index — it has a filter but no tile, and a second
             * low-cardinality B-tree on a write-heavy table costs every insert
             * to serve a query nobody runs by default.
             */
            $table->index(['vpn_suspected', 'created_at'], 'so_visits_vpn_created_idx');
        });

        Schema::table('special_offer_visits', function (Blueprint $table): void {
            /*
             * REDUNDANT since the day it shipped: `primary_ip` alone is a
             * strict leftmost prefix of so_visits_dedup_idx
             * (primary_ip, special_offer_id, created_at), which answers
             * everything this one could. It was a second B-tree written on
             * every visit for nothing.
             */
            $table->dropIndex('special_offer_visits_primary_ip_index');
        });

        Schema::table('special_offer_visit_ips', function (Blueprint $table): void {
            /*
             * The "top countries" tile is `GROUP BY country_code` with a
             * `COUNT(DISTINCT special_offer_visit_id)`, and the country filter
             * is an EXISTS on the same two columns. With both in one index the
             * tile is answered from the index alone; with `country_code` by
             * itself every matching row had to be fetched to read its visit id.
             *
             * Added before the single-column index is dropped, so the filter is
             * never unindexed in between — the same reason the two statements
             * are not one closure.
             */
            $table->index(['country_code', 'special_offer_visit_id'], 'so_visit_ips_country_visit_idx');
        });

        Schema::table('special_offer_visit_ips', function (Blueprint $table): void {
            $table->dropIndex('special_offer_visit_ips_country_code_index');
        });
    }

    public function down(): void
    {
        Schema::table('special_offer_visit_ips', function (Blueprint $table): void {
            $table->index('country_code', 'special_offer_visit_ips_country_code_index');
        });

        Schema::table('special_offer_visit_ips', function (Blueprint $table): void {
            $table->dropIndex('so_visit_ips_country_visit_idx');
        });

        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->index('primary_ip', 'special_offer_visits_primary_ip_index');
        });

        Schema::table('special_offer_visits', function (Blueprint $table): void {
            $table->dropIndex('so_visits_vpn_created_idx');
            $table->dropIndex('so_visits_created_at_idx');
        });
    }
};
