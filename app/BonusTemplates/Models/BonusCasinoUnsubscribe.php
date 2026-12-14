<?php

declare(strict_types=1);

namespace App\BonusTemplates\Models;

use App\Models\Casino;
use App\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One address, one casino: "no more bonus offers from this brand".
 *
 * The bonus stream's own opt-out store. See the create migration for why this
 * is not a row in `unsubscribes` — in short, that table stops EVERY stream a
 * site sends, and this stops ONE casino's bonus campaigns across every site.
 *
 * ── What this does NOT do ───────────────────────────────────────────────────
 *
 * It does not replace the global gate. A row in `unsubscribes` still stops
 * bonus mail outright, as it always did: that check sits beside this one in
 * {@see \App\BonusTemplates\Services\RecipientFinder} and in
 * {@see \App\BonusTemplates\Jobs\SendBonusTemplateJob}. This store only adds a
 * narrower reason to skip somebody, it never licenses a send.
 */
class BonusCasinoUnsubscribe extends Model
{
    protected $table = 'bonus_casino_unsubscribes';

    protected $fillable = [
        'casino_id',
        'email',
        'bonus_template_id',
        'source_site_id',
        'unsubscribed_at',
    ];

    protected function casts(): array
    {
        return [
            'unsubscribed_at' => 'datetime',
        ];
    }

    /**
     * Normalised on the way in, for the same reason {@see BonusTemplateSend}
     * does it: the unique index is the gate, and two spellings of one address
     * would be two rows that let the second one through.
     */
    public function setEmailAttribute(mixed $value): void
    {
        $this->attributes['email'] = BonusTemplateSend::normalise((string) $value);
    }

    public function casino(): BelongsTo
    {
        return $this->belongsTo(Casino::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(BonusTemplate::class, 'bonus_template_id');
    }

    public function sourceSite(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'source_site_id');
    }

    /**
     * Record (or refresh) the opt-out idempotently.
     *
     * Idempotent because a reader may press the link twice, a provider may POST
     * it alongside a human click, and a retry may replay it — none of which is
     * an error, and all of which must land on one row.
     *
     * The attribution columns are refreshed on each press so the row names the
     * most recent campaign that prompted it, rather than freezing the first.
     */
    public static function record(int $casinoId, string $email, ?int $templateId = null, ?int $sourceSiteId = null): self
    {
        return static::updateOrCreate(
            ['casino_id' => $casinoId, 'email' => BonusTemplateSend::normalise($email)],
            [
                'bonus_template_id' => $templateId,
                'source_site_id'    => $sourceSiteId,
                'unsubscribed_at'   => now(),
            ],
        );
    }

    /** Whether this address has opted out of this casino's bonus campaigns. */
    public static function has(int $casinoId, string $email): bool
    {
        return static::query()
            ->where('casino_id', $casinoId)
            ->where('email', BonusTemplateSend::normalise($email))
            ->exists();
    }
}
