<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The country the SUBSCRIBER chose, beside the one their address resolves to.
 *
 * ── WHY NOT JUST WRITE `country_code` ──────────────────────────────────────
 *
 * `country_code` / `country` on this table are an OBSERVATION: they are filled
 * by {@see \App\Jobs\ResolveSignupGeo} from the signup address, through a
 * billed provider, and stamped with `geo_resolved_at` so a miss is never
 * re-bought. The admin greys a row whose address has no claim behind it,
 * because such a country names a datacentre rather than a person.
 *
 * What the form now collects is a CLAIM: the visitor said so. Writing it into
 * the observation would destroy both — the geo stamp would no longer describe
 * what is in the column, `signupGeoAttempted()` would be answering about a
 * value no lookup produced, and the "this address is not attributable" signal
 * would be silently overwritten by a dropdown. A claim and a measurement are
 * two facts, and the interesting case is precisely when they DISAGREE: an
 * address in Frankfurt and a subscriber who says Austria is either a traveller
 * or a VPN, and neither reading survives collapsing the two into one column.
 *
 * ── NULLABLE, AND NULL IS THE NORMAL CASE ──────────────────────────────────
 *
 * The field is optional on the form, by instruction: a visitor who ignores it
 * still subscribes. So NULL means "not stated" on every row written before
 * this migration AND on most rows written after it, and nothing may treat it
 * as a failure. There is no default, because a default here would be a country
 * nobody chose.
 *
 * ── char(2) ────────────────────────────────────────────────────────────────
 *
 * The same width and type as `country_code` beside it, and the stored value is
 * always upper-case: {@see \App\Support\Countries::normalise()} is the single
 * place that decides that, so "de" and "DE" cannot both end up on file.
 *
 * The NAME is not stored. It is derived from the code on read, so a country
 * that is renamed is renamed everywhere at once rather than on new rows only.
 * (`country` beside it DOES store a name, because that one is whatever the geo
 * provider returned and we cannot re-derive it.)
 *
 * NO INDEX. Nothing queries by it yet; the admin list reads it per row and
 * campaign targeting does not look at it. An index on a column that is NULL on
 * most rows, to serve no query, is paid on every signup for nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->char('declared_country_code', 2)->nullable()->after('country');
        });
    }

    public function down(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->dropColumn('declared_country_code');
        });
    }
};
