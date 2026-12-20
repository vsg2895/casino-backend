<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second SHAPE of bonus campaign: one message, several casinos.
 *
 * The builder could only ever advertise ONE casino — `casino_id` plus the
 * frozen `bonus_snapshot` behind the `{{bonus_*}}` placeholders. The owner
 * asked for the other shape every affiliate newsletter uses: a headline, a
 * paragraph, and then a LIST of offers, each a logo, two or three lines of
 * terms and its own button.
 *
 * ── Why a layout column rather than a second table ──────────────────────────
 *
 * Everything around the message is identical: the brand, the from address, the
 * audience, the recipient scope, the delay after verification, the once-ever
 * claim, the send history, activation and pausing. Only the middle of the email
 * differs. A second table would have duplicated all of that — and every future
 * change to the schedule would have had to be made twice, which is how the two
 * halves of a feature drift apart.
 *
 * So a campaign carries a `layout`, and the renderer picks the view. `single`
 * is the default, which is what makes this migration a no-op for every campaign
 * that already exists: the column arrives, says `single`, and the message
 * renders byte for byte as it did.
 *
 * ── Why the rows are JSON ───────────────────────────────────────────────────
 *
 * A row is a casino, an optional logo and link override, a button label and a
 * handful of free lines of terms ("🎁 19% Cashback", "🖊 Bonus Code: AGBLAZE19").
 * The lines are an EDITOR'S COPY, not the casino's columns — the operator
 * writes what this campaign is offering, which is why they cannot be derived
 * from `casinos` and why their shape is this feature's own business. A child
 * table would buy ordering and referential integrity for a list that is read
 * once, by id, to render one message, and never filtered on.
 *
 * `casino_id` on the row is kept as an id, NOT as a foreign key: the resolved
 * name, logo and link are frozen into the row beside it, so a casino deleted
 * after the campaign was written still renders the message that has already
 * gone to half a list — the same rule `bonus_snapshot` follows for the single
 * layout.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bonus_templates')) {
            return;
        }

        Schema::table('bonus_templates', function (Blueprint $table): void {
            /*
             * Which middle the renderer draws. A plain string, not an enum:
             * MySQL enums need a table rebuild to gain a value, and a third
             * layout is a likely request.
             *
             * The default is what keeps every existing campaign unchanged.
             */
            if (! Schema::hasColumn('bonus_templates', 'layout')) {
                $table->string('layout', 16)->default('single')->after('name');
            }

            // The offer list, only read when `layout` is `multi`.
            if (! Schema::hasColumn('bonus_templates', 'bonus_rows')) {
                $table->json('bonus_rows')->nullable()->after('bonus_snapshot');
            }

            /*
             * One label for every row's button, because in the design they all
             * say the same thing ("Play here"). A row may still override it —
             * the column is the default, not the rule.
             */
            if (! Schema::hasColumn('bonus_templates', 'row_button_text')) {
                $table->string('row_button_text', 80)->nullable();
            }

            /*
             * The tile behind each logo. Nullable and WITHOUT a default: most
             * casino logos here are light marks drawn on black, so a tile is
             * usually wanted — but inventing one would paint a dark square
             * behind a logo that already has a white background. Empty means
             * "no tile", and the editor offers black for a new campaign.
             */
            if (! Schema::hasColumn('bonus_templates', 'row_tile_color')) {
                $table->string('row_tile_color', 32)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('bonus_templates')) {
            return;
        }

        $present = array_values(array_filter(
            ['layout', 'bonus_rows', 'row_button_text', 'row_tile_color'],
            static fn (string $column): bool => Schema::hasColumn('bonus_templates', $column),
        ));

        if ($present === []) {
            return;
        }

        Schema::table('bonus_templates', function (Blueprint $table) use ($present): void {
            $table->dropColumn($present);
        });
    }
};
