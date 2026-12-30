<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Public;

use App\BigBrightDay\Http\Requests\SubscribeRequest;
use App\BigBrightDay\Jobs\SendBbdMessage;
use App\BigBrightDay\Mail\SubscriptionConfirmEmail;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdSubscriber;
use App\Http\Controllers\Controller;
use App\Services\VisitorIpResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Subscribe, confirm, unsubscribe — the whole consent lifecycle.
 *
 * ── EVERY ANSWER IS THE SAME ANSWER ────────────────────────────────────────
 *
 * The brief requires that subscribing replies identically whether or not the
 * address is already on the list, and the reason is that the DIFFERENCE is the
 * leak: a form that says "you are already subscribed" is an oracle that tells
 * anyone, one address at a time, who is on it. So there is one success body,
 * one status code, and the only thing that varies is whether a confirmation
 * is queued — which the caller cannot observe.
 */
class SubscriptionController extends Controller
{
    public function __construct(private readonly VisitorIpResolver $resolver) {}

    public function store(SubscribeRequest $request): JsonResponse
    {
        $data = $request->validated();

        [$subscriber, $shouldConfirm] = BbdSubscriber::remember(
            (string) $data['email'],
            (array) $data['interests'],
            (string) $data['consent_text'],
            $this->ip($request),
        );

        if ($shouldConfirm) {
            SendBbdMessage::dispatch(
                $subscriber->id,
                new SubscriptionConfirmEmail,
                BbdEmailLog::KIND_CONFIRM,
            )->onQueue((string) config('bigbrightday.queues.transactional', 'high'));
        }

        /*
         * ONE BODY, ALWAYS. Deliberately says what WILL happen rather than
         * what did: "check your inbox" is true for a new address and harmless
         * for one already confirmed, and neither reader learns anything about
         * the other.
         */
        return response()->json([
            'ok'      => true,
            'message' => 'Check your inbox and press the link to confirm.',
        ]);
    }

    /**
     * The double opt-in landing, reached from the confirmation email.
     *
     * POST-ONLY, which is a platform rule with a real cause behind it: mail
     * clients PREFETCH links, so a GET here would confirm subscriptions
     * nobody pressed — the same reason `/api/v1/verify/{token}` and
     * `/api/v1/unsubscribe/{token}` are POST-only.
     */
    /*
     * ── `$site` IS DECLARED EVEN THOUGH IT IS UNUSED, AND MUST STAY ───────
     *
     * Laravel fills a controller's scalar arguments from the route's
     * parameters POSITIONALLY, not by name — only class-typed parameters are
     * resolved by binding. This route is
     * `public/sites/{site}/bbd/...`, so it has TWO parameters, and a method
     * declaring only the second one receives the FIRST: the site slug.
     *
     * That is not a type error and nothing warns about it. It silently made
     * every link in this feature dead — the confirmation link could not
     * confirm and no event page could be found — while the endpoints went on
     * answering a perfectly well-formed 404. Found by
     * BbdSubscriptionTest::test_the_confirmation_link_verifies_and_is_idempotent
     * on 2026-12-30, after the front end had already been built against it.
     *
     * Declaring both is the fix. Do not "tidy up" the unused one.
     */
    public function verify(string $site, string $token): JsonResponse
    {
        $subscriber = BbdSubscriber::byToken('verify_token', $token);

        if ($subscriber === null) {
            return response()->json([
                'ok'      => false,
                'message' => 'That confirmation link is not valid. Subscribe again and we will send a new one.',
            ], 404);
        }

        if ($subscriber->verified_at === null && ! $subscriber->verifyLinkIsFresh()) {
            return response()->json([
                'ok'      => false,
                'expired' => true,
                'message' => 'That confirmation link has expired. Subscribe again and we will send a new one.',
            ], 410);
        }

        $subscriber->confirm();

        // Idempotent: pressing the link twice is not an error, and saying so
        // would only confuse somebody who double-clicked.
        return response()->json([
            'ok'      => true,
            'message' => 'You are on the list. We will email you when a date is announced.',
        ]);
    }

    /**
     * Opt out. Also the target of `List-Unsubscribe-Post`, which arrives from
     * a mailbox provider with no browser, no session and no CSRF token — so it
     * must answer on the POST alone and render nothing.
     *
     * ALWAYS 200, even for a token that matches nothing. A reader pressing
     * unsubscribe needs to be told they are off the list; an error page would
     * send them to the spam button instead, which is the outcome the whole
     * mechanism exists to avoid. The honest answer to "did it work" for a
     * forged token is that nobody was subscribed under it either way.
     */
    public function unsubscribe(string $token): JsonResponse
    {
        BbdSubscriber::byToken('unsubscribe_token', $token)?->optOut();

        return response()->json([
            'ok'      => true,
            'message' => 'You are unsubscribed. We will not email you about events again.',
        ]);
    }

    /**
     * The subscriber's own address, resolved the way the rest of the platform
     * resolves one.
     *
     * The call reaches this API through the site's Next.js server, which is
     * itself behind Cloudflare — so `CF-Connecting-IP` on THIS request names
     * that server, not the person. `VisitorIpResolver` prefers the
     * `X-Visitor-IP` the site's route handler states, which it read from the
     * browser's own request.
     */
    private function ip(Request $request): ?string
    {
        // `primary` is the resolver's own verdict — the strongest claim it
        // trusts, X-Visitor-IP first. `?:` and not `??`: it is null when
        // nothing could be classified, and an empty string is no better.
        return $this->resolver->resolve($request)['primary'] ?: $request->ip();
    }
}
