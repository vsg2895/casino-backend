<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreEmailScheduleRequest;
use App\Http\Requests\Admin\UpdateEmailScheduleRequest;
use App\Http\Resources\EmailScheduleResource;
use App\Jobs\SendScheduledPromotionJob;
use App\Models\EmailSchedule;
use App\Services\ScheduleRecipientService;
use App\Support\CsvExport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Admin CRUD for scheduled promotion campaigns, plus an on-demand "run now"
 * that queues the campaign immediately (handy for verifying a schedule).
 */
class EmailScheduleController extends Controller
{
    /** What every single-schedule response carries. */
    private const array RELATIONS = ['site', 'sendgridKey', 'mailgunKey', 'tags'];

    /** Rows per page when the admin asks for none. */
    private const PER_PAGE = 50;

    /** Ceiling on `?per_page`, so one request cannot ask for the whole table. */
    private const MAX_PER_PAGE = 200;

    /** `per_page` is honoured because the admin table offers a rows-per-page control. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page') ?: self::PER_PAGE, 1), self::MAX_PER_PAGE);

        // No COUNT here: the screen's total comes from count() below.
        return EmailScheduleResource::collection(
            EmailSchedule::with(['site', 'sendgridKey', 'mailgunKey', 'tags'])->latest()->simplePaginate($perPage),
        );
    }

    /** Total schedules, as a dedicated COUNT. The listing has no filters, so neither has this. */
    public function count(): JsonResponse
    {
        return response()->json(['total' => EmailSchedule::query()->count()]);
    }

    public function store(StoreEmailScheduleRequest $request): JsonResponse
    {
        $data = $request->validated();
        unset($data['tag_ids']);

        $schedule = EmailSchedule::create($data);
        $this->syncTags($schedule, $request);

        return (new EmailScheduleResource($schedule->load(self::RELATIONS)))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateEmailScheduleRequest $request, EmailSchedule $schedule): EmailScheduleResource
    {
        $data = $request->validated();
        unset($data['tag_ids']);

        /*
         * RESCHEDULING A ONE-OFF CLEARS ITS RUN.
         *
         * `last_run_at` is what makes a one-off fire exactly once, so a
         * campaign that already went out would ignore a new date forever —
         * the admin would move the date, save, and watch nothing happen with
         * no explanation. Moving the date is an explicit "run it again at
         * this moment", so the claim is released with it.
         *
         * Scoped to one-offs and to a date that actually CHANGED: a recurring
         * schedule's last_run_at is never touched here, and neither is a
         * one-off being edited for any other reason. Re-running is still
         * guarded — the dispatcher's claim is atomic and the admin's Run now
         * takes the same lock.
         */
        // Decided BEFORE the fill, while run_once_at still holds the stored
        // value — afterwards the model carries the incoming one and the
        // comparison would always say "unchanged".
        $moved = ($data['frequency'] ?? null) === EmailSchedule::FREQ_ONCE
            && $this->oneOffMoved($schedule, $data);

        // fill(), not forceFill(): the validated payload goes through the
        // model's own mass-assignment guard exactly as it did before. Only
        // `last_run_at` — which is deliberately not fillable — is forced, and
        // only in this one case.
        $schedule->fill($data);

        if ($moved) {
            $schedule->forceFill(['last_run_at' => null]);
        }

        $schedule->save();
        $this->syncTags($schedule, $request);

        return new EmailScheduleResource($schedule->load(self::RELATIONS));
    }

    /**
     * Replace the schedule's tag selection.
     *
     * Absent `tag_ids` leaves the selection alone; an empty array clears it.
     * The two are different on purpose — a client that does not know about
     * tags must not silently un-tag a campaign by saving the form.
     */
    private function syncTags(EmailSchedule $schedule, StoreEmailScheduleRequest $request): void
    {
        if (! $request->has('tag_ids')) {
            return;
        }

        // Newsletters carry no tags; validation refuses the pair, and this
        // keeps a switch of audience from leaving a selection behind.
        $schedule->tags()->sync(
            $schedule->audienceModel() === null ? [] : $request->filledTagIds()
        );

        $schedule->load('tags');
    }

    /** Whether an update moves a one-off campaign to a different minute. */
    private function oneOffMoved(EmailSchedule $schedule, array $data): bool
    {
        $incoming = $data['run_once_at'] ?? null;

        if ($incoming === null) {
            return false;
        }

        $incoming = strtotime(is_string($incoming) ? $incoming : (string) $incoming);
        $stored = $schedule->run_once_at?->getTimestamp();

        return $incoming !== false
            && ($stored === null || intdiv($incoming, 60) !== intdiv($stored, 60));
    }

    public function destroy(EmailSchedule $schedule): JsonResponse
    {
        $schedule->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Who would receive this campaign if it ran right now.
     *
     * Resolved by {@see ScheduleRecipientService} — the SAME query the send
     * itself uses — so the number shown here is the number that will be mailed.
     * Always reads live data (no caching). Returns the exact total plus a small
     * sample for the table; the full list is available via {@see exportRecipients()}.
     */
    public function recipients(Request $request, EmailSchedule $schedule, ScheduleRecipientService $recipients): JsonResponse
    {
        // Bounded so a preview can never pull an unbounded list into memory.
        $sampleSize = min(max($request->integer('sample', 25), 1), 200);

        return response()->json([
            'data' => [
                'count'       => $recipients->count($schedule),
                'sample_size' => $sampleSize,
                'audience'    => $schedule->audienceKey(),
                'sample'      => $recipients->sample($schedule, $sampleSize)
                    ->map(fn (Model $row): array => [
                        'email'      => $row->email,
                        'created_at' => $row->created_at?->toDateTimeString(),
                    ])->all(),
                'generated_at' => now()->toDateTimeString(),
            ],
        ]);
    }

    /**
     * Stream the full recipient list as CSV — email + created_at only.
     *
     * Same resolver as the preview and the send, streamed row by row so a
     * 50k-recipient export never materialises in memory.
     */
    public function exportRecipients(EmailSchedule $schedule, ScheduleRecipientService $recipients): StreamedResponse
    {
        $filename = 'schedule-' . $schedule->id . '-recipients-' . now()->format('Ymd-His') . '.csv';

        Log::info('Schedule recipients exported', [
            'schedule_id' => $schedule->id,
            'site_id'     => $schedule->site_id,
            'admin_id'    => auth()->id(),
        ]);

        return CsvExport::download($filename, ['email', 'created_at'], $recipients->exportRows($schedule));
    }

    /**
     * Queue this campaign immediately, regardless of its cadence.
     *
     * Guarded three ways, because this button can mean 50k emails:
     *  - the conditions the fan-out would silently return on (paused schedule,
     *    promotion template switched off) are reported here instead, so the
     *    admin is never told "queued" when nothing will be sent;
     *  - a lock keeps one campaign in flight per schedule, so a double-click or
     *    two admins on the same screen cannot fan out the same audience twice.
     *    The fan-out releases it when it finishes;
     *  - `last_run_at` is stamped, so the scheduler will not also fire this
     *    schedule during the same minute.
     */
    public function run(EmailSchedule $schedule): JsonResponse
    {
        if (! $schedule->active) {
            return $this->refuse('This schedule is paused. Activate it before running the campaign.');
        }

        $site = $schedule->site;

        if ($site === null) {
            return $this->refuse('This schedule has no site attached.');
        }

        // Whichever template this schedule sends has to be able to send: the
        // site's stored one switched on, or a custom schedule's own body saved.
        $templateBlocker = $schedule->templateBlocker($site);

        if ($templateBlocker !== null) {
            return $this->refuse($templateBlocker);
        }

        if ($schedule->runBlocker() !== null) {
            return $this->refuse($schedule->runBlocker());
        }

        // Held for the fan-out's lifetime; the job releases it on completion or
        // failure, and the TTL covers a worker that dies outright.
        $lock = Cache::lock(
            SendScheduledPromotionJob::runLockKey($schedule->id),
            (int) config('promotions.fan_out_timeout', 900),
        );

        if (! $lock->get()) {
            return response()->json([
                'ok'      => false,
                'message' => 'This campaign is already running. Wait for it to finish before starting another.',
            ], Response::HTTP_CONFLICT);
        }

        // Stamp first: if the dispatch throws, the scheduler must not pick the
        // same minute up and send a second time.
        $schedule->forceFill(['last_run_at' => now()])->save();

        try {
            SendScheduledPromotionJob::dispatch($schedule->id, $lock->owner());
        } catch (Throwable $e) {
            $lock->release();

            Log::error('Manual promotion run could not be queued', [
                'schedule_id' => $schedule->id,
                'admin_id'    => auth()->id(),
                'error'       => $e->getMessage(),
            ]);

            return $this->refuse('The campaign could not be queued. Check the queue connection and try again.');
        }

        Log::info('Promotion campaign queued manually', [
            'schedule_id' => $schedule->id,
            'site_id'     => $schedule->site_id,
            'admin_id'    => auth()->id(),
        ]);

        return response()->json([
            'ok'      => true,
            'message' => 'Campaign queued for ' . $site->name . '.',
        ]);
    }

    /** A refused run: 422 with the reason, and nothing queued. */
    private function refuse(string $message): JsonResponse
    {
        return response()->json(
            ['ok' => false, 'message' => $message],
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
