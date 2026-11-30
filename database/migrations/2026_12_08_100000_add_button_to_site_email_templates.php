<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An optional call-to-action button on the subscription email.
 *
 * NULLABLE AND OFF BY DEFAULT. Every existing template keeps sending exactly
 * what it sends today: the blade renders the button only when both the label
 * and the URL are present, so a half-filled row — a label with nowhere to go,
 * or a link with nothing to click — produces no button rather than a broken
 * one.
 *
 * There is no `button_text_color`, deliberately. It is derived from
 * `button_color`'s luminance at render time (SiteEmailTemplate::buttonTextColor),
 * so an operator cannot pick white on yellow and ship an unreadable button. The
 * one thing a colour picker reliably produces, given two free colour fields, is
 * a pair that fails contrast.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_email_templates', function (Blueprint $table): void {
            $table->string('button_text', 60)->nullable()->after('spam_notice');
            $table->string('button_url', 2048)->nullable()->after('button_text');
            // #rrggbb — 7 characters, validated on the way in.
            $table->string('button_color', 7)->nullable()->after('button_url');
            // Pixels. Email clients ignore rem/em inconsistently, so the stored
            // unit is the one that actually survives: px.
            $table->unsignedTinyInteger('button_font_size')->nullable()->after('button_color');
        });
    }

    public function down(): void
    {
        Schema::table('site_email_templates', function (Blueprint $table): void {
            $table->dropColumn(['button_text', 'button_url', 'button_color', 'button_font_size']);
        });
    }
};
