<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What a visitor's browser was, at the moment they signed up.
 *
 * Recorded beside the IP and the country that already sit on `newsletters` and
 * `forum_users`, and for the same reasons: the country answers *where* a signup
 * came from, this answers *what it came from*. Together they are how an
 * operator tells a real phone in Poland from a headless browser in a
 * datacentre, and how they read a list where half the addresses never confirm.
 *
 * ── TWO SOURCES, AND ONLY ONE OF THEM IS A HEADER ───────────────────────────
 *
 * Most of this cannot be read server-side at all. Screen size, timezone,
 * language list, colour scheme, CPU and memory live in the BROWSER, so the page
 * collects them and posts them with the form. The User-Agent is the exception:
 * it is a header, and {@see self::from()} takes it separately.
 *
 * The header has to be passed in rather than read off the request, because of
 * the hop. A site's Next.js server calls this API on the visitor's behalf, so
 * `User-Agent` on the inbound request is NODE'S, not the visitor's — the same
 * trap `X-Visitor-IP` exists for ({@see \App\Services\VisitorIpResolver}). The
 * route handler forwards the real one as `X-Visitor-UA`, and the controller
 * hands it here.
 *
 * ── EVERYTHING HERE IS UNTRUSTED ────────────────────────────────────────────
 *
 * The client half is typed by a browser we do not control and can be anything
 * at all, including a megabyte of nonsense. So nothing is stored as it arrives:
 * every string is trimmed and capped, every number is bounded, every list is
 * truncated, and anything unrecognised is DROPPED rather than kept "just in
 * case". A fixed shape also means the admin can render it without checking
 * whether each key happens to exist.
 *
 * It is a description, never a credential. Nothing is authorised, rate-limited
 * or priced on it — a visitor who lies about their screen size has lied about
 * their screen size.
 *
 * ── Why one JSON column and not twenty ──────────────────────────────────────
 *
 * These fields are read together, by a human, one row at a time; none of them
 * is ever a predicate. Twenty columns would be twenty migrations the next time
 * a browser exposes something new, and nineteen of them NULL on every row.
 */
final class DeviceProfile
{
    /** Longest raw User-Agent kept. Real ones are ~120 chars. */
    private const int MAX_UA = 400;

    /** Longest any other free-text value may be. */
    private const int MAX_TEXT = 120;

    /** `navigator.languages` is usually 1–3 entries. */
    private const int MAX_LANGUAGES = 8;

    /**
     * Build the stored profile, or null when there is nothing worth storing.
     *
     * Null rather than an empty array, so "we have no idea what this was" is a
     * state the admin can render as a dash instead of as an empty table — an
     * older row, or a signup from a client that sent nothing.
     *
     * @param  array<string, mixed>|null  $client  the browser's own report
     * @return array<string, mixed>|null
     */
    public static function from(?array $client, ?string $userAgent): ?array
    {
        $client ??= [];
        $ua = self::text($userAgent, self::MAX_UA);

        $profile = array_filter([
            'user_agent' => $ua,

            // Derived from the UA, and overridden below by the browser's own
            // answer where it gave one: User-Agent Client Hints are structured
            // and the UA string is a guess, so the hint wins when present.
            ...self::parseUserAgent($ua),

            'platform'     => self::text($client['platform'] ?? null, self::MAX_TEXT),
            'model'        => self::text($client['model'] ?? null, self::MAX_TEXT),
            'screen'       => self::dimensions($client['screen_width'] ?? null, $client['screen_height'] ?? null),
            'viewport'     => self::dimensions($client['viewport_width'] ?? null, $client['viewport_height'] ?? null),
            'pixel_ratio'  => self::number($client['pixel_ratio'] ?? null, 0.5, 8.0),
            'touch_points' => self::integer($client['touch_points'] ?? null, 0, 32),
            'cpu_cores'    => self::integer($client['cpu_cores'] ?? null, 1, 512),
            'memory_gb'    => self::number($client['memory_gb'] ?? null, 0.25, 1024.0),
            'languages'    => self::languages($client['languages'] ?? null),
            'timezone'     => self::timezone($client['timezone'] ?? null),
            'color_scheme' => self::oneOf($client['color_scheme'] ?? null, ['light', 'dark']),
            'reduced_motion' => self::boolean($client['reduced_motion'] ?? null),
            'connection'   => self::connection($client['connection'] ?? null),
            'referrer'     => self::url($client['referrer'] ?? null),
        ], static fn (mixed $v): bool => $v !== null && $v !== [] && $v !== '');

        // A client hint beats the UA guess for these three, where it exists.
        foreach (['browser', 'os', 'type'] as $key) {
            $hint = $key === 'type'
                ? self::oneOf($client['type'] ?? null, ['mobile', 'tablet', 'desktop'])
                : self::text($client[$key] ?? null, self::MAX_TEXT);

            if ($hint !== null) {
                $profile[$key] = $hint;
            }
        }

        return $profile === [] ? null : $profile;
    }

    /**
     * A one-line summary, for a table cell beside the country.
     *
     * Built here rather than in the admin so the list, the detail panel and any
     * future export all say the same thing. Returns '' when the profile holds
     * nothing nameable, which the screen renders as a dash.
     *
     * @param  array<string, mixed>|null  $profile
     */
    public static function summary(?array $profile): string
    {
        if ($profile === null) {
            return '';
        }

        $parts = array_filter([
            self::label($profile['type'] ?? null),
            is_string($profile['os'] ?? null) ? $profile['os'] : null,
            is_string($profile['browser'] ?? null) ? $profile['browser'] : null,
        ], static fn (?string $v): bool => $v !== null && $v !== '');

        return implode(' · ', $parts);
    }

    private static function label(mixed $type): ?string
    {
        return match ($type) {
            'mobile'  => 'Mobile',
            'tablet'  => 'Tablet',
            'desktop' => 'Desktop',
            'bot'     => 'Bot',
            default   => null,
        };
    }

    /**
     * Browser, OS and device class from the User-Agent string.
     *
     * A hand-rolled parser rather than a package, and deliberately a SMALL one:
     * it names the engines that actually appear in these lists and gives up on
     * anything else, because a wrong name presented confidently is worse than
     * no name. The full string is stored alongside, so nothing is lost to a
     * miss — the parse is a convenience for reading a table, not the record.
     *
     * Order matters throughout. Every Chromium browser claims "Chrome", every
     * WebKit browser claims "Safari", and Edge claims both, so the specific
     * names are tested before the generic ones.
     *
     * @return array{type: string|null, os: string|null, browser: string|null}
     */
    private static function parseUserAgent(?string $ua): array
    {
        if ($ua === null) {
            return ['type' => null, 'os' => null, 'browser' => null];
        }

        return [
            'type'    => self::deviceType($ua),
            'os'      => self::operatingSystem($ua),
            'browser' => self::browser($ua),
        ];
    }

    private static function deviceType(string $ua): ?string
    {
        // Crawlers first: many also say "Mobile", and filing Googlebot as a
        // phone is how a list of signups starts looking like real traffic.
        if (preg_match('/bot|crawler|spider|crawling|headless|preview|facebookexternalhit/i', $ua) === 1) {
            return 'bot';
        }

        // iPad before the generic tablet test: modern iPadOS reports itself as
        // a Macintosh, and only the touch-point count gives it away — which is
        // a CLIENT hint, so an iPad with JS off is read as a desktop here. That
        // is the honest answer from a UA string alone.
        if (preg_match('/iPad|Android(?!.*Mobile)|Tablet|PlayBook|Silk/i', $ua) === 1) {
            return 'tablet';
        }

        if (preg_match('/Mobi|iPhone|iPod|Android|Windows Phone|IEMobile|Opera Mini/i', $ua) === 1) {
            return 'mobile';
        }

        return 'desktop';
    }

    private static function operatingSystem(string $ua): ?string
    {
        $patterns = [
            // iOS reports its version with underscores: "OS 17_4_1".
            '/(?:iPhone|iPad|iPod).*?OS (\d+(?:[_.]\d+)*)/i' => 'iOS',
            '/Android (\d+(?:\.\d+)*)/i'                     => 'Android',
            '/Windows NT (\d+(?:\.\d+)*)/i'                  => 'Windows NT',
            '/Mac OS X (\d+(?:[_.]\d+)*)/i'                  => 'macOS',
            '/CrOS \S+ (\d+(?:\.\d+)*)/i'                    => 'ChromeOS',
        ];

        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $ua, $m) === 1) {
                $version = str_replace('_', '.', $m[1]);

                // "Windows NT 10.0" is Windows 10 or 11 and the UA cannot tell
                // them apart, so the kernel version is reported as itself
                // rather than guessed into a marketing name.
                return self::text($name . ' ' . $version, self::MAX_TEXT);
            }
        }

        foreach (['Linux' => '/Linux/i', 'Windows' => '/Windows/i', 'macOS' => '/Macintosh/i'] as $name => $pattern) {
            if (preg_match($pattern, $ua) === 1) {
                return $name;
            }
        }

        return null;
    }

    private static function browser(string $ua): ?string
    {
        // Specific before generic — see the note on parseUserAgent().
        $patterns = [
            '/(?:Edg|Edge|EdgA|EdgiOS)\/(\d+)/i' => 'Edge',
            '/OPR\/(\d+)/i'                      => 'Opera',
            '/Opera[ \/](\d+)/i'                 => 'Opera',
            '/SamsungBrowser\/(\d+)/i'           => 'Samsung Internet',
            '/YaBrowser\/(\d+)/i'                => 'Yandex',
            '/Vivaldi\/(\d+)/i'                  => 'Vivaldi',
            '/Brave\/(\d+)/i'                    => 'Brave',
            '/FxiOS\/(\d+)/i'                    => 'Firefox',
            '/Firefox\/(\d+)/i'                  => 'Firefox',
            '/CriOS\/(\d+)/i'                    => 'Chrome',
            '/Chrome\/(\d+)/i'                   => 'Chrome',
            /*
             * Safari states its marketing version in `Version/`, while the
             * `Safari/` token is a WebKit build number every Chromium browser
             * also carries — which is why this runs last and reads Version.
             *
             * `.*` between the two is load-bearing: on an IPHONE the string is
             * `Version/17.4 Mobile/15E148 Safari/604.1`, so a pattern requiring
             * them adjacent matches the iPad and silently loses the version on
             * the single most common browser in this traffic.
             */
            '/Version\/(\d+)[\d.]*.*\bSafari\//i' => 'Safari',
        ];

        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $ua, $m) === 1) {
                return $name . ' ' . $m[1];
            }
        }

        return preg_match('/Safari/i', $ua) === 1 ? 'Safari' : null;
    }

    // ── Normalisers ─────────────────────────────────────────────────────────

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        // Control characters out: these land in an admin table and a stray
        // newline or NUL would break the cell rather than inform anybody.
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }

    private static function integer(mixed $value, int $min, int $max): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $n = (int) $value;

        return ($n < $min || $n > $max) ? null : $n;
    }

    /** Out-of-range is DROPPED, never clamped: a clamp invents a measurement. */
    private static function number(mixed $value, float $min, float $max): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $n = round((float) $value, 2);

        return ($n < $min || $n > $max) ? null : $n;
    }

    private static function boolean(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    /** `1440x900`, or null unless BOTH halves are sane. */
    private static function dimensions(mixed $width, mixed $height): ?string
    {
        $w = self::integer($width, 1, 30000);
        $h = self::integer($height, 1, 30000);

        return ($w === null || $h === null) ? null : $w . 'x' . $h;
    }

    /**
     * BCP-47 tags, shortest-first as the browser ordered them.
     *
     * Validated by shape rather than against a registry: the list is for a
     * human to read, and a tag that is well-formed but unassigned is still a
     * truer record of what the browser said than silence.
     *
     * @return list<string>
     */
    private static function languages(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];

        foreach ($value as $tag) {
            if (! is_string($tag)) {
                continue;
            }

            $tag = trim($tag);

            if (preg_match('/^[A-Za-z]{2,8}(-[A-Za-z0-9]{2,8})*$/', $tag) !== 1) {
                continue;
            }

            // De-duplicated case-insensitively: "en-US" and "en-us" are one
            // language, and a browser can report both. The FIRST spelling wins,
            // because that is the one the browser led with.
            $out[mb_strtolower($tag)] ??= $tag;

            if (count($out) >= self::MAX_LANGUAGES) {
                break;
            }
        }

        return array_values($out);
    }

    /** An IANA name PHP can resolve, or null — reusing the one validator. */
    private static function timezone(mixed $value): ?string
    {
        $tz = self::text($value, 64);

        return ($tz !== null && DayWindow::isValidTimezone($tz)) ? $tz : null;
    }

    /** @param list<string> $allowed */
    private static function oneOf(mixed $value, array $allowed): ?string
    {
        $text = self::text($value, 32);

        return ($text !== null && in_array($text, $allowed, true)) ? $text : null;
    }

    /**
     * The Network Information API's report, where the browser has one.
     *
     * Chromium only; Safari and Firefox expose nothing, so this is null for
     * roughly half of real traffic and the admin must not present its absence
     * as a slow connection.
     *
     * @return array<string, mixed>|null
     */
    private static function connection(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $out = array_filter([
            'type'      => self::oneOf($value['type'] ?? null, ['slow-2g', '2g', '3g', '4g']),
            'downlink'  => self::number($value['downlink'] ?? null, 0.0, 1000.0),
            'rtt'       => self::integer($value['rtt'] ?? null, 0, 600000),
            'save_data' => self::boolean($value['save_data'] ?? null),
        ], static fn (mixed $v): bool => $v !== null);

        return $out === [] ? null : $out;
    }

    /**
     * The referring page — ORIGIN AND PATH ONLY.
     *
     * The query string is dropped, and that is not tidiness. A referrer carries
     * whatever the previous page had in its URL, which on an ad click is the
     * click id and on a webmail page can be a session token. None of that is
     * needed to know where somebody arrived from, and all of it would then live
     * in this table and in every export of it.
     */
    private static function url(mixed $value): ?string
    {
        $raw = self::text($value, 2048);

        if ($raw === null) {
            return null;
        }

        $parts = parse_url($raw);

        if ($parts === false || ! isset($parts['host'])) {
            return null;
        }

        $scheme = isset($parts['scheme']) ? mb_strtolower($parts['scheme']) : 'https';

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return mb_substr($scheme . '://' . $parts['host'] . ($parts['path'] ?? ''), 0, 255);
    }
}
