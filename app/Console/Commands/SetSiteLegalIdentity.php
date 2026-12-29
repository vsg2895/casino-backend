<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RevalidateNextJsSites;
use App\Models\{Site, CmsPage, OfferPageText};
use App\Support\{LegalPageContent, LegalIdentity, SiteCache};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Schema, DB};
use Throwable;

/**
 * Sets a site's legal identity and makes its legal pages read it — the one
 * command to run for every new site. `--analytics` names the analytics
 * service the site loads, if any: the Privacy and Cookie policies mention
 * analytics only where it is set.
 *
 * ── What it does, in one transaction ────────────────────────────────────────
 *
 *  1. Writes the values given to the site row — the same columns as admin →
 *     Sites → Edit → Legal identity. Only the options given are written; an
 *     option given as "" clears that field, which hides its line on the public
 *     pages (see App\Support\LegalIdentity).
 *  1b. THE FOOTER, whenever `--address` is given. The registered address a
 *     visitor reads at the bottom of every page is NOT the `sites` column set
 *     in step 1 — it is `footer_postal_address` in the site's own copy, and
 *     failing that the string compiled into that site's `constants/copy.ts`.
 *     So setting the legal identity alone used to leave the footer printing
 *     the OLD address on every page while the legal pages printed the new one,
 *     with nothing to say the two had diverged. This writes the override so
 *     both read the same value, and `--address=""` removes it again. Skip with
 *     `--no-footer`.
 *
 *     It does NOT edit `constants/copy.ts`; that string is the compiled
 *     fallback and only a deploy changes it. The override wins over it, so a
 *     site is correct from the moment this runs — but the two will disagree in
 *     the repository until the site is next deployed, which is worth knowing
 *     when somebody later reads copy.ts and believes it.
 *
 *  2. Only with `--rewrite-pages` (off by default, so a plain run never
 *     changes a page's text): converts identity TEXT inside the site's pages to tokens, so the pages,
 *     the footer and the JSON-LD all read the value from the row:
 *       - the three bracketed seed placeholders, always;
 *       - the entity, address and governing law being set, where a page already
 *         carries them as text (what the retired sites:fill-legal-identity
 *         wrote);
 *       - `--entity-was`, `--address-was`, `--jurisdiction-was` (repeatable):
 *         OLD text a page shows in their place, e.g. a previous company name;
 *       - the role mailboxes older seeds printed as text (dpo@, legal@,
 *         compliance@, partners@ + the site's domain): dpo@ becomes the privacy
 *         address, the others the contact address, and the two sentences that
 *         offered dpo@ BESIDE the privacy address lose that clause rather than
 *         naming one inbox twice.
 *     Literal, case-sensitive matches only, in `content` and in a pending
 *     `draft_content` — never a guess at a sentence pattern.
 *  3. Flushes the site's cache and revalidates its pages, as an admin save does.
 *
 * Pages seeded today already carry tokens, so on a new site step 2 finds
 * nothing and only step 1 writes. Idempotent: a second run changes nothing.
 *
 * ── Usage ───────────────────────────────────────────────────────────────────
 *
 *   php artisan sites:set-legal-identity fsozbet \
 *       --entity="Fsozbet LTD" \
 *       --address="48 Meadowfield Drive, Nottingham, NG5 3JL, United Kingdom" \
 *       --contact-email=info@fsozbet.com --dry-run
 *
 * Always run `--dry-run` first: it prints every field before/after and every
 * page match with the surrounding words, so a value that also occurs somewhere
 * unrelated is caught before anything is written.
 */
class SetSiteLegalIdentity extends Command
{
    protected $signature = 'sites:set-legal-identity
                            {site : Site slug or numeric id}
                            {--entity= : Legal entity name, e.g. "Example LTD"}
                            {--address= : Registered address}
                            {--company-number= : Company registration number}
                            {--law= : Governing law, e.g. "England and Wales"}
                            {--contact-email= : General contact e-mail (support and privacy fall back to it)}
                            {--support-email= : Support e-mail}
                            {--privacy-email= : Privacy / data-protection e-mail}
                            {--analytics= : Analytics service the site runs, by name, e.g. "Google Analytics" ("" = none)}
                            {--entity-was=* : Old text printed in the pages where the legal entity belongs}
                            {--address-was=* : Old text printed in the pages where the registered address belongs}
                            {--jurisdiction-was=* : Old text printed in the pages where the governing law belongs}
                            {--rewrite-pages : Also convert identity text inside the site pages to tokens (step 2), off by default}
                            {--no-footer : Do not point the site footer at the address being set (step 1b)}
                            {--dry-run : Report what would change and write nothing}';

    protected $description = "Set a site's legal identity and point its legal pages, footer and JSON-LD at it";

    /**
     * WHAT THE FOOTER SHOULD SAY, or null for "leave it alone".
     *
     * The address at the bottom of every page is `footer_postal_address` in
     * the site's own copy, falling back to the string compiled into that
     * site's `constants/copy.ts` — it is NOT the `sites.registered_address`
     * column this command's step 1 writes. Setting one without the other left
     * a site printing its OLD address in the footer and the new one on its
     * legal pages, which is exactly the kind of divergence nobody notices
     * until a compliance check does.
     *
     * So an `--address` run points both at the same value by default:
     *
     *   --address="…"   writes the override;
     *   --address=""    removes it, so the footer falls back to copy.ts (the
     *                   override cannot express "print nothing" — see the note
     *                   on OfferPageCopy::forChrome);
     *   --no-footer     leaves it entirely alone.
     *
     * @return array{value: ?string, now: string}|null
     */
    private function footerUpdate(Site $site): ?array
    {
        if ($this->option('no-footer') || $this->option('address') === null) {
            return null;
        }

        $value = trim((string) $this->option('address'));
        $value = $value === '' ? null : $value;

        $now = (string) (OfferPageText::query()
            ->where('site_id', $site->getKey())
            ->whereNull('casino_id')
            ->where('key', self::FOOTER_KEY)
            ->value('value') ?? '');

        // Nothing to say when it already reads what it would be set to.
        if ($now === ($value ?? '')) {
            return null;
        }

        return ['value' => $value, 'now' => $now];
    }

    /**
     * Through the MODEL, never a raw query: OfferPageTextObserver is what
     * flushes the site's `site-copy` cache and revalidates the footer, and a
     * builder update would write the row and leave every page serving the old
     * address from cache.
     *
     * A ROW MEANS "OVERRIDDEN" in this feature, so clearing deletes rather
     * than storing an empty string — see the OfferPageText docblock.
     */
    private function writeFooter(Site $site, ?string $value): void
    {
        $query = OfferPageText::query()
            ->where('site_id', $site->getKey())
            ->whereNull('casino_id')
            ->where('key', self::FOOTER_KEY);

        if ($value === null) {
            $query->get()->each->delete();

            return;
        }

        $row = $query->first() ?? new OfferPageText([
            'site_id'   => $site->getKey(),
            'casino_id' => null,
            'key'       => self::FOOTER_KEY,
        ]);

        $row->value = $value;
        $row->save();
    }

    /** The site-copy key the footer's <address> element reads. */
    private const string FOOTER_KEY = 'footer_postal_address';

    /** option => [column, max length], lengths as in 2026_11_20_100000. */
    private const array FIELDS = [
        'entity'         => ['legal_entity_name', 200],
        'address'        => ['registered_address', 500],
        'company-number' => ['company_number', 60],
        'law'            => ['governing_law', 120],
        'contact-email'  => ['contact_email', 190],
        'support-email'  => ['support_email', 190],
        'privacy-email'  => ['privacy_email', 190],
        'analytics'      => ['analytics_provider', 120],
    ];

    /** Options whose value, found as text in a page, becomes its token. */
    private const array TOKENIZED = [
        'entity'  => ['entity-was', '{{legal_entity_name}}'],
        'address' => ['address-was', '{{registered_address}}'],
        'law'     => ['jurisdiction-was', '{{governing_law}}'],
    ];

    /** Characters of context shown on each side of a match in the report. */
    private const int CONTEXT = 40;

    public function handle(): int
    {
        if (! Schema::hasColumn('sites', 'legal_entity_name')) {
            $this->error('The legal identity columns do not exist yet. Run `php artisan migrate --force` first.');

            return self::FAILURE;
        }

        $identifier = trim((string) $this->argument('site'));
        $site = ctype_digit($identifier)
            ? Site::query()->find((int) $identifier)
            : Site::query()->where('slug', $identifier)->first();

        if ($site === null) {
            $this->error('No site matches "' . $identifier . '".');

            return self::FAILURE;
        }

        $fields = $this->fieldUpdates();

        if ($fields === null) {
            return self::FAILURE;
        }

        $footer = $this->footerUpdate($site);

        // Step 2 only on request: by default the pages' text is never touched,
        // so running this to set a field cannot change what a legal page says.
        $rewritePages = (bool) $this->option('rewrite-pages');
        $pages = $rewritePages
            ? $this->pageUpdates($site, $this->replacements($site))
            : ['rows' => [], 'changed' => []];

        if ($fields === [] && $pages['changed'] === [] && $footer === null) {
            $this->error('Nothing to do — pass at least one of: --' . implode(', --', array_keys(self::FIELDS)) . '.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $this->info(sprintf('%s legal identity for %s (%s)', $dryRun ? 'Would set' : 'Setting', $site->name, $site->slug));

        if ($fields !== []) {
            $this->table(['Field', 'Now', 'Becomes'], array_map(
                static fn (string $column, ?string $value): array => [$column, (string) ($site->getAttribute($column) ?? '—'), $value ?? '— (cleared)'],
                array_keys($fields),
                array_values($fields),
            ));
        }

        if ($footer !== null) {
            $this->table(['Footer address', 'Now', 'Becomes'], [[
                'footer_postal_address',
                $footer['now'] === '' ? '— (site\'s own constants/copy.ts)' : $footer['now'],
                $footer['value'] === null ? '— (override removed)' : $footer['value'],
            ]]);
        } elseif ($this->option('no-footer')) {
            $this->line('  Footer: not touched (--no-footer).');
        }

        if (! $rewritePages) {
            $this->line('  Pages: not touched (pass --rewrite-pages to convert identity text to tokens).');
        } elseif ($pages['rows'] === []) {
            $this->line('  Pages: no identity text to convert — they already read the site settings.');
        } else {
            $this->table(['Page', 'Column', 'Becomes', 'Context'], $pages['rows']);
        }

        if ($dryRun) {
            $this->comment(sprintf('  Dry run — %d field(s), %d page replacement(s). Nothing written.', count($fields), count($pages['rows'])));

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($site, $fields, $pages, $footer): void {
                if ($fields !== []) {
                    $site->forceFill($fields)->save();
                }

                if ($footer !== null) {
                    $this->writeFooter($site, $footer['value']);
                }

                foreach ($pages['changed'] as $entry) {
                    // forceFill + quiet: the draft timestamp must not move just
                    // because a token replaced text inside an existing draft.
                    $entry['page']->forceFill($entry['updates'])->saveQuietly();
                }
            });
        } catch (Throwable $e) {
            $this->error('Write failed, nothing was changed: ' . $e->getMessage());

            return self::FAILURE;
        }

        // Every page, not only the ones whose text changed: the values set in
        // step 1 are substituted into all of them when served.
        $this->invalidate($site, CmsPage::query()->where('site_id', $site->id)->pluck('slug')->map(static fn ($slug): string => (string) $slug)->all());

        $this->info(sprintf('  Saved %d field(s); replaced %d occurrence(s) across %d page(s).', count($fields), count($pages['rows']), count($pages['changed'])));

        $missing = LegalIdentity::missingFor($site->fresh());

        if ($missing !== []) {
            $this->warn('  Still empty (their lines stay hidden): ' . implode(', ', $missing));
        }

        return self::SUCCESS;
    }

    /**
     * The site columns to write, or null after printing a validation error.
     *
     * @return array<string, ?string>|null
     */
    private function fieldUpdates(): ?array
    {
        $updates = [];

        foreach (self::FIELDS as $option => [$column, $max]) {
            $raw = $this->option($option);

            if ($raw === null) {
                continue; // not given: leave the field alone
            }

            $value = trim((string) $raw);

            if (mb_strlen($value) > $max) {
                $this->error("--{$option} is longer than {$max} characters.");

                return null;
            }

            if ($value !== '' && str_ends_with($column, '_email') && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $this->error("--{$option} is not a valid e-mail address: {$value}");

                return null;
            }

            $updates[$column] = $value === '' ? null : $value;
        }

        return $updates;
    }

    /** @return array<string, string> search text => token ('' removes it), longest first */
    private function replacements(Site $site): array
    {
        $map = [
            LegalPageContent::PLACEHOLDER_ENTITY       => '{{legal_entity_name}}',
            LegalPageContent::PLACEHOLDER_ADDRESS      => '{{registered_address}}',
            LegalPageContent::PLACEHOLDER_JURISDICTION => '{{governing_law}}',
        ];

        foreach (self::TOKENIZED as $option => [$wasOption, $token]) {
            foreach ([$this->option($option), ...(array) $this->option($wasOption)] as $value) {
                $value = trim((string) $value);

                if ($value !== '') {
                    $map[$value] = $token;
                }
            }
        }

        $domain = trim((string) $site->domain);

        if ($domain !== '') {
            $dpo = 'dpo@' . $domain;
            $map[' (Data Protection contact: <a href="mailto:' . $dpo . '">' . $dpo . '</a>)'] = '';
            $map[' or our Data Protection contact at <a href="mailto:' . $dpo . '">' . $dpo . '</a>'] = '';
            $map[$dpo] = '{{privacy_email}}';

            foreach (['legal', 'compliance', 'partners'] as $role) {
                $map[$role . '@' . $domain] = '{{contact_email}}';
            }
        }

        // Longest first, so a full address is replaced before a postcode that
        // happens to be part of it.
        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $map;
    }

    /**
     * @param  array<string, string>  $replacements
     * @return array{rows: list<array{0: string, 1: string, 2: string, 3: string}>, changed: list<array{page: CmsPage, updates: array<string, string>}>}
     */
    private function pageUpdates(Site $site, array $replacements): array
    {
        $rows = [];
        $changed = [];

        foreach (CmsPage::query()->where('site_id', $site->id)->orderBy('slug')->get() as $page) {
            $updates = [];

            foreach (['content', 'draft_content'] as $column) {
                $original = (string) $page->getAttribute($column);
                $text = $original;

                foreach ($replacements as $search => $token) {
                    $offset = 0;

                    while (($at = strpos($text, $search, $offset)) !== false) {
                        $rows[] = [(string) $page->slug, $column, $token === '' ? '(removed)' : $token, $this->snippetAround($text, $at, strlen($search))];
                        $offset = $at + strlen($search);
                    }

                    $text = str_replace($search, $token, $text);
                }

                if ($text !== $original) {
                    $updates[$column] = $text;
                }
            }

            if ($updates !== []) {
                $changed[] = ['page' => $page, 'updates' => $updates];
            }
        }

        return ['rows' => $rows, 'changed' => $changed];
    }

    private function snippetAround(string $text, int $at, int $length): string
    {
        $start = max(0, $at - self::CONTEXT);
        $snippet = substr($text, $start, $length + 2 * self::CONTEXT);

        return trim((string) preg_replace('/\s+/', ' ', strip_tags($snippet)));
    }

    /**
     * Same invalidation an admin save performs. Best-effort: the data is
     * already written.
     *
     * @param  list<string>  $slugs
     */
    private function invalidate(Site $site, array $slugs): void
    {
        try {
            SiteCache::flushSite((int) $site->id);

            if ($site->active) {
                RevalidateNextJsSites::dispatch(
                    ['editorial', ...array_map(static fn (string $slug): string => 'page:' . $slug, array_values(array_unique($slugs)))],
                    [$site->id],
                );
            }
        } catch (Throwable $e) {
            $this->warn('  Saved, but invalidation failed: ' . $e->getMessage());
        }
    }
}
