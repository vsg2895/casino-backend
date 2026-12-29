<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusTemplateEmailService;
use App\Models\Site;
use App\Models\VerificationPromotionEmail;
use App\Services\PostVerificationPromotionEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * EVERY LINE OF COPY STARTS ON THE SAME EDGE.
 *
 * ── WHAT WENT WRONG ────────────────────────────────────────────────────────
 *
 * The bonus email's MULTI layout put its eyebrow and headline in a cell marked
 * `align="center"` while the paragraph below it was left-aligned. Centred text
 * starts at a different x on every line — the wider the line, the further left
 * it begins — so the eyebrow, the headline and the prose each had their own
 * left edge and none of them matched. Reported from a preview on 2026-12-28.
 *
 * ── WHY ASSERTING THE ATTRIBUTE IS THE RIGHT TEST ──────────────────────────
 *
 * The misalignment is not something a string search for "text-align" can see:
 * these messages carry a dozen cells and most of them are centred ON PURPOSE —
 * the masthead, the buttons, the offer tiles, the whole footer. What matters is
 * that each cell holding PROSE says `align="left"` ITSELF, rather than relying
 * on a client not to inherit the `align="center"` that centres the card in the
 * window three levels up. Chrome happens to reset it at the next cell; Outlook
 * does not. So the thing to pin is the statement, on the cell carrying the
 * text, which is what {@see alignmentAround()} reads.
 *
 * NO EMAIL IS SENT: every test renders a Mailable and reads its HTML.
 */
class EmailCopyAlignmentTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private const string EYEBROW = 'ZZEYEBROWMARKER';

    private const string HEADING = 'ZZHEADINGMARKER';

    private const string INTRO = 'ZZINTROMARKER';

    private const string SECONDARY = 'ZZSECONDARYMARKER';

    /**
     * The `align` stated on the cell that carries `$marker`.
     *
     * The CELL, not the element: `align` is a cell attribute in this markup and
     * the paragraphs inside carry only colour and size. Returns '' when the
     * cell states nothing, which is the failure this test exists for — a cell
     * that says nothing takes whatever the client decides to inherit.
     */
    private function alignmentAround(string $html, string $marker): string
    {
        $pos = $this->firstTextOccurrence($html, $marker);
        $this->assertNotNull($pos, "the marker {$marker} was not rendered as text at all");

        $cellStart = mb_strrpos(mb_substr($html, 0, $pos), '<td');
        $this->assertNotFalse($cellStart);

        $cell = mb_substr($html, $cellStart, mb_strpos($html, '>', $cellStart) - $cellStart + 1);

        return preg_match('/\balign="([a-z]+)"/i', $cell, $m) === 1 ? mb_strtolower($m[1]) : '';
    }

    /**
     * Where `$marker` first appears as TEXT rather than inside a tag.
     *
     * The distinction is load-bearing twice over. The hero image's `alt` is
     * filled from the HEADING, so a plain search finds `<img alt="...">` first —
     * in a cell that states no alignment, because an image is not prose, and the
     * test then reports a misalignment that does not exist. And the markers are
     * not all written the same way: some sit flush after `>`, others on their
     * own indented line, so "preceded by `>`" is too narrow.
     *
     * The test is positional: a point is inside a tag when the nearest `<`
     * before it comes AFTER the nearest `>`. Crude for HTML in general, exact
     * for these templates, which contain no literal angle brackets in copy.
     */
    private function firstTextOccurrence(string $html, string $marker): ?int
    {
        $offset = 0;

        while (($pos = mb_strpos($html, $marker, $offset)) !== false) {
            $before = mb_substr($html, 0, $pos);
            $openedAt = mb_strrpos($before, '<');
            $closedAt = mb_strrpos($before, '>');

            if ($openedAt === false || ($closedAt !== false && $closedAt > $openedAt)) {
                return $pos;
            }

            $offset = $pos + mb_strlen($marker);
        }

        return null;
    }

    /** Every copy marker present in `$html`, with the alignment of its cell. */
    private function assertAllCopyIsLeft(string $html, string $where): void
    {
        foreach ([self::EYEBROW, self::HEADING, self::INTRO, self::SECONDARY] as $marker) {
            $this->assertSame(
                'left',
                $this->alignmentAround($html, $marker),
                "{$where}: the cell holding {$marker} must state align=\"left\" rather than inherit the card's centring",
            );
        }
    }

    // ── The bonus email, both layouts ──────────────────────────────────────

    private function bonusHtml(string $layout): string
    {
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);

        $template = BonusTemplate::create([
            'name'       => 'Alignment ' . $layout,
            'layout'     => $layout,
            'site_id'    => $site->id,
            'subject'    => 'Subject',
            'from_name'  => 'Brand',
            'from_email' => 'brand@example.com',
            'delay_days' => 1,

            'eyebrow_text'   => self::EYEBROW,
            'heading'        => self::HEADING,
            'intro_text'     => self::INTRO,
            'secondary_text' => self::SECONDARY,

            'bonus_rows' => $layout === BonusTemplate::LAYOUT_MULTI
                ? [[
                    'casino_id'   => null,
                    'name'        => 'Casino',
                    'logo_url'    => null,
                    'lines'       => ['200% up to $500'],
                    'button_text' => 'Play',
                    'button_url'  => 'https://example.com/go',
                ]]
                : null,
        ]);

        return (string) app(BonusTemplateEmailService::class)->previewMail($template)->render();
    }

    public function test_the_single_layout_starts_every_line_on_one_edge(): void
    {
        $this->assertAllCopyIsLeft($this->bonusHtml(BonusTemplate::LAYOUT_SINGLE), 'bonus single');
    }

    public function test_the_multi_layout_starts_every_line_on_one_edge(): void
    {
        /*
         * THE REGRESSION. This layout's eyebrow and headline shared a cell
         * marked align="center" while the prose below was left-aligned, so the
         * three began at three different x positions.
         */
        $this->assertAllCopyIsLeft($this->bonusHtml(BonusTemplate::LAYOUT_MULTI), 'bonus multi');
    }

    public function test_the_multi_layouts_headline_is_no_longer_centred(): void
    {
        // Stated separately from the sweep above, because this is the exact
        // attribute that was wrong and a future "centre the headline again"
        // should fail on a test that names it.
        $html = $this->bonusHtml(BonusTemplate::LAYOUT_MULTI);

        $this->assertSame('left', $this->alignmentAround($html, self::HEADING));
        $this->assertSame('left', $this->alignmentAround($html, self::EYEBROW));
    }

    // ── The post-verification email ───────────────────────────────────────

    public function test_the_after_verification_email_starts_every_line_on_one_edge(): void
    {
        /*
         * The sibling design, and the one most likely to drift back: its copy
         * cells stated no alignment at all, so they were correct only because
         * Chrome resets the inherited centring at the next cell.
         */
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);

        $config = VerificationPromotionEmail::current();
        $config->update([
            'eyebrow_text'   => self::EYEBROW,
            'heading'        => self::HEADING,
            'intro_text'     => self::INTRO,
            'secondary_text' => self::SECONDARY,
        ]);

        $html = (string) app(PostVerificationPromotionEmailService::class)
            ->previewMail($site, $config)
            ->render();

        $this->assertAllCopyIsLeft($html, 'after verification');
    }

    // ── What stays centred, and must ──────────────────────────────────────

    public function test_the_footer_is_still_centred(): void
    {
        /*
         * The guard against over-correcting. "Everything left" is not the rule —
         * the rule is that PROSE shares one edge. The footer, the buttons and
         * the offer tiles are centred by design, and a sweep that pulled them
         * left would be a different bug reported the same week.
         */
        $html = $this->bonusHtml(BonusTemplate::LAYOUT_MULTI);

        $this->assertStringContainsString('align="center"', $html, 'the centred elements are still centred');
        $this->assertSame('center', $this->alignmentAround($html, 'Unsubscribe'));
    }
}
