<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateOperatorSettingRequest;
use App\Http\Resources\OperatorSettingResource;
use App\Models\OperatorSetting;
use Illuminate\Http\JsonResponse;

/**
 * Admin management of the ONE global operator row.
 *
 * No {site} parameter anywhere, like
 * {@see VerificationPromotionEmailController}: this is the brand behind every
 * site, and {@see OperatorSetting::current()} materialises it with defaults on
 * first access, so `show` never 404s and the screen never has to "create" it.
 *
 * A site's own override of the operated-by line is NOT here — it belongs to the
 * site, so it is a field on the Sites form (`operator_line_mode`), edited where
 * the rest of that site's settings are.
 */
class OperatorSettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'data' => (new OperatorSettingResource(OperatorSetting::current()))->resolve(),
        ]);
    }

    public function update(UpdateOperatorSettingRequest $request): JsonResponse
    {
        $operator = OperatorSetting::current();
        $operator->update($request->validated());

        return response()->json([
            'data' => (new OperatorSettingResource($operator->refresh()))->resolve(),
        ]);
    }
}
