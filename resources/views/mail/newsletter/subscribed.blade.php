<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="x-apple-disable-message-reformatting">
    <title>{{ $t['header_title'] }}</title>
</head>
{{-- Body fields (intro/offer/spam/footer notes) are pre-escaped + **bold** converted
     in SiteEmailTemplate::render(), so they are emitted with {!! !!}. All other
     strings come through {{ }} and are escaped by Blade. --}}
<body style="margin:0; padding:0; background-color:#f3f4f6; -webkit-font-smoothing:antialiased; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">
    @if (! empty($t['header_subtitle']))
        <span style="display:none!important; visibility:hidden; opacity:0; height:0; width:0; font-size:0; color:transparent;">
            {{ $t['header_subtitle'] }}
        </span>
    @endif

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f3f4f6;">
        <tr>
            <td align="center" style="padding:32px 16px;">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px; background-color:#ffffff; border-radius:14px; overflow:hidden; box-shadow:0 1px 3px rgba(0,0,0,0.08);">

                    {{-- Header band — dropped when both strings are cleared --}}
                    @if (! empty($t['header_title']) || ! empty($t['header_subtitle']))
                        <tr>
                            <td style="background-color:{{ $accent }}; padding:28px 32px;">
                                @if (! empty($t['header_title']))
                                    <p style="margin:0; font-size:18px; font-weight:700; color:#ffffff;">
                                        {{ $t['header_title'] }}
                                    </p>
                                @endif
                                @if (! empty($t['header_subtitle']))
                                    <p style="margin:6px 0 0; font-size:13px; color:rgba(255,255,255,0.82);">
                                        {{ $t['header_subtitle'] }}
                                    </p>
                                @endif
                            </td>
                        </tr>
                    @endif

                    {{-- Body --}}
                    <tr>
                        <td style="padding:32px;">
                            @if (! empty($t['heading']))
                                <h1 style="margin:0 0 18px; font-size:22px; font-weight:700; color:#111827;">
                                    {{ $t['heading'] }}
                                </h1>
                            @endif

                            @if (! empty($greeting))
                                {{-- Optional "Dear {name}," greeting — only when a name was captured. --}}
                                <p style="margin:0 0 14px; font-size:15px; line-height:1.6; color:#374151;">
                                    {{ $greeting }}
                                </p>
                            @endif

                            @if (! empty($t['intro_text']))
                                <p style="margin:0 0 14px; font-size:15px; line-height:1.6; color:#374151;">
                                    {!! $t['intro_text'] !!}
                                </p>
                            @endif
                            @if (! empty($t['offer_text']))
                                <p style="margin:0 0 14px; font-size:15px; line-height:1.6; color:#374151;">
                                    {!! $t['offer_text'] !!}
                                </p>
                            @endif
                            @if (! empty($t['spam_notice']))
                                <p style="margin:0; font-size:14px; line-height:1.6; color:#6b7280;">
                                    {!! $t['spam_notice'] !!}
                                </p>
                            @endif

                            {{-- CALL TO ACTION, optional.

                                 A TABLE, NOT A STYLED <a>. Outlook on Windows
                                 renders through Word, which ignores padding on
                                 an inline element — a padded anchor collapses
                                 there to underlined text with a coloured
                                 background the size of the words. The cell
                                 carries the padding and the anchor fills it,
                                 which is the one construction that holds up
                                 across Outlook, Gmail and Apple Mail alike.

                                 Rendered only when BOTH label and URL survived
                                 SiteEmailTemplate::render() — a label with no
                                 destination, or a URL whose scheme was rejected,
                                 produces nothing rather than a dead button. --}}
                            @if (! empty($t['button_text']) && ! empty($t['button_url']))
                                <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0 0;">
                                    <tr>
                                        <td align="center" bgcolor="{{ $t['button_color'] }}" style="border-radius:6px;">
                                            <a href="{{ $t['button_url'] }}"
                                               target="_blank"
                                               rel="noopener noreferrer"
                                               style="display:inline-block; padding:14px 28px; font-family:Arial,Helvetica,sans-serif; font-size:{{ $t['button_font_size'] }}px; font-weight:bold; line-height:1.2; color:{{ $t['button_text_color'] }}; text-decoration:none; border-radius:6px;">
                                                {!! $t['button_text'] !!}
                                            </a>
                                        </td>
                                    </tr>
                                </table>
                            @endif

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:28px 0 0;">
                                <tr><td style="border-top:1px solid #e5e7eb; font-size:0; line-height:0;">&nbsp;</td></tr>
                            </table>

                            {{-- Footer note + unsubscribe --}}
                            @if (! empty($t['footer_note']))
                                <p style="margin:24px 0 8px; font-size:12px; line-height:1.6; color:#9ca3af;">
                                    {!! $t['footer_note'] !!}
                                </p>
                            @endif
                            <p style="margin:0; font-size:12px;">
                                <a href="{{ $unsubscribeUrl }}" style="color:{{ $accent }}; text-decoration:underline;">
                                    {{ $t['unsubscribe_label'] }}
                                </a>
                            </p>
                        </td>
                    </tr>

                    {{-- Copyright — removable --}}
                    @if (! empty($t['copyright_text']))
                        <tr>
                            <td style="padding:18px 32px; background-color:#f9fafb; border-top:1px solid #f0f1f3;">
                                @if (! empty($t['copyright_text']))
                                    <p style="margin:0; font-size:11px; color:#9ca3af; text-align:center;">
                                        {{ $t['copyright_text'] }}
                                    </p>
                                @endif
                            </td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
