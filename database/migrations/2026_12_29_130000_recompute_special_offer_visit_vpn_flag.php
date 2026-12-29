<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Re-answer `vpn_suspected` for every visit already recorded.
 *
 * ── WHY ────────────────────────────────────────────────────────────────────
 *
 * The flag is STORED, not computed on read — the admin filters and sorts on it
 * and there is an index leading with it — so narrowing its definition changes
 * nothing about the rows that already exist. Without this migration the screen
 * would report one rule for traffic arriving after the deploy and the old one
 * for everything before it, in the same column, with no way to tell which rule
 * a given row was judged by.
 *
 * ── WHAT CHANGED ───────────────────────────────────────────────────────────
 *
 * It was `ip_mismatch OR (ANY public address on this visit is a proxy, a VPN
 * or a hosting range)`. Both halves were true on essentially every visit, and
 * neither was about the visitor:
 *
 *   every visit records `remote_addr`, which on this platform is Cloudflare's
 *   edge or the load balancer, and the proxy headers resolve to the Next.js
 *   server — all hosting ranges by definition, so the "any address" test was
 *   really testing our own infrastructure;
 *
 *   and the visitor's address beside our server's address is two different
 *   IPv4 addresses on one visit, so `ip_mismatch` was true as well.
 *
 * Production read 95% of all traffic as VPN. It is now the verdict on the
 * PRIMARY address alone — `X-Visitor-IP`, the address the site's own server
 * states about the browser that called it. `ip_mismatch` is untouched: it is a
 * real signal about the path, it stays stored, filterable and displayed, and
 * it is simply no longer confused with "this person is behind a VPN".
 *
 * See App\Models\SpecialOfferVisit::refreshDerivedFlags(), which is the one
 * definition this statement has to agree with.
 *
 * ── SAFE AND REPEATABLE ────────────────────────────────────────────────────
 *
 * One UPDATE with a correlated EXISTS — no model hydration, no provider calls,
 * nothing billed. It touches a table bounded by a thirty-day retention window,
 * and running it twice produces the same answer.
 *
 * `down()` restores the OLD, wider rule, so a rollback puts the column back the
 * way the previous release expects to read it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('special_offer_visits')->update([
            'vpn_suspected' => DB::raw(
                'EXISTS ('
                . ' SELECT 1 FROM special_offer_visit_ips p'
                . ' WHERE p.special_offer_visit_id = special_offer_visits.id'
                . '   AND p.ip = special_offer_visits.primary_ip'
                // Private ranges and mDNS names carry no provider verdict, so
                // they can neither confirm nor deny — the same two rows
                // refreshDerivedFlags() filters out before it looks.
                . '   AND p.is_private = 0 AND p.is_mdns = 0'
                . '   AND (p.is_proxy = 1 OR p.is_vpn = 1 OR p.is_hosting = 1)'
                . ')',
            ),
        ]);
    }

    public function down(): void
    {
        // The previous rule, restored verbatim: the mismatch flag OR any
        // public address on the visit carrying a provider flag.
        DB::table('special_offer_visits')->update([
            'vpn_suspected' => DB::raw(
                '(ip_mismatch = 1 OR EXISTS ('
                . ' SELECT 1 FROM special_offer_visit_ips p'
                . ' WHERE p.special_offer_visit_id = special_offer_visits.id'
                . '   AND p.is_private = 0 AND p.is_mdns = 0'
                . '   AND (p.is_proxy = 1 OR p.is_vpn = 1 OR p.is_hosting = 1)'
                . '))',
            ),
        ]);
    }
};
