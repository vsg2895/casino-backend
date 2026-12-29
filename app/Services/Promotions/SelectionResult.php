<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\Concerns\TargetsPromotionRecipients;
use Illuminate\Database\Eloquent\Model;

/**
 * WHICH campaign a person gets, and WHY.
 *
 * The "why" is not decoration. The brief requires the send log to carry the
 * template, the effective country and its source, the matched tier, the
 * free-spin match, the status and the reason — and "no campaign matched" is a
 * result that has to be recordable, not an exception and not a bare null.
 *
 * ── WHY THE REASON TRAVELS WITH THE CHOICE ─────────────────────────────────
 *
 * Because the question this feature will actually be asked is never "which
 * campaign exists" — it is "why did THIS person get THAT email", or more often
 * "why did this person get nothing". Reconstructing that after the fact means
 * re-running the selector against data that has since changed. Recording it at
 * the moment of the decision is the only way the answer stays true.
 *
 * Immutable, with no behaviour beyond describing itself.
 */
final readonly class SelectionResult
{
    /** The person's exact country was named by the campaign. */
    public const string TIER_COUNTRY = 'country';

    /** The person is European and the campaign names Europe. */
    public const string TIER_EUROPE = 'europe';

    /** The campaign names Worldwide, and the person's country is known. */
    public const string TIER_WORLDWIDE = 'worldwide';

    /** No campaign claimed them more specifically. */
    public const string TIER_DEFAULT = 'default';

    /** Nothing matched at all. {@see self::$template} is null. */
    public const string TIER_NONE = 'none';

    /**
     * @param  (Model&object{id:int})|null  $template  the campaign, or null when nothing matched
     * @param  string  $tier      one of the TIER_* constants
     * @param  int|null  $freeSpinRank  0 this exact type, 1 any type, 2 not a
     *                                  free-spin campaign; null when nothing matched
     * @param  string  $reason    one sentence, for the log
     */
    private function __construct(
        public ?Model $template,
        public string $tier,
        public ?int $freeSpinRank,
        public string $reason,
    ) {}

    /**
     * A campaign was chosen.
     *
     * @param  Model  $template  a model using {@see TargetsPromotionRecipients}
     */
    public static function matched(Model $template, string $tier, int $freeSpinRank, string $reason): self
    {
        return new self($template, $tier, $freeSpinRank, $reason);
    }

    /**
     * Nothing matched, and here is why.
     *
     * A real outcome rather than a failure: a person in a country no campaign
     * names, with no Default campaign active, is simply not owed an email. The
     * brief says to send nothing and record the reason, which is exactly this.
     */
    public static function none(string $reason): self
    {
        return new self(null, self::TIER_NONE, null, $reason);
    }

    public function matchedAny(): bool
    {
        return $this->template !== null;
    }

    /**
     * The decision, flattened for a log line.
     *
     * Merged with {@see \App\Support\EffectiveCountry::toLog()} by the caller,
     * which holds the other half — the country and where it came from.
     *
     * @return array<string, mixed>
     */
    public function toLog(): array
    {
        return [
            'template_id'    => $this->template?->getKey(),
            'template_name'  => $this->template?->name,
            'tier'           => $this->tier,
            'free_spin_rank' => $this->freeSpinRank,
            'reason'         => $this->reason,
        ];
    }
}
