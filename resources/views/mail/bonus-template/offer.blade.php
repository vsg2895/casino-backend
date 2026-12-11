<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>{{ $subject }}</title>
</head>
{{-- Bonus Template Builder's OWN layout.

     Block order mirrors the post-verification promotion: eyebrow, heading and
     intro come BEFORE the banner, so the message still reads with images off;
     then the banner, the call to action, the offer ticket, and a closing
     paragraph. Everything here is optional — an empty block is skipped.

     A copy of the promotion layout's structure rather than an include of it:
     the brief forbids changing anything the Promotion Emails feature owns, and
     a shared partial would be exactly that the first time this design needed
     to move. The palette and the footer identity are READ from the branding
     site's promotion template, so the two still look like the same brand.

     $body arrives already escaped and placeholder-substituted, so it is the
     one value emitted with {!! !!}. --}}
@php
    $c = $colors;
    $hasFooterIdentity = trim((string) $postalAddress) !== '' || trim((string) $contactEmail) !== '';

    // One helper, because every block below is drawn only when it has
    // something in it — an empty block renders nothing at all, not an empty
    // padded row.
    $has = static fn (?string $v): bool => trim((string) $v) !== '';

    // Equal columns, whatever the operator entered. Six is the Form Request's
    // ceiling; the division is what keeps three terms from each taking a third
    // of the width while four overflow.
    $termWidth = count($terms) > 0 ? (int) floor(100 / count($terms)) : 100;
@endphp
<body style="margin:0; padding:0; background-color:{{ $c['background_color'] }}; -webkit-font-smoothing:antialiased; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">
    @if (trim((string) $preheader) !== '')
        {{-- The inbox preview line. Hidden in the body itself. --}}
        <span style="display:none!important; visibility:hidden; opacity:0; height:0; width:0; font-size:0; color:transparent;">
            {{ $preheader }}
        </span>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:{{ $c['background_color'] }};">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">

                    {{-- Copy FIRST: the reader is told what the offer is before
                         any image has loaded. --}}
                    @if ($has($eyebrow) || $has($heading) || $has($intro))
                        <tr>
                            <td style="padding:28px 24px 16px;">
                                @if ($has($eyebrow))
                                    <p style="margin:0 0 8px 0; font-size:13px; font-weight:bold; letter-spacing:0.5px; text-transform:uppercase; color:{{ $c['accent_color'] }};">{{ $eyebrow }}</p>
                                @endif

                                @if ($has($heading))
                                    <h1 style="margin:0 0 10px 0; font-size:26px; line-height:1.3; color:{{ $c['heading_color'] }};">{{ $heading }}</h1>
                                @endif

                                @if ($has($intro))
                                    <p style="margin:0; font-size:15px; line-height:1.65; color:{{ $c['text_color'] }};">{!! $intro !!}</p>
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- The banner. Filled from the chosen bonus's own artwork
                         unless the operator typed a different URL. --}}
                    @if ($has($heroImageUrl))
                        <tr>
                            <td style="padding:0; font-size:0; line-height:0;">
                                @if ($has($heroUrl))
                                    <a href="{{ $heroUrl }}" target="_blank" rel="nofollow sponsored noopener">
                                        <img src="{{ $heroImageUrl }}" width="600" alt="{{ $heading !== '' ? $heading : $subject }}" style="display:block; width:100%; max-width:600px; height:auto; border:0;">
                                    </a>
                                @else
                                    <img src="{{ $heroImageUrl }}" width="600" alt="{{ $heading !== '' ? $heading : $subject }}" style="display:block; width:100%; max-width:600px; height:auto; border:0;">
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- Call to action ABOVE the ticket: the reader has been told
                         the offer already, so the action comes before the small
                         print rather than after it. --}}
                    @if ($has($ctaUrl) && $has($ctaText))
                        <tr>
                            <td align="center" style="padding:24px 24px 0;">
                                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;">
                                    <tr>
                                        <td align="center" width="280" style="width:280px; border-radius:8px; background-color:{{ $c['button_color'] }};">
                                            <a href="{{ $ctaUrl }}" target="_blank" rel="nofollow sponsored noopener"
                                               style="display:block; padding:14px 12px; font-size:16px; font-weight:700; color:#ffffff; text-decoration:none; text-align:center;">
                                                {{ $ctaText }}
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
                    @if ($has($highlight) || count($terms) > 0)
                        <tr>
                            <td style="padding:16px 24px 0;">
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:{{ $c['background_color'] }}; border:1px solid rgba(255,255,255,0.14); border-radius:8px;">
                                    @if ($has($highlight))
                                        <tr>
                                            <td align="center" style="padding:20px 20px 14px;">
                                                <p style="margin:0; font-size:26px; line-height:1.2; font-weight:bold; color:{{ $c['button_color'] }};">{{ $highlight }}</p>
                                            </td>
                                        </tr>
                                    @endif

                                    @if (count($terms) > 0)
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

                    {{-- Closing paragraph: reassurance and fine print, after the
                         offer rather than in front of it. --}}
                    @if ($has($secondary))
                        <tr>
                            <td style="padding:20px 24px 8px; font-size:14px; line-height:1.65; color:{{ $c['secondary_text_color'] }};">
                                {!! $secondary !!}
                            </td>
                        </tr>
                    @endif

                    <tr><td style="height:20px; font-size:0; line-height:0;">&nbsp;</td></tr>

                    <tr>
                        <td style="padding:0 24px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                                <tr><td style="border-top:1px solid rgba(255,255,255,0.12); font-size:0; line-height:0;">&nbsp;</td></tr>
                            </table>
                        </td>
                    </tr>

                    {{-- Footer identity, read from the BRANDING site's promotion
                         template. Each line is dropped when it is empty rather
                         than rendered blank. --}}
                    @if ($hasFooterIdentity)
                        <tr>
                            <td style="padding:18px 24px 4px; text-align:center; font-size:11px; line-height:1.5; color:{{ $c['muted_text_color'] }};">
                                @php
                                    // Built in PHP rather than with inline
                                    // directives: `@endif@if` on one line is
                                    // read by Blade as a single unknown
                                    // directive and the view will not compile.
                                    $identityParts = array_values(array_filter([
                                        trim((string) $postalAddress),
                                        trim((string) $contactEmail) === ''
                                            ? ''
                                            : '<a href="mailto:' . e($contactEmail) . '" style="color:' . e($c['accent_color']) . '; text-decoration:underline;">' . e($contactEmail) . '</a>',
                                    ]));
                                @endphp
                                {!! implode(' &nbsp;·&nbsp; ', array_map(static fn (string $p): string => str_starts_with($p, '<a ') ? $p : e($p), $identityParts)) !!}
                            </td>
                        </tr>
                    @endif

                    {{-- The opt-out. NEVER conditional: this is a marketing
                         message and the link is not a layout choice. --}}
                    <tr>
                        <td style="padding:8px 24px 0; text-align:center; font-size:12px; color:{{ $c['muted_text_color'] }};">
                            <a href="{{ $unsubscribeUrl }}" style="color:{{ $c['accent_color'] }}; text-decoration:underline;">{{ $unsubscribeLabel }}</a>
                        </td>
                    </tr>

                    @if (trim((string) $copyright) !== '')
                        <tr>
                            <td style="padding:12px 24px 0; text-align:center; font-size:11px; color:{{ $c['muted_text_color'] }};">
                                {{ $copyright }}
                            </td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
