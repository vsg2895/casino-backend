<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreReceiverTagRequest;
use App\Http\Requests\Admin\UpdateReceiverTagRequest;
use App\Http\Resources\ReceiverTagResource;
use App\Models\ReceiverTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tags for the three global address lists — Custom Receivers (Mailgun and
 * SendGrid) and Warmup.
 *
 * NOT PAGINATED, deliberately, where every other listing in this admin is.
 * Tags are picked from dropdowns in three different screens; a paged picker
 * that hides the tag you are looking for behind a page button is worse than a
 * long list, and a network that needs more tags than fit in one response has a
 * naming problem rather than a pagination problem. The name is capped at 64
 * characters and the response carries counts, so the payload stays small.
 */
class ReceiverTagController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $tags = ReceiverTag::query()->alphabetical()->get();

        return ReceiverTagResource::collection($this->withCounts($tags));
    }

    public function store(StoreReceiverTagRequest $request): JsonResponse
    {
        $tag = ReceiverTag::create($request->validated());

        return (new ReceiverTagResource($this->withCounts(collect([$tag]))->first()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(ReceiverTag $receiverTag): ReceiverTagResource
    {
        return new ReceiverTagResource($this->withCounts(collect([$receiverTag]))->first());
    }

    public function update(UpdateReceiverTagRequest $request, ReceiverTag $receiverTag): ReceiverTagResource
    {
        $receiverTag->update($request->validated());

        return new ReceiverTagResource($this->withCounts(collect([$receiverTag]))->first());
    }

    /**
     * Delete a tag.
     *
     * The LINKS go with it (`ON DELETE CASCADE`) and the ADDRESSES do not.
     * That asymmetry is the whole point and is worth being explicit about: a
     * tag is a label on a list, never a list of its own, so removing it can
     * never remove an address from Custom Receivers or Warmup. A schedule that
     * filtered by this tag loses the filter and goes back to mailing its whole
     * list, which is why the admin asks for confirmation naming the schedules
     * involved.
     */
    public function destroy(ReceiverTag $receiverTag): JsonResponse
    {
        $receiverTag->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Attach the per-list counts in ONE grouped query for the whole page.
     *
     * @param  Collection<int, ReceiverTag>  $tags
     * @return Collection<int, ReceiverTag>
     */
    private function withCounts(Collection $tags): Collection
    {
        $counts = ReceiverTag::countsFor($tags->pluck('id')->map(static fn ($id): int => (int) $id)->all());

        return $tags->each(static function (ReceiverTag $tag) use ($counts): void {
            $tag->setAttribute('list_counts', $counts[$tag->id] ?? []);
        });
    }
}
