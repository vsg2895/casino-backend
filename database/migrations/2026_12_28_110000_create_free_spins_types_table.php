<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kinds of free-spin offer — "100 free spins", "50 free spins", and so on.
 *
 * ── WHAT IT IS FOR ─────────────────────────────────────────────────────────
 *
 * A special offer can be marked as a free-spin offer and given one of these
 * types. When somebody subscribes from that offer's page, the type is SNAPSHOT
 * onto their newsletter row — and a promotion template can then target "people
 * whose free spin offer was this type". That is the whole mechanism: this table
 * is the vocabulary the offer and the template both speak.
 *
 * ── WHY A TABLE AND NOT AN ENUM OR A STRING COLUMN ─────────────────────────
 *
 * Because operators invent these. "100 free spins" today, "200 free spins" next
 * month, "Starburst spins" after that — an enum would need a migration every
 * time and a free-text column would collect "100 Free Spins", "100 free spins"
 * and "100 FS" and then be worth nothing to target on. A row has an id, so the
 * offer, the subscriber's snapshot and the template all point at the SAME thing
 * and a rename reaches every one of them at once.
 *
 * ── name IS UNIQUE, AND THAT IS A PRODUCT RULE ─────────────────────────────
 *
 * Two types called "100 free spins" are indistinguishable on every screen that
 * shows one, and an operator picking from a dropdown with two identical entries
 * cannot know which offer or which template is pointing at which. The constraint
 * is in the database rather than only in the Form Request because the request is
 * not the only writer — a seeder or a tinker session is one too.
 *
 * ── NO SLUG, NO POSITION, NO ACTIVE FLAG ───────────────────────────────────
 *
 * Deliberately smaller than `bonus_categories`, which it otherwise resembles:
 *
 *   NO SLUG — nothing public ever addresses a free-spin type. It appears in the
 *   admin and inside the selector; it is in no URL and no cache key, so a slug
 *   would be a column nothing reads and a second identity to keep in step.
 *
 *   NO POSITION — the only place a type is listed is a dropdown of a handful of
 *   entries, read alphabetically. An operator-managed order buys nothing there.
 *
 *   NO ACTIVE FLAG — a type cannot be "switched off" meaningfully: subscribers'
 *   snapshots already point at it and templates already target it, so hiding it
 *   would mean those rows reference something the admin claims does not exist.
 *   Retiring one means deleting it, which is blocked while anything references
 *   it (see the restrictOnDelete foreign keys in the migrations that follow).
 *
 * ── NO SOFT DELETES, FOR THE SAME REASON ───────────────────────────────────
 *
 * The references are enforced by the database, so a type that is in use cannot
 * be deleted at all. A type that is NOT in use has nothing to recover.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('free_spins_types', function (Blueprint $table): void {
            $table->id();

            // 120 to match `bonus_categories.name`, which is the field this one
            // sits beside on every screen that shows both.
            $table->string('name', 120)->unique();

            // What the type means, for whoever has to pick it a year from now.
            // Nullable by instruction: it is a note, not part of the identity.
            $table->text('description')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('free_spins_types');
    }
};
