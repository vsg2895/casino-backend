<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Admin;

use App\BigBrightDay\Http\Resources\BbdEnquiryResource;
use App\BigBrightDay\Models\BbdEnquiry;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

/**
 * "Plan an event with us" submissions.
 *
 * READ AND MARK, nothing else. The submission itself is a record of what
 * somebody sent and is never edited — `handled_at` is the only thing an
 * operator changes, and it answers the one question the list exists to
 * answer: has anybody replied to this yet.
 *
 * REPLYING HAPPENS IN A MAIL CLIENT, not here. A reply form would make this
 * company's correspondence depend on the platform's transport and would put
 * a one-to-one conversation through a bulk mailer; the screen gives the
 * address and gets out of the way.
 */
class EnquiryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(100, max(1, (int) $request->query('per_page', 25)));

        return BbdEnquiryResource::collection(
            $this->filtered($request)->forReview()->simplePaginate($perPage),
        );
    }

    public function count(Request $request): JsonResponse
    {
        $base = $this->filtered($request);

        return response()->json([
            'total'     => (clone $base)->count(),
            // The badge an operator actually reads.
            'unhandled' => (clone $base)->whereNull('handled_at')->count(),
        ]);
    }

    public function show(BbdEnquiry $enquiry): JsonResponse
    {
        return response()->json(new BbdEnquiryResource($enquiry));
    }

    /** Mark as dealt with, or put it back. Both directions, so a mis-click is undoable. */
    public function handled(BbdEnquiry $enquiry, Request $request): JsonResponse
    {
        $request->validate(['handled' => ['required', 'boolean']]);

        $enquiry->forceFill([
            'handled_at' => $request->boolean('handled') ? Carbon::now() : null,
        ])->save();

        return response()->json(new BbdEnquiryResource($enquiry->refresh()));
    }

    public function destroy(BbdEnquiry $enquiry): JsonResponse
    {
        $enquiry->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return Builder<BbdEnquiry> */
    private function filtered(Request $request): Builder
    {
        $query = BbdEnquiry::query();

        match ((string) $request->query('status', '')) {
            'unhandled' => $query->whereNull('handled_at'),
            'handled'   => $query->whereNotNull('handled_at'),
            default     => null,
        };

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('email', 'like', $search . '%')
                    ->orWhere('name', 'like', $search . '%');
            });
        }

        return $query;
    }
}
