<?php

declare(strict_types=1);

namespace App\BonusTemplates;

use App\BonusTemplates\Console\DispatchBonusTemplates;
use App\BonusTemplates\Console\RelinkBonusTemplates;
use Illuminate\Support\ServiceProvider;

/**
 * Everything Bonus Template Builder adds, registered from ONE place.
 *
 * Same arrangement as {@see \App\Perfume\PerfumeServiceProvider}: the module
 * lives entirely under `app/BonusTemplates`, and this provider is what makes
 * the application aware of it — so the platform's own bootstrap files stay
 * untouched apart from the single line in `bootstrap/providers.php` that
 * lists this class.
 */
class BonusTemplateServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Laravel auto-discovers app/Console/Commands only; this module's
        // command lives under app/BonusTemplates/Console, so it is named here.
        if ($this->app->runningInConsole()) {
            $this->commands([DispatchBonusTemplates::class, RelinkBonusTemplates::class]);
        }
    }
}
