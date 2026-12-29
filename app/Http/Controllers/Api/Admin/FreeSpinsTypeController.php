<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreFreeSpinsTypeRequest;
use App\Http\Requests\Admin\UpdateFreeSpinsTypeRequest;
use App\Http\Resources\FreeSpinsTypeResource;
use App\Models\FreeSpinsType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Free spins types — the vocabulary a free-spin offer and a promotion template
 * both speak.
 *
 * Global master data, so a top-level screen rather than one nested under a site.
 *
 * ── NOTHING HERE FLUSHES A CACHE OR REVALIDATES A SITE ─────────────────────
 *
 * Deliberately unlike {@see BonusCategoryController}, which fans every change
 * out to every site publishing the Bonus area. A free-spin type is NOT rendered
 * anywhere public: it is internal targeting data, read by the admin's offer form
 * and by the template selector. No public endpoint returns it and no page is
 * built from it, so a flush here would evict every site's content to no effect.
 *
 * If a type ever starts appearing on a site — a badge on an offer card, say —
 * that stops being true and this class needs what BonusCategoryController has.
 *
 * ── DELETING ───────────────────────────────────────────────────────────────
 *
 * Four tables reference a type and all four foreign keys are restrictOnDelete,
 * so the DATABASE refuses to orphan anything — a guarantee that holds for a
 * seeder and a tinker session too. {@see destroy()} checks first only so the
 * operator gets a sentence naming what is in the way instead of an SQLSTATE.
 */
class FreeSpinsTypeController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return FreeSpinsTypeResource::collection(FreeSpinsType::query()->ordered()->get());
    }

    public function show(FreeSpinsType $freeSpinsType): JsonResponse
    {
        return response()->json(['data' => (new FreeSpinsTypeResource($freeSpinsType))->resolve()]);
    }

    public function store(StoreFreeSpinsTypeRequest $request): JsonResponse
    {
        $type = FreeSpinsType::create($request->validated());

        return (new FreeSpinsTypeResource($type))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateFreeSpinsTypeRequest $request, FreeSpinsType $freeSpinsType): JsonResponse
    {
        $freeSpinsType->update($request->validated());

        return response()->json(['data' => (new FreeSpinsTypeResource($freeSpinsType))->resolve()]);
    }

    /**
     * Delete a type, or explain why it cannot go.
     *
     * 409 CONFLICT rather than 422: nothing about the REQUEST is invalid — the
     * id exists and the operator is allowed to delete it. What is wrong is the
     * state of other rows, which is what 409 is for, and which tells the admin
     * to show the message rather than attach it to a form field.
     *
     * The check is not a substitute for the foreign keys. Between this count and
     * the delete, another operator can file an offer under the type; the
     * database still refuses, and nothing is orphaned. What this buys is that
     * the overwhelmingly common case produces a readable sentence.
     */
    public function destroy(FreeSpinsType $freeSpinsType): JsonResponse
    {
        $blocker = $freeSpinsType->deletionBlocker();

        if ($blocker !== null) {
            return response()->json([
                'deleted'    => false,
                'message'    => $blocker,
                // The same breakdown the list already shows, so the dialog can
                // name each thing rather than restating the sentence.
                'references' => $freeSpinsType->referenceCounts(),
            ], Response::HTTP_CONFLICT);
        }

        $name = (string) $freeSpinsType->name;

        $freeSpinsType->delete();

        return response()->json([
            'deleted' => true,
            'message' => "Free spins type \"{$name}\" deleted.",
        ]);
    }
}
