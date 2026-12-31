<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\SendsAdminTestEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendTestSiteEmailRequest;
use App\Http\Requests\Admin\StoreVerificationPromotionEmailRequest;
use App\Http\Requests\Admin\UpdateVerificationPromotionEmailRequest;
use App\Http\Requests\Admin\UpdateVerificationPromotionOverrideRequest;
use App\Http\Resources\VerificationPromotionEmailResource;
use App\Http\Resources\VerificationPromotionSendResource;
use App\Models\Site;
use App\Models\VerificationPromotionEmail;
use App\Models\VerificationPromotionSend;
use App\Services\PostVerificationPromotionEmailService;
use App\Services\PostVerificationPromotionTestSender;
use App\Services\VerificationPromotionOverrideService;
use App\Support\DayWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin management of the ONE global post-verification promotion.
 *
 * Deliberately has no {site} parameter anywhere: a single template serves
 * subscribers from every registered site, and since the branding is pinned to
 * Winpalack in config('promotions.after_verification') there is no longer
 * anything for a site to resolve either — the picker this page used to carry is
 * gone. Otherwise, it follows
 * {@see SitePromotionEmailController} — show (materialising defaults on first
 * access), update, live preview of unsaved edits, and a test send.
 *
 * The test send deliberately does NOT use
 * {@see SendsAdminTestEmail}; it mirrors the
 * real send instead. See {@see PostVerificationPromotionTestSender}.
 */
class VerificationPromotionEmailController extends Controller
{
    public function __construct(private readonly PostVerificationPromotionEmailService $promotions) {}

    /** Rows per page in the history listing. */
    private const int HISTORY_PER_PAGE = 25;

    /** Ceiling on a caller-supplied page size. */
    private const int HISTORY_MAX_PER_PAGE = 200;

    /**
     * Every post-verification promotion this platform has sent, newest first.
     *
     * The same shape as the Warmup History screen, because it answers the same
     * question: one row per attempt — address, site, outcome, when — filtered by
     * site, status, address prefix and date range.
     *
     * It reads {@see VerificationPromotionSend}, this stream's own log, rather
     * than `promotion_email_histories`. That shared table is where the 24-hour
     * dedup looks and must keep receiving these sends, but it carries no stream
     * column and merges a campaign send and a post-verification send that reach
     * one address on one day — so it cannot answer "what did THIS stream send".
     */
    public function history(Request $request): AnonymousResourceCollection
    {
        $perPage = min(
            max($request->integer('per_page') ?: self::HISTORY_PER_PAGE, 1),
            self::HISTORY_MAX_PER_PAGE,
        );

        return VerificationPromotionSendResource::collection(
            $this->filteredHistory($request)
                // `template` is what answers "which campaign sent this". Only
                // the columns the resource reads — the row's body is a whole
                // email template and no listing needs it.
                ->with(['site:id,name,domain', 'template:id,name'])
                ->newest()
                ->simplePaginate($perPage),
        );
    }

    /**
     * Totals for the current filters, as a dedicated COUNT.
     *
     * Separate from the listing for the same reason every other section does it:
     * the screen only ever holds one page, so counting the rows in hand would be
     * wrong the moment there is a second one. `failed` rides along because the
     * banner above the table reports how many attempts did not arrive, and that
     * number must describe the filtered set rather than the page.
     */
    public function historyCount(Request $request): JsonResponse
    {
        $base = $this->filteredHistory($request);

        return response()->json([
            'total' => (clone $base)->count(),
            'failed' => (clone $base)->where('status', VerificationPromotionSend::STATUS_FAILED)->count(),
        ]);
    }

    /** Delete one row of this stream's history. */
    public function destroyHistory(VerificationPromotionSend $send): JsonResponse
    {
        $send->delete();

        return response()->json(null, 204);
    }

    /**
     * The history filter conditions, and nothing else. Shared by the listing and
     * the count so the two can never disagree about what is being described.
     *
     * @return Builder<VerificationPromotionSend>
     */
    private function filteredHistory(Request $request): Builder
    {
        /*
         * The operator's own IANA timezone, sent by the browser.
         *
         * `sent_from`/`sent_to` are CALENDAR DAYS picked from a local calendar
         * and `sent_at` is stored in UTC, so the zone is what decides where the
         * operator's day starts. Absent falls back to UTC — exactly what this
         * filter did before. See App\Support\DayWindow.
         *
         * Read straight off the query string rather than validated: this is a
         * read-only history listing whose other filters are deliberately
         * forgiving of a stale bookmark, and DayWindow ignores a zone it does
         * not recognise rather than throwing.
         */
        $tz = $this->filterTimezone($request);

        return VerificationPromotionSend::query()
            ->search($request->query('search'))
            ->forSite($request->query('site_id'))
            // "Everything THIS campaign sent" — the question the template
            // column makes askable, and which a column alone cannot answer once
            // the log runs to several pages.
            ->forTemplate($request->query('template_id'))
            ->withStatus($request->query('status'))
            ->sentFrom($request->query('sent_from'), $tz)
            ->sentUntil($request->query('sent_to'), $tz);
    }

    /**
     * EVERY campaign, oldest first.
     *
     * This section held exactly one template until 2026-12-28 and the screen was
     * a single form. It is a list now, so a campaign can be written per country
     * and per free-spin type, exactly as bonus templates already are.
     *
     * Oldest first rather than newest: the first row is the one that existed
     * before there were many — the Default-country fallback — and a list whose
     * top row keeps changing is a list nobody builds a habit around. It also
     * matches the selector's own tie-break, which is lowest id, so the screen
     * reads in the order the code resolves.
     */
    public function index(): AnonymousResourceCollection
    {
        return VerificationPromotionEmailResource::collection(
            VerificationPromotionEmail::query()
                ->with(['countries:id,name,slug,code,image_path', 'freeSpinsType:id,name'])
                ->orderBy('id')
                ->get(),
        );
    }

    /** One campaign. */
    public function showOne(VerificationPromotionEmail $verificationPromotionEmail): JsonResponse
    {
        return response()->json(
            new VerificationPromotionEmailResource($this->loaded($verificationPromotionEmail)),
        );
    }

    /**
     * Create a campaign.
     *
     * STARTS PAUSED, always, and `active` in the payload is ignored for it —
     * the same rule bonus templates follow. A campaign that could be born
     * switched on would be a campaign nobody had the chance to preview, and
     * with `include_existing` unset it would immediately be eligible for
     * everybody whose delay had already elapsed.
     *
     * The template's own fields come from the same request the singleton PUT
     * uses, so there is one definition of what a valid campaign looks like.
     */
    public function store(StoreVerificationPromotionEmailRequest $request): JsonResponse
    {
        $data = $request->validated();

        $template = DB::transaction(function () use ($data): VerificationPromotionEmail {
            // Defaults first, so a create that states only a name and a subject
            // still produces a complete, previewable template rather than a row
            // of nulls.
            $template = new VerificationPromotionEmail([
                ...VerificationPromotionEmail::defaults(),
                ...$data,
            ]);

            $template->active = false;
            $template->activated_at = null;
            $template->save();

            $this->syncTargetCountries($template, $data);

            return $template;
        });

        return response()->json(
            new VerificationPromotionEmailResource($this->loaded($template)),
            Response::HTTP_CREATED,
        );
    }

    /** Save edits to one campaign. */
    public function updateOne(
        UpdateVerificationPromotionEmailRequest $request,
        VerificationPromotionEmail $verificationPromotionEmail,
    ): JsonResponse {
        $data = $request->validated();

        DB::transaction(function () use ($verificationPromotionEmail, $data): void {
            $this->stampIfSwitchingOn($verificationPromotionEmail, $data);
            $verificationPromotionEmail->update($data);
            $this->syncTargetCountries($verificationPromotionEmail, $data);
        });

        return response()->json(
            new VerificationPromotionEmailResource($this->loaded($verificationPromotionEmail->refresh())),
        );
    }

    /**
     * Delete a campaign.
     *
     * THE LAST ONE CANNOT GO. `VerificationPromotionEmail::current()` is read by
     * roughly twenty callers that want "a template" rather than "the right
     * template" — the preview, the test sender, the per-site override screens,
     * the branding defaults — and it creates one from defaults when the table is
     * empty. Deleting the last row would therefore not leave the feature empty;
     * it would silently mint a blank replacement the next time any of those ran,
     * discarding the operator's wording without saying so.
     *
     * Pausing is what "switch this off" means here, and the message says so.
     */
    public function destroy(VerificationPromotionEmail $verificationPromotionEmail): JsonResponse
    {
        if (VerificationPromotionEmail::query()->count() <= 1) {
            return response()->json([
                'deleted' => false,
                'message' => 'This is the only post-verification campaign. Pause it instead of deleting it — '
                    . 'with none at all, the next preview or test send would create a blank one and your wording '
                    . 'would be gone.',
            ], Response::HTTP_CONFLICT);
        }

        $name = (string) $verificationPromotionEmail->name;

        // The country pivot cascades; the send HISTORY does not reference the
        // template at all (it is keyed by site and address), so deleting a
        // campaign never deletes a record of what was sent.
        $verificationPromotionEmail->delete();

        return response()->json(['deleted' => true, 'message' => "Campaign \"{$name}\" deleted."]);
    }

    /**
     * Copy a campaign, paused.
     *
     * The same action bonus templates and special offers carry, and the reason
     * is sharper here: the whole point of several campaigns is that they differ
     * in TARGETING and are identical in everything else — forty-odd message and
     * colour fields. Writing the second one by hand is how two campaigns end up
     * with subtly different footers.
     *
     * `active` and `activated_at` are deliberately not copied: a duplicate is a
     * draft, and inheriting a backfill line from the original would be a line
     * stamped at a moment this copy did not exist.
     */
    public function duplicate(VerificationPromotionEmail $verificationPromotionEmail): JsonResponse
    {
        $copy = DB::transaction(function () use ($verificationPromotionEmail): VerificationPromotionEmail {
            $copy = $verificationPromotionEmail->replicate(['active', 'activated_at', 'created_at', 'updated_at']);

            $copy->name = $this->copyName((string) $verificationPromotionEmail->name);
            $copy->active = false;
            $copy->activated_at = null;
            $copy->save();

            /*
             * `replicate()` copies columns, not relations, so a copy of a
             * country-targeted campaign would arrive with `default_country = 0`
             * and NO countries — the one state the validator exists to refuse,
             * and a campaign that can never reach anybody while looking
             * perfectly configured.
             */
            $copy->countries()->sync(
                $verificationPromotionEmail->countries()->pluck('countries.id')->all(),
            );

            return $copy;
        });

        return response()->json(
            new VerificationPromotionEmailResource($this->loaded($copy)),
            Response::HTTP_CREATED,
        );
    }

    /*
     * THE EDITOR'S "Enabled" SWITCH IS AN ACTIVATION TOO, and must leave the
     * same mark the list's play button leaves.
     *
     * `activate()` below stamps `activated_at`, and that stamp is the whole
     * floor: with `include_existing` off, `eligibilityFloor()` returns it and
     * only people whose due time falls at or after it are eligible. But the
     * editor does not go through `activate()` — it PUTs the whole template with
     * `active` among the fields — so switching a campaign on from the form used
     * to set `active = 1` and leave `activated_at` NULL.
     *
     * That is not a smaller version of the rule, it is the OPPOSITE of it.
     * `eligibilityFloor()` returns null for a campaign with no stamp, and
     * `VerificationCandidateFilter` reads a null floor as "no limit" — so a
     * brand-new campaign with the backlog switch deliberately OFF, switched on
     * from its own editor, would mail the entire historical list on the next
     * sweep. The screen that promises "only people due since it started" was
     * the one way to get the other behaviour.
     *
     * Only on the TRANSITION, and only when the campaign is not already on. An
     * ordinary save of a live campaign — a changed subject line — must not
     * move the floor forward, or every save would silently skip whoever came
     * due since the last one.
     *
     * @param  array<string, mixed>  $data
     */
    private function stampIfSwitchingOn(VerificationPromotionEmail $template, array $data): void
    {
        if (! array_key_exists('active', $data)) {
            return;
        }

        if (! (bool) $data['active'] || (bool) $template->active) {
            return;
        }

        // forceFill: `activated_at` is deliberately not fillable, so that no
        // request can choose its own backfill line. The controller is the one
        // place allowed to write it.
        $template->forceFill(['activated_at' => now()]);
    }

    /**
     * Switch a campaign on, and stamp the backfill line.
     *
     * The stamp is the whole point. With `include_existing` off — the default
     * for anything new — only people whose due time falls AT OR AFTER this
     * instant are eligible, so switching a campaign on cannot mail the
     * historical list. Re-stamped on every activation, so a campaign paused for
     * a month and switched back on does not suddenly owe that month's
     * subscribers an email.
     */
    public function activate(VerificationPromotionEmail $verificationPromotionEmail): JsonResponse
    {
        $verificationPromotionEmail->forceFill([
            'active'       => true,
            'activated_at' => now(),
        ])->save();

        return response()->json(
            new VerificationPromotionEmailResource($this->loaded($verificationPromotionEmail)),
        );
    }

    /**
     * Switch a campaign off.
     *
     * `activated_at` is LEFT ALONE. It is a record of when this campaign last
     * started, and the next activation overwrites it; clearing it here would
     * mean a paused campaign briefly looks like one that has never run.
     */
    public function pause(VerificationPromotionEmail $verificationPromotionEmail): JsonResponse
    {
        $verificationPromotionEmail->forceFill(['active' => false])->save();

        return response()->json(
            new VerificationPromotionEmailResource($this->loaded($verificationPromotionEmail)),
        );
    }

    /**
     * The countries this campaign is aimed at, and ONLY when it is not the
     * default one.
     *
     * The exact mirror of the bonus-template controller's method of the same
     * name — read that one for why switching Default country ON clears the
     * pivot, and why the ids are NOT collapsed through
     * {@see \App\Models\Country::collapseWorldwide()}.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncTargetCountries(VerificationPromotionEmail $template, array $data): void
    {
        if ($template->default_country) {
            $template->countries()->sync([]);

            return;
        }

        if (! array_key_exists('country_ids', $data)) {
            return;
        }

        $template->countries()->sync(array_values(array_unique(
            array_map(static fn (mixed $id): int => (int) $id, (array) $data['country_ids']),
        )));
    }

    /**
     * "X" → "X (copy)" → "X (copy 2)".
     *
     * The same shape the schedules screen and the special-offer duplicate use,
     * so a copy is recognisable wherever it appears. Capped so a name cannot
     * grow past the column.
     */
    private function copyName(string $name): string
    {
        $base = trim($name) === '' ? 'Campaign' : trim($name);
        $candidate = mb_substr($base . ' (copy)', 0, 120);
        $suffix = 1;

        while (VerificationPromotionEmail::query()->where('name', $candidate)->exists()) {
            $suffix++;
            $candidate = mb_substr($base . ' (copy ' . $suffix . ')', 0, 120);
        }

        return $candidate;
    }

    /** Everything the resource needs, in one place so no endpoint forgets a piece. */
    private function loaded(VerificationPromotionEmail $template): VerificationPromotionEmail
    {
        return $template->load(['countries:id,name,slug,code,image_path', 'freeSpinsType:id,name']);
    }

    /** The global template + settings, created with defaults the first time. */
    public function show(): JsonResponse
    {
        return response()->json(
            new VerificationPromotionEmailResource(VerificationPromotionEmail::current()),
        );
    }

    /** Persist edits to the global template + settings. */
    public function update(UpdateVerificationPromotionEmailRequest $request): JsonResponse
    {
        $config = VerificationPromotionEmail::current();
        $data = $request->validated();

        $this->stampIfSwitchingOn($config, $data);
        $config->update($data);

        return response()->json(
            new VerificationPromotionEmailResource($config->refresh()),
        );
    }

    /**
     * Render the (possibly unsaved) template to HTML for the live preview.
     *
     * There is no "preview as <site>" any more: the branding is fixed to
     * Winpalack in config, so every site would produce the same pixels. The
     * preview is therefore always what a subscriber receives, whichever of the
     * six they came from.
     *
     * A Site is still passed down, for the unsubscribe link alone — the preview
     * shows a realistic one rather than a dead string.
     */
    public function preview(UpdateVerificationPromotionEmailRequest $request): JsonResponse
    {
        $site = $this->promotions->previewSite();

        if ($site === null) {
            return response()->json([
                'message' => 'Register a site before previewing — the unsubscribe link is built from one.',
            ], 422);
        }

        $template = new VerificationPromotionEmail($request->validated());

        return response()->json([
            'html' => $this->promotions->previewMail($site, $template)->render(),
        ]);
    }

    /**
     * Per-site image + link overrides, one entry per registered site.
     *
     * Returns a row for EVERY site, including sites with nothing set, so the
     * admin screen can render the full list without inventing placeholders and
     * without the operator having to create a row before editing one.
     */
    public function overrides(VerificationPromotionOverrideService $overrides): JsonResponse
    {
        return response()->json($overrides->listing());
    }

    /**
     * Save one site's overrides.
     *
     * An upsert, because the screen edits sites rather than rows: the operator
     * never creates an override, they fill one in. Clearing every field leaves
     * a row of nulls, which `overrides()` reads as "nothing set" and the send
     * path ignores — so clearing the form restores the default without the
     * operator having to find a delete button.
     */
    public function updateOverride(
        UpdateVerificationPromotionOverrideRequest $request,
        Site $site,
        VerificationPromotionOverrideService $overrides,
    ): JsonResponse {
        $row = $overrides->save($site, $request->validated(), $request->has('footer_link_urls'));

        return response()->json([
            'data' => [
                'site_id' => (int) $site->id,
                'active' => $row->overrides() !== [],
            ],
        ]);
    }

    /**
     * Send a one-off test of the SAVED template through the SAVED transport.
     *
     * Uses the configured provider/credential rather than SMTP, so a green
     * result here means the real send path works. See
     * {@see PostVerificationPromotionTestSender}.
     */
    public function sendTest(SendTestSiteEmailRequest $request, PostVerificationPromotionTestSender $tester): JsonResponse
    {
        $siteId = $request->validated('site_id');

        $result = $tester->send(
            VerificationPromotionEmail::current(),
            $siteId === null ? null : (int) $siteId,
            $request->validated('to'),
            $request->validated('name'),
        );

        return response()->json(
            ['ok' => $result->ok, 'message' => $result->message],
            match (true) {
                $result->ok => 200,
                $result->attempted => 502,
                default => 422,
            },
        );
    }

    /**
     * The caller's IANA timezone, or null.
     *
     * Null for anything unrecognised, which DayWindow then reads as UTC — the
     * behaviour every one of these filters had before it learned about zones.
     */
    private function filterTimezone(Request $request): ?string
    {
        $tz = $request->query('tz');

        return (is_string($tz) && DayWindow::isValidTimezone($tz)) ? $tz : null;
    }
}
