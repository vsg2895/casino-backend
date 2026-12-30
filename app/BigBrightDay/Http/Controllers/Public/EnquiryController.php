<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Public;

use App\BigBrightDay\Http\Requests\EnquiryRequest;
use App\BigBrightDay\Models\BbdEnquiry;
use App\Http\Controllers\Controller;
use App\Services\VisitorIpResolver;
use Illuminate\Http\JsonResponse;

/**
 * "Plan an event with us".
 *
 * THIS WRITES TO `bbd_enquiries` AND NOWHERE ELSE. The form promises the
 * reader that sending an enquiry does not subscribe them, and that promise is
 * kept by the shape of the code rather than by remembering it: no sending path
 * reads this table, and there is no branch here that could add a row to
 * `bbd_subscribers`. Somebody who wants both does both, each with its own
 * consent record.
 */
class EnquiryController extends Controller
{
    public function __construct(private readonly VisitorIpResolver $resolver) {}

    public function store(EnquiryRequest $request): JsonResponse
    {
        $data = $request->validated();

        BbdEnquiry::create([
            'name'           => $data['name'],
            'email'          => $data['email'],
            'event_type'     => $data['event_type'] ?? null,
            'preferred_date' => $data['preferred_date'] ?? null,
            'message'        => $data['message'],
            'ip'             => $this->resolver->resolve($request)['primary'] ?: $request->ip(),
            // Bounded: the column is 255 and a crafted agent string is not
            // worth a truncation error on a form somebody filled in honestly.
            'user_agent'     => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        return response()->json([
            'ok'      => true,
            'message' => 'Enquiry sent. We will reply by email.',
        ], 201);
    }
}
