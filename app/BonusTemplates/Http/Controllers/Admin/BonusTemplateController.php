<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Controllers\Admin;

use App\BonusTemplates\Http\Requests\PreviewBonusTemplateRequest;
use App\BonusTemplates\Http\Requests\SendTestBonusTemplateRequest;
use App\BonusTemplates\Http\Requests\SendTestDraftBonusTemplateRequest;
use App\BonusTemplates\Http\Requests\StoreBonusTemplateRequest;
use App\BonusTemplates\Http\Requests\UpdateBonusTemplateRequest;
use App\BonusTemplates\Http\Resources\BonusOptionResource;
use App\BonusTemplates\Http\Resources\BonusTemplateResource;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusSnapshot;
use App\BonusTemplates\Services\BonusTemplateEmailService;
use App\BonusTemplates\Services\BonusTemplateTestSender;
use App\Http\Controllers\Controller;
use App\Models\SpecialOffer;
use App\Models\SitePromotionEmail;
use App\Models\Site;
use App\Services\Mail\PromotionTestSendResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Bonus Template Builder — the campaigns themselves.
 *
 * Thin by the project's convention: Form Request in, service out, Resource
 * back. The one piece of real logic kept here is the SNAPSHOT RULE, because it
 * belongs to saving rather than to sending:
 *
 *   • creating a template freezes the chosen bonus;
 *   • changing the bonus re-freezes it;
 *   • leaving the bonus alone leaves the snapshot alone, even when the offer
 *     has since been edited.
 *
 * That last line is the whole reason the column exists. An operator editing an
 * offer must not silently rewrite copy that has already reached half a list,
 * nor change what the other half is about to receive. {@see refreshBonus()} is
 * the deliberate way to take the new values.
 */
class BonusTemplateController extends Controller
{
    /** Rows per page in the listing. */
    private const int PER_PAGE = 25;

    private const int MAX_PER_PAGE = 100;

    /**
     * Every campaign, newest first.
     *
     * The three send counts ride along as `withCount` subqueries — one query
     * for the page rather than three per row, which is the N+1 that stays
     * invisible until there are a dozen campaigns.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page') ?: self::PER_PAGE, 1), self::MAX_PER_PAGE);

        $templates = BonusTemplate::query()
            // The whole bonus, not three columns: the resource compares every
            // snapshot field against the live offer to decide whether
            // "Refresh from bonus" is worth offering, and a constrained select
            // would leave those fields null and mark every row stale.
            // `recipientSites` too: the list screen prints "N selected sites",
            // and an unloaded relation makes the resource omit the ids, which
            // the screen reads as a selection of zero.
            ->with(['site:id,name,slug,domain', 'bonus', 'bonus.casino:id,name,affiliate_url', 'bonus.casino.sites:id', 'recipientSites:id'])
            ->withCount(['sentSends', 'failedSends', 'queuedSends'])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->query('search')));
                $query->where('name', 'like', '%' . $term . '%');
            })
            ->when($request->filled('site_id'), fn ($q) => $q->where('site_id', $request->integer('site_id')))
            ->when(
                $request->query('status') === 'active',
                fn ($q) => $q->where('is_active', true),
            )
            ->when(
                $request->query('status') === 'paused',
                fn ($q) => $q->where('is_active', false),
            )
            ->orderByDesc('id')
            ->simplePaginate($perPage);

        return BonusTemplateResource::collection($templates);
    }

    /**
     * How many campaigns match the filters.
     *
     * A dedicated COUNT, like every other listing here: the screen holds one
     * page, so counting the rows in hand would be wrong the moment there is a
     * second one.
     */
    public function count(Request $request): JsonResponse
    {
        $base = BonusTemplate::query()
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->query('search')));
                $query->where('name', 'like', '%' . $term . '%');
            })
            ->when($request->filled('site_id'), fn ($q) => $q->where('site_id', $request->integer('site_id')));

        return response()->json([
            'total'  => (clone $base)->count(),
            'active' => (clone $base)->where('is_active', true)->count(),
        ]);
    }

    public function show(BonusTemplate $bonusTemplate): JsonResponse
    {
        return response()->json([
            'data' => new BonusTemplateResource($this->loaded($bonusTemplate)),
        ]);
    }

    /**
     * Create a campaign. Paused, always.
     *
     * `is_active` is not a field on the form: a new template that started
     * sending the moment it was saved would mail the list from a half-checked
     * draft. The operator previews it, tests it, then presses Activate — which
     * is also what stamps the backfill line.
     */
    public function store(StoreBonusTemplateRequest $request): JsonResponse
    {
        $data = $request->validated();

        $template = DB::transaction(function () use ($data): BonusTemplate {
            $template = new BonusTemplate($this->fields($data));
            $template->bonus_snapshot = BonusSnapshot::take(
                $this->bonusFor($data['bonus_id'] ?? null),
                (int) $data['site_id'],
            );
            $template->is_active = false;
            $template->save();

            $this->syncRecipientSites($template, $data);

            return $template;
        });

        return response()->json(['data' => new BonusTemplateResource($this->loaded($template))], 201);
    }

    /**
     * Save edits.
     *
     * Note what re-snapshots and what does not: the snapshot is retaken ONLY
     * when `bonus_id` actually changes value. Saving the same bonus after it
     * was edited elsewhere keeps the frozen copy, which is the behaviour the
     * whole snapshot design exists for.
     */
    public function update(UpdateBonusTemplateRequest $request, BonusTemplate $bonusTemplate): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $bonusTemplate): void {
            $changingBonus = array_key_exists('bonus_id', $data)
                && (int) ($data['bonus_id'] ?? 0) !== (int) ($bonusTemplate->bonus_id ?? 0);

            // The brand decides the offer link, so moving the campaign to
            // another site has to move the link with it — and ONLY the link.
            // See BonusSnapshot::relink().
            $changingBrand = array_key_exists('site_id', $data)
                && (int) $data['site_id'] !== (int) $bonusTemplate->site_id;

            $bonusTemplate->fill($this->fields($data));

            if ($changingBonus) {
                $bonusTemplate->bonus_snapshot = BonusSnapshot::take(
                    $this->bonusFor($data['bonus_id'] ?? null),
                    (int) $bonusTemplate->site_id,
                );
            } elseif ($changingBrand) {
                $bonusTemplate->bonus_snapshot = BonusSnapshot::relink(
                    $bonusTemplate->bonus_snapshot ?? [],
                    $this->bonusFor($bonusTemplate->bonus_id),
                    (int) $bonusTemplate->site_id,
                );
            }

            $bonusTemplate->save();

            $this->syncRecipientSites($bonusTemplate, $data);
        });

        return response()->json(['data' => new BonusTemplateResource($this->loaded($bonusTemplate->refresh()))]);
    }

    /**
     * Soft-delete a campaign.
     *
     * Soft, so the send history keeps its subject: `bonus_template_sends` rows
     * cascade on a HARD delete, and losing the record of who was mailed is not
     * something a delete button should quietly do.
     */
    public function destroy(BonusTemplate $bonusTemplate): JsonResponse
    {
        $bonusTemplate->delete();

        return response()->json(null, 204);
    }

    /**
     * Copy a campaign, paused, with no send history.
     *
     * The copy keeps the SNAPSHOT rather than re-reading the bonus: duplicating
     * is how an operator makes a variant of a message that is already going
     * out, and that variant should start from the same words.
     */
    public function duplicate(BonusTemplate $bonusTemplate): JsonResponse
    {
        $copy = DB::transaction(function () use ($bonusTemplate): BonusTemplate {
            $copy = $bonusTemplate->replicate([
                'is_active',
                'activated_at',
                'created_at',
                'updated_at',
                'deleted_at',
            ]);

            $copy->name = $this->copyName($bonusTemplate->name);
            $copy->is_active = false;
            $copy->activated_at = null;
            $copy->save();

            // The pivot is not replicated by `replicate()`, so the recipient
            // selection has to be copied explicitly or a `selected_sites` copy
            // would reach nobody.
            $ids = $bonusTemplate->recipientSites()->pluck('sites.id')->all();

            if ($ids !== []) {
                $copy->recipientSites()->sync($ids);
            }

            return $copy;
        });

        return response()->json(['data' => new BonusTemplateResource($this->loaded($copy))], 201);
    }

    /**
     * Switch a campaign on, and stamp the backfill line.
     *
     * Refuses an incomplete template with reasons rather than a bare 422: each
     * blocker is one field away from fixed, and "cannot activate" with no
     * explanation is how an operator ends up emailing support.
     */
    public function activate(BonusTemplate $bonusTemplate): JsonResponse
    {
        $bonusTemplate->loadMissing('site');
        $blockers = $bonusTemplate->activationBlockers();

        if ($blockers !== []) {
            return response()->json([
                'message'  => 'This campaign is not ready to send yet.',
                'blockers' => $blockers,
            ], 422);
        }

        $bonusTemplate->activate();

        return response()->json(['data' => new BonusTemplateResource($this->loaded($bonusTemplate->refresh()))]);
    }

    /**
     * Switch it off.
     *
     * Stops the sweep AND the mail already queued: the job re-reads `is_active`
     * before it sends, so pausing catches messages in flight rather than only
     * the next batch.
     */
    public function pause(BonusTemplate $bonusTemplate): JsonResponse
    {
        $bonusTemplate->pause();

        return response()->json(['data' => new BonusTemplateResource($this->loaded($bonusTemplate->refresh()))]);
    }

    /**
     * Re-read the live offer onto the template.
     *
     * The deliberate counterpart to the snapshot. It changes what everybody
     * NOT YET SENT will receive, and nothing about what has already gone — so
     * the admin screen says so before calling it.
     */
    public function refreshBonus(BonusTemplate $bonusTemplate): JsonResponse
    {
        if ($bonusTemplate->bonus_id === null) {
            return response()->json([
                'message' => 'This campaign has no bonus attached, so there is nothing to refresh from.',
            ], 422);
        }

        $bonus = $this->bonusFor($bonusTemplate->bonus_id);

        if ($bonus === null) {
            return response()->json([
                'message' => 'That bonus no longer exists. The frozen copy is kept — pick another bonus to change it.',
            ], 422);
        }

        $bonusTemplate->forceFill([
            'bonus_snapshot' => BonusSnapshot::take($bonus, (int) $bonusTemplate->site_id),
        ])->save();

        return response()->json(['data' => new BonusTemplateResource($this->loaded($bonusTemplate->refresh()))]);
    }

    /**
     * Render a SAVED template's current state, with the operator's unsaved
     * edits applied on top.
     *
     * The stored snapshot is used, not a fresh read of the offer: the preview
     * has to show what this campaign will actually send.
     */
    public function preview(PreviewBonusTemplateRequest $request, BonusTemplate $bonusTemplate): JsonResponse
    {
        $draft = $this->draft($request->validated(), $bonusTemplate->bonus_snapshot ?? []);

        return response()->json(['html' => app(BonusTemplateEmailService::class)->previewMail($draft)->render()]);
    }

    /**
     * Render a template that does not exist yet — the create screen's pane.
     *
     * Here the snapshot IS read fresh from the chosen bonus, because there is
     * no frozen copy yet and `store()` is about to take the same one.
     */
    public function previewDraft(PreviewBonusTemplateRequest $request): JsonResponse
    {
        $data = $request->validated();
        $snapshot = BonusSnapshot::take(
            $this->bonusFor($data['bonus_id'] ?? null),
            (int) $data['site_id'],
        );

        return response()->json([
            'html' => app(BonusTemplateEmailService::class)->previewMail($this->draft($data, $snapshot))->render(),
        ]);
    }

    /**
     * Send one test of the SAVED template through the real transport.
     *
     * Nothing is written to `bonus_template_sends` — see
     * {@see BonusTemplateTestSender}, where that decision and its reason live.
     */
    public function sendTest(
        SendTestBonusTemplateRequest $request,
        BonusTemplate $bonusTemplate,
        BonusTemplateTestSender $tester,
    ): JsonResponse {
        return $this->testResponse($tester->send(
            $bonusTemplate->load('site'),
            (string) $request->validated('to'),
            $request->validated('name') === null ? null : (string) $request->validated('name'),
        ));
    }

    /**
     * Send one test of a campaign that has NOT been saved — the create screen.
     *
     * The counterpart to {@see previewDraft()}, and it exists for the same
     * reason: everything an operator needs to check before committing a
     * campaign should be checkable before committing it. Without this, the only
     * way to see the message in a real inbox is to create the campaign first,
     * which leaves a half-finished row in the list every time somebody is only
     * trying things out.
     *
     * The snapshot is read FRESH from the chosen bonus, exactly as the preview
     * does and exactly as `store()` is about to — there is no frozen copy yet.
     *
     * Nothing is written to `bonus_template_sends`. That is true of every test
     * send here and the reason lives on {@see BonusTemplateTestSender}, but it
     * is worth saying twice for this one: a draft has no id, so a history row
     * could not even be attributed to the campaign it came from.
     */
    public function sendTestDraft(
        SendTestDraftBonusTemplateRequest $request,
        BonusTemplateTestSender $tester,
    ): JsonResponse {
        $data = $request->validated();
        $snapshot = BonusSnapshot::take(
            $this->bonusFor($data['bonus_id'] ?? null),
            (int) $data['site_id'],
        );

        return $this->testResponse($tester->send(
            $this->draft($data, $snapshot),
            (string) $data['to'],
            ($data['name'] ?? null) === null ? null : (string) $data['name'],
        ));
    }

    /**
     * One response shape for both test endpoints.
     *
     * The three outcomes are deliberately different statuses: 422 when the
     * message never left (nothing is configured, so the operator has something
     * to fix here), 502 when it was handed to the provider and the provider
     * refused it (nothing on this screen is wrong), and 200 with the credential
     * fingerprint on success.
     */
    private function testResponse(PromotionTestSendResult $result): JsonResponse
    {
        return response()->json(
            ['ok' => $result->ok, 'message' => $result->message],
            match (true) {
                $result->ok        => 200,
                $result->attempted => 502,
                default            => 422,
            },
        );
    }

    /**
     * The bonuses this builder may choose from.
     *
     * Everything EXCEPT special offers — and that exclusion is not a slug
     * comparison, because an uncategorised offer counts as a special offer too.
     * See {@see BonusSnapshot::selectable()}.
     */
    public function bonusOptions(Request $request): AnonymousResourceCollection
    {
        $offers = BonusSnapshot::selectable(SpecialOffer::query())
            ->with(['bonusCategory:id,name,slug', 'casino:id,name,affiliate_url', 'casino.sites:id'])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->query('search')));

                // The casino too, not just the title: bonus titles repeat
                // across brands, so the casino is how an operator usually
                // knows the offer — and it is what the picker invites them
                // to type.
                $query->where(static function ($q) use ($term): void {
                    $q->where('special_offers.title', 'like', '%' . $term . '%')
                        ->orWhereHas('casino', static fn ($c) => $c->where('casinos.name', 'like', '%' . $term . '%'));
                });
            })
            ->orderBy('title')
            ->get();

        return BonusOptionResource::collection($offers);
    }

    /**
     * The sender defaults a new campaign starts from, for one site.
     *
     * Read from that site's Promotion Emails row — the brief asks for the from
     * name and address to be PRE-FILLED from it, not slaved to it, so these
     * are a starting point the operator can overwrite and the template stores
     * its own copy.
     *
     * Read-only: `promotionEmail()->first()` and that feature's own defaults,
     * never `promotionEmailOrDefault()`, which would insert a row into a table
     * this module must not write to.
     */
    public function senderDefaults(Site $site): JsonResponse
    {
        $row = $site->promotionEmail()->first() ?? new SitePromotionEmail(SitePromotionEmail::defaultsFor($site));

        return response()->json([
            'data' => [
                'site_id'    => (int) $site->id,
                'from_name'  => (string) $row->from_name,
                'from_email' => (string) $row->from_email,
                'subject'    => (string) $row->subject,
            ],
        ]);
    }

    // ── internals ───────────────────────────────────────────────────────────

    /**
     * An unsaved template carrying the draft, for the preview renderer.
     *
     * The site relation is SET rather than left to lazy-load, because the
     * draft's `site_id` may differ from the stored one and the renderer reads
     * `$template->site`.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $snapshot
     */
    private function draft(array $data, array $snapshot): BonusTemplate
    {
        $template = new BonusTemplate([
            'from_name'  => (string) ($data['from_name'] ?? ''),
            'from_email' => (string) ($data['from_email'] ?? ''),
            // Every message block, from ONE list — a block missing here would
            // render in the saved email and not in the preview of it.
            ...array_intersect_key($data, array_flip(BonusTemplate::MESSAGE_FIELDS)),
        ]);

        $template->bonus_snapshot = $snapshot;
        $template->setRelation('site', Site::query()->findOrFail($data['site_id']));

        return $template;
    }

    /**
     * The editable columns, minus the pivot, which is not a column.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'name',
            'site_id',
            'bonus_id',
            'from_name',
            'from_email',
            ...BonusTemplate::MESSAGE_FIELDS,
            'audience',
            'recipient_scope',
            'delay_days',
            'include_existing',
        ]));
    }

    /**
     * The chosen sites, and ONLY under `selected_sites`.
     *
     * Switching back to `all_sites` clears the pivot: leaving a stale selection
     * behind would make a later switch back to `selected_sites` silently reuse
     * a list the operator last saw weeks ago.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncRecipientSites(BonusTemplate $template, array $data): void
    {
        if ($template->recipient_scope !== BonusTemplate::SCOPE_SELECTED) {
            $template->recipientSites()->sync([]);

            return;
        }

        // Absent on an update means "leave the stored list alone".
        if (! array_key_exists('recipient_site_ids', $data)) {
            return;
        }

        $template->recipientSites()->sync(array_values(array_unique(
            array_map(static fn (mixed $id): int => (int) $id, (array) $data['recipient_site_ids']),
        )));
    }

    /** The offer, restricted to the selectable set so nothing can slip past. */
    private function bonusFor(mixed $bonusId): ?SpecialOffer
    {
        if ($bonusId === null || $bonusId === '') {
            return null;
        }

        return BonusSnapshot::selectable(SpecialOffer::query())->whereKey($bonusId)->first();
    }

    /** "Welcome offer" → "Welcome offer (copy)", without growing forever. */
    private function copyName(string $name): string
    {
        $base = preg_replace('/\s*\(copy( \d+)?\)$/', '', $name) ?? $name;
        $candidate = $base . ' (copy)';

        for ($n = 2; BonusTemplate::withTrashed()->where('name', $candidate)->exists(); $n++) {
            $candidate = $base . ' (copy ' . $n . ')';
        }

        return mb_substr($candidate, 0, 255);
    }

    /** Everything the resource needs, in one place so no endpoint forgets a piece. */
    private function loaded(BonusTemplate $template): BonusTemplate
    {
        return $template->load(['site:id,name,slug,domain', 'bonus', 'bonus.casino:id,name,affiliate_url', 'bonus.casino.sites:id', 'recipientSites:id'])
            ->loadCount(['sentSends', 'failedSends', 'queuedSends']);
    }
}
