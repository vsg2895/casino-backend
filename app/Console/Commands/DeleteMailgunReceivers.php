<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CampaignReceiver;
use App\Models\MailgunReceiver;
use App\Services\CampaignReceiverPurger;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Removes addresses from a Custom Receivers list in bulk — a real
 * `DELETE FROM mailgun_receivers`, or, with `--list=sendgrid`, from
 * `sendgrid_receivers`.
 *
 *   php artisan mailgun:delete-receivers                        → the whole list
 *   php artisan mailgun:delete-receivers --email=a@b.com        → one address (repeatable)
 *   php artisan mailgun:delete-receivers --unsubscribed         → only those who opted out
 *   php artisan mailgun:delete-receivers --since=2026-09-01     → only rows added since that day
 *   php artisan mailgun:delete-receivers --dry-run              → report, write nothing
 *   php artisan mailgun:delete-receivers --force                → no confirmation prompt
 *   php artisan mailgun:delete-receivers --list=sendgrid        → the SendGrid list instead
 *
 * Filters are optional and compose; omitting them all targets every receiver on
 * the list.
 *
 * EVERY DELETE ON THESE LISTS IS PERMANENT, here and in the admin alike. The
 * lists used to soft-delete and no longer do: a `deleted_at` row still held the
 * unique index on `email`, so the importer counted it as a DUPLICATE while the
 * listing and the COUNT hid it — "Receivers 0 / Imported 0 / Duplicates 52" from
 * a panel with no way to clear it. The `--trashed` option that swept those rows
 * up went with the column; there are no trashed rows to sweep.
 *
 * This command and the admin's Delete button are the same code —
 * {@see CampaignReceiverPurger} — so the panel and the CLI cannot drift into
 * destroying different things. What that code guarantees, and why (the opt-out
 * carried to `mailgun_suppressions`, the tag links, the FK rules on the claim
 * and history tables), is documented there rather than repeated here.
 * `--forget-opt-outs` is the one thing this command adds, and it is the only way
 * to make a delete lose an opt-out.
 *
 * Rows go in chunks, so a 100k list neither loads into memory nor holds one
 * enormous transaction.
 */
class DeleteMailgunReceivers extends Command
{
    protected $signature = 'mailgun:delete-receivers
        {--list=mailgun : Which Custom Receivers list: mailgun or sendgrid}
        {--email=* : Only this address (repeatable). Matched after the same lowercase+trim the column stores.}
        {--unsubscribed : Only receivers who opted out}
        {--since= : Only receivers created on or after this date (Y-m-d)}
        {--forget-opt-outs : Do NOT carry opted-out addresses over to the suppression list}
        {--dry-run : Report what would be deleted and change nothing}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Delete Custom Receivers in bulk, carrying opt-outs over to the suppression list';

    /** Addresses listed by --dry-run before the count. */
    private const int SAMPLE = 10;

    public function handle(): int
    {
        if (CampaignReceiver::forList((string) $this->option('list')) === null) {
            $this->error('Unknown --list value. Use --list=mailgun or --list=sendgrid.');

            return self::INVALID;
        }

        try {
            $since = $this->since();
        } catch (InvalidFormatException) {
            $this->error('Invalid --since value. Use the Y-m-d format, e.g. --since=2026-09-01.');

            return self::INVALID;
        }

        $emails = $this->emails();
        $total  = $this->query($emails, $since)->count();

        if ($emails !== [] && $total < count($emails)) {
            // A typo in an address must not read as "already gone". Report the
            // misses by name and let the run continue with the hits.
            $this->reportUnmatched($emails);
        }

        if ($total === 0) {
            $this->info('No matching receiver — nothing to delete.');

            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $this->reportDryRun($emails, $since, $total);

            return self::SUCCESS;
        }

        if (! $this->confirmDeletion($emails, $since, $total)) {
            return self::SUCCESS;
        }

        [$deleted, $suppressed] = $this->deleteInChunks($emails, $since, $total);

        $this->newLine();
        $this->info(sprintf('Deleted %d receiver(s).', $deleted));

        if ($suppressed > 0) {
            $this->info(sprintf(
                'Carried %d opt-out(s) over to the suppression list, so those addresses stay unmailable.',
                $suppressed,
            ));
        }

        $this->comment('Send history is intact (receiver id nulled). These addresses can be imported again.');

        return self::SUCCESS;
    }

    // ── Options ──────────────────────────────────────────────────────────────

    /**
     * The --email values, normalised the way the column stores them.
     *
     * Without the same lowercase+trim the model applies on write, `--email=A@X.com`
     * would match nothing while looking like a perfectly good address.
     *
     * @return list<string>
     */
    private function emails(): array
    {
        /** @var list<string> $raw */
        $raw = (array) $this->option('email');

        return collect($raw)
            ->map(static fn (string $email): string => Str::lower(trim($email)))
            ->filter(static fn (string $email): bool => $email !== '')
            ->unique()
            ->values()
            ->all();
    }

    /** The --since option as a start-of-day instant, or null when omitted. */
    private function since(): ?Carbon
    {
        $raw = trim((string) $this->option('since'));

        if ($raw === '') {
            return null;
        }

        // '!' resets every unparsed field, so the result is exactly 00:00:00 of
        // that day. The round-trip check rejects input Carbon would otherwise
        // accept loosely (e.g. '2026-9-1' or '2026-13-01').
        $date = Carbon::createFromFormat('!Y-m-d', $raw);

        if ($date->format('Y-m-d') !== $raw) {
            throw new InvalidFormatException("Not a Y-m-d date: {$raw}");
        }

        return $date;
    }

    // ── Selection ────────────────────────────────────────────────────────────

    /**
     * The set to delete.
     *
     * Built fresh on every call, including once per chunk of the purge: the
     * rows a pass removed are gone, so the same query returns the next of them
     * until it returns none.
     *
     * @param  list<string>  $emails
     * @return Builder<CampaignReceiver>
     */
    private function query(array $emails, ?Carbon $since): Builder
    {
        $query = $this->model()::query();

        if ($emails !== []) {
            $query->whereIn('email', $emails);
        }

        if ((bool) $this->option('unsubscribed')) {
            $query->whereNotNull('unsubscribed_at');
        }

        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        return $query;
    }

    // ── Reporting ────────────────────────────────────────────────────────────

    /** @param  list<string>  $emails */
    private function reportUnmatched(array $emails): void
    {
        $found = $this->model()::query()
            ->whereIn('email', $emails)
            ->pluck('email')
            ->all();

        $missing = array_values(array_diff($emails, $found));

        if ($missing !== []) {
            $this->warn('Not on the receiver list: ' . implode(', ', $missing));
        }
    }

    /**
     * What a real run would do, as numbers. Writes nothing.
     *
     * @param  list<string>  $emails
     */
    private function reportDryRun(array $emails, ?Carbon $since, int $total): void
    {
        $this->info('Dry run — nothing was deleted.');
        $this->line($this->scope($emails, $since));
        $this->line(sprintf('  Would permanently delete: %d receiver(s)', $total));

        $optOuts = $this->query($emails, $since)->whereNotNull('unsubscribed_at')->count();

        $this->line($this->keepsOptOuts()
            ? sprintf('  Opt-outs carried to the suppression list: %d', $optOuts)
            : sprintf('  Opt-outs that would be LOST (--forget-opt-outs): %d', $optOuts));

        $sample = $this->query($emails, $since)
            ->orderBy('id')
            ->limit(self::SAMPLE)
            ->pluck('email');

        if ($sample->isNotEmpty()) {
            $this->newLine();
            $this->line('  First ' . $sample->count() . ':');
            $sample->each(fn (string $email): mixed => $this->line('    ' . $email));

            if ($total > $sample->count()) {
                $this->line(sprintf('    … and %d more', $total - $sample->count()));
            }
        }
    }

    /**
     * Show the blast radius and get a yes, unless --force was passed.
     *
     * @param  list<string>  $emails
     */
    private function confirmDeletion(array $emails, ?Carbon $since, int $total): bool
    {
        $this->warn(sprintf(
            'About to PERMANENTLY delete %d receiver row(s) from the database.',
            $total,
        ));
        $this->warn($this->scope($emails, $since));
        $this->warn('These addresses lose their place in the unique index, so a future import can add them again.');

        if (! $this->keepsOptOuts()) {
            $this->warn('--forget-opt-outs: unsubscribed addresses will NOT be suppressed, so a re-import could mail them.');
        }

        if ($this->option('force')) {
            return true;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Refusing to delete without confirmation. Pass --force when running non-interactively.');

            return false;
        }

        if (! $this->confirm('Proceed?', false)) {
            $this->info('Aborted; nothing was deleted.');

            return false;
        }

        return true;
    }

    /**
     * One line naming the filters in force, so neither the prompt nor the dry run
     * can describe a different set than the one the query builds.
     *
     * @param  list<string>  $emails
     */
    private function scope(array $emails, ?Carbon $since): string
    {
        $parts = [];

        if ($emails !== []) {
            $parts[] = count($emails) === 1
                ? 'address ' . $emails[0]
                : count($emails) . ' listed addresses';
        }

        if ((bool) $this->option('unsubscribed')) {
            $parts[] = 'unsubscribed';
        }

        if ($since !== null) {
            $parts[] = 'created since ' . $since->toDateString();
        }

        return $parts === []
            ? 'Scope: the ENTIRE receiver list.'
            : 'Scope: ' . implode(', ', $parts) . '.';
    }

    // ── Deletion ─────────────────────────────────────────────────────────────

    /**
     * Hand the set to the purger and draw a progress bar over it.
     *
     * The deleting itself is deliberately NOT here: the admin's Delete button
     * removes receivers too, and one rule about what a delete destroys and what
     * it preserves must live in one place. {@see CampaignReceiverPurger}.
     *
     * @param  list<string>  $emails
     * @return array{0: int, 1: int}  deleted rows, suppressions written
     */
    private function deleteInChunks(array $emails, ?Carbon $since, int $total): array
    {
        $progress = $this->output->createProgressBar($total);
        $progress->start();

        $result = (new CampaignReceiverPurger($this->model()))->purge(
            fn (): Builder => $this->query($emails, $since),
            $this->keepsOptOuts(),
            static function (int $removed) use ($progress): void {
                $progress->advance($removed);
            },
        );

        $progress->finish();

        // The purger stops rather than spinning when a pass matches rows and
        // removes none. Say so: the numbers below are then a partial run.
        if ($result['halted']) {
            $this->newLine();
            $this->error('Delete affected no rows; stopping to avoid an endless loop.');
        }

        return [$result['deleted'], $result['suppressed']];
    }

    /**
     * The list --list names. Validated in handle(), so this never sees a typo.
     *
     * @return class-string<CampaignReceiver>
     */
    private function model(): string
    {
        return CampaignReceiver::forList((string) $this->option('list')) ?? MailgunReceiver::class;
    }

    private function keepsOptOuts(): bool
    {
        return ! (bool) $this->option('forget-opt-outs');
    }
}
