<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SiteVerifyEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Brings every site's stored Verify Email template onto the operator copy.
 *
 * ── Why this is a command and not a migration ───────────────────────────────
 *
 * A migration would overwrite editorial copy on deploy, in one direction, with
 * nobody looking. These rows are text somebody may have edited by hand, and the
 * only honest way to replace them is to show what changes first and let a
 * person say yes. So: `--dry-run` prints a field-level diff, a run without it
 * writes a full JSON backup BEFORE touching anything, and `--force` is required
 * to proceed without a prompt.
 *
 * ── What it rewrites, and what it leaves alone ──────────────────────────────
 *
 * Only the COPY fields in {@see FIELDS}. It never touches `from_name`,
 * `from_email` or `subject` — the sender stays per-site, which is the point of
 * the whole design — nor `accent_color`, `footer_text_color` or any sizing, so
 * each site keeps its own colours. `contact_email` is left as it is too: it is
 * that site's monitored mailbox.
 *
 * A row already carrying the new text is reported as unchanged and not written,
 * so re-running is free and the backup of a second run is not a backup of the
 * first run's output.
 *
 *   php artisan verify-emails:apply-operator-copy --dry-run
 *   php artisan verify-emails:apply-operator-copy --site=betpulsehq --dry-run
 *   php artisan verify-emails:apply-operator-copy --force
 */
class ApplyOperatorVerifyCopy extends Command
{
    /**
     * The fields this change owns.
     *
     * Everything here is wording that now has to name the operator, or wording
     * the operator copy restates. Anything NOT here is per-site by design.
     *
     * @var list<string>
     */
    public const array FIELDS = [
        'header_title',
        'header_subtitle',
        'heading',
        'intro_text',
        'offer_text',
        'spam_notice',
        'footer_note',
        'postal_address',
        'copyright_text',
        'verify_button_text',
    ];

    /** Where backups land, under storage/app. */
    private const string BACKUP_DIR = 'backups/verify-emails';

    protected $signature = 'verify-emails:apply-operator-copy
                            {--site= : Limit to one site (slug or numeric id)}
                            {--dry-run : Show the diff and write nothing, not even a backup}
                            {--backup= : Write the backup to this path under storage/app instead}
                            {--force : Apply without asking (needed when not interactive)}';

    protected $description = 'Rewrite every site Verify Email template to the operator copy (backs up and diffs first)';

    public function handle(): int
    {
        $templates = $this->targets();

        if ($templates === []) {
            $this->info('No verify email templates to change.');

            return self::SUCCESS;
        }

        /** @var array<int, array{template: SiteVerifyEmail, site: Site, changes: array<string, array{0: string, 1: string}>}> $planned */
        $planned = [];

        foreach ($templates as [$template, $site]) {
            $changes = $this->changesFor($template, $site);

            if ($changes !== []) {
                $planned[] = ['template' => $template, 'site' => $site, 'changes' => $changes];
            }
        }

        $this->report($planned, count($templates));

        if ($planned === []) {
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry run — nothing written, and no backup taken. Re-run without --dry-run to apply.');

            return self::SUCCESS;
        }

        // The backup is written BEFORE the confirmation, and covers every row in
        // scope rather than only the ones about to change: restoring from a
        // partial snapshot is not restoring.
        $path = $this->backup($templates);

        $this->line('Backup written: ' . $path);

        if (! $this->option('force') && ! $this->confirm('Apply the operator copy to ' . count($planned) . ' template(s)?')) {
            $this->line('Nothing written. The backup above is still on disk.');

            return self::SUCCESS;
        }

        foreach ($planned as $row) {
            $row['template']->update(array_map(
                static fn (array $pair): string => $pair[1],
                $row['changes'],
            ));
        }

        $this->info(count($planned) . ' template(s) updated.');
        $this->line('Restore with the JSON above if the copy is not what you wanted.');

        return self::SUCCESS;
    }

    /**
     * Every template in scope, each with its site, materialising the row for a
     * site that has never had one — the same `…OrDefault()` path the admin uses.
     *
     * @return list<array{0: SiteVerifyEmail, 1: Site}>
     */
    private function targets(): array
    {
        $identifier = trim((string) $this->option('site'));

        $sites = Site::query()
            ->when($identifier !== '', static fn ($q) => ctype_digit($identifier)
                ? $q->whereKey((int) $identifier)
                : $q->where('slug', $identifier))
            ->orderBy('slug')
            ->get();

        if ($identifier !== '' && $sites->isEmpty()) {
            $this->error('No site matches "' . $identifier . '".');

            return [];
        }

        return $sites->map(static fn (Site $site): array => [$site->verifyEmailOrDefault(), $site])->all();
    }

    /**
     * Field => [old, new] for everything that would actually change.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function changesFor(SiteVerifyEmail $template, Site $site): array
    {
        $defaults = SiteVerifyEmail::defaultsFor($site);
        $changes = [];

        foreach (self::FIELDS as $field) {
            $old = (string) ($template->{$field} ?? '');
            $new = (string) ($defaults[$field] ?? '');

            if ($old !== $new) {
                $changes[$field] = [$old, $new];
            }
        }

        return $changes;
    }

    /**
     * @param  list<array{0: SiteVerifyEmail, 1: Site}>  $templates
     */
    private function backup(array $templates): string
    {
        $rows = array_map(
            static fn (array $pair): array => $pair[0]->attributesToArray(),
            $templates,
        );

        $path = trim((string) $this->option('backup')) !== ''
            ? trim((string) $this->option('backup'))
            : self::BACKUP_DIR . '/site-verify-emails-' . Carbon::now()->format('Y-m-d-His') . '.json';

        Storage::disk('local')->put($path, (string) json_encode([
            'taken_at' => Carbon::now()->toIso8601String(),
            'table'    => 'site_verify_emails',
            'rows'     => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return (string) Storage::disk('local')->path($path);
    }

    /**
     * @param  list<array{template: SiteVerifyEmail, site: Site, changes: array<string, array{0: string, 1: string}>}>  $planned
     */
    private function report(array $planned, int $scanned): void
    {
        $this->line("Scanned {$scanned} site template(s).");

        if ($planned === []) {
            $this->info('Every one already carries the operator copy. Nothing to change.');

            return;
        }

        foreach ($planned as $row) {
            $this->newLine();
            $this->line('── ' . $row['site']->slug . ' (' . $row['site']->name . ')');

            foreach ($row['changes'] as $field => [$old, $new]) {
                $this->line('   ' . $field . ':');
                $this->line('     <fg=red>- ' . ($old === '' ? '(empty)' : $old) . '</>');
                $this->line('     <fg=green>+ ' . ($new === '' ? '(empty)' : $new) . '</>');
            }
        }

        $this->newLine();
        $this->warn(count($planned) . ' of ' . $scanned . ' template(s) would change.');
        $this->line('Sender (from name/address), subject and all colours are left untouched.');
    }
}
