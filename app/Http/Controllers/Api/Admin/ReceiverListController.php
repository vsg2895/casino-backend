<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\FiltersByReceiverTags;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkMailgunReceiversRequest;
use App\Http\Requests\Admin\ImportMailgunReceiversRequest;
use App\Http\Requests\Admin\ResetMailgunReceiverSendsRequest;
use App\Http\Resources\MailgunReceiverResource;
use App\Models\CampaignReceiver;
use App\Models\CampaignReceiverImport;
use App\Services\CampaignReceiverPurger;
use App\Services\MailgunReceiverSendStateResetter;
use App\Support\DayWindow;
use App\Support\Mail\ReceiverSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Admin CRUD for one Custom Receivers list.
 *
 * {@see MailgunReceiverController} and {@see SendgridReceiverController} are
 * the two lists; each names its models and import job through the hooks at the
 * bottom and keeps the route-bound actions (update, destroy, import status),
 * whose type-hinted parameters are what resolve `{mailgun_receiver}` against
 * the right table. Everything a list screen does that is not bound to a row
 * lives here, once, so the two screens cannot drift into filtering, counting or
 * importing differently.
 *
 * Shaped after {@see NewsletterController} — paginated listing, a dedicated
 * COUNT endpoint so the badge never rides on the paginated query, a queued
 * import polled through its own row. Nothing here reads or writes the newsletter
 * tables.
 */
abstract class ReceiverListController extends Controller
{
    // The tag picker, read the same way here and on the warmup screen.
    use FiltersByReceiverTags;

    private const int DEFAULT_PER_PAGE = 50;

    private const int MAX_PER_PAGE = 200;

    /** @return class-string<CampaignReceiver> */
    abstract protected function receiverModel(): string;

    /** @return class-string<CampaignReceiverImport> */
    abstract protected function importModel(): string;

    /** Queue the job that processes a staged import row. */
    abstract protected function dispatchImport(int $importId): void;

    /** Local-disk directory uploads are staged in until the job reads them. */
    abstract protected function importDirectory(): string;

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(
            max($request->integer('per_page') ?: self::DEFAULT_PER_PAGE, 1),
            self::MAX_PER_PAGE,
        );

        return MailgunReceiverResource::collection(
            // `tags` eager-loaded: the listing shows them, and without this
            // a page of 50 rows is 50 extra queries.
            $this->filtered($request)->with('tags')->latest('id')->simplePaginate($perPage),
        );
    }

    /** Total matching the current filters, as a dedicated COUNT. */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->filtered($request)->count()]);
    }

    /**
     * Bulk delete — PERMANENT, like every other delete on these lists.
     *
     * Chunked statements rather than a loop of model saves: the admin can select
     * thousands of rows, and N queries would time out the request.
     *
     * Activate/deactivate used to live here and no longer do. Every receiver is
     * sendable now, so "deactivate" would have left a row on the list that looks
     * present but is never mailed — a state with no honest meaning. Removing an
     * address from the audience means deleting it; opting a person out means
     * their unsubscribe, which no admin action may forge.
     */
    public function bulk(BulkMailgunReceiversRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $model = $this->receiverModel();
        /** @var list<int> $ids */
        $ids = $validated['ids'];

        $result = (new CampaignReceiverPurger($model))->purge(
            static fn (): Builder => $model::query()->whereIn('id', $ids),
        );

        return response()->json(['affected' => $result['deleted']]);
    }

    /**
     * Clear "Last sent" and "Sent" on every receiver of THIS list.
     *
     * Deliberately takes no id list. This is the whole-list reset the artisan
     * command performs, exposed for the button on the credentials screen; both
     * go through {@see MailgunReceiverSendStateResetter}, so the panel and the
     * CLI cannot drift into resetting different things.
     *
     * Clearing `last_sent_at` drops the cooldown filter for everyone, so the next
     * campaign can mail the whole list. The confirmation lives in the admin
     * dialog — by the time this runs, the answer was yes.
     */
    public function resetSends(ResetMailgunReceiverSendsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $resetter = new MailgunReceiverSendStateResetter($this->receiverModel());

        $affected = $resetter->reset((bool) ($validated['clear_errors'] ?? false));

        return response()->json(['affected' => $affected]);
    }

    /**
     * Stage an uploaded spreadsheet and queue the import.
     *
     * The file is written to the local disk and only its id is queued, so the
     * queue payload never carries megabytes of spreadsheet. The admin polls the
     * import-status endpoint until `finished_at`.
     */
    public function import(ImportMailgunReceiversRequest $request): JsonResponse
    {
        $file = $request->file('file');
        $path = $file->store($this->importDirectory(), 'local');
        $importModel = $this->importModel();

        $import = $importModel::create([
            'user_id' => $request->user()?->id,
            'filename' => $file->getClientOriginalName(),
            // Stamped on every row the job writes. Stored here rather than
            // passed to the job because the upload and the processing are two
            // requests, and the choice belongs to the upload.
            'source_label' => $request->validated()['source_label'] ?? ReceiverSource::DEFAULT,
            // Likewise the tags: the operator picks them on the upload form
            // and the job that runs minutes later is the thing that applies
            // them. An empty selection stores an empty list and tags nothing.
            'tag_ids' => $request->tagIds(),
            'path' => $path,
            'status' => CampaignReceiverImport::STATUS_QUEUED,
        ]);

        $this->dispatchImport((int) $import->id);

        return response()->json(['data' => $import], Response::HTTP_ACCEPTED);
    }

    /**
     * The two sources, each with how many addresses of THIS list carry it.
     *
     * Drives the pickers: the Receivers filter and the "Send to sources"
     * control on the credentials screen. The VALUES come from the enum — a
     * closed set — while the counts come from the table, so the control can say
     * how much is behind each option before it is chosen.
     */
    public function sources(): JsonResponse
    {
        $model = $this->receiverModel();

        $counts = $model::query()
            ->selectRaw('source_label, COUNT(*) as total')
            ->groupBy('source_label')
            ->pluck('total', 'source_label');

        $sources = array_map(
            static fn (ReceiverSource $source): array => [
                'value' => $source->value,
                'label' => $source->label(),
                // Present even at zero: an option that disappears when its list
                // empties is an option an operator cannot plan with.
                'total' => (int) ($counts[$source->value] ?? 0),
            ],
            ReceiverSource::cases(),
        );

        return response()->json(['data' => ['sources' => $sources]]);
    }

    /** @param  array<string, mixed>  $validated */
    protected function storeReceiver(array $validated): JsonResponse
    {
        $model = $this->receiverModel();

        $receiver = $model::create([
            ...$validated,
            'source' => CampaignReceiver::SOURCE_MANUAL,
            'consent_recorded_at' => now(),
            // Every receiver is active. There is no half-member of this list:
            // an address is either on it and mailed, or removed.
            'is_active' => true,
        ]);

        return (new MailgunReceiverResource($receiver))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /** @param  array<string, mixed>  $validated */
    protected function updateReceiver(CampaignReceiver $receiver, array $validated): MailgunReceiverResource
    {
        $receiver->update([...$validated, 'is_active' => true]);

        return new MailgunReceiverResource($receiver);
    }

    /**
     * Permanent delete — the row is gone from the table.
     *
     * This used to be a soft delete, on the argument that keeping the row kept
     * its place in the unique index on `email`, so a later re-import was
     * reported as a duplicate rather than quietly resurrecting someone who was
     * removed on purpose. The argument was wrong about which of those an
     * operator sees. The importer must read soft-deleted rows — they still hold
     * the index — so it counted every one of them as a duplicate, while the
     * listing and the COUNT hid them: clearing a list in this panel and
     * re-uploading the same file reported "Receivers 0 / Imported 0 /
     * Duplicates 52", and nothing in the admin could undo it.
     *
     * What actually needed protecting was the opt-out, not the row, and
     * {@see CampaignReceiverPurger} carries that to `mailgun_suppressions`
     * before deleting — so an unsubscribed address stays unmailable through any
     * future import, while an ordinary address becomes importable again, which
     * is what "delete" has to mean on a screen with an Import button next to it.
     */
    protected function destroyReceiver(CampaignReceiver $receiver): JsonResponse
    {
        $model = $this->receiverModel();
        $id = (int) $receiver->getKey();

        (new CampaignReceiverPurger($model))->purge(
            static fn (): Builder => $model::query()->whereKey($id),
        );

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * The filter set, shared by the listing and the count so the two can never
     * disagree about how many rows match.
     */
    private function filtered(Request $request): Builder
    {
        $model = $this->receiverModel();
        $query = $model::query()->search($request->query('search'));

        // No `active` filter: every receiver is active, so it would only ever
        // return everything or nothing.

        if (in_array($request->query('source'), CampaignReceiver::SOURCES, true)) {
            $query->where('source', $request->query('source'));
        }

        // Whose list an address came from. An unrecognised value is ignored
        // rather than matched, so a stale link shows everything instead of
        // nothing.
        $source = ReceiverSource::parse($request->query('source_label'));

        if ($source !== null) {
            $query->where('source_label', $source->value);
        }

        /*
         * TAGS, and "no tags" as a choice of its own.
         *
         * The same audience the schedule form's tag picker describes, through
         * the same scope — so an operator can read what a filtered page shows
         * against what a schedule with that selection would mail, rather than
         * two screens answering "who is in this tag" differently.
         *
         * An empty selection filters nothing, exactly as `source` does above.
         * `untagged=1` alone is the addresses carrying no tag at all; with tag
         * ids it is OR'd with them, because that is what this control means
         * everywhere else in the admin.
         */
        $this->applyTagFilter($query, $request);

        // Has this address been mailed at all?
        //
        // Keyed on `last_sent_at` and NOT on `sent_count`, so this filter and the
        // date range below can never disagree: both read the one column, and the
        // reset action clears them together. `sent_count` counts sends, which is
        // the same answer today and one schema change away from not being.
        $sent = $request->query('sent');

        if ($sent === 'yes') {
            $query->whereNotNull('last_sent_at');
        } elseif ($sent === 'no') {
            $query->whereNull('last_sent_at');
        }

        // Last-sent date range, inclusive of both days.
        //
        // Compared as DATETIMES against day boundaries rather than with
        // whereDate(): wrapping the column in DATE() would make the
        // `last_sent_at` index unusable and turn every filtered page into a
        // full scan of the list.
        /*
         * Resolved in the OPERATOR'S zone, then compared against the UTC
         * column. Without the zone a calendar day was read as UTC midnight, so
         * an operator east of Greenwich lost the first hours of their own day
         * out of every window while the table — which renders `last_sent_at` in
         * local time — still showed those rows. Absent `tz` falls back to UTC,
         * exactly as before. See App\Support\DayWindow.
         */
        $tz = $request->query('tz');
        $tz = (is_string($tz) && DayWindow::isValidTimezone($tz)) ? $tz : null;

        if ($from = DayWindow::startUtc($this->dayString($request->query('last_sent_from')), $tz)) {
            $query->where('last_sent_at', '>=', $from);
        }

        if ($to = DayWindow::endUtc($this->dayString($request->query('last_sent_to')), $tz)) {
            $query->where('last_sent_at', '<=', $to);
        }

        return $query;
    }

    /**
     * A filter date, or null when the value is absent or unparseable.
     *
     * Lenient on purpose, matching how `source` is handled above: a junk value in
     * a query string filters nothing rather than 422-ing a listing. The admin
     * sends ISO dates from its own picker, so a bad one means a hand-edited URL.
     */
    private function dayString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
