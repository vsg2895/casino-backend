<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The country the MEMBER chose, beside the one their address resolves to.
 *
 * The exact mirror of `newsletters.declared_country_code`, added for the same
 * reason and with the same rules — read that migration
 * (2026_12_25_100000_add_declared_country_to_newsletters) for the full argument.
 * In short:
 *
 *   `registration_country_code` is an OBSERVATION, filled by
 *   {@see \App\Jobs\ResolveSignupGeo} from the registration address through a
 *   billed provider and stamped with `registration_geo_resolved_at`. This
 *   column is a CLAIM: the member said so on the form. Writing one into the
 *   other would destroy both facts, and the interesting case is precisely when
 *   they disagree.
 *
 * ── WHY A MEMBER NEEDS ONE AT ALL ──────────────────────────────────────────
 *
 * Because the two promotion streams now pick a template by the person's
 * country, and they read `forum_users` and `newsletters` through one interface
 * ({@see \App\Models\Contracts\StatesCountry}). Without this column a member
 * could only ever be targeted by their IP — and the whole point of asking on a
 * form is that an address is frequently not where the person is.
 *
 * ── NULLABLE, AND NULL IS THE NORMAL CASE ──────────────────────────────────
 *
 * Optional on the form, by the same product decision: a member who ignores the
 * field still registers. NULL means "not stated" on every row written before
 * this migration AND on most rows written after it. There is no default,
 * because a default here would be a country nobody chose.
 *
 * ── char(2), UPPER-CASE, AND NO NAME COLUMN ────────────────────────────────
 *
 * Same width and type as `registration_country_code` beside it.
 * {@see \App\Support\Countries::normalise()} is the single place that decides
 * the case, so "de" and "DE" cannot both end up on file. The NAME is derived
 * from the code on read, so a country that is renamed is renamed everywhere at
 * once rather than on new rows only.
 *
 * ── NO INDEX ───────────────────────────────────────────────────────────────
 *
 * Nothing queries BY it. The template selector reads it per row, already
 * loaded, for a person it has in hand; the admin renders it in a cell. An index
 * on a column that is NULL on most rows, serving no query, is paid on every
 * registration for nothing — the same call the newsletter column made.
 *
 * Registration exists on winpalack only, so this column is written by one site
 * today. It is on the table rather than anywhere site-specific because that is
 * where every other registration fact lives, and because the day a second site
 * opens registration nothing here has to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_users', function (Blueprint $table): void {
            $table->char('declared_country_code', 2)->nullable()->after('registration_country');
        });
    }

    public function down(): void
    {
        Schema::table('forum_users', function (Blueprint $table): void {
            $table->dropColumn('declared_country_code');
        });
    }
};
