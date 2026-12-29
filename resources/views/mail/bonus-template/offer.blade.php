<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>{{ $subject }}</title>
</head>
{{-- Bonus Template Builder's OWN layout.

     Block order mirrors the post-verification promotion, which is now also its
     field set: header band, confirmation strip, eyebrow/heading/intro, banner,
     top button, call to action, offer ticket, closing paragraph, disclaimer,
     responsible-gambling notice, then the footer.

     Copy comes BEFORE the banner on purpose, so the message still reads with
     images off.

     A copy of the promotion layout's structure rather than an include of it:
     the brief forbids changing anything the Promotion Emails feature owns, and
     a shared partial would be exactly that the first time this design needed
     to move.

     ── TWO THINGS DECIDE WHETHER A BLOCK IS DRAWN ──────────────────────────
     `$show[...]` is the operator's switch: the text stays in the database and
     the block is not rendered, so restoring it is a toggle and not a retype.
     `$has(...)` is emptiness: nothing to draw. Both must pass. `$block()`
     is the one helper that applies the pair, so neither can be forgotten.

     The rich blocks ($b['intro_text'], 'secondary_text', 'disclaimer_text',
     'responsible_notice_text', 'footer_tagline', 'affiliate_disclosure_text')
     arrive already escaped and placeholder-substituted, which is why they are
     the values emitted with {!! !!}. --}}
@php
    $c = $colors;

    $has = static fn (?string $v): bool => trim((string) $v) !== '';

    // Visible AND non-empty. Unknown keys default to visible, so a block added
    // to the layout before the model lists it as optional still renders.
    $block = static function (string $key) use ($b, $show, $has): bool {
        return ($show[$key] ?? true) && $has($b[$key] ?? '');
    };

    // Lists carry their own emptiness, so they take the flag and a count.
    $showTerms = ($show['offer_terms'] ?? true) && count($terms) > 0;
    $showFooterLinks = ($show['footer_links'] ?? true) && count($footerLinks) > 0;

    // A button needs BOTH halves; one without the other is a dead control.
    $showTopButton = $block('top_button_text') && $block('top_button_url');
    $showCta = $block('cta_button_text') && $block('cta_button_url');

    // Same rule, and for this one the rule is the whole feature: "See more"
    // has no fallback link, so an empty destination hides it rather than
    // sending the reader to the offer a second time.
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

    // Equal columns, whatever the operator entered. Six is the Form Request's
    // ceiling; the division is what keeps three terms from each taking a third
    // of the width while four overflow.
    $termWidth = count($terms) > 0 ? (int) floor(100 / count($terms)) : 100;

    $introSize = (int) ($fontSizes['intro'] ?? 16);
    $buttonSize = (int) ($fontSizes['button'] ?? 16);

    // The three footer legal lines, so the band is skipped entirely when the
    // operator has switched all of them off.
    $hasFooterIdentity = $block('postal_address') || $block('contact_email');
    $hasFooterLegal = $block('reason_text') || $block('age_disclaimer_text') || $hasFooterIdentity;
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

                    {{-- NO HEADER BAND.

                         The after-verification promotion opens with a coloured
                         strip carrying the brand name. This template does not,
                         by explicit decision on 2026-12-18 — the two layouts
                         are otherwise the same. Written down because an email
                         with no brand at the top looks like an omission, and
                         the next person to notice would put it back. --}}

                    {{-- Confirmation strip: one line of fact, at the top of
                         the card. --}}
                    @if ($block('confirmation_text'))
                        <tr>
                            <td align="center" style="padding:10px 24px; background-color:{{ $c['button_color'] }}; font-size:13px; font-weight:bold; color:#ffffff;">
                                {{ $b['confirmation_text'] }}
                            </td>
                        </tr>
                    @endif

                    {{-- Copy FIRST: the reader is told what the offer is before
                         any image has loaded. --}}
                    @if ($block('eyebrow_text') || $block('heading') || $block('intro_text'))
                        <tr>
                            <td align="left" style="padding:28px 24px 16px;">
                                @if ($block('eyebrow_text'))
                                    <p style="margin:0 0 8px 0; font-size:13px; font-weight:bold; letter-spacing:0.5px; text-transform:uppercase; color:{{ $c['accent_color'] }};">{{ $b['eyebrow_text'] }}</p>
                                @endif

                                @if ($block('heading'))
                                    <h1 style="margin:0 0 10px 0; font-size:26px; line-height:1.3; color:{{ $c['heading_color'] }};">{{ $b['heading'] }}</h1>
                                @endif

                                @if ($block('intro_text'))
                                    {{-- The optional panel behind the intro.
                                         Null means no panel, which is why the
                                         padding and radius ride with it. --}}
                                    <p style="margin:0; font-size:{{ $introSize }}px; line-height:1.65; color:{{ $c['text_color'] }};@if ($introBackground) background-color:{{ $introBackground }}; padding:14px 16px; border-radius:8px;@endif">{!! $b['intro_text'] !!}</p>
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- The banner. Filled from the chosen bonus's own artwork
                         unless the operator typed or uploaded a different one. --}}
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

                    {{-- Top button: the first chance to act, right under the
                         artwork the reader just looked at. --}}
                    @if ($showTopButton)
                        <tr>
                            <td align="center" style="padding:20px 24px 0;">
                                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
                                    <tr>
                                        <td align="center" width="280" style="width:280px; border-radius:8px; background-color:{{ $c['button_color'] }};">
                                            <a href="{{ $b['top_button_url'] }}" target="_blank" rel="nofollow sponsored noopener"
                                               style="display:block; padding:14px 12px; font-size:{{ $buttonSize }}px; font-weight:700; color:#ffffff; text-decoration:none; text-align:center;">
                                                {{ $b['top_button_text'] }}
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endif

                    {{-- Call to action ABOVE the ticket: the reader has been told
                         the offer already, so the action comes before the small
                         print rather than after it. --}}
                    @if ($showCta)
                        <tr>
                            <td align="center" style="padding:24px 24px 0;">
                                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
                                    <tr>
                                        <td align="center" width="280" style="width:280px; border-radius:8px; background-color:{{ $c['button_color'] }};">
                                            <a href="{{ $b['cta_button_url'] }}" target="_blank" rel="nofollow sponsored noopener"
                                               style="display:block; padding:14px 12px; font-size:{{ $buttonSize }}px; font-weight:700; color:#ffffff; text-decoration:none; text-align:center;">
                                                {{ $b['cta_button_text'] }}
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endif

                    {{-- The offer ticket: the amount over the terms somebody
                         checks before clicking, in equal columns under a dashed
                         perforation. --}}
                    @if ($block('highlight_text') || $showTerms)
                        <tr>
                            <td style="padding:16px 24px 0;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:{{ $c['background_color'] }}; border:1px solid rgba(255,255,255,0.14); border-radius:8px;">
                                    @if ($block('highlight_text'))
                                        <tr>
                                            <td align="center" style="padding:20px 20px 14px;">
                                                <p style="margin:0; font-size:26px; line-height:1.2; font-weight:bold; color:{{ $c['button_color'] }};">{{ $b['highlight_text'] }}</p>
                                            </td>
                                        </tr>
                                    @endif

                                    @if ($showTerms)
                                        <tr>
                                            <td style="padding:0 16px 16px;">
                                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px dashed rgba(255,255,255,0.22);">
                                                    <tr>
                                                        @foreach ($terms as $term)
                                                            <td align="center" valign="top" width="{{ $termWidth }}%" style="padding:14px 6px 0; width:{{ $termWidth }}%;">
                                                                <div style="font-size:16px; font-weight:bold; color:{{ $c['heading_color'] }};">{{ $term['value'] }}</div>
                                                                <div style="margin-top:3px; font-size:11px; letter-spacing:0.4px; text-transform:uppercase; color:{{ $c['muted_text_color'] }};">{{ $term['label'] }}</div>
                                                            </td>
                                                        @endforeach
                                                    </tr>
                                                </table>
                                            </td>
                                        </tr>
                                    @endif
                                </table>
                            </td>
                        </tr>
                    @endif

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

                    {{-- Closing paragraph: reassurance, after the offer rather
                         than in front of it. --}}
                    @if ($block('secondary_text'))
                        <tr>
                            <td align="left" style="padding:20px 24px 8px; font-size:14px; line-height:1.65; color:{{ $c['secondary_text_color'] }};">
                                {!! $b['secondary_text'] !!}
                            </td>
                        </tr>
                    @endif

                    {{-- Fine print about the offer itself. --}}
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
                     Its own table, outside the body card, so it can carry its
                     own background without inheriting the card's. --}}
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
                         The preferences link sits beside it when there is one,
                         because "get fewer" is the answer for a reader who does
                         not actually want to go. --}}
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
