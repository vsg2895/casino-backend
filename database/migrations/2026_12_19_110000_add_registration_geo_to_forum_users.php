<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a member registered from.
 *
 * `registration_ip` has existed since the table was created and its own
 * migration says "kept for abuse forensics only, never exposed by any
 * resource". That changes here, at the site owner's direction: the Users
 * screen now shows the address and the country beside the account, which is
 * the same information the Newsletter screen gained in the migration before
 * this one.
 *
 * ── Two things an operator has to know about the OLD rows ──────────────────
 *
 * 1. Every `registration_ip` written before today is the address Laravel saw,
 *    which — because registration arrives through the site's Next.js server
 *    and Cloudflare — is our own infrastructure, not the member. Those rows
 *    get `registration_ip_source = NULL`, and the screen shows an unattributed
 *    address rather than claiming it is the member's.
 * 2. The address column stays `varbinary(16)`. Converting it would mean
 *    rewriting every row of a table that is authenticated against on every
 *    forum request, to save one inet_ntop per rendered row. ForumUser exposes
 *    it as `registration_ip_text` instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_users', function (Blueprint $table): void {
            // Which header the address came from — `site_reported` is the
            // member, `remote_addr` is almost certainly one of our own hops.
            $table->string('registration_ip_source', 24)->nullable()->after('registration_ip');

            $table->char('registration_country_code', 2)->nullable()->after('registration_ip_source');
            $table->string('registration_country', 100)->nullable()->after('registration_country_code');
            $table->string('registration_region', 100)->nullable()->after('registration_country');
            $table->string('registration_city', 100)->nullable()->after('registration_region');

            // A lookup has been ATTEMPTED — the guard that stops a retried job
            // paying for the same address twice.
            $table->timestamp('registration_geo_resolved_at')->nullable()->after('registration_city');

            // "Which members registered from this country", per site, which is
            // every question this column gets asked.
            $table->index(['site_id', 'registration_country_code'], 'forum_users_country_idx');
        });
    }

    public function down(): void
    {
        Schema::table('forum_users', function (Blueprint $table): void {
            $table->dropIndex('forum_users_country_idx');
            $table->dropColumn([
                'registration_ip_source', 'registration_country_code', 'registration_country',
                'registration_region', 'registration_city', 'registration_geo_resolved_at',
            ]);
        });
    }
};
