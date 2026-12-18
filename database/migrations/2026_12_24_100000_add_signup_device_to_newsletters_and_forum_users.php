<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the visitor's browser was, at the moment they signed up.
 *
 * Both tables already record WHERE a signup came from — `ip_address`,
 * `ip_source`, `country_code`, `country`, `region`, `city`. Neither records
 * WHAT it came from, so a list of a thousand addresses gives no way to tell a
 * real phone in Poland from a headless browser in a datacentre, and the admin's
 * Country column answers half a question.
 *
 * ── ONE JSON COLUMN, NOT TWENTY ─────────────────────────────────────────────
 *
 * These fields are read together, by a human, one row at a time, and not one of
 * them is ever a predicate — nothing filters, sorts or joins on a screen size.
 * Twenty columns would be a migration every time a browser exposes something
 * new and nineteen NULLs on every row; the shape is owned by
 * {@see \App\Support\DeviceProfile}, which is also the only thing that writes
 * it, so it can change without touching the schema at all.
 *
 * Nullable, with no default and no backfill. NULL means "we did not record it"
 * — an older signup, or a client that sent nothing — and the admin renders that
 * as a dash. An empty object would claim we asked and got nothing back, which
 * is a different and untrue statement.
 *
 * No index. A JSON column cannot be indexed usefully without a generated
 * column, and there is nothing to index for: every read is by row id.
 *
 * ── What goes in it, and what deliberately does not ─────────────────────────
 *
 * Browser, OS, device class, screen and viewport, pixel ratio, touch points,
 * CPU cores, memory, language list, timezone, colour scheme, reduced-motion,
 * the Network Information report, and the referring page's ORIGIN AND PATH.
 * The referrer's query string is dropped before it is ever stored — it carries
 * whatever the previous page had in its URL, which on an ad click is a click id
 * and on a webmail page can be a session token.
 *
 * This is descriptive data about a real person's device, collected beside an
 * email address they gave us. It is not a credential: nothing is authorised,
 * rate-limited or priced on it. Sites that show a consent banner should say
 * they collect it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('newsletters') && ! Schema::hasColumn('newsletters', 'signup_device')) {
            Schema::table('newsletters', function (Blueprint $table): void {
                // Beside the geo block it completes, so `DESCRIBE` reads as one
                // "where and what this signup came from" group.
                $table->json('signup_device')->nullable()->after('geo_resolved_at');
            });
        }

        if (Schema::hasTable('forum_users') && ! Schema::hasColumn('forum_users', 'registration_device')) {
            Schema::table('forum_users', function (Blueprint $table): void {
                // `registration_` prefix to match the geo columns on this table,
                // which are all prefixed because a member row also carries
                // last-seen state that is NOT about registration.
                $table->json('registration_device')->nullable()->after('registration_geo_resolved_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('newsletters', 'signup_device')) {
            Schema::table('newsletters', function (Blueprint $table): void {
                $table->dropColumn('signup_device');
            });
        }

        if (Schema::hasColumn('forum_users', 'registration_device')) {
            Schema::table('forum_users', function (Blueprint $table): void {
                $table->dropColumn('registration_device');
            });
        }
    }
};
