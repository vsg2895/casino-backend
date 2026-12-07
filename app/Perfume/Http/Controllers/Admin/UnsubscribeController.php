<?php

declare(strict_types=1);

namespace App\Perfume\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Perfume\Http\Resources\SubscriberResource;
use App\Perfume\Models\Subscriber;
use App\Support\CsvExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Big Glow Day → Unsubscribes: who left the shop's mailing list, and when.
 *
 * ── Why this is its own section, separate from Admin → Unsubscribes ─────────
 *
 * The casino network's opt-outs live in `unsubscribes`: one row per (site,
 * address, stream), written because an address belongs to many sites and may
 * leave one stream and stay on another. The shop has one list, one email and
 * no sites, so an opt-out there is not a row of its own — it is the state of
 * the subscriber: `active = false` plus the moment it happened.
 *
 * Joining the two screens would mean either inventing perfume rows in a
 * per-site table that has no site to point at, or teaching the casino screen
 * a second source with no `site` and no `type`. Both make the casino listing
 * lie about what it counts. They stay apart, as the rest of Big Glow Day does.
 *
 * ── What "delete" means here ────────────────────────────────────────────────
 *
 * {@see destroy()} deletes THE OPT-OUT, not the person — the address goes back
 * on the list, which is exactly what the casino section's row delete does. It
 * never removes a subscriber; that is Big Glow Day → Subscribers.
 */
class UnsubscribeController extends Controller
{
    private const int DEFAULT_PER_PAGE = 50;

    private const int MAX_PER_PAGE = 200;

    /** Everyone who has opted out, most recent first. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(self::MAX_PER_PAGE, max(1, (int) $request->query('per_page', (string) self::DEFAULT_PER_PAGE)));

        return SubscriberResource::collection(
            $this->filtered($request)
                ->orderByDesc('unsubscribed_at')
                ->orderByDesc('id')
                ->paginate($perPage)
                ->withQueryString(),
        );
    }

    /**
     * The badge's number, from the same {@see filtered()} builder the listing
     * uses — the contract every admin listing here follows, so the count and
     * the rows can never describe different sets.
     */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->filtered($request)->count()]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filtered($request)
            ->orderByDesc('unsubscribed_at')
            ->cursor()
            ->map(static fn (Subscriber $s): array => [
                $s->email,
                (string) $s->name,
                $s->unsubscribed_at?->format('d/m/Y, g:i A') ?? '',
                $s->created_at?->format('d/m/Y, g:i A') ?? '',
            ]);

        // No token column, here or anywhere: it is the opt-out credential and
        // a spreadsheet is the last place it should end up.
        return CsvExport::download(
            'bigglowday-unsubscribes.csv',
            ['Email address', 'Name', 'Unsubscribed at', 'Subscribed at'],
            $rows,
        );
    }

    /**
     * Put the address back on the list — the opt-out is cleared, the
     * subscriber stays.
     *
     * Deliberately does NOT send the welcome email again: that one goes out
     * when a person subscribes themselves, and an operator undoing a mistake
     * is not that.
     */
    public function destroy(Subscriber $subscriber): JsonResponse
    {
        $subscriber->update(['active' => true, 'unsubscribed_at' => null]);

        return response()->json(null, 204);
    }

    /**
     * The one definition of "an opt-out", shared by all three endpoints.
     *
     * `unsubscribed_at` must be present as well as `active = false`: a row can
     * be switched off by an operator through the Subscribers screen, and that
     * path stamps the date too, so the two conditions agree — but a row
     * created inactive by hand, with no date, never left anything and does not
     * belong in a list of departures.
     *
     * @return Builder<Subscriber>
     */
    private function filtered(Request $request): Builder
    {
        $search = trim((string) $request->query('search', ''));

        return Subscriber::query()
            ->where('active', false)
            ->whereNotNull('unsubscribed_at')
            ->when($search !== '', fn (Builder $q): Builder => $q->where(fn (Builder $w): Builder => $w
                ->where('email', 'like', '%' . $this->escapeLike($search) . '%')
                ->orWhere('name', 'like', '%' . $this->escapeLike($search) . '%')));
    }

    /** LIKE wildcards escaped, so a typed `%` searches for a per-cent sign. */
    private function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }
}
