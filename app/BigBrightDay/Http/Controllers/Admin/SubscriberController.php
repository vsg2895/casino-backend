<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Admin;

use App\BigBrightDay\Http\Resources\BbdSubscriberResource;
use App\BigBrightDay\Models\BbdSubscriber;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The event list, for the admin: read, filter, export, and remove.
 *
 * NO WAY TO ADD ONE. There is no store endpoint and there will not be: every
 * row in this table carries the sentence its owner ticked and the moment they
 * ticked it, and an address typed in by an operator has neither. A list whose
 * consent can be manufactured from the admin is not a consent-based list, and
 * the import the brief forbids is the same mistake at scale.
 */
class SubscriberController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(200, max(1, (int) $request->query('per_page', 50)));

        return BbdSubscriberResource::collection(
            $this->filtered($request)->orderByDesc('id')->simplePaginate($perPage),
        );
    }

    public function count(Request $request): JsonResponse
    {
        $base = $this->filtered($request);

        return response()->json([
            'total' => (clone $base)->count(),
            // The three numbers the screen's badges show. Counted from the
            // SAME filtered set, so a badge and its rows agree.
            'confirmed'    => (clone $base)->whereNotNull('verified_at')->whereNull('unsubscribed_at')->count(),
            'pending'      => (clone $base)->whereNull('verified_at')->whereNull('unsubscribed_at')->count(),
            'unsubscribed' => (clone $base)->whereNotNull('unsubscribed_at')->count(),
        ]);
    }

    /**
     * CSV of whatever the filters currently describe.
     *
     * STREAMED, not built in memory: an export is the one place a list of any
     * size is held at once, and a 50,000-row string is how an admin export
     * takes the API down.
     *
     * NEITHER TOKEN IS EXPORTED. A spreadsheet of unsubscribe tokens is a
     * spreadsheet that can remove anybody from the list, and it would be
     * emailed around. `consent_text` and `consent_at` ARE exported: they are
     * the evidence, and an export without them is a list of addresses with no
     * provenance, which is the thing nobody should be passing around.
     */
    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filtered($request)->orderBy('id');
        $name = 'bigbrightday-subscribers-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');

            // UTF-8 BOM, so Excel does not mangle a name with an accent in it.
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'Email', 'Status', 'Interests', 'Confirmed at',
                'Unsubscribed at', 'Consent text', 'Consent at', 'Consent IP',
            ]);

            $rows->chunkById(500, function ($chunk) use ($out): void {
                foreach ($chunk as $s) {
                    fputcsv($out, [
                        $s->email,
                        match (true) {
                            $s->unsubscribed_at !== null => 'unsubscribed',
                            $s->verified_at !== null     => 'confirmed',
                            default                      => 'pending',
                        },
                        implode(', ', $s->interests ?? []),
                        $s->verified_at?->toDateTimeString(),
                        $s->unsubscribed_at?->toDateTimeString(),
                        $s->consent_text,
                        $s->consent_at->toDateTimeString(),
                        $s->consent_ip,
                    ]);
                }
            });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Remove a row outright — the "erase me" request, not an unsubscribe.
     *
     * Unsubscribing is what the link in every email does and it KEEPS the row,
     * because a record that somebody opted out is what stops them being added
     * again by a later import. This is the different, rarer thing: a person
     * asking to be erased. It cascades the send log with them, which is the
     * point.
     */
    public function destroy(BbdSubscriber $subscriber): JsonResponse
    {
        $email = $subscriber->email;
        $subscriber->delete();

        return response()->json([
            'deleted' => true,
            'message' => "{$email} was erased, with their send history. If they only wanted to stop "
                . 'receiving email, unsubscribing keeps the record that they asked.',
        ]);
    }

    /**
     * The one definition of "which subscribers is the operator looking at".
     *
     * @return Builder<BbdSubscriber>
     */
    private function filtered(Request $request): Builder
    {
        $query = BbdSubscriber::query();

        match ((string) $request->query('status', '')) {
            'confirmed'    => $query->whereNotNull('verified_at')->whereNull('unsubscribed_at'),
            'pending'      => $query->whereNull('verified_at')->whereNull('unsubscribed_at'),
            'unsubscribed' => $query->whereNotNull('unsubscribed_at'),
            default        => null,
        };

        /*
         * Interest filter. `JSON_CONTAINS` cannot use an index, so this is a
         * full scan — acceptable on a list of this size and on a screen an
         * operator opens by hand, and the honest alternative (a pivot table)
         * is a schema change for a filter used occasionally.
         */
        $interest = (string) $request->query('interest', '');

        if ($interest !== '' && in_array($interest, (array) config('bigbrightday.interests'), true)) {
            $query->whereJsonContains('interests', $interest);
        }

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            // Leading @ means "the whole domain", the same shorthand the
            // casino Newsletter screen uses, so one habit works on both.
            $query->where(
                'email',
                'like',
                str_starts_with($search, '@') ? '%' . $search . '%' : $search . '%',
            );
        }

        return $query;
    }
}
