<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SpecialOfferVisitIp;
use App\Support\TrustedProxies;
use Illuminate\Http\Request;

/**
 * Turns one request into the set of addresses it claims to come from.
 *
 * THE RULE THIS SERVICE EXISTS TO ENFORCE: a forwarding header is evidence
 * only when the connection carrying it came from a proxy we run. Symfony
 * already applies that rule to the standard `X-Forwarded-*` family once
 * config/proxies.php is set, but `CF-Connecting-IP`, `True-Client-IP`,
 * `X-Real-IP` and `X-Client-IP` are vendor conventions it knows nothing about.
 * Reading those unconditionally — which is what almost every "get the real IP"
 * snippet on the internet does — hands every visitor the ability to choose
 * their own recorded address, and with it their recorded country.
 *
 * So every vendor header below is gated on trustsConnectionFrom(REMOTE_ADDR),
 * and REMOTE_ADDR itself is always recorded, because it is the only value in
 * the whole set that cannot be forged.
 */
final class VisitorIpResolver
{
    /**
     * Vendor headers, in the order they win when choosing primary_ip.
     *
     * Cloudflare first because it is the outermost proxy in this platform's
     * chain and therefore the one that saw the real client; the rest follow in
     * descending specificity, with the multi-entry X-Forwarded-For last of the
     * headers because its leftmost entry is the most client-controlled value
     * of all — a client can simply send one and have it prepended.
     */
    private const array VENDOR_HEADERS = [
        /*
         * FIRST, and it has to be: everything below it is rewritten by
         * Cloudflare when the API is reached at its public hostname. The site's
         * Next.js server is the last component that saw the visitor directly,
         * so it states the address here and nothing in the path alters it.
         */
        'X-Visitor-IP'     => SpecialOfferVisitIp::SITE_REPORTED,
        'CF-Connecting-IP' => 'cf_connecting_ip',
        'True-Client-IP'   => 'true_client_ip',
        'X-Real-IP'        => 'x_real_ip',
        'X-Client-IP'      => 'x_client_ip',
    ];

    /** Headers captured verbatim for the audit trail, interpreted or not. */
    private const array AUDIT_HEADERS = [
        'X-Visitor-IP',
        'X-Visitor-Country',
        'CF-Connecting-IP',
        'CF-IPCountry',
        'True-Client-IP',
        'X-Real-IP',
        'X-Forwarded-For',
        'X-Client-IP',
        'Forwarded',
        'Via',
    ];

    /**
     * @return array{
     *     primary: string|null,
     *     primary_type: string|null,
     *     trusted: bool,
     *     country_hint: string|null,
     *     headers_raw: array<string, string|null>,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function resolve(Request $request): array
    {
        $remoteAddr = $request->server('REMOTE_ADDR');
        $trusted    = TrustedProxies::trustsConnectionFrom(is_string($remoteAddr) ? $remoteAddr : null);

        $headersRaw = ['REMOTE_ADDR' => is_string($remoteAddr) ? $remoteAddr : null];
        foreach (self::AUDIT_HEADERS as $header) {
            $headersRaw[$header] = $request->header($header);
        }

        /** @var array<string, array<string, mixed>> $rows keyed by "ip|type" to honour the table's unique key */
        $rows = [];

        $add = function (?string $value, string $type) use (&$rows): void {
            if ($value === null) {
                return;
            }

            $classified = SpecialOfferVisitIp::classify($value);

            if ($classified === null) {
                return;
            }

            $rows[$classified['ip'].'|'.$type] = $classified + [
                'type'   => $type,
                'source' => 'server_seen',
            ];
        };

        // Always. The transport-level peer is the one unforgeable fact here.
        $add(is_string($remoteAddr) ? $remoteAddr : null, 'remote_addr');

        $candidates = [];

        if ($trusted) {
            foreach (self::VENDOR_HEADERS as $header => $type) {
                $value = $request->header($header);
                $add($value, $type);

                if (is_string($value) && $this->isUsablePublic($value)) {
                    $candidates[$type] ??= trim($value);
                }
            }

            // EVERY entry, each as its own row: an X-Forwarded-For is a path,
            // "client, proxy1, proxy2", and collapsing it to one value throws
            // away the only record of what the path was.
            foreach ($this->splitForwardedFor($request->header('X-Forwarded-For')) as $entry) {
                $add($entry, 'x_forwarded_for');

                if ($this->isUsablePublic($entry)) {
                    $candidates['x_forwarded_for'] ??= $entry;
                }
            }

            foreach ($this->parseForwarded($request->header('Forwarded')) as $entry) {
                $add($entry, 'forwarded');

                if ($this->isUsablePublic($entry)) {
                    $candidates['forwarded'] ??= $entry;
                }
            }
        }

        $primary = $this->choosePrimary($candidates, is_string($remoteAddr) ? $remoteAddr : null);

        return [
            'primary'      => $primary['ip'],
            /*
             * WHICH CLAIM WON, and it is not a detail.
             *
             * The visit table records every claim as its own row and can be
             * read for provenance afterwards. The signup tables store ONE
             * address per person, so without this they store a country with no
             * way to say whether it is the subscriber's or the datacentre's —
             * `site_reported` is the visitor, `remote_addr` is one of our own
             * hops, and the two are indistinguishable once written.
             */
            'primary_type' => $primary['type'],
            'trusted'      => $trusted,
            // Cloudflare's own country verdict. Free, already present, and the
            // only geography available before the lookup job runs — so the
            // admin is never completely blank while a queue is backed up.
            // Which header it is read from matters; see countryHint().
            'country_hint' => $trusted ? $this->countryHint($request) : null,
            'headers_raw'  => $headersRaw,
            'rows'         => array_values($rows),
        ];
    }

    /**
     * The three facts a SIGNUP needs, and nothing else.
     *
     * A visit stores every claim; a subscriber or a member stores one address,
     * where it came from, and a country. This is {@see resolve()} with the
     * audit trail dropped, so the two signup paths read one line rather than
     * reaching into a six-key array and picking three.
     *
     * @return array{ip: string|null, source: string|null, country_hint: string|null}
     */
    public function resolveOrigin(Request $request): array
    {
        $resolved = $this->resolve($request);

        return [
            'ip'           => $resolved['primary'],
            'source'       => $resolved['primary_type'],
            'country_hint' => $resolved['country_hint'],
        ];
    }

    /**
     * The address a RATE LIMITER must count against.
     *
     * ── The bug this exists to fix ─────────────────────────────────────────
     *
     * `$request->ip()` is the wrong key for every endpoint a site's Next.js
     * server calls on a visitor's behalf — subscribe, register, sign in, post
     * a reply. Those calls are made by that one server, through Cloudflare, so
     * Symfony resolves the same address for every visitor on the site (the
     * Cloudflare edge, the forwarded hop being a private range). Laravel's
     * `throttle:` middleware keys on exactly that, so each limit was not "per
     * visitor" but "per SITE": `forum-register` admitted two registrations a
     * minute and TEN A DAY across the whole domain, and the seventh person to
     * sign in within a minute was refused because six strangers had.
     *
     * The limits themselves are unchanged. Only the key is, from "whoever
     * connected to us" to "whose action this is" — which is what every one of
     * those limiters' comments already said it meant.
     *
     * ── Why this is not a way around a limit ───────────────────────────────
     *
     * The claim is believed under exactly the same rule as everywhere else: a
     * vendor header counts only when the connection came from a proxy we run
     * (see the class docblock). A caller reaching the origin directly is keyed
     * on their own unforgeable peer address, so nobody can mint keys by
     * rotating a header. Only our own sites can state one, about the visitor
     * they are serving — which is the whole point.
     */
    public function throttleKey(Request $request): string
    {
        // resolveOrigin() falls back to REMOTE_ADDR, so this is effectively
        // never null; 'unknown' covers a request with no peer at all (a
        // console-dispatched one), where one shared bucket is correct anyway.
        return $this->resolveOrigin($request)['ip'] ?? 'unknown';
    }

    /**
     * Precedence for the one address the visit is filed under.
     *
     * REMOTE_ADDR is the fallback rather than the preference: behind
     * Cloudflare it is an edge address, which is true but useless. It is still
     * returned when nothing better exists, including when it is private —
     * recording "we only ever saw 127.0.0.1" is more honest than recording
     * nothing and letting the row look like a lookup failure.
     *
     * @param array<string, string> $candidates
     * @return array{ip: string|null, type: string|null}
     */
    private function choosePrimary(array $candidates, ?string $remoteAddr): array
    {
        foreach ([SpecialOfferVisitIp::SITE_REPORTED, 'cf_connecting_ip', 'true_client_ip', 'x_real_ip', 'x_forwarded_for', 'x_client_ip', 'forwarded'] as $type) {
            if (isset($candidates[$type])) {
                return ['ip' => $candidates[$type], 'type' => $type];
            }
        }

        // `remote_addr` names the fallback as a fallback. A caller storing one
        // address can then tell "nothing said where this came from, so this is
        // the peer we happened to be talking to" from a real client claim.
        return ['ip' => $remoteAddr, 'type' => $remoteAddr === null ? null : 'remote_addr'];
    }

    /** A value worth preferring: a real, routable, public address. */
    private function isUsablePublic(string $value): bool
    {
        $classified = SpecialOfferVisitIp::classify($value);

        return $classified !== null && ! $classified['is_private'] && ! $classified['is_mdns'];
    }

    /**
     * @return list<string>
     */
    private function splitForwardedFor(?string $header): array
    {
        if ($header === null || trim($header) === '') {
            return [];
        }

        // Cap the walk: a hostile proxy chain header can be arbitrarily long,
        // and we would otherwise classify and store every entry of it.
        return array_slice(
            array_values(array_filter(array_map('trim', explode(',', $header)), static fn (string $v): bool => $v !== '')),
            0,
            20
        );
    }

    /**
     * RFC 7239 `Forwarded: for=1.2.3.4;proto=https, for="[2001:db8::1]:443"`.
     *
     * @return list<string>
     */
    private function parseForwarded(?string $header): array
    {
        if ($header === null || trim($header) === '') {
            return [];
        }

        $out = [];

        foreach (array_slice(explode(',', $header), 0, 20) as $element) {
            foreach (explode(';', $element) as $pair) {
                $pair = trim($pair);

                if (! str_starts_with(strtolower($pair), 'for=')) {
                    continue;
                }

                $value = trim(substr($pair, 4), " \t\"");

                // Bracketed IPv6, optionally with a port: [2001:db8::1]:443
                if (str_starts_with($value, '[')) {
                    $close = strpos($value, ']');
                    if ($close !== false) {
                        $out[] = substr($value, 1, $close - 1);

                        continue;
                    }
                }

                // IPv4 with a port — strip it. A bare IPv6 has many colons and
                // must be left alone, so only split when there is exactly one.
                if (substr_count($value, ':') === 1) {
                    $value = substr($value, 0, (int) strpos($value, ':'));
                }

                if ($value !== '') {
                    $out[] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * The free country verdict, from the right header.
     *
     * `CF-IPCountry` CANNOT be forwarded, for exactly the reason
     * `CF-Connecting-IP` cannot: this API is reached at its public hostname,
     * which is behind Cloudflare, so a request from a site's Next.js server
     * enters Cloudflare a second time and every CF-* header is re-stated for
     * whoever made that call. A site that forwards the visitor's country under
     * that name has it replaced with the hosting provider's country before
     * Laravel ever sees it — silently, and indistinguishably from a correct
     * answer.
     *
     * So a site states it as `X-Visitor-Country`, a name no proxy in the path
     * claims, and that wins whenever it is present. `CF-IPCountry` remains the
     * fallback for a request that reaches the origin directly, where it is
     * Cloudflare's verdict about the actual client.
     *
     * Present-but-unusable does NOT fall through to CF-IPCountry. If the site
     * said "XX" it is telling us Cloudflare could not place the visitor, and
     * the CF header at this hop would answer about our own datacentre — a
     * confident wrong country is worse than none.
     */
    private function countryHint(Request $request): ?string
    {
        $stated = $request->header('X-Visitor-Country');

        return $stated !== null
            ? $this->normaliseCountry($stated)
            : $this->normaliseCountry($request->header('CF-IPCountry'));
    }

    private function normaliseCountry(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $code = strtoupper(trim($code));

        // Cloudflare sends XX for "unknown" and T1 for Tor. Neither is a
        // country and neither belongs in a country column.
        if (! preg_match('/^[A-Z]{2}$/', $code) || in_array($code, ['XX', 'T1'], true)) {
            return null;
        }

        return $code;
    }
}
