<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One overridden string on one site's special-offer pages.
 *
 * `casino_id` NULL is the site's own default; a row with a casino overrides it
 * for that operator alone. The catalogue of keys, the canonical wording and the
 * whole resolution live in {@see App\Support\OfferPageCopy} — this model is the
 * row and nothing more.
 *
 * A ROW MEANS "OVERRIDDEN". There is no empty value: clearing a field in the
 * admin deletes the row, so "not overridden" has exactly one representation and
 * no caller has to decide whether "" means blank or means default.
 *
 * `casino_scope` is a database-generated mirror of `casino_id` that the unique
 * index is built on, because a UNIQUE index does not constrain NULLs — see the
 * migration. It is read-only here and must never be written.
 */
class OfferPageText extends Model
{
    /**
     * `casino_scope` is deliberately absent: the database computes it, and a
     * mass-assigned value would be rejected by MySQL as a write to a generated
     * column. `$guarded` is not used alongside this — Eloquent ignores it
     * whenever `$fillable` is set, so listing the column there would read as a
     * protection that does nothing.
     *
     * @var list<string>
     */
    protected $fillable = ['site_id', 'casino_id', 'key', 'value'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function casino(): BelongsTo
    {
        return $this->belongsTo(Casino::class);
    }
}
