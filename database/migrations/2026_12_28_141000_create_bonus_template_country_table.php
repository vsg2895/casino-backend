<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which countries a bonus template is aimed at.
 *
 * A PIVOT, not a comma-separated column and not JSON, by instruction and for
 * the obvious reason: a country list that is a string cannot be joined, cannot
 * be constrained, and goes stale the moment a country row is renamed or
 * removed. Here the template points at `countries.id` and a rename reaches it
 * for free.
 *
 * ── TWO OF THESE ROWS ARE NOT COUNTRIES, AND THAT IS THE FEATURE ───────────
 *
 * The `countries` table carries two pseudo-rows beside the real places:
 *
 *   `europe`    (code EU)  — every European country
 *   `worldwide` (code WW)  — every country at all
 *
 * Both are selectable here and both are a TIER of their own in the selector:
 * exact country, then Europe, then Worldwide, then the Default-country
 * templates. So "Bitstarz is worldwide" is expressed by ticking Worldwide, and
 * a template written specifically for Germany still wins a German reader — the
 * wildcard is broader, not stronger.
 *
 * ── WHY collapseWorldwide() IS DELIBERATELY NOT APPLIED HERE ───────────────
 *
 * {@see \App\Models\Country::collapseWorldwide()} reduces a casino's country
 * list containing Worldwide to Worldwide alone, because listing a casino under
 * both the wildcard and Germany is redundant — it appears under Germany either
 * way.
 *
 * A TEMPLATE is the opposite case. `[Germany, Worldwide]` means "Germans match
 * me at the exact tier, everybody else at the wildcard tier", which is strictly
 * more expressive than either alone. Collapsing it would DEMOTE Germans to the
 * wildcard tier and could hand them to a different template entirely. Two
 * questions that look alike and are not.
 *
 * ── cascadeOnDelete BOTH WAYS ──────────────────────────────────────────────
 *
 * A deleted template takes its targeting with it, and a deleted country stops
 * being targetable. Neither leaves a row pointing at nothing, and neither needs
 * a decision from anybody — unlike a free-spin type, where the reference IS the
 * fact and deletion is therefore refused.
 *
 * Note that `bonus_templates` soft-deletes, so these rows survive a soft delete
 * and come back with a restore. Only a force-delete takes them.
 *
 * ── NO SURROGATE KEY ───────────────────────────────────────────────────────
 *
 * The pair IS the identity, so it is the primary key: that both de-duplicates
 * (a template cannot name the same country twice) and serves the only read —
 * "which countries does this template name", which scans the leading column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bonus_template_country', function (Blueprint $table): void {
            $table->foreignId('bonus_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('country_id')->constrained()->cascadeOnDelete();

            $table->primary(['bonus_template_id', 'country_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_template_country');
    }
};
