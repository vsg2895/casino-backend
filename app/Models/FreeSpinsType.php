<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SchemaGuard;
use Illuminate\Database\Eloquent\{Builder, Model};
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A kind of free-spin offer — "100 free spins", "50 free spins".
 *
 * Global master data, like {@see BonusCategory}: the same row is pointed at by
 * a special offer, by the snapshot on a subscriber's newsletter row, and by a
 * promotion template's targeting. That shared identity is the entire reason it
 * is a table — see the migration for why an enum or a string column would not
 * do.
 *
 * THREE THINGS REFERENCE IT, and all three are restrictOnDelete:
 *
 *   special_offers.free_spins_type_id            what this offer gives
 *   newsletters.signup_free_spins_type_id        what a subscriber was promised
 *   bonus_templates / verification_promotion_emails
 *                    .free_spins_type_id         what a template targets
 *
 * So a type IN USE cannot be deleted, by the database rather than by a check
 * somebody might forget. {@see self::referenceCounts()} is what turns that into
 * a sentence an operator can act on, instead of a foreign-key error.
 */
class FreeSpinsType extends Model
{
    protected $fillable = [
        'name',
        'description',
    ];

    /**
     * {@see self::referenceCounts()}'s memo. Not an attribute — a plain
     * property, so it is never mistaken for a column and never written.
     *
     * @var array<string, int>|null
     */
    private ?array $referenceCounts = null;

    /** What this offer gives. */
    public function specialOffers(): HasMany
    {
        return $this->hasMany(SpecialOffer::class);
    }

    /**
     * Every table and column that can point at a free-spin type.
     *
     * The LABEL is what an operator is shown, so it says what the reference
     * MEANS rather than naming a column: "3 special offers" is actionable,
     * "special_offers.free_spins_type_id = 3" is not.
     *
     * Every label is a SINGULAR NOUN PHRASE and nothing else: the counts are
     * pluralised by appending an "s", and the callers put them in a list. A
     * label carrying a parenthetical would read as "… keep this type)s". Advice
     * about what to DO belongs in {@see self::deletionBlocker()}, which has a
     * sentence to put it in.
     *
     * `trashed` selects which half of a soft-deleting table an entry counts:
     * absent or false means live rows only, true means the deleted ones. A
     * table without `deleted_at` is counted whole and must not carry it.
     *
     * @var array<string, array{table: string, column: string, label: string, trashed?: bool}>
     */
    private const array REFERENCES = [
        'offers' => [
            'table'  => 'special_offers',
            'column' => 'free_spins_type_id',
            'label'  => 'special offer',
        ],
        /*
         * SOFT-DELETED offers are counted SEPARATELY, and counted at all
         * because the foreign key counts them.
         *
         * `special_offers` uses SoftDeletes, so a deleted offer's row — and its
         * `free_spins_type_id` — is still there. restrictOnDelete therefore
         * refuses the delete, and a check that skipped those rows would promise
         * an operator a delete the database then rejects with an SQLSTATE. That
         * is exactly what this pair of entries was added to stop, on
         * 2026-12-28, after the test asserting the opposite failed.
         *
         * And the foreign key is RIGHT to count them: a soft-deleted offer is
         * recoverable, so restoring one after its type had been deleted would
         * restore a row pointing at nothing. The type outliving the offer is the
         * conservative direction.
         *
         * Its own label because the FIX is different: an operator cannot
         * re-point a deleted offer from any screen. They have to restore it,
         * change its type and delete it again — or leave the type alone, which
         * is usually the right answer.
         */
        'deleted_offers' => [
            'table'      => 'special_offers',
            'column'     => 'free_spins_type_id',
            'label'      => 'deleted special offer',
            'trashed'    => true,
        ],
        'subscribers' => [
            'table'  => 'newsletters',
            'column' => 'signup_free_spins_type_id',
            'label'  => 'subscriber signed up through a free-spin offer of this type',
        ],
        'bonus_templates' => [
            'table'  => 'bonus_templates',
            'column' => 'free_spins_type_id',
            'label'  => 'bonus template targeting this type',
        ],
        'verification_templates' => [
            'table'  => 'verification_promotion_emails',
            'column' => 'free_spins_type_id',
            'label'  => 'post-verification template targeting this type',
        ],
    ];

    /**
     * How many rows of each kind point at this type, counting only the non-zero
     * ones.
     *
     * ── WHY THIS EXISTS RATHER THAN LETTING THE FOREIGN KEY SPEAK ──────────
     *
     * All four references are restrictOnDelete, so the database already refuses
     * a delete that would orphan something — which is the guarantee that
     * matters, because it holds for a seeder and a tinker session too. What it
     * does NOT do is explain itself: the operator gets an SQLSTATE[23000] and no
     * idea which of four things is in the way. This turns the same facts into
     * the sentence the admin shows instead.
     *
     * ── WHY IT IS SCHEMA-AWARE ─────────────────────────────────────────────
     *
     * The four referencing columns arrive in three different migrations, so
     * there are intermediate states — and every one of them is a state some
     * database is really in during a deploy. A count against a column that does
     * not exist yet is a fatal error on a screen that was working a minute ago;
     * skipping it simply means that reference cannot exist yet, which is true.
     *
     * Raw DB queries rather than relations on purpose: three of the four tables
     * are in other domains (one of them another namespace entirely), and a
     * belongsTo on each would make this model know about all of them to answer
     * one question about itself.
     *
     * @return array<string, int> label => count, only where count > 0
     */
    public function referenceCounts(): array
    {
        /*
         * Memoised PER INSTANCE, not statically: the admin list renders one
         * resource per row and each asks once, so without this the screen would
         * run four counts per type per serialisation pass. A static cache would
         * outlive the request inside a queue worker and start answering about a
         * type somebody has since pointed an offer at.
         */
        if ($this->referenceCounts !== null) {
            return $this->referenceCounts;
        }

        $counts = [];

        foreach (self::REFERENCES as $reference) {
            if (! SchemaGuard::hasColumn($reference['table'], $reference['column'])) {
                continue;
            }

            $query = DB::table($reference['table'])->where($reference['column'], $this->getKey());

            /*
             * DB::table() applies no global scopes, so a soft-deleting table has
             * to be split by hand. BOTH halves are counted, under separate
             * labels, because the foreign key counts both — see the
             * `deleted_offers` entry above for why that is the correct reading
             * and not a limitation to work around.
             */
            if (SchemaGuard::hasColumn($reference['table'], 'deleted_at')) {
                $query->{($reference['trashed'] ?? false) ? 'whereNotNull' : 'whereNull'}('deleted_at');
            } elseif ($reference['trashed'] ?? false) {
                // A `trashed` entry on a table with no deleted_at would silently
                // double-count every row under both labels.
                continue;
            }

            $count = $query->count();

            if ($count > 0) {
                $counts[$reference['label']] = $count;
            }
        }

        return $this->referenceCounts = $counts;
    }

    /** Whether anything at all points at this type. */
    public function isReferenced(): bool
    {
        return $this->referenceCounts() !== [];
    }

    /**
     * The reason a delete is refused, as one sentence, or null when it is free
     * to go.
     *
     * Pluralised per clause because the clauses are counted independently and
     * "1 special offers" reads as a bug in the sentence rather than a fact
     * about the data.
     */
    public function deletionBlocker(): ?string
    {
        $counts = $this->referenceCounts();

        if ($counts === []) {
            return null;
        }

        $parts = [];

        foreach ($counts as $label => $count) {
            $parts[] = $count . ' ' . $label . ($count === 1 ? '' : 's');
        }

        $message = 'This free spins type is still in use by ' . implode(', ', $parts)
            . '. Point those at another type first, or rename this one instead of deleting it.';

        /*
         * A DELETED offer cannot be re-pointed from any screen, so the sentence
         * above would be advice an operator cannot follow. The extra clause is
         * added only when such a reference is actually in the way — see the
         * `deleted_offers` entry for why those rows count at all.
         */
        if (isset($counts[self::REFERENCES['deleted_offers']['label']])) {
            $message .= ' A deleted offer still holds its type: restore it, change its type and delete it again — or'
                . ' simply keep this type, which costs nothing.';
        }

        return $message;
    }

    /**
     * Display order: alphabetical, because the only place a type is listed is a
     * dropdown that is read rather than ranked. There is no `position` column —
     * see the migration.
     *
     * @param  Builder<FreeSpinsType>  $query
     * @return Builder<FreeSpinsType>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('name');
    }
}
