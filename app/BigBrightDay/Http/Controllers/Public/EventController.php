<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Public;

use App\BigBrightDay\Http\Resources\BbdEventResource;
use App\BigBrightDay\Models\BbdEvent;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the public site reads: published upcoming events.
 *
 * A DRAFT IS NEVER SERVED, by any route here, including by slug — an event
 * being written is not a 404 waiting to be published, it is private, and a
 * direct link to one must not preview it to the world.
 */
class EventController extends Controller
{
    /**
     * The listing. Not paginated on purpose: an events company has dates in
     * the tens, not the thousands, and the design renders them as one filtered
     * list with a client-side sort. A capped `take` is the guard against the
     * day that stops being true.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = BbdEvent::query()->publiclyUpcoming();

        /*
         * Optional type filter. Validated against the configured buckets
         * rather than passed through: an unknown value returns EVERYTHING
         * rather than nothing, which is the same choice the newsletter
         * device filter makes — a filter nobody can read is better than an
         * empty page that looks like a broken site.
         */
        $type = (string) $request->query('type', '');

        if ($type !== '' && in_array($type, (array) config('bigbrightday.interests'), true)) {
            $query->where('type', $type);
        }

        return BbdEventResource::collection($query->take(200)->get());
    }

    /** One event by slug. */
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
    public function show(string $site, string $slug): JsonResponse
    {
        $event = BbdEvent::query()
            ->whereIn('status', BbdEvent::PUBLIC_STATUSES)
            ->where('slug', $slug)
            ->first();

        if ($event === null) {
            return response()->json(['message' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        return response()->json(new BbdEventResource($event));
    }
}
