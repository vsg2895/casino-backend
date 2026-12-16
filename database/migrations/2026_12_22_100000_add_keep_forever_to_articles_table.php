<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Keep forever" — a news post an editor has pinned, which NOTHING deletes.
 *
 * News is the one content type this application deletes on its own: a run of
 * `news:scrape` that brings items in also deletes everything past
 * `news.prune_older_than_days`, and `news:delete-old` sweeps old unused posts.
 * Both are blind to editorial worth — a post that took a rewrite, a reviewer
 * and a hand-picked cover leaves on the same day as a filler item nobody
 * touched, and because news deletion is PERMANENT (force delete + a 410
 * tombstone) there is nothing to restore afterwards.
 *
 * This flag is the editor's veto. While it is on, the post is excluded from the
 * rolling window and from `news:delete-old`, the admin's Delete button refuses
 * it, and the model itself vetoes a delete that reached it by any other path —
 * soft delete and force delete alike. See NewsRemovalService, which is the one
 * place every news deletion goes through.
 *
 * Default FALSE: pinning is a decision an editor makes per post, never a state
 * a deploy puts rows into. Guides are unaffected — nothing deletes a guide
 * automatically, so the column simply stays false on them.
 *
 * No index. The prune query is already keyed by (site_id, type, published_at)
 * and this only narrows a set that is small by then; an index on a boolean
 * column that is false on almost every row would not be read.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('articles', 'keep_forever')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table): void {
            $table->boolean('keep_forever')->default(false)->after('to_be_most_popular');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('articles', 'keep_forever')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table): void {
            $table->dropColumn('keep_forever');
        });
    }
};
