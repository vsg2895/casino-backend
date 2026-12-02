<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CampaignReceiver;
use App\Models\MailgunSuppression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Permanently removes rows from a Custom Receivers list.
 *
 * ONE implementation of "delete a receiver", shared by the admin's Delete
 * button, its bulk Delete and {@see \App\Console\Commands\DeleteMailgunReceivers},
 * for the same reason {@see MailgunReceiverSendStateResetter} is shared: three
 * copies of a destructive rule is how the panel and the CLI end up destroying
 * different things.
 *
 * There is no recoverable mode. The receiver lists used to soft-delete, and the
 * cost was invisible and total: the listing hid the row, the COUNT hid the row,
 * and the importer — which must read `deleted_at` rows, because they still hold
 * the unique index on `email` — counted every one of them as a DUPLICATE. An
 * operator who cleared a list and re-uploaded the same spreadsheet got
 * "Receivers 0 / Imported 0 / Duplicates 52" and no way to fix it from the
 * panel. Deleting means deleting.
 *
 * ── Three things that must happen in the same pass, in this order ───────────
 *
 *  1. OPT-OUTS ARE CARRIED OVER FIRST. `unsubscribed_at` lives on the receiver
 *     row, so deleting the row destroys the record of that person's own
 *     decision — and with the row gone, the next import would add them back and
 *     mail them. Every matched row carrying `unsubscribed_at` is written to
 *     `mailgun_suppressions`, which is keyed by email and read by
 *     {@see CampaignReceiver::scopeNotSuppressed()}, so the opt-out outlives
 *     the row and survives any future import. A crash between the two steps
 *     must leave an extra suppression, never an address that became mailable
 *     again — which is why this is first.
 *  2. THE ROWS GO.
 *  3. THE TAG LINKS GO, after the rows. `receiver_taggables` is polymorphic, so
 *     no foreign key can cascade it, and a bulk delete fires no model events —
 *     the `deleted` hook on {@see \App\Models\Concerns\HasReceiverTags} only
 *     covers one row at a time. Links are dropped AFTER the rows on purpose: a
 *     crash in between leaves orphan links, which match nothing, where the
 *     other order would strip the tags off addresses that are still on the list.
 *
 * What the database does with the rest is in the migrations, not here:
 * `receiver_daily_claims` / `sendgrid_receiver_daily_claims` CASCADE (the claim
 * exists to stop a second send to a row that is about to not exist), while
 * `mailgun_receiver_sends`, `smtp_receiver_sends` and `sendgrid_receiver_sends`
 * are SET NULL — both denormalise `email`, so the delivery log stays readable
 * and is never destroyed to tidy a list.
 *
 * Rows go in id-ordered chunks: a 100k list neither loads into memory nor holds
 * one enormous transaction.
 */
final class CampaignReceiverPurger
{
    /** Rows removed per round-trip. */
    public const int CHUNK = 1000;

    /** @param  class-string<CampaignReceiver>  $receiverModel */
    public function __construct(private readonly string $receiverModel) {}

    /**
     * Delete everything the scope matches.
     *
     * `$scope` is a FACTORY, not a builder: each pass re-runs it and the rows it
     * matched are gone, so the set shrinks until it is empty. Handing a single
     * builder in would re-execute a query whose bindings have already been
     * consumed.
     *
     * @param  callable():Builder<CampaignReceiver>  $scope
     * @param  bool  $keepOptOuts  false only where the caller has said in so many words
     *                             that it wants the opt-outs lost
     * @param  (callable(int):void)|null  $onProgress  rows removed, per chunk
     * @return array{deleted:int, suppressed:int, halted:bool}
     */
    public function purge(callable $scope, bool $keepOptOuts = true, ?callable $onProgress = null): array
    {
        $deleted = 0;
        $suppressed = 0;

        while (true) {
            /** @var Collection<int, CampaignReceiver> $rows */
            $rows = $scope()
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get(['id', 'email', 'unsubscribed_at']);

            if ($rows->isEmpty()) {
                break;
            }

            if ($keepOptOuts) {
                $suppressed += $this->preserveOptOuts($rows);
            }

            /** @var list<int> $ids */
            $ids = $rows->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

            $removed = $this->receiverModel::query()->whereKey($ids)->delete();

            // A pass that matches rows but removes none would spin forever.
            if ($removed === 0) {
                return ['deleted' => $deleted, 'suppressed' => $suppressed, 'halted' => true];
            }

            $this->receiverModel::deleteReceiverTagLinksFor($ids);

            $deleted += $removed;

            if ($onProgress !== null) {
                $onProgress($removed);
            }
        }

        return ['deleted' => $deleted, 'suppressed' => $suppressed, 'halted' => false];
    }

    /**
     * Carry the opt-outs in this chunk over to `mailgun_suppressions`.
     *
     * insertOrIgnore, not upsert: an address already suppressed keeps the reason
     * it has. A recorded bounce or complaint is a stronger fact about
     * deliverability than "the row was deleted", and overwriting it would hide
     * why the address went unmailable in the first place.
     *
     * ONE suppression table for both lists, keyed by email — the same table
     * `scopeNotSuppressed()` reads — so an opt-out preserved here stops the
     * Mailgun list and the SendGrid list alike.
     *
     * @param  Collection<int, CampaignReceiver>  $rows
     * @return int  suppression rows actually written
     */
    private function preserveOptOuts(Collection $rows): int
    {
        $now = Carbon::now();

        $records = $rows
            ->filter(static fn (CampaignReceiver $receiver): bool => $receiver->unsubscribed_at !== null)
            ->map(static fn (CampaignReceiver $receiver): array => [
                'email'      => $receiver->email,
                'reason'     => MailgunSuppression::REASON_UNSUBSCRIBE,
                'detail'     => 'Receiver row permanently deleted on ' . $now->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();

        if ($records === []) {
            return 0;
        }

        return MailgunSuppression::query()->insertOrIgnore($records);
    }
}
