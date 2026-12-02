<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\WarmupEmail;
use App\Support\Spreadsheet\EmailSpreadsheetReader;
use App\Support\Spreadsheet\SpreadsheetScan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bulk-imports warmup addresses from an uploaded .xlsx / .csv.
 *
 * Parsing is the SAME {@see EmailSpreadsheetReader} the newsletter import uses —
 * header detection, normalisation, validation and in-file de-duplication are not
 * reimplemented here. What differs is the write and the reporting:
 *
 *  - writes go through insertOrIgnore against the unique `email` index, so a
 *    duplicate costs nothing and needs no existence query;
 *  - a {@see SpreadsheetScan} is threaded through the reader so the admin gets a
 *    real breakdown (rows read, imported, duplicates, invalid) rather than just
 *    a count of what landed.
 *
 * Batched and streamed: a large file neither loads into memory nor issues one
 * query per row.
 */
class WarmupImportService
{
    /** Addresses written per round-trip. */
    private const int BATCH_SIZE = 500;

    public function __construct(private readonly EmailSpreadsheetReader $reader) {}

    /**
     * @return array{rows: int, imported: int, duplicates: int, invalid: int}
     *         `duplicates` covers both repeats inside the file and addresses
     *         already on the list — from the admin's point of view they are the
     *         same outcome: nothing was added.
     */
    /**
     * @param  list<int>  $tagIds  applied to every address in the file,
     *                             including ones already on the list; empty
     *                             tags nothing and costs no extra query
     */
    public function import(string $path, string $extension, array $tagIds = []): array
    {
        $scan = new SpreadsheetScan();
        $imported = 0;

        foreach ($this->reader->batches($path, $extension, self::BATCH_SIZE, $scan) as $batch) {
            $imported += $this->writeBatch($batch);

            /*
             * Tagged AFTER the write and by EMAIL, not by the ids the insert
             * produced — because insertOrIgnore returns a count and nothing
             * else, and because the addresses that were already on the list
             * are exactly the ones a re-upload is usually meant to label.
             */
            $this->tagBatch($batch, $tagIds);
        }

        return [
            'rows'       => $scan->rows,
            'imported'   => $imported,
            'duplicates' => ($scan->valid - $imported) + $scan->duplicatesInFile,
            'invalid'    => $scan->invalid,
        ];
    }

    /**
     * Insert a batch, ignoring rows that collide with the unique index.
     *
     * insertOrIgnore returns the number of rows actually written, which is
     * exactly the "imported" figure — no follow-up count needed.
     *
     * @param  list<string>  $batch
     */
    private function writeBatch(array $batch): int
    {
        if ($batch === []) {
            return 0;
        }

        $now = Carbon::now();
        $rows = array_map(
            // The token is set HERE, not by the model's `creating` hook: a bulk
            // insertOrIgnore fires no model events, so an imported address
            // would otherwise be mailable with no way to unsubscribe. The same
            // reason MailgunReceiverImportService sets it inline.
            static fn (string $email): array => [
                'email'             => $email,
                'unsubscribe_token' => WarmupEmail::newToken(),
                'created_at'        => $now,
                'updated_at'        => $now,
            ],
            $batch,
        );

        return DB::table((new WarmupEmail())->getTable())->insertOrIgnore($rows);
    }

    /**
     * Attach the import's tags to every address of this batch that is on the
     * list — the ones just written and the ones already there.
     *
     * @param  list<string>  $batch
     * @param  list<int>  $tagIds
     */
    private function tagBatch(array $batch, array $tagIds): void
    {
        if ($tagIds === [] || $batch === []) {
            return;
        }

        WarmupEmail::query()
            ->whereIn('email', $batch)
            ->pluck('id')
            ->chunk(500)
            ->each(static fn ($ids) => WarmupEmail::tagMany($ids->all(), $tagIds));
    }
}
