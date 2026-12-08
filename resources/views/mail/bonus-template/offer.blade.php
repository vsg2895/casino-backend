<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>{{ $subject }}</title>
</head>
{{-- Bonus Template Builder's OWN layout.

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

                    @if (trim((string) $heroImageUrl) !== '')
                        <tr>
                            <td style="padding:0;">
                                @if (trim((string) $heroUrl) !== '')
                                    <a href="{{ $heroUrl }}" target="_blank" rel="noopener">
                                        <img src="{{ $heroImageUrl }}" width="600" alt="" style="display:block; width:100%; max-width:600px; height:auto; border:0;">
                                    </a>
                                @else
                                    <img src="{{ $heroImageUrl }}" width="600" alt="" style="display:block; width:100%; max-width:600px; height:auto; border:0;">
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- The operator's own copy. Everything above and below is
                         chrome; this is what the editor writes. --}}
                    <tr>
                        <td style="padding:28px 24px 8px; font-size:15px; line-height:1.65; color:{{ $c['text_color'] }};">
                            {!! $body !!}
                        </td>
                    </tr>

                    @if (trim((string) $ctaUrl) !== '' && trim((string) $ctaText) !== '')
                        <tr>
                            <td align="center" style="padding:8px 24px 28px;">
                                <table role="presentation" cellpadding="0" cellspacing="0">
                                    <tr>
                                        <td align="center" style="border-radius:8px; background-color:{{ $c['button_color'] }};">
                                            <a href="{{ $ctaUrl }}" target="_blank" rel="noopener"
                                               style="display:inline-block; padding:14px 32px; font-size:16px; font-weight:700; color:#ffffff; text-decoration:none; border-radius:8px;">
                                                {{ $ctaText }}
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endif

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
