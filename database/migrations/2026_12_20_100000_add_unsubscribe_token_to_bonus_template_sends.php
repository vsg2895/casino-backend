<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bonus stream's own opt-out credential.
 *
 * ── Why this row needs a token of its own ───────────────────────────────────
 *
 * Until now a bonus email carried the RECIPIENT's promotion token, which
 * resolves to a person and nothing else. That was enough while the opt-out was
 * global — "this person wants no more mail" needs no further context.
 *
 * A per-casino opt-out does: the endpoint has to know WHICH casino the reader
 * was looking at when they pressed unsubscribe, and the recipient's own token
 * cannot say. This row already knows — it is the claim for exactly one
 * (campaign, address) pair, and the campaign names the casino — so the token
 * goes here rather than on `newsletters` and `forum_users`, neither of which
 * this module may touch.
 *
 * NULLABLE, and unique only over non-null values: rows written before this
 * migration have none, and backfilling them would hand out live opt-out
 * credentials for messages that were sent without one. {@see
 * \App\BonusTemplates\Models\BonusTemplateSend::ensureUnsubscribeToken()} mints
 * one for any row that reaches the send path without it.
 *
 * 64 chars to match every other unsubscribe token on the platform.
 */
return new class extends Migration
{
    private const string TABLE = 'bonus_template_sends';

    private const string COLUMN = 'unsubscribe_token';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->string(self::COLUMN, 64)->nullable()->unique()->after('email');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropUnique([self::COLUMN]);
            $table->dropColumn(self::COLUMN);
        });
    }
};
