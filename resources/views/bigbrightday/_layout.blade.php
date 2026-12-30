{{--
    The shell every Big Bright Day email uses.

    INLINE STYLES ONLY and a single-column table: an email client is not a
    browser, and a <style> block, a grid or a flexbox is discarded by enough of
    them that the message arrives unreadable rather than unstyled.

    The palette is the site's own (docs/design/index.html): sun #ffcb2e, ink
    #2a1747, red #d02145, grass #1c6b46.

    THE FOOTER IS NOT DECORATION. The company's registered name and address and
    a visible unsubscribe link are what make this a lawful marketing email, and
    Mailer::identity() refuses to send while the first two are empty — so if
    they render blank here, nothing sent this message through the right path.
--}}
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $title ?? 'Big Bright Day' }}</title></head>
<body style="margin:0;padding:0;background:#fff1bf;font-family:Helvetica,Arial,sans-serif;color:#2a1747;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fff1bf;padding:24px 12px;">
<tr><td align="center">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;background:#ffffff;border-radius:14px;overflow:hidden;">

        <tr><td style="background:#ffc31a;padding:22px 28px;">
            <span style="font-size:22px;font-weight:bold;color:#2a1747;">Big Bright Day</span>
        </td></tr>

        <tr><td style="padding:28px;font-size:16px;line-height:1.55;">
            @yield('body')
        </td></tr>

        <tr><td style="background:#1c6b46;padding:22px 28px;font-size:13px;line-height:1.5;color:#ffffff;">
            <p style="margin:0 0 10px;font-weight:bold;font-size:15px;">{{ $company['name'] ?? '' }}</p>
            <p style="margin:0 0 10px;">{{ $company['address'] ?? '' }}</p>
            @if (! empty($company['email']))
                <p style="margin:0 0 10px;">
                    <a href="mailto:{{ $company['email'] }}" style="color:#ffcb2e;">{{ $company['email'] }}</a>
                </p>
            @endif
            <p style="margin:0;">
                You are receiving this because you asked for Big Bright Day event emails.
                <a href="{{ $unsubUrl }}" style="color:#ffcb2e;font-weight:bold;">Unsubscribe</a>.
            </p>
        </td></tr>

    </table>
</td></tr>
</table>
</body>
</html>
