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
 * The intro paragraph lines up with the heading — unless it is a panel.
 *
 * WHAT THIS PINS. With no panel colour the intro must carry NO horizontal
 * padding of its own, so it starts on exactly the left edge the eyebrow, the
 * heading, the closing paragraph and the disclaimer start on, and ends on the
 * same right edge. With a panel colour it must gain INNER padding — text flush
 * against a coloured edge reads as a rendering fault — while the panel's own
 * outer edge stays on that same gutter.
 *
 * WHY IT IS WORTH A TEST. The padding and the background travel together in a
 * single inline style, and "always pad the intro" is a one-character change
 * away at all times: delete the `@if` and every message indents by 16px with no
 * visible panel to explain it. That is a defect nobody reports as a bug — it
 * reads as sloppy typography — so it has to be caught here.
 *
 * NOT STRING MATCHING. `assertStringContainsString('padding:...')` over a whole
 * email proves nothing: these messages carry a dozen padded cells, and the
 * existing PromotionIntroStylingTest's panel assertion is satisfied by the
 * responsible-gambling notice rather than by the intro. {@see paddingAround()}
 * finds the element that actually carries the marker text and reports the
 * padding on it and on its enclosing cell, so an assertion here is about the
 * intro or it fails.
 *
 * NO EMAIL IS SENT: every test renders a Mailable and reads its HTML.
 */
class IntroPanelAlignmentTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private const string INTRO = 'ZZINTROMARKER';

    private const string HEADING = 'ZZHEADINGMARKER';

    /**
     * The padding on the element carrying `$marker`, and on the cell around it.
     *
     * @return array{own: string, cell: string}
     */
    private function paddingAround(string $html, string $marker): array
    {
        $pos = mb_strpos($html, $marker);
        $this->assertNotFalse($pos, "the marker {$marker} was not rendered at all");

        $elementStart = mb_strrpos(mb_substr($html, 0, $pos), '<');
        $element = mb_substr($html, $elementStart, mb_strpos($html, '>', $elementStart) - $elementStart + 1);

        $cellStart = mb_strrpos(mb_substr($html, 0, $pos), '<td');
        $cell = mb_substr($html, $cellStart, mb_strpos($html, '>', $cellStart) - $cellStart + 1);

        return [
            'own'  => $this->paddingIn($element),
            'cell' => $this->paddingIn($cell),
        ];
    }

    private function paddingIn(string $tag): string
    {
        return preg_match('/padding:\s*([^;"]+)/i', $tag, $m) === 1 ? trim($m[1]) : '';
    }

    /**
     * The HORIZONTAL component of a CSS padding shorthand — the gutter.
     *
     * What alignment actually depends on, and the only part two blocks in
     * DIFFERENT rows can be expected to share: the single layout puts the
     * heading and the intro in one cell, so their whole padding matches, while
     * the multi layout gives each its own row and therefore its own vertical
     * spacing. Comparing the full shorthand there would fail on a difference
     * that is not a misalignment.
     */
    private function gutter(string $padding): string
    {
        $parts = preg_split('/\s+/', trim($padding)) ?: [];

        return match (count($parts)) {
            0       => '',
            1       => $parts[0],          // all four sides
            default => $parts[1],          // top | RIGHT-LEFT | ...
        };
    }

    // ── The Bonus Template Builder, both layouts ────────────────────────────

    /** @return array{0: BonusTemplate, 1: BonusTemplateEmailService} */
    private function bonusCampaign(string $layout, ?string $panel): array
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

            'eyebrow_text'                => 'EYEBROW',
            'heading'                     => self::HEADING,
            'intro_text'                  => self::INTRO,
            'secondary_text'              => 'Closing paragraph.',
            'intro_text_background_color' => $panel,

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

        return [$template, app(BonusTemplateEmailService::class)];
    }

    public function test_the_single_layout_intro_has_no_padding_of_its_own_without_a_panel(): void
    {
        [$template, $service] = $this->bonusCampaign(BonusTemplate::LAYOUT_SINGLE, null);

        $html = (string) $service->previewMail($template)->render();

        $intro = $this->paddingAround($html, self::INTRO);
        $heading = $this->paddingAround($html, self::HEADING);

        $this->assertSame('', $intro['own'], 'an intro with no panel must not pad itself in from the heading');
        $this->assertSame(
            $heading['cell'],
            $intro['cell'],
            'the intro and the heading share one cell, so they share one left and right edge',
        );
    }

    public function test_the_single_layout_intro_is_padded_inside_its_panel(): void
    {
        [$template, $service] = $this->bonusCampaign(BonusTemplate::LAYOUT_SINGLE, '#123456');

        $html = (string) $service->previewMail($template)->render();
        $intro = $this->paddingAround($html, self::INTRO);
        $heading = $this->paddingAround($html, self::HEADING);

        $this->assertNotSame('', $intro['own'], 'a panel must not have its text flush against its own edge');
        $this->assertStringContainsString('background-color:#123456', $html);
        $this->assertSame(
            $heading['cell'],
            $intro['cell'],
            "the panel's OUTER edge stays on the heading's gutter — only its inside is inset",
        );
    }

    /**
     * The list layout keeps the same rule, measured on the GUTTER.
     *
     * Here the heading and the intro are separate rows — the headline sits
     * under the masthead and the intro is the prose below it — so they share a
     * horizontal gutter rather than a whole padding value.
     *
     * (The headline in that layout was CENTRED until 2026-12-28, which is why
     * the two were in separate rows to begin with. It is left-aligned now, with
     * everything else that is read; EmailCopyAlignmentTest pins that.)
     */
    public function test_the_multi_layout_follows_the_same_rule(): void
    {
        [$none, $service] = $this->bonusCampaign(BonusTemplate::LAYOUT_MULTI, null);
        $html = (string) $service->previewMail($none)->render();

        $intro = $this->paddingAround($html, self::INTRO);
        $closing = $this->paddingAround($html, 'Closing paragraph.');

        $this->assertSame('', $intro['own'], 'the list layout pads its intro no more than the single one does');
        $this->assertSame(
            $this->gutter($closing['cell']),
            $this->gutter($intro['cell']),
            'the intro and the closing paragraph start on the same left edge',
        );

        [$panelled] = $this->bonusCampaign(BonusTemplate::LAYOUT_MULTI, '#123456');
        $panelHtml = (string) $service->previewMail($panelled)->render();
        $withPanel = $this->paddingAround($panelHtml, self::INTRO);

        $this->assertNotSame('', $withPanel['own'], 'a panel is inset from its own edge');
        $this->assertSame(
            $this->gutter($intro['cell']),
            $this->gutter($withPanel['cell']),
            "turning the panel on moves nothing OUTSIDE it: the cell's gutter is unchanged",
        );
    }

    /**
     * The gutter is the same number on every block of the message.
     *
     * Stated as its own test because the alignment the operator sees is this
     * property, not the intro's padding on its own: a correct intro beside a
     * heading in a differently padded cell still looks wrong.
     */
    public function test_every_block_of_a_bonus_message_shares_one_gutter(): void
    {
        [$template, $service] = $this->bonusCampaign(BonusTemplate::LAYOUT_SINGLE, null);
        $html = (string) $service->previewMail($template)->render();

        $heading = $this->gutter($this->paddingAround($html, self::HEADING)['cell']);
        $intro = $this->gutter($this->paddingAround($html, self::INTRO)['cell']);
        $closing = $this->gutter($this->paddingAround($html, 'Closing paragraph.')['cell']);

        $this->assertNotSame('', $heading, 'the heading cell states a horizontal padding');
        $this->assertSame($heading, $intro);
        $this->assertSame($heading, $closing);
    }

    // ── The post-verification promotion, which has its own panel markup ──────

    private function afterVerificationHtml(?string $panel): string
    {
        [$site] = $this->siteWithKey(['slug' => 'idevaffiliation']);

        $config = VerificationPromotionEmail::current();
        $config->forceFill([
            'heading'                     => self::HEADING,
            'intro_text'                  => self::INTRO,
            'secondary_text'              => 'Closing paragraph.',
            'intro_text_background_color' => $panel,
            'hidden_blocks'               => [],
        ])->save();

        return (string) app(PostVerificationPromotionEmailService::class)
            ->previewMail($site, $config->refresh())
            ->render();
    }

    public function test_the_after_verification_intro_has_no_padding_without_a_panel(): void
    {
        $html = $this->afterVerificationHtml(null);

        $intro = $this->paddingAround($html, self::INTRO);
        $heading = $this->paddingAround($html, self::HEADING);

        $this->assertSame('', $intro['own']);
        $this->assertSame($heading['cell'], $intro['cell'], 'with no panel the intro is a plain paragraph in the heading cell');
    }

    public function test_the_after_verification_panel_pads_inside_and_not_outside(): void
    {
        $html = $this->afterVerificationHtml('#f3f4f6');

        $intro = $this->paddingAround($html, self::INTRO);

        // The panel wraps the paragraph in its own table, so the padding sits
        // on that table's cell rather than on the <p>.
        $this->assertNotSame('', $intro['cell'], 'the panel cell carries the inner padding');
        $this->assertStringContainsString('background-color:#f3f4f6', $html);
    }
}
