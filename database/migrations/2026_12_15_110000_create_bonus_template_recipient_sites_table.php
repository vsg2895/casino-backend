<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which sites' audiences a template reaches, when `recipient_scope` is
 * `selected_sites`.
 *
 * IGNORED ENTIRELY while the scope is `all_sites`, and deliberately not
 * cleared when an operator switches to it — flipping back to selected sites
 * restores the list they chose rather than handing them an empty picker.
 *
 * A pivot rather than a JSON column so a site deletion cannot leave a dangling
 * id behind, and so "which templates target this site?" is an index lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bonus_template_recipient_sites')) {
            return;
        }

        Schema::create('bonus_template_recipient_sites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bonus_template_id')->constrained('bonus_templates')->cascadeOnDelete();
            $table->foreignId('site_id')->constrained('sites')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['bonus_template_id', 'site_id'], 'bonus_template_site_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_template_recipient_sites');
    }
};
