<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RevalidateNextJsSites;
use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\Redirect;
use App\Models\SpecialOffer;
use App\Support\SiteCache;

/**
 * Keeps an OLD public address working after a slug moves.
 *
 * No slug here follows its title: a casino's, an offer's and a bonus
 * category's are each minted once and then owned by the admin (see
 * {@see Casino::getSlugOptions()}, {@see SpecialOffer::booted()} and
 * {@see BonusCategory::booted()}). So a slug only ever moves because someone
 * typed a new one — and that is exactly when this matters, because every URL
 * already shared, indexed, or SENT IN AN EMAIL points at an address that stops
 * resolving the moment it changes. An email cannot be edited after it is in
 * someone's inbox; the redirect is the only thing that can keep its links
 * alive.
 *
 * For every site the record appears on it:
 *
 *  1. writes a 301 from the old path to the new one;
 *  2. RE-POINTS any redirect that already led to the old path, so a second
 *     move does not leave A → B → 404. This is the part that is easy to miss
 *     and only shows up the second time an address is changed;
 *  3. REMOVES a rule whose source is the new path, which would otherwise
 *     shadow the live page with a redirect away from it.
 *
 * ── Why PATH TEMPLATES and not one prefix ──────────────────────────────────
 *
 * The front end matches a redirect on the WHOLE path, exactly (see the
 * `normalise()` in each site's `src/proxy.ts`) — there is no prefix matching.
 * One slug can therefore appear in several addresses: a casino has a detail
 * page, a bonuses page and a click-out route, and a rule for one of them says
 * nothing about the other two. Each entity declares every public path its slug
 * appears in, and a move writes one rule per path per site.
 *
 * Rules are per site because `redirects` is a per-site table and the front end
 * matches them in middleware on every request — see
 * {@see \App\Http\Controllers\Api\Public\RedirectController}.
 */
final class SlugRedirectService
{
    /**
     * Public paths an OFFER's slug appears in, on every site.
     *
     * @var list<string>
     */
    public const array OFFER_PATHS = ['/special-offers/{slug}'];

    /**
     * Public paths a CASINO's slug appears in, on every site.
     *
     * `/go/{slug}` is the click-out route — the link an email's button most
     * often carries — and it resolves the affiliate URL by casino slug, so it
     * breaks with the rest of them.
     *
     * @var list<string>
     */
    public const array CASINO_PATHS = ['/casinos/{slug}', '/casinos/{slug}/bonuses', '/go/{slug}'];

    /**
     * Public paths a BONUS CATEGORY's slug appears in, on every site that
     * publishes the Bonus area.
     *
     * One page, paginated with `?page=`. Only the path is matched, so the one
     * rule covers every page of the listing.
     *
     * @var list<string>
     */
    public const array BONUS_CATEGORY_PATHS = ['/bonuses/{slug}'];

    /**
     * Record a slug change. Returns the number of sites rules were written for.
     *
     * @param  list<string>  $pathTemplates  `{slug}` is replaced in each.
     * @param  list<int>  $siteIds  Sites the record is on — before AND after the
     *                              save, since attachments can change in the
     *                              same request.
     */
    public function record(array $pathTemplates, string $previousSlug, string $newSlug, array $siteIds): int
    {
        $previousSlug = trim($previousSlug);
        $newSlug = trim($newSlug);

        if ($previousSlug === '' || $newSlug === '' || $previousSlug === $newSlug) {
            return 0;
        }

        $siteIds = array_values(array_unique(array_filter($siteIds)));

        if ($siteIds === [] || $pathTemplates === []) {
            return 0;
        }

        foreach ($siteIds as $siteId) {
            foreach ($pathTemplates as $template) {
                $this->writeRule(
                    $siteId,
                    str_replace('{slug}', $previousSlug, $template),
                    str_replace('{slug}', $newSlug, $template),
                );
            }
        }

        // The rules are cached per site and read by middleware on every page
        // view, so a new one is useless until both caches are told.
        foreach ($siteIds as $siteId) {
            SiteCache::flushSite($siteId);
        }

        RevalidateNextJsSites::dispatch(['redirects'], $siteIds);

        return count($siteIds);
    }

    private function writeRule(int $siteId, string $from, string $to): void
    {
        // Normalised exactly as the model does on write, so "already exists"
        // means the same thing here as it does in the unique index.
        $from = Redirect::normalisePath($from);
        $to = Redirect::normalisePath($to);

        // A rule pointing AWAY from the address the record now occupies would
        // redirect visitors off a live page.
        Redirect::query()->where('site_id', $siteId)->where('source_path', $to)->delete();

        // Earlier moves: A → B becomes A → C when B becomes C. Without this a
        // second move leaves the oldest links redirecting to a 404.
        Redirect::query()
            ->where('site_id', $siteId)
            ->where('destination_path', $from)
            ->update(['destination_path' => $to]);

        Redirect::updateOrCreate(
            ['site_id' => $siteId, 'source_path' => $from],
            ['destination_path' => $to, 'status_code' => 301, 'active' => true],
        );
    }
}
