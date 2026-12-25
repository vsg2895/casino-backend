<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Services\IpInfo\IpInfoService;
use App\Services\IpInfo\IpInfoUnavailable;
use App\Services\VisitorIpResolver;
use App\Support\Countries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where the visitor is, for preselecting the subscribe form's country picker.
 *
 * ── WHY A SITE NEEDS THIS AT ALL ───────────────────────────────────────────
 *
 * Each site answers its own `/api/visitor-country` from Cloudflare's
 * `cf-ipcountry`, which is free and instant. This endpoint is the fallback for
 * when that header is not there — a deployment not behind Cloudflare, a
 * request Cloudflare could not place — and it uses the SAME provider the rest
 * of the platform uses for a subscriber's country, so the picker and the
 * admin's Country column cannot disagree about the same address.
 *
 * ── THE ADDRESS IS THE ONE THE SITE STATES ─────────────────────────────────
 *
 * Through {@see VisitorIpResolver}, not $request->ip(). This endpoint is
 * called by the site's Next.js server, so the address Symfony resolves is that
 * server's — every visitor on a site would be told the datacentre's country,
 * silently and indistinguishably from a correct answer. The site forwards the
 * browser's own address as `X-Visitor-IP`, which the resolver gives top
 * priority; the call carries the site key, which only that server holds.
 *
 * ── IT COSTS MONEY, SO IT IS GUARDED THREE WAYS ────────────────────────────
 *
 * A lookup is billed. `verify.site` means only a registered site can ask;
 * `throttle:visitor-country` counts against the VISITOR's address rather than
 * the calling server's, so one site cannot be used to drain a month of
 * credits; and IpInfoService caches per address for seven days, so a returning
 * visitor is resolved once a week however many pages they open.
 *
 * ── NOTHING ABOUT IT CAN FAIL A PAGE ───────────────────────────────────────
 *
 * Every outcome that is not a country is `{"country": null}` with a 200: no
 * address, an unresolvable one, a provider that cannot place it, and a
 * provider that did not answer. The picker simply stays on "not selected",
 * which is a supported state — the field is optional, and a wrong
 * preselection is worse than none.
 */
class VisitorCountryController extends Controller
{
    public function __construct(private readonly VisitorIpResolver $ips) {}

    public function __invoke(Request $request): JsonResponse
    {
        $origin = $this->ips->resolveOrigin($request);

        /*
         * Cloudflare's own verdict first, when the site managed to forward one
         * as `X-Visitor-Country`. It is free and already decided, so buying a
         * lookup to re-answer the same question would be money for nothing.
         */
        $hint = Countries::normalise($origin['country_hint']);

        if ($hint !== null) {
            return $this->answer($hint, 'header');
        }

        $ip = $origin['ip'];

        if ($ip === null) {
            return $this->answer(null, 'no-address');
        }

        $service = IpInfoService::make();

        if (! $service->isEnabled()) {
            return $this->answer(null, 'provider-off');
        }

        try {
            $geo = $service->lookup($ip);
        } catch (IpInfoUnavailable) {
            /*
             * Caught HERE and nowhere else in this codebase.
             *
             * The two geo JOBS deliberately let this out so the queue retries
             * and the row is not written off. Nothing is being recorded here —
             * this is one visitor waiting on one dropdown — so a provider that
             * is down means "no preselection", not a failed request and
             * certainly not a page that waits for a retry.
             */
            return $this->answer(null, 'provider-unavailable');
        }

        return $this->answer(Countries::normalise($geo['country_code'] ?? null), 'lookup');
    }

    /**
     * `source` is diagnostic only. It says HOW the answer was reached — which
     * is the difference between "this site is not forwarding X-Visitor-IP" and
     * "the provider is off" — and both of those look identical from the
     * outside otherwise. It names no address and leaks nothing about the
     * visitor.
     */
    private function answer(?string $code, string $source): JsonResponse
    {
        return response()->json([
            'country' => $code,
            'source'  => $source,
        ]);
    }
}
