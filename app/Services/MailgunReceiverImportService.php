<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CampaignReceiver;
use App\Models\CampaignReceiverImport;
use App\Support\Mail\ReceiverSource;
use App\Support\Spreadsheet\EmailSpreadsheetReader;
use App\Support\Spreadsheet\SpreadsheetScan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes an uploaded spreadsheet into a Custom Receivers list.
 *
 * The list is the import row's: a {@see \App\Models\MailgunReceiverImport}
 * writes `mailgun_receivers`, a {@see \App\Models\SendgridReceiverImport}
 * writes `sendgrid_receivers`. Duplicates are resolved within that list only;
 * the suppression check is shared, because the suppression list is.
 *
 * Mirrors {@see NewsletterImportService}: the same streaming reader, the same
 * batched writes, the same "collect failures, never abort the file" contract.
 * It does NOT share that class, because the outcomes differ — this import also
 * reports rows rejected for suppression, which the newsletter import has no
 * concept of.
 *
 * Memory is bounded by {@see EmailSpreadsheetReader::batches()}, a Generator: a
 * 100k-row file is never held in PHP. Each batch is resolved against the
 * database with TWO set queries — existing addresses and suppressed addresses —
 * rather than one query per row, which is what keeps a large import from
 * degenerating into 100k round-trips.
 */
final class MailgunReceiverImportService
{
    /** Rows per read batch. Matches the newsletter importer. */
    private const int BATCH_SIZE = 1000;

    /** Cap on stored rejection detail, so a pathological file cannot write an unbounded blob. */
    private const int MAX_REJECTED_LOGGED = 500;

    public function __construct(private readonly EmailSpreadsheetReader $reader) {}

    /**
     * Import one file, updating the import row as it goes.
     *
     * @return array{imported:int, duplicates:int, suppressed:int, rejected:int}
     */
    public function import(
        CampaignReceiverImport $import,
        string $path,
        string $extension,
    ): array {
        $model = $import->receiverModel();
        $table = (new $model())->getTable();

        /*
         * One source for the whole file: ours or somebody else's.
         *
         * The reader yields addresses, not rows — it is shared with the
         * newsletter import and deliberately knows about one column — so a
         * per-row "Source" column would mean changing what every importer
         * reads. A file IS the list in practice, which is also what makes the
         * choice meaningful at send time.
         *
         * Falls back to the column's own default, so an import that says
         * nothing files its addresses the same way every pre-existing one is
         * filed.
         */
        $sourceLabel = ($import->source_label ?? ReceiverSource::OurClients)->value;

        /*
         * THE TAGS THIS FILE APPLIES, and they apply to the whole file —
         * including addresses already on the list.
         *
         * That is the one decision here worth stating out loud. A duplicate
         * is not imported (nothing about the address changes, and the
         * `duplicates` figure still counts it), but it IS tagged, because
         * re-uploading a file to label a batch you already hold is the
         * obvious thing an operator will do and the alternative — silently
         * tagging only the new addresses — would build a half-complete
         * audience that looks complete.
         *
         * SUPPRESSED ADDRESSES ARE NOT TAGGED. They were refused at the door;
         * giving them a label would put them in an audience they can never be
         * mailed from, which is exactly the kind of number that makes an
         * operator think a campaign is broken.
         *
         * Empty for every import that predates the column, which then does
         * not run a single extra query.
         */
        $tagIds = $import->tagIds();

        $scan = new SpreadsheetScan();
        $now = Carbon::now();

        $imported = 0;
        $duplicates = 0;
        $suppressed = 0;
        $rejectedRows = [];

        foreach ($this->reader->batches($path, $extension, self::BATCH_SIZE, $scan) as $batch) {
            // The reader already normalised and de-duplicated WITHIN the file.
            // What remains is to resolve the batch against existing state.
            $emails = array_values(array_unique($batch));

            if ($emails === []) {
                continue;
            }

            // One query for addresses we already hold.
            //
            // This used to be `withTrashed()`, and had to be: a soft-deleted
            // receiver still occupied the unique index, so inserting it again
            // would throw. It also made every address an operator had deleted
            // in the panel come back as a DUPLICATE on the next upload, of a
            // row the same panel refused to show them. The lists no longer soft
            // delete (see CampaignReceiver), so a row counted here is a row
            // that is really on the list.
            $existing = $model::query()
                ->whereIn('email', $emails)
                ->pluck('email')
                ->all();

            // One query for suppressed addresses. Re-importing someone who
            // unsubscribed or hard-bounced is the single most damaging thing a
            // bulk import can do, so it is blocked at the door.
            $blocked = DB::table('mailgun_suppressions')
                ->whereIn('email', $emails)
                ->pluck('email')
                ->all();

            $existingSet = array_flip($existing);
            $blockedSet = array_flip($blocked);

            $insert = [];

            foreach ($emails as $email) {
                if (isset($blockedSet[$email])) {
                    $suppressed++;

                    if (count($rejectedRows) < self::MAX_REJECTED_LOGGED) {
                        $rejectedRows[] = $email . ' — suppressed (previously unsubscribed or bounced)';
                    }

                    continue;
                }

                if (isset($existingSet[$email])) {
                    $duplicates++;

                    continue;
                }

                $insert[] = [
                    'email'               => $email,
                    'name'                => null,
                    'source'              => CampaignReceiver::SOURCE_IMPORT,
                    'source_label'        => $sourceLabel,
                    'consent_recorded_at' => $now,
                    'unsubscribe_token'   => CampaignReceiver::newToken(),
                    'is_active'           => true,
                    'sent_count'          => 0,
                    'created_at'          => $now,
                    'updated_at'          => $now,
                ];
            }

            // Everything in this batch that is ON the list now: the rows just
            // written and the ones that were already there. Not the suppressed.
            $taggable = array_values(array_filter(
                $emails,
                static fn (string $email): bool => ! isset($blockedSet[$email]),
            ));

            if ($insert !== []) {
                // insertOrIgnore, not insert: two concurrent imports of
                // overlapping files would otherwise collide on the unique index
                // and fail the whole batch. Ignored rows are counted as
                // duplicates below, which is what they are.
                $before = count($insert);
                DB::table($table)->insertOrIgnore($insert);

                $written = $model::whereIn('email', array_column($insert, 'email'))->count();
                $imported += $written;
                $duplicates += max(0, $before - $written);
            }

            // One id lookup per batch, and only when tags were chosen — so an
            // untagged import issues exactly the queries it always did.
            if ($tagIds !== [] && $taggable !== []) {
                $model::query()
                    ->whereIn('email', $taggable)
                    ->pluck('id')
                    ->chunk(500)
                    ->each(static fn ($ids) => $model::tagMany($ids->all(), $tagIds));
            }

            // Progress is written per batch so the admin's poll shows movement
            // on a long file rather than jumping from 0 to done.
            $import->forceFill([
                'status'     => CampaignReceiverImport::STATUS_RUNNING,
                'total'      => $scan->rows,
                'imported'   => $imported,
                'duplicates' => $duplicates,
                'suppressed' => $suppressed,
                'rejected'   => $scan->invalid,
            ])->save();

            unset($batch, $emails, $existing, $blocked, $existingSet, $blockedSet, $insert, $taggable);
        }

        $import->forceFill([
            'status'        => CampaignReceiverImport::STATUS_FINISHED,
            'total'         => $scan->rows,
            'imported'      => $imported,
            'duplicates'    => $duplicates,
            'suppressed'    => $suppressed,
            'rejected'      => $scan->invalid,
            'rejected_rows' => $rejectedRows === [] ? null : Str::limit(implode("\n", $rejectedRows), 60000, ''),
            'finished_at'   => Carbon::now(),
        ])->save();

        return [
            'imported'   => $imported,
            'duplicates' => $duplicates,
            'suppressed' => $suppressed,
            'rejected'   => $scan->invalid,
        ];
    }
}
