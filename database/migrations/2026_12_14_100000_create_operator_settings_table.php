<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The parent brand, as DATA rather than configuration.
 *
 * Every site in this network is run by one operator, and the verify email now
 * has to say so. That is a fact about the business, which an operator edits
 * when the company moves office or renames itself — not an environment value,
 * so it is not an `env()`. A postal address in `.env` would also mean a deploy
 * to correct a typo, and it would differ between the web server and the queue
 * worker for as long as it took to sync them, which for a CAN-SPAM identity
 * line is the one thing it must never do.
 *
 * ONE ROW, like `verification_promotion_emails` beside it: there is no
 * `site_id`, and {@see App\Models\OperatorSetting::current()} materialises it
 * with these defaults on first access, so nothing has to be "created" before
 * the admin screen can edit it.
 *
 * `operator_address` is deliberately NULLABLE and empty by default. The old
 * templates carried a made-up "123 Example Street, City 00000, Country", which
 * is worse than no address at all: it reads as a real identity line and is a
 * lie. Empty renders nothing, and the admin fills in the real one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operator_settings')) {
            return;
        }

        Schema::create('operator_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('operator_name')->default('Winpalack');
            $table->string('operator_domain')->default('winpalack.com');
            $table->text('operator_address')->nullable();
            // The "{site} is operated by {operator}." line, network-wide. A site
            // may override it either way; see sites.operator_line_mode.
            $table->boolean('operator_line_enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_settings');
    }
};
