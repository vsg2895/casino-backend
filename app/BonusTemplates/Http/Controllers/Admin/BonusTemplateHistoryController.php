<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Controllers\Admin;

use App\BonusTemplates\Http\Resources\BonusTemplateSendResource;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\Http\Controllers\Controller;
use App\Support\DayWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The send log: one row per address per campaign, which is also the claim that
 * makes delivery once-only.
 *
 * Read-only apart from deleting a single row. Nobody presses send for this
 * stream, so this screen is the only place a failure is ever visible — and the
 * only place to answer the two questions a network-wide campaign raises:
 * "why did someone on roulettingo get mail branded Winpalack" (`source_site`
 * vs `branding_site`) and "why today" (`anchor_at` + `due_at`).
 *
 * Shaped exactly like the post-verification and warmup histories: a lazy
 * listing, filters committed as a draft by the screen, and a dedicated COUNT so
 * the badge never rides on the paginated query.
 *
 * ── Deleting a row RE-OPENS the address ─────────────────────────────────────
 *
 * The unique `(bonus_template_id, email)` index is the claim. Removing a row
 * therefore does not just tidy the log, it makes that address eligible again —
 * and if the campaign is still active, the next sweep will mail it a second
 * time. That is occasionally what an operator wants (a failed send they have
 * fixed the cause of), so the delete stays, but the admin screen says it out
 * loud before calling this.
 */
class BonusTemplateHistoryController extends Controller
{
    private const int PER_PAGE = 50;

    private const int MAX_PER_PAGE = 200;

    /**
     * The log, newest attempt first.
     *
     * One listing serves both screens: the global history, and a single
     * campaign's own page, which simply passes `bonus_template_id`. Two
     * endpoints would be two places for a filter to drift.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page') ?: self::PER_PAGE, 1), self::MAX_PER_PAGE);

        return BonusTemplateSendResource::collection(
            $this->filtered($request)
                ->with([
                    'template:id,name',
                    'brandingSite:id,name',
                    'sourceSite:id,name',
                ])
                ->newest()
                ->simplePaginate($perPage),
        );
    }

    /**
     * Totals for the current filters.
     *
     * All four numbers the header shows, counted over the whole filtered set
     * rather than the page — a "3 failed" badge computed from 50 visible rows
     * is worse than no badge.
     */
    public function count(Request $request): JsonResponse
    {
        $base = $this->filtered($request);

        return response()->json([
            'total'  => (clone $base)->count(),
            'sent'   => (clone $base)->where('status', BonusTemplateSend::STATUS_SENT)->count(),
            'failed' => (clone $base)->where('status', BonusTemplateSend::STATUS_FAILED)->count(),
            'queued' => (clone $base)->where('status', BonusTemplateSend::STATUS_QUEUED)->count(),
        ]);
    }

    /** Remove one row — and with it, the claim on that address. See the class note. */
    public function destroy(BonusTemplateSend $send): JsonResponse
    {
        $send->delete();

        return response()->json(null, 204);
    }

    /**
     * The filter conditions and nothing else, shared by the listing and the
     * count so the two can never describe different sets.
     *
     * @return Builder<BonusTemplateSend>
     */
    private function filtered(Request $request): Builder
    {
        /*
         * The operator's own IANA zone, sent by the browser.
         *
         * The date filters are CALENDAR DAYS picked from a local calendar while
         * the column is UTC, so the zone is what decides where the day starts.
         * Read straight off the query string rather than validated: this is a
         * read-only listing, and DayWindow ignores a zone it does not
         * recognise instead of throwing.
         */
        $tz = $this->filterTimezone($request);

        return BonusTemplateSend::query()
            ->search($request->query('search'))
            ->forTemplate($request->query('bonus_template_id'))
            ->forSourceSite($request->query('source_site_id'))
            ->withStatus($request->query('status'))
            ->forRecipientType($request->query('recipient_type'))
            ->attemptedFrom($request->query('sent_from'), $tz)
            ->attemptedUntil($request->query('sent_to'), $tz);
    }

    private function filterTimezone(Request $request): ?string
    {
        $tz = $request->query('tz');

        return (is_string($tz) && DayWindow::isValidTimezone($tz)) ? $tz : null;
    }
}
