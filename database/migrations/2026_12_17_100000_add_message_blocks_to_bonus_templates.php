<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives a bonus campaign the same message STRUCTURE the post-verification
 * promotion has: banner, eyebrow, heading, intro, offer ticket, CTA and a
 * closing paragraph — instead of one free-text body.
 *
 * `body` is not dropped blindly: every row's text moves into `intro_text`
 * first, which is the block it rendered as. `down()` reverses that exactly.
 *
 * The palette and the footer identity are NOT copied here. Those still come
 * from the branding site's promotion row, as they always have — this module
 * reads that feature and writes none of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            // Sizes match the promotion templates' own columns, so copy moved
            // between the two features cannot be truncated on the way.
            $table->string('eyebrow_text', 255)->nullable()->after('preheader');
            $table->string('heading', 255)->nullable()->after('eyebrow_text');
            $table->text('intro_text')->nullable()->after('heading');
            $table->string('hero_image_url', 2048)->nullable()->after('intro_text');
            $table->string('hero_url', 2048)->nullable()->after('hero_image_url');
            $table->string('cta_button_text', 255)->nullable()->after('hero_url');
            $table->string('cta_button_url', 2048)->nullable()->after('cta_button_text');
            $table->string('highlight_text', 255)->nullable()->after('cta_button_url');
            // [{label, value}] — the ticket's columns, max six, enforced by the
            // Form Request rather than by the column.
            $table->json('offer_terms')->nullable()->after('highlight_text');
            $table->text('secondary_text')->nullable()->after('offer_terms');
        });

        // The free body was rendered as the one paragraph of the message, so
        // that is the block it becomes.
        DB::table('bonus_templates')
            ->whereNotNull('body')
            ->where('body', '!=', '')
            ->update(['intro_text' => DB::raw('body')]);

        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropColumn('body');
        });
    }

    public function down(): void
    {
        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->text('body')->nullable()->after('from_email');
        });

        DB::table('bonus_templates')
            ->whereNotNull('intro_text')
            ->where('intro_text', '!=', '')
            ->update(['body' => DB::raw('intro_text')]);

        Schema::table('bonus_templates', function (Blueprint $table): void {
            $table->dropColumn([
                'eyebrow_text',
                'heading',
                'intro_text',
                'hero_image_url',
                'hero_url',
                'cta_button_text',
                'cta_button_url',
                'highlight_text',
                'offer_terms',
                'secondary_text',
            ]);
        });
    }
};
