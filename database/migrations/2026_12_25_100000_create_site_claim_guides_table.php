<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The "Claim it in 3 steps" block on one site's special-offer page.
 *
 * PER SITE, one row, every column NULLABLE — and the nullability is the whole
 * design. The wording shipped in each site's `page.tsx` stays the default; a
 * row exists only to override it, and a column left empty means "keep the
 * default", not "print nothing". An operator who changes one sentence is not
 * signing up to maintain the other eight, and a default that improves later
 * reaches every site that never overrode it.
 *
 * NO ROW IS CREATED on registration. A site with no row behaves exactly as it
 * did before this table existed, which is what makes the migration safe to run
 * against production ahead of any admin work.
 *
 * `site_id` is UNIQUE rather than a plain foreign key: the block is one
 * paragraph of copy per domain, not a list, and a second row would make "which
 * wording is live?" ambiguous with no way for the admin to express an answer.
 *
 * Bodies are TEXT and titles are strings: a title sits inside a card and breaks
 * the layout long before 255 characters, while a body is a sentence an operator
 * may legitimately want two of.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_claim_guides')) {
            return;
        }

        Schema::create('site_claim_guides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();

            // "Claim it in 3 steps".
            $table->string('heading')->nullable();

            // Step 1 — the title carries {casino}.
            $table->string('step_one_title')->nullable();
            $table->text('step_one_body')->nullable();

            // Step 2.
            $table->string('step_two_title')->nullable();
            $table->text('step_two_body')->nullable();

            // Step 3, when the offer has NO bonus code.
            $table->string('step_three_title')->nullable();
            $table->text('step_three_body')->nullable();

            // Step 3, when the offer HAS one — the title carries {code}. A
            // separate pair rather than a conditional inside one string,
            // because the two say genuinely different things and an operator
            // editing the no-code wording must not silently change the other.
            $table->string('code_step_title')->nullable();
            $table->text('code_step_body')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_claim_guides');
    }
};
