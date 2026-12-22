<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Support\OfferPageCopy;
use Illuminate\Http\JsonResponse;

/**
 * The admin's wording for the SITE CHROME: the header, the newsletter bar and
 * the footer that wrap every page.
 *
 * Its own endpoint, and not a slice of `special-offers/page-copy`, because the
 * chrome is not part of the offers feature. It is read by the root layout on
 * every page of the site — the home page, a casino, a legal page — and a route
 * that said `special-offers` would be a lie on all of them, as well as one more
 * reason for somebody to wire the two together later.
 *
 * ONLY OVERRIDDEN KEYS ARE PRESENT. An untouched site gets `{}` and its layout
 * keeps every string compiled into its own `copy.ts`, which is the whole point:
 * the sites are separate domains serving one catalogue, and flattening their
 * footers onto identical wording is what gets all but one suppressed as
 * duplicate content. See the contract in {@see OfferPageCopy}.
 *
 * Deliberately NOT cached through SiteCache, for the same reason as the
 * features endpoint: this is a short map read from rows the admin edits
 * directly, and the point of the screen is that a save shows up. The Next.js
 * side still holds it for an hour through ISR, which the save's revalidation
 * clears.
 */
class SiteCopyController extends Controller
{
    public function index(): JsonResponse
    {
        /** @var Site $site */
        $site = app('current_site');

        // (object), so an untouched site answers `{}` and not `[]`: an empty
        // PHP array encodes as a JSON ARRAY, and the clients type this as a map.
        return response()->json(['data' => (object) OfferPageCopy::forChrome($site)]);
    }
}
