<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the visitor was USING, as the newsletter and the forum already record it.
 *
 * THE GAP THIS CLOSES. The row already carries `browser`, `os`, `device_type`,
 * `platform` and `screen_size` — but every one of those is PARSED FROM THE
 * User-Agent string, which is a guess the browser is free to lie in and which
 * modern browsers deliberately freeze. The newsletter and the forum stopped
 * relying on it months ago: they ask the browser directly (User-Agent Client
 * Hints, screen and viewport, cpu, memory, languages, timezone, colour scheme,
 * connection) and keep the answer. A visit to an offer page is the one signup
 * funnel still reading the guess, so the same visitor looks like two different
 * devices depending on which screen you open.
 *
 * ONE JSON COLUMN, NOT FIFTEEN. The same decision, for the same reason, as
 * `newsletters.signup_device` and `forum_users.registration_device`: the shape
 * is owned by {@see App\Support\DeviceProfile} alone, which trims, bounds and
 * drops what it does not recognise, so adding a field it learns to read is not
 * a migration. Columns here would be a second definition to keep in step.
 *
 * The flat columns STAY and keep being written. They are what the existing
 * filters and the "Seen as" dropdown query, and an index on a JSON path to
 * replace them would be a rewrite of a working screen to store the same fact
 * twice. This column is additive: nothing reads it that did not ask for it.
 *
 * NULLABLE, and null is a real answer the admin renders as a dash — a row
 * written before this column existed, a visitor with JavaScript off, a direct
 * API call. It is NOT backfilled from the User-Agent: that would manufacture a
 * precise-looking record out of the guess this column exists to replace.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('special_offer_visits') && ! Schema::hasColumn('special_offer_visits', 'device')) {
            Schema::table('special_offer_visits', function (Blueprint $table): void {
                // After `os`, so it sits with the other device facts rather
                // than at the end past the geo and consent columns. `os` is
                // chosen over a newer column on purpose: it has existed since
                // the table was created, so this migration does not care
                // whether the claim-click one has run yet.
                $table->json('device')->nullable()->after('os');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('special_offer_visits', 'device')) {
            Schema::table('special_offer_visits', function (Blueprint $table): void {
                $table->dropColumn('device');
            });
        }
    }
};
