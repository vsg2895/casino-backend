<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site say over the "operated by" line — three states, not two.
 *
 * A boolean could not express this. The network-wide switch lives on
 * `operator_settings`, and a site needs to be able to say "whatever the network
 * says" as well as "always" and "never". With a boolean, every existing row
 * would have had to be backfilled to one of the two, and a later change to the
 * network default would then skip every site — silently, because nothing would
 * record that the value was a backfill rather than a decision.
 *
 * INHERIT for every existing and new row, so turning the line on or off stays
 * one edit in one place until somebody deliberately pins a site.
 *
 * A string rather than a MySQL enum: adding a state to an enum is a table
 * rebuild, and the allowed values belong where they are read — see
 * {@see App\Models\Site::OPERATOR_LINE_MODES}, which the Form Request, the
 * resolver and the admin's dropdown all share.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            if (! Schema::hasColumn('sites', 'operator_line_mode')) {
                $table->string('operator_line_mode', 16)->default('inherit')->after('legal_entity_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            if (Schema::hasColumn('sites', 'operator_line_mode')) {
                $table->dropColumn('operator_line_mode');
            }
        });
    }
};
