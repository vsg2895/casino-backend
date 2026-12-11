<?php

declare(strict_types=1);

namespace App\BonusTemplates\Console;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusSnapshot;
use App\Models\SpecialOffer;
use Illuminate\Console\Command;

/**
 * Re-points every frozen snapshot's offer link at the casino that owns it.
 *
 * A campaign built before `{{bonus_url}}` meant the casino's link froze the
 * offer's own `special_offers.affiliate_url` — which is a per-offer landing
 * page holding whatever the offer was imported with, in one real case a
 * review page on a third-party site. Those campaigns keep mailing that link
 * until something re-takes their snapshot, and the only in-app ways to do
 * that are "Refresh from bonus" (which also pulls in every other offer edit)
 * and moving the brand. This is the narrow one: the LINK and nothing else,
 * so frozen copy already half-sent stays exactly as it is.
 *
 *   php artisan bonus-templates:relink --dry-run
 *   php artisan bonus-templates:relink
 */
class RelinkBonusTemplates extends Command
{
    protected $signature = 'bonus-templates:relink
                            {--template= : Only this template id}
                            {--dry-run : Report what would change and change nothing}';

    protected $description = 'Re-resolve each campaign\'s offer link to the casino that owns the bonus';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = 0;

        BonusTemplate::query()
            ->whereNotNull('bonus_id')
            ->when($this->option('template') !== null, fn ($q) => $q->whereKey((int) $this->option('template')))
            ->with(['bonus.casino.sites:id'])
            ->orderBy('id')
            ->chunkById(100, function ($templates) use ($dryRun, &$changed): void {
                foreach ($templates as $template) {
                    $bonus = $template->bonus;

                    // The offer is gone. The frozen copy is all this campaign
                    // has, and inventing a link for it would be worse.
                    if (! $bonus instanceof SpecialOffer) {
                        continue;
                    }

                    $before = trim((string) ($template->bonus_snapshot['affiliate_url'] ?? ''));
                    $after = BonusSnapshot::linkFor($bonus, (int) $template->site_id);

                    if ($before === $after) {
                        continue;
                    }

                    $changed++;
                    $this->line("#{$template->id} {$template->name}");
                    $this->line("  <fg=red>- {$before}</>");
                    $this->line("  <fg=green>+ {$after}</>");

                    if (! $dryRun) {
                        $template->forceFill([
                            'bonus_snapshot' => BonusSnapshot::relink(
                                $template->bonus_snapshot ?? [],
                                $bonus,
                                (int) $template->site_id,
                            ),
                        ])->save();
                    }
                }
            });

        $this->info($dryRun
            ? "{$changed} campaign(s) would be re-pointed. Nothing was written."
            : "{$changed} campaign(s) re-pointed.");

        return self::SUCCESS;
    }
}
