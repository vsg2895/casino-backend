<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Middleware;

use App\Models\Site;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * These routes belong to ONE registered site, and this says which.
 *
 * ── WHY `VerifySiteAccess` IS NOT ENOUGH ON ITS OWN ────────────────────────
 *
 * It runs first and does its job: it resolves the site from the slug in the
 * path, checks the key, asserts the site is active and binds it. What it does
 * NOT do — and should not — is care WHICH site answered. Every one of the
 * thirty-odd sites in this network holds a valid key, so without this a
 * casino site's key would open the events company's subscribe endpoint and
 * write into its consent-based list.
 *
 * ── AND WHY THIS IS NOT "HARDCODING A SLUG" ────────────────────────────────
 *
 * That rule is about RESOLVING a tenant: never assume `site_id = 1`, never
 * assume a slug instead of reading the request. The resolution still happens
 * in `VerifySiteAccess`, from the request, exactly as everywhere else. This is
 * the separate question of which tenant a feature belongs to, it is answered
 * from config rather than from a literal in code, and an operator can change
 * it without a deploy.
 *
 * A 404, not a 403: a site that is not this one should not learn that these
 * routes exist at all.
 */
class VerifyBigBrightDaySite
{
    public function handle(Request $request, Closure $next): Response
    {
        $site = $request->get('_site');
        $expected = (string) config('bigbrightday.site_slug');

        if (! $site instanceof Site || $site->slug !== $expected) {
            abort(404);
        }

        return $next($request);
    }
}
