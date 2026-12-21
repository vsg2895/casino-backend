<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One site's wording for the "Claim it in 3 steps" block on an offer page.
 *
 * EVERY FIELD IS AN OVERRIDE. {@see DEFAULTS} holds the wording the sites have
 * always shipped in their own `page.tsx`; a column is consulted only when it is
 * non-empty, so an operator who rewrites one sentence inherits every later
 * improvement to the other eight. Blank is normalised to NULL on save, so "not
 * overridden" is one value rather than two — see UpdateSiteClaimGuideRequest.
 *
 * THE DEFAULTS LIVE HERE AND IN EACH SITE, on purpose, and the duplication is
 * not an accident waiting to drift. The server's copy is what the admin shows
 * as placeholder text and what {@see resolve()} substitutes into; the site's
 * copy is what renders when the API is unreachable or predates this feature, so
 * a network fault degrades to the wording that was already on the page instead
 * of to an empty section. If you change the wording, change it in both or
 * accept that an offline render shows the old sentence.
 *
 * PLACEHOLDERS, resolved per offer by {@see resolve()}:
 *
 *   {casino} — the operator's name, or "the casino" when the offer carries no
 *              casino. Never left as literal braces.
 *   {code}   — the bonus code. Only ever substituted into the `code_step_*`
 *              pair, which is the only step that runs when a code exists.
 *
 * An unknown placeholder is left alone rather than stripped: an operator who
 * writes "{bonus}" should see their own text on the page and notice, not watch
 * a word vanish.
 */
class SiteClaimGuide extends Model
{
    /**
     * The wording every site ships, and the fallback for every empty column.
     *
     * Keyed by column name so {@see valueFor()} is a lookup rather than a match
     * statement that has to be kept in step with the schema.
     *
     * @var array<string, string>
     */
    public const array DEFAULTS = [
        'heading'          => 'Claim it in 3 steps',

        'step_one_title'   => 'Open {casino}',
        'step_one_body'    => 'Use the button above, so the offer is tied to the account you create.',

        'step_two_title'   => 'Register and verify your email',
        'step_two_body'    => 'The casino confirms the address before it credits anything.',

        'step_three_title' => 'Claim it in your account',
        'step_three_body'  => 'The bonus appears in your account once the casino has approved the claim.',

        'code_step_title'  => 'Enter the code {code}',
        'code_step_body'   => 'Add it where the casino asks for a bonus code, before you finish the claim.',
    ];

    /** What {casino} becomes when the offer carries no casino. */
    public const string CASINO_FALLBACK = 'the casino';

    /** @var list<string> */
    protected $fillable = [
        'site_id',
        'heading',
        'step_one_title',
        'step_one_body',
        'step_two_title',
        'step_two_body',
        'step_three_title',
        'step_three_body',
        'code_step_title',
        'code_step_body',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * One field's live value: this site's override when it has one, else the
     * default.
     *
     * Whitespace-only counts as empty. A field cleared to spaces in a textarea
     * is an operator clearing it, not an operator asking for a blank card.
     */
    public function valueFor(string $column): string
    {
        $own = trim((string) ($this->getAttribute($column) ?? ''));

        return $own !== '' ? $own : (self::DEFAULTS[$column] ?? '');
    }

    /**
     * The block as a page renders it: a heading and exactly three steps, with
     * every placeholder already substituted.
     *
     * The THIRD step is the one that varies. An offer with a bonus code tells
     * the visitor to enter it — that is the step that actually stands between
     * them and the bonus — and an offer without one falls back to the generic
     * "it lands in your account". This mirrors what the sites have always done
     * in TypeScript; it moved here so all 14 of them stop deciding it
     * separately, and so an operator's override applies to whichever variant
     * their visitor sees.
     *
     * @return array{heading: string, steps: list<array{title: string, body: string}>}
     */
    public function resolve(?string $casinoName, ?string $bonusCode): array
    {
        $casino = trim((string) $casinoName);
        $casino = $casino !== '' ? $casino : self::CASINO_FALLBACK;
        $code = trim((string) $bonusCode);

        $third = $code !== ''
            ? ['code_step_title', 'code_step_body']
            : ['step_three_title', 'step_three_body'];

        $replace = static fn (string $text): string => strtr($text, [
            '{casino}' => $casino,
            '{code}'   => $code,
        ]);

        return [
            'heading' => $replace($this->valueFor('heading')),
            'steps'   => [
                ['title' => $replace($this->valueFor('step_one_title')), 'body' => $replace($this->valueFor('step_one_body'))],
                ['title' => $replace($this->valueFor('step_two_title')), 'body' => $replace($this->valueFor('step_two_body'))],
                ['title' => $replace($this->valueFor($third[0])), 'body' => $replace($this->valueFor($third[1]))],
            ],
        ];
    }
}
