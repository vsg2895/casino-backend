<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>{{ $subject }}</title>
</head>
{{-- The Bonus Template Builder's MULTI-CASINO layout.

     One message, several offers — the shape every affiliate newsletter uses:
     a banner, a headline, a paragraph, and then a LIST of casinos, each a logo,
     the lines of terms an editor wrote, and its own button.

     ── How it differs from offer.blade.php, and why ─────────────────────────
     1. THE BANNER IS AT THE TOP, above the copy. In the single layout the copy
        comes first so the message reads with images off; here the banner is
        the masthead of a newsletter and the headline belongs under it.
     2. THE MIDDLE IS THE LIST. There is no offer ticket and no single call to
        action, because every row carries its own button — a second, global
        button would be a seventh destination in a message about six brands.
     3. Everything else — the confirmation strip, the closing copy, the
        disclaimer, the notice and the entire footer — is the SAME, field for
        field, so the two layouts cannot drift apart below the fold.

     The two views are separate files rather than one with a branch, because
     the branch would have interleaved two documents line by line.

     ── WHAT DECIDES WHETHER A BLOCK IS DRAWN ────────────────────────────────
     `$show[...]` is the operator's switch (the text stays in the database);
     `$has(...)` is emptiness. `$block()` applies the pair, so neither can be
     forgotten.

     The rich blocks ($b['intro_text'], 'secondary_text', 'disclaimer_text',
     'responsible_notice_text', 'footer_tagline', 'affiliate_disclosure_text')
     arrive already escaped and placeholder-substituted, which is why they are
     the values emitted with {!! !!}. The ROWS are not: every string in them is
     escaped here, because an operator types them a line at a time. --}}
@php
    $c = $colors;

    $has = static fn (?string $v): bool => trim((string) $v) !== '';

    $block = static function (string $key) use ($b, $show, $has): bool {
        return ($show[$key] ?? true) && $has($b[$key] ?? '');
    };

    $showFooterLinks = ($show['footer_links'] ?? true) && count($footerLinks) > 0;

    /*
     * "See more" — the only global button this layout draws.
     *
     * The top button and the CTA are deliberately absent here: every offer is
     * a row with its own button, and a global one above them would read as a
     * seventh offer in a message about six. This one has the opposite
     * relationship to the list — it sits UNDER it and points away from all of
     * them — which is why it belongs in both layouts. Both halves required; it
     * has no fallback destination.
     */
    $showSeeMore = $block('see_more_button_text') && $block('see_more_button_url');

    // The banner is only clickable when its destination survived both checks.
    $heroLinked = $block('hero_url');
    /*
     * The "See more" button's colours.
     *
     * `$seeMoreInk` is the label AND the outline — one value, because a border
     * in a different colour from the word inside it reads as a mistake. Unset
     * it falls back to the accent colour, which is exactly what the button used
     * before these two were editable, so an untouched campaign renders
     * identically.
     *
     * `$seeMoreFill` is null when the operator has chosen no fill. That is NOT
     * "a default colour": null leaves the button outlined, which is the form it
     * shipped in. Setting it makes the same button solid.
     */
    $seeMoreInk = $seeMoreInk ?: $c['accent_color'];

    $introSize = (int) ($fontSizes['intro'] ?? 16);
    $buttonSize = (int) ($fontSizes['button'] ?? 16);

    // One size down for a row's button: it shares its line with the terms, and
    // the label at full size pushes the pill wider than the column.
    $rowButtonSize = max(12, $buttonSize - 2);

    $hasFooterIdentity = $block('postal_address') || $block('contact_email');
    $hasFooterLegal = $block('reason_text') || $block('age_disclaimer_text') || $hasFooterIdentity;

    /*
     * The rule between offers.
     *
     * Drawn as a one-cell table with a top border rather than an <hr>: Outlook
     * gives <hr> a 3D border of its own colour choosing, and the rule is the
     * only thing separating two rows that otherwise look alike.
     */
    $ruleColor = $c['muted_text_color'];
@endphp
<body style="margin:0; padding:0; background-color:{{ $c['background_color'] }}; -webkit-font-smoothing:antialiased; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">
    @if ($block('preheader'))
        {{-- The inbox preview line. Hidden in the body itself. --}}
        <span style="display:none!important; visibility:hidden; opacity:0; height:0; width:0; font-size:0; color:transparent;">
            {{ $b['preheader'] }}
        </span>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:{{ $c['background_color'] }};">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px; background-color:{{ $c['body_background_color'] }};">

                    @if ($block('confirmation_text'))
                        <tr>
                            <td align="center" style="padding:10px 24px; background-color:{{ $c['button_color'] }}; font-size:13px; font-weight:bold; color:#ffffff;">
                                {{ $b['confirmation_text'] }}
                            </td>
                        </tr>
                    @endif

                    {{-- The masthead. First in this layout, unlike the single
                         one — see the note at the top of the file. --}}
                    @if ($block('hero_image_url'))
                        <tr>
                            <td style="padding:0; font-size:0; line-height:0;">
                                @if ($heroLinked)
                                    <a href="{{ $b['hero_url'] }}" target="_blank" rel="nofollow sponsored noopener">
                                        <img src="{{ $b['hero_image_url'] }}" width="600" alt="{{ $has($b['heading'] ?? '') ? $b['heading'] : $subject }}" style="display:block; width:100%; max-width:600px; height:auto; border:0;">
                                    </a>
                                @else
                                    <img src="{{ $b['hero_image_url'] }}" width="600" alt="{{ $has($b['heading'] ?? '') ? $b['heading'] : $subject }}" style="display:block; width:100%; max-width:600px; height:auto; border:0;">
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- Headline, LEFT, like everything else that is read.

                         It was centred under the masthead until 2026-12-28, and
                         the paragraph below it never was — so the eyebrow, the
                         headline and the prose each began at a different x, the
                         first two moving with their own width. Reported from a
                         preview, where the eyebrow sat right of the headline and
                         both sat left of the copy.

                         `align="left"` is stated rather than left to the
                         default: the wrapper cell three levels up carries
                         `align="center"` to centre the CARD in the window, and
                         `text-align` inherits — Chrome happens to reset it at
                         the next cell, Outlook does not. Every copy cell in this
                         file says what it means for that reason. --}}
                    @if ($block('eyebrow_text') || $block('heading'))
                        <tr>
                            <td align="left" style="padding:26px 24px 0;">
                                @if ($block('eyebrow_text'))
                                    <p style="margin:0 0 8px 0; font-size:13px; font-weight:bold; letter-spacing:0.5px; text-transform:uppercase; color:{{ $c['accent_color'] }};">{{ $b['eyebrow_text'] }}</p>
                                @endif

                                @if ($block('heading'))
                                    <h1 style="margin:0; font-size:24px; line-height:1.35; color:{{ $c['heading_color'] }};">{{ $b['heading'] }}</h1>
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- The paragraph that introduces the list. Left aligned:
                         it is prose, and centred prose over three lines is
                         read a word at a time. --}}
                    @if ($block('intro_text'))
                        <tr>
                            <td align="left" style="padding:20px 24px 0;">
                                <p style="margin:0; font-size:{{ $introSize }}px; line-height:1.65; color:{{ $c['text_color'] }};@if ($introBackground) background-color:{{ $introBackground }}; padding:14px 16px; border-radius:8px;@endif">{!! $b['intro_text'] !!}</p>
                            </td>
                        </tr>
                    @endif

                    {{-- ── THE OFFERS ────────────────────────────────────────
                         One row per casino: the logo, the terms the editor
                         wrote, and that casino's own button. Each is its own
                         <tr> with a rule between, so a row can be added or
                         removed without touching the ones around it. --}}
                    @foreach ($rows as $index => $row)
                        @if ($index > 0)
                            <tr>
                                <td style="padding:0 24px;">
                                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                        <tr>
                                            <td style="height:1px; font-size:0; line-height:0; border-top:1px solid {{ $ruleColor }};">&nbsp;</td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        @endif

                        <tr>
                            <td style="padding:22px 24px;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                    <tr>
                                        {{-- The mark. A tile only when the
                                             operator asked for one: most
                                             casino logos here are light marks
                                             drawn on black, but a tile behind
                                             one that is not would be a black
                                             square nobody chose. --}}
                                        <td width="88" valign="middle" style="width:88px;">
                                            @if ($row['logo'] !== '')
                                                <table role="presentation" width="88" cellpadding="0" cellspacing="0" border="0" style="width:88px;@if ($rowTileColor) background-color:{{ $rowTileColor }}; border-radius:10px;@endif">
                                                    <tr>
                                                        <td align="center" valign="middle" style="padding:{{ $rowTileColor ? '8px' : '0' }};">
                                                            <img src="{{ $row['logo'] }}" width="72" alt="{{ $row['name'] }}" style="display:block; width:72px; max-width:72px; height:auto; border:0;">
                                                        </td>
                                                    </tr>
                                                </table>
                                            @else
                                                {{-- No artwork: the brand's
                                                     name, so the row still
                                                     says whose offer it is. --}}
                                                <div style="font-size:14px; font-weight:bold; line-height:1.3; color:{{ $c['heading_color'] }};">{{ $row['name'] }}</div>
                                            @endif
                                        </td>

                                        <td width="12" style="width:12px; font-size:0; line-height:0;">&nbsp;</td>

                                        {{-- The terms, in the bordered ticket
                                             the design puts beside the logo. --}}
                                        <td valign="middle">
                                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:2px solid {{ $c['button_color'] }}; border-radius:12px;">
                                                <tr>
                                                    <td style="padding:12px 14px;">
                                                        @foreach ($row['lines'] as $line)
                                                            <div style="margin:0 0 4px 0; font-size:15px; line-height:1.45; color:{{ $c['text_color'] }};">
                                                                @if ($line['icon'] !== '')
                                                                    <span style="padding-right:6px;">{{ $line['icon'] }}</span>
                                                                @endif
                                                                {{ $line['text'] }}
                                                            </div>
                                                        @endforeach
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>

                                        <td width="12" style="width:12px; font-size:0; line-height:0;">&nbsp;</td>

                                        {{-- This row's own destination. --}}
                                        <td width="118" align="right" valign="middle" style="width:118px;">
                                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 0 auto;">
                                                <tr>
                                                    <td align="center" style="border-radius:8px; background-color:{{ $c['button_color'] }};">
                                                        <a href="{{ $row['url'] }}" target="_blank" rel="nofollow sponsored noopener"
                                                           style="display:block; padding:12px 14px; font-size:{{ $rowButtonSize }}px; font-weight:700; color:#ffffff; text-decoration:none; text-align:center; white-space:nowrap;">
                                                            {{ $row['button_text'] }}
                                                        </a>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endforeach

                    {{-- "See more": the one button that points AWAY from the
                         offer, so it sits below everything about it. Drawn only
                         when the operator filled both halves — it has no
                         fallback destination, because a See more landing on the
                         offer is the button above it with a different word on
                         it. Outlined rather than filled so it reads as the
                         secondary action beside the primary one. --}}
                    @if ($showSeeMore)
                        <tr>
                            <td align="center" style="padding:20px 24px 0;">
                                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
                                    <tr>
                                        <td align="center" style="border-radius:8px; border:1px solid {{ $seeMoreInk }};@if ($seeMoreFill) background-color:{{ $seeMoreFill }};@endif">
                                            <a href="{{ $b['see_more_button_url'] }}" target="_blank" rel="nofollow sponsored noopener"
                                               style="display:block; padding:12px 26px; font-size:{{ $buttonSize }}px; font-weight:700; color:{{ $seeMoreInk }}; text-decoration:none; text-align:center;">
                                                {{ $b['see_more_button_text'] }}
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endif

                    {{-- Closing paragraph, under the list. --}}
                    @if ($block('secondary_text'))
                        <tr>
                            <td align="left" style="padding:8px 24px 0; font-size:14px; line-height:1.65; color:{{ $c['secondary_text_color'] }};">
                                {!! $b['secondary_text'] !!}
                            </td>
                        </tr>
                    @endif

                    @if ($block('disclaimer_text'))
                        <tr>
                            <td align="left" style="padding:12px 24px 0; font-size:12px; line-height:1.6; color:{{ $c['muted_text_color'] }};">
                                {!! $b['disclaimer_text'] !!}
                            </td>
                        </tr>
                    @endif

                    {{-- Responsible gambling. Visually separated from the offer
                         copy, because it is not more marketing. --}}
                    @if ($block('responsible_notice_text'))
                        <tr>
                            <td style="padding:16px 24px 0;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-left:3px solid {{ $c['accent_color'] }};">
                                    <tr>
                                        <td align="left" style="padding:10px 14px; font-size:12px; line-height:1.6; color:{{ $c['muted_text_color'] }};">
                                            {!! $b['responsible_notice_text'] !!}
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endif

                    <tr><td style="height:24px; font-size:0; line-height:0;">&nbsp;</td></tr>
                </table>

                {{-- ── FOOTER ────────────────────────────────────────────────
                     Identical to the single layout's, field for field. Its own
                     table, outside the body card, so it can carry its own
                     background without inheriting the card's. --}}
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px; background-color:{{ $c['footer_background_color'] }};">

                    @if ($block('footer_tagline'))
                        <tr>
                            <td align="center" style="padding:22px 24px 0; font-size:13px; line-height:1.6; color:{{ $c['footer_text_color'] }};">
                                {!! $b['footer_tagline'] !!}
                            </td>
                        </tr>
                    @endif

                    @if ($showFooterLinks)
                        <tr>
                            <td align="center" style="padding:14px 24px 0; font-size:12px; line-height:1.9; color:{{ $c['footer_text_color'] }};">
                                @php
                                    // Built in PHP rather than with inline
                                    // directives: `@endif@if` on one line is
                                    // read by Blade as a single unknown
                                    // directive and the view will not compile.
                                    $rendered = array_map(
                                        static fn (array $l): string => '<a href="' . e($l['url']) . '" target="_blank" rel="noopener" style="color:' . e($c['footer_link_color']) . '; text-decoration:underline;">' . e($l['label']) . '</a>',
                                        $footerLinks,
                                    );
                                @endphp
                                {!! implode(' &nbsp;·&nbsp; ', $rendered) !!}
                            </td>
                        </tr>
                    @endif

                    @if ($block('affiliate_disclosure_text'))
                        <tr>
                            <td align="center" style="padding:14px 24px 0; font-size:11px; line-height:1.6; color:{{ $c['footer_text_color'] }};">
                                {!! $b['affiliate_disclosure_text'] !!}
                            </td>
                        </tr>
                    @endif

                    @if ($hasFooterLegal)
                        <tr>
                            <td align="center" style="padding:16px 24px 0; font-size:11px; line-height:1.6; color:{{ $c['footer_text_color'] }};">
                                @php
                                    $legal = [];

                                    if ($block('reason_text')) {
                                        $legal[] = e($b['reason_text']);
                                    }

                                    if ($block('age_disclaimer_text')) {
                                        $legal[] = e($b['age_disclaimer_text']);
                                    }

                                    $identity = [];

                                    if ($block('postal_address')) {
                                        $identity[] = e($b['postal_address']);
                                    }

                                    if ($block('contact_email')) {
                                        $identity[] = '<a href="mailto:' . e($b['contact_email']) . '" style="color:' . e($c['footer_link_color']) . '; text-decoration:underline;">' . e($b['contact_email']) . '</a>';
                                    }

                                    if ($identity !== []) {
                                        $legal[] = implode(' &nbsp;·&nbsp; ', $identity);
                                    }
                                @endphp
                                {!! implode('<br>', $legal) !!}
                            </td>
                        </tr>
                    @endif

                    {{-- The opt-out. NEVER conditional and never in the
                         optional-block list: this is a marketing message and
                         whether the reader can leave is not a layout choice.

                         On THIS layout the link is wider than on the other
                         one: a message advertising six brands cannot offer to
                         stop one of them, so pressing it stops the marketing
                         mail outright. See UnsubscribeController. --}}
                    <tr>
                        <td align="center" style="padding:16px 24px 0; font-size:12px; color:{{ $c['footer_text_color'] }};">
                            <a href="{{ $unsubscribeUrl }}" style="color:{{ $c['footer_link_color'] }}; text-decoration:underline;">{{ $unsubscribeLabel }}</a>
                            @if ($block('email_preferences_label') && $block('email_preferences_url'))
                                &nbsp;·&nbsp;
                                <a href="{{ $b['email_preferences_url'] }}" target="_blank" rel="noopener" style="color:{{ $c['footer_link_color'] }}; text-decoration:underline;">{{ $b['email_preferences_label'] }}</a>
                            @endif
                        </td>
                    </tr>

                    @if ($block('copyright_text'))
                        <tr>
                            <td align="center" style="padding:12px 24px 0; font-size:11px; color:{{ $c['footer_text_color'] }};">
                                {{ $b['copyright_text'] }}
                            </td>
                        </tr>
                    @endif

                    <tr><td style="height:22px; font-size:0; line-height:0;">&nbsp;</td></tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
