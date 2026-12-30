<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Admin;

use App\BigBrightDay\Http\Requests\EventRequest;
use App\BigBrightDay\Http\Resources\BbdEventResource;
use App\BigBrightDay\Models\BbdEvent;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Events CRUD for the admin. */
class EventController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));

        // simplePaginate: the screen sizes its paginator from the separate
        // /count call, the platform's rule for every paginated list here.
        return BbdEventResource::collection(
            $this->filtered($request)->orderByDesc('starts_at')->simplePaginate($perPage),
        );
    }

    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->filtered($request)->count()]);
    }

    public function show(BbdEvent $event): JsonResponse
    {
        return response()->json(new BbdEventResource($event));
    }

    public function store(EventRequest $request): JsonResponse
    {
        $data = $request->validated();

        $event = BbdEvent::create([
            ...$data,
            // Derived once and never editable afterwards — see EventRequest.
            'slug' => BbdEvent::uniqueSlug((string) $data['title']),
        ]);

        return response()->json(new BbdEventResource($event), 201);
    }

    /**
     * Update. The slug stays as it is, deliberately: changing it would break
     * every link this company has already emailed about this event.
     */
    public function update(EventRequest $request, BbdEvent $event): JsonResponse
    {
        $event->update($request->validated());

        return response()->json(new BbdEventResource($event->refresh()));
    }

    /**
     * SOFT delete, so the send history keeps pointing at something.
     *
     * `bbd_email_logs.bbd_event_id` is `nullOnDelete`, which only fires on a
     * hard delete — a soft one leaves the rows intact AND resolvable, so the
     * record of who was told about this event survives the event itself.
     */
    public function destroy(BbdEvent $event): JsonResponse
    {
        $title = $event->title;
        $event->delete();

        return response()->json([
            'deleted' => true,
            'message' => "“{$title}” was deleted. Anyone already emailed about it keeps their record.",
        ]);
    }

    /**
     * The one definition of "which events is the operator looking at", shared
     * by the listing and the count so a badge can never describe a different
     * set from the rows under it.
     *
     * @return Builder<BbdEvent>
     */
    private function filtered(Request $request): Builder
    {
        $query = BbdEvent::query();

        $status = (string) $request->query('status', '');

        if (in_array($status, BbdEvent::STATUSES, true)) {
            $query->where('status', $status);
        }

        $type = (string) $request->query('type', '');

        if ($type !== '') {
            $query->where('type', $type);
        }

        if ($request->boolean('upcoming')) {
            $query->where('starts_at', '>=', now());
        }

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            // Prefix match on the title: an index-usable shape, and the way an
            // operator looks for an event they know the name of.
            $query->where('title', 'like', $search . '%');
        }

        return $query;
    }
}
