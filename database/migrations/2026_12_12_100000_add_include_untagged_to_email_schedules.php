<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Addresses with no tags" as a choice a schedule can make.
 *
 * The tag picker could say "any of these tags" and nothing else, so there was
 * no way to express the audience an operator asks for immediately after their
 * first tagged import: EVERYONE ELSE. No tag means "the rest" — every address
 * that predates tagging carries none — and ids alone cannot name that set.
 *
 * A column rather than a sentinel id in `email_schedule_receiver_tag`: that
 * pivot has a real foreign key, and a magic row in it would have to be excluded
 * by hand from every join, count and eager load that reads the relation.
 *
 * FALSE for every existing row, which is the audience they have today — the
 * same compatibility guarantee the empty pivot carries. Nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_schedules', function (Blueprint $table): void {
            if (! Schema::hasColumn('email_schedules', 'include_untagged')) {
                $table->boolean('include_untagged')->default(false)->after('limit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('email_schedules', function (Blueprint $table): void {
            if (Schema::hasColumn('email_schedules', 'include_untagged')) {
                $table->dropColumn('include_untagged');
            }
        });
    }
};
