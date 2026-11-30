<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SiteEmailTemplateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Per-site subscription confirmation email template.
 *
 * Holds every editable string for the "you're subscribed" email. The from
 * identity is per-site but always lands on the SendGrid-verified domain
 * (see config('services.sendgrid.from_domain')). Placeholders in any text are
 * resolved at send time via {@see self::render()}.
 */
class SiteEmailTemplate extends Model
{
    /** @use HasFactory<SiteEmailTemplateFactory> */
    use HasFactory;

    /** Body fields that support a light **bold** syntax when rendered to HTML. */
    public const array RICH_FIELDS = ['intro_text', 'offer_text', 'spam_notice', 'footer_note'];

    protected $fillable = [
        'site_id',
        'from_name',
        'from_email',
        'subject',
        'header_title',
        'header_subtitle',
        'heading',
        'intro_text',
        'offer_text',
        'spam_notice',
        'button_text',
        'button_url',
        'button_color',
        'button_font_size',
        'footer_note',
        'unsubscribe_label',
        'copyright_text',
        'accent_color',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'active'           => 'boolean',
            'button_font_size' => 'integer',
        ];
    }

    /** The pixel size a button falls back to when none was chosen. */
    public const int BUTTON_FONT_SIZE_DEFAULT = 16;

    /**
     * Whether this template has a complete button to render.
     *
     * BOTH halves or neither. A label with no destination is a dead control
     * and a URL with no label is invisible, so a half-filled row renders
     * nothing rather than something broken — which is also what lets the
     * columns be nullable without every existing template changing.
     */
    public function hasButton(): bool
    {
        return filled($this->button_text) && filled($this->button_url);
    }

    public function buttonColor(): string
    {
        return $this->button_color ?: ($this->accent_color ?: '#4f1d96');
    }

    public function buttonFontSize(): int
    {
        return $this->button_font_size ?: self::BUTTON_FONT_SIZE_DEFAULT;
    }

    /**
     * Black or white, whichever is readable on the chosen button colour.
     *
     * DERIVED RATHER THAN STORED, and that is the point: given two free colour
     * fields an operator will eventually ship white on yellow. This computes
     * relative luminance the way WCAG defines it — sRGB channels linearised,
     * then weighted 0.2126 / 0.7152 / 0.0722 — and picks the text colour with
     * the better contrast, so every button is legible whatever the brand
     * colour is.
     *
     * The 0.179 threshold is where black and white contrast equally against a
     * background; above it black wins, below it white does.
     */
    public function buttonTextColor(): string
    {
        $hex = ltrim($this->buttonColor(), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            return '#ffffff';
        }

        $channel = static function (int $value): float {
            $c = $value / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };

        $luminance = 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));

        return $luminance > 0.179 ? '#000000' : '#ffffff';
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Default copy for a freshly-attached site. Mirrors the approved design
     * (purple "Subscription Confirmed" band → body → unsubscribe footer).
     *
     * @return array<string, mixed>
     */
    public static function defaultsFor(Site $site): array
    {
        $domain = (string) config('services.sendgrid.from_domain', 'example.com');

        return [
            'from_name'         => $site->name,
            'from_email'        => 'offers@' . $domain,
            'subject'           => 'Thanks for subscribing to {{site_name}} offers',
            'header_title'      => 'Subscription Confirmed',
            'header_subtitle'   => 'Thanks for joining — your custom offer is on the way.',
            'heading'           => 'Thank you for subscribing!',
            'intro_text'        => "You're all set. We'll deliver your custom offer within **24 hours**.",
            'offer_text'        => 'Your offer will include a **No-Deposit Registration Bonus** for {{site_name}}.',
            'spam_notice'       => "If you don't see the email, please check your spam or junk folder.",
            'footer_note'       => 'You received this email because you subscribed at {{site_name}}.',
            'unsubscribe_label' => 'Unsubscribe',
            'copyright_text'    => '© {{year}} {{site_name}}. All rights reserved.',
            'accent_color'      => '#4f1d96',
            'active'            => true,
        ];
    }

    /**
     * Resolve this template into render-ready strings for the Blade view.
     *
     * Placeholders ({{site_name}}, {{site_url}}, {{email}}, {{year}},
     * {{unsubscribe_url}}) are substituted everywhere; RICH_FIELDS additionally
     * get HTML-escaped and a minimal **bold** → <strong> conversion so admins
     * cannot inject markup.
     *
     * @param  array<string, string>  $context
     * @return array<string, string>
     */
    public function render(array $context): array
    {
        $replace = static function (string $value) use ($context): string {
            foreach ($context as $key => $val) {
                $value = str_replace('{{' . $key . '}}', $val, $value);
                $value = str_replace('{{ ' . $key . ' }}', $val, $value);
            }

            return $value;
        };

        $out = [];

        foreach (['from_name', 'from_email', 'subject', 'header_title', 'header_subtitle', 'heading', 'unsubscribe_label', 'copyright_text'] as $field) {
            $out[$field] = $replace((string) $this->{$field});
        }

        foreach (self::RICH_FIELDS as $field) {
            $out[$field] = self::richToHtml($replace((string) $this->{$field}));
        }

        $out['accent_color'] = $this->accent_color;

        /*
         * THE BUTTON, resolved here rather than in the blade.
         *
         * The label goes through placeholder substitution like any other copy
         * ("Claim your {{site_name}} bonus"), and is then ESCAPED — it is a
         * label, not rich text, so `**bold**` has no meaning inside a button
         * and raw HTML in it would be an injection point.
         *
         * The URL is substituted but deliberately NOT escaped here: it lands
         * in an href, and the blade escapes it there with the right context.
         * Only http(s) survives — see buttonUrlOrNull(). An operator who
         * pastes `javascript:` gets no button rather than a live one.
         */
        $out['button_text']       = $this->hasButton() ? e($replace((string) $this->button_text)) : '';
        $out['button_url']        = $this->hasButton() ? ($this->buttonUrlOrNull($replace((string) $this->button_url)) ?? '') : '';
        $out['button_color']      = $this->buttonColor();
        $out['button_text_color'] = $this->buttonTextColor();
        $out['button_font_size']  = (string) $this->buttonFontSize();

        return $out;
    }

    /**
     * The button URL, or null if it is not a plain http(s) address.
     *
     * A button in an email is the single most clicked thing in it, so the one
     * place a stray scheme must never survive is here: `javascript:`,
     * `data:` and friends are dropped rather than sanitised, and the blade
     * then renders no button at all.
     */
    private function buttonUrlOrNull(string $url): ?string
    {
        $url = trim($url);

        if ($url === '') {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $url : null;
    }

    /** Escape HTML, then convert a minimal **bold** syntax to <strong>. */
    private static function richToHtml(string $value): string
    {
        $escaped = e($value);

        return (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped);
    }

    /**
     * Build the absolute unsubscribe URL for a subscriber on this site.
     *
     * The URL carries only the opaque per-stream token — never the email or any
     * other subscriber data. Base resolves to the site's real public https URL
     * via Site::frontendBaseUrl().
     */
    public function unsubscribeUrl(Site $site, string $token): string
    {
        return $site->frontendBaseUrl() . '/unsubscribe/' . Str::of($token)->trim();
    }
}
