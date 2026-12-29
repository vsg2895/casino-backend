<?php

declare(strict_types=1);

namespace App\Support;

/**
 * WHERE ON THE SITE a subscription came from, reduced to something storable.
 *
 * The subscribe form is mounted from `layout.tsx` on every one of 32 sites, so
 * it is on every page and knows nothing about which. What it CAN state is the
 * path it is on, and that is the only thing it sends: the backend parses the
 * offer out of it, loads that offer and derives the free-spin data itself. A
 * client never gets to say what somebody was promised.
 *
 * Side-effect free and entirely string work — no queries, no clock, no config.
 * The database lookup belongs to {@see \App\Jobs\ProcessNewsletterSubscription},
 * which is where it can be eager, cached or skipped.
 */
final class SignupSource
{
    /**
     * The longest path stored, matching the column.
     *
     * A longer one is TRUNCATED rather than rejected: the path is context for a
     * person reading the admin, and a cut-off path still names the section. A
     * subscription must never fail over it.
     */
    public const int MAX_LENGTH = 255;

    /** The route an offer's page lives at, on every site. */
    private const string OFFER_PREFIX = 'special-offers';

    /**
     * A submitted path, reduced to a leading-slash path with no query, no
     * fragment and no origin — or null when there is nothing usable.
     *
     * ── WHY THE QUERY STRING IS DROPPED ────────────────────────────────────
     *
     * Because it is where tracking parameters live, and those are
     * per-visitor: `?utm_content=...`, `?fbclid=...`, a session token somebody
     * pasted. Storing them would turn a column about WHICH PAGE into a column
     * holding a different value for every subscriber on the same page, and
     * would quietly file identifiers from third-party ad platforms against an
     * email address. The fragment goes for the same reason and because the
     * server never sees it anyway.
     *
     * ── WHY AN ABSOLUTE URL IS ACCEPTED AND REDUCED ────────────────────────
     *
     * A client is told to send `window.location.pathname`, but one that sends
     * `href` is describing the same page, and refusing it would lose the fact
     * over a formatting difference. Only the PATH is kept — the host is not
     * stored, because the site is already known from the request's own site key
     * and a host from the body is a claim nobody needs to trust.
     */
    public static function normalisePath(?string $raw): ?string
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        // An absolute URL is reduced to its path. parse_url returns false on
        // something badly malformed, which is treated as "nothing usable".
        if (preg_match('#^https?://#i', $value) === 1) {
            $path = parse_url($value, PHP_URL_PATH);

            if (! is_string($path) || $path === '') {
                return '/';
            }

            $value = $path;
        }

        // Everything from the first ? or # onwards.
        $value = (string) preg_replace('/[?#].*$/s', '', $value);

        if ($value === '') {
            return null;
        }

        // A path, not a relative fragment of one: a stored "casinos/x" would
        // sort and read differently from "/casinos/x" for no reason.
        if (! str_starts_with($value, '/')) {
            $value = '/' . $value;
        }

        /*
         * Collapse repeated slashes. `//special-offers/x` is the same page as
         * `/special-offers/x` to every router involved, and would otherwise be
         * a second value for it — and, more to the point, would stop
         * {@see self::offerSlug()} recognising the offer.
         */
        $value = (string) preg_replace('#/{2,}#', '/', $value);

        // A trailing slash is the same page. Kept on the root alone, which IS
        // "/" and cannot be shortened further.
        if ($value !== '/' && str_ends_with($value, '/')) {
            $value = rtrim($value, '/');
        }

        return mb_substr($value, 0, self::MAX_LENGTH);
    }

    /**
     * The special-offer slug a path names, or null when it names none.
     *
     * Matches `/special-offers/{slug}` and nothing deeper: the listing page
     * `/special-offers` is not an offer, and a path with further segments is not
     * a route this application serves.
     *
     * Case is preserved and the slug is NOT normalised here. Slugs are stored
     * lower-case, so a mis-cased path simply finds no offer — which is the right
     * answer, because that URL does not resolve to one on the site either.
     *
     * @param  string|null  $path  already through {@see self::normalisePath()}
     */
    public static function offerSlug(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));

        if (count($segments) !== 2 || $segments[0] !== self::OFFER_PREFIX) {
            return null;
        }

        // urldecode, because a path can arrive percent-encoded and a slug never
        // contains a character that needs it — so anything still encoded would
        // simply fail to match the row it names.
        $slug = urldecode($segments[1]);

        return $slug === '' ? null : $slug;
    }
}
