<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a subscriber signed up from.
 *
 * The admin's Newsletter screen could say WHEN somebody subscribed and never
 * WHERE FROM, which is the question actually asked of a list: a sudden run of
 * signups from one country is either a campaign working or a bot farm, and the
 * table held nothing that could tell the two apart.
 *
 * ── Why the address is a varchar and not the forum's varbinary(16) ──────────
 *
 * `forum_users.registration_ip` is packed with inet_pton because it was built
 * for forensics — compared, never read. This column is READ, by a person, in a
 * table cell. A varchar(45) holds either family in the form it is displayed in,
 * and skips an inet_ntop on every row of every page.
 *
 * ── Why `ip_source` exists ─────────────────────────────────────────────────
 *
 * Because the address can be the WRONG one and look identical. Every public
 * endpoint here is called by the site's own Next.js server, through
 * Cloudflare, which rewrites CF-Connecting-IP with the address of whoever
 * called it — so an unprefixed read records the hosting provider, and the
 * country column then confidently names a datacentre. The site states the
 * visitor's address in `X-Visitor-IP` instead (see VisitorIpResolver), and
 * this column records WHICH claim won: `site_reported` is the visitor,
 * `remote_addr` is very likely our own infrastructure. Without it an operator
 * reading "Germany" cannot tell whether that is a subscriber or a server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->string('ip_address', 45)->nullable()->after('full_name');

            // Which header the address came from — one of
            // SpecialOfferVisitIp::SERVER_TYPES. NULL on every row written
            // before this migration, and that is the honest value: those rows
            // never recorded an address at all.
            $table->string('ip_source', 24)->nullable()->after('ip_address');

            $table->char('country_code', 2)->nullable()->after('ip_source');
            $table->string('country', 100)->nullable()->after('country_code');
            $table->string('region', 100)->nullable()->after('country');
            $table->string('city', 100)->nullable()->after('region');

            // Set once a lookup has been ATTEMPTED, successful or not. The
            // guard that stops a retried job paying for the same address
            // twice — the same rule ResolveVisitGeoInfo follows.
            $table->timestamp('geo_resolved_at')->nullable()->after('city');

            // "Who signed up from this country", the one aggregate this data
            // is for. Site first: every such question is asked per site.
            $table->index(['site_id', 'country_code'], 'newsletters_country_idx');
            // "Who else signed up from this address" — the duplicate-signup
            // check, which is the other reason to store it.
            $table->index('ip_address', 'newsletters_ip_idx');
        });
    }

    public function down(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->dropIndex('newsletters_country_idx');
            $table->dropIndex('newsletters_ip_idx');
            $table->dropColumn([
                'ip_address', 'ip_source', 'country_code', 'country',
                'region', 'city', 'geo_resolved_at',
            ]);
        });
    }
};
