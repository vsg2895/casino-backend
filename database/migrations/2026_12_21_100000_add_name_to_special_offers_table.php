<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An offer's INTERNAL name — the admin's label for it, never published.
 *
 * `title` is what a visitor reads on the card and the offer page, and it has to
 * stay written for them: "100 Free Spins In Bitstarz Casino". That makes it a
 * poor handle for the person managing fifty of them, who wants to call this row
 * "BitStarz — Q1 reg spins" and find it again.
 *
 * NULLABLE, and it stays nullable: every existing offer has no name, the admin
 * falls back to the title, and nothing about the public side changes. A site
 * never receives this column — `SpecialOfferResource` adds it only for a
 * request with no site bound to it, which is the admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('special_offers', function (Blueprint $table): void {
            $table->string('name')->nullable()->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('special_offers', function (Blueprint $table): void {
            $table->dropColumn('name');
        });
    }
};
