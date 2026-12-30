<?php

declare(strict_types=1);

namespace App\BigBrightDay;

use App\BigBrightDay\Console\Commands\SendEventReminders;
use App\BigBrightDay\Http\Middleware\VerifyBigBrightDaySite;
use App\BigBrightDay\Services\Announcer;
use App\BigBrightDay\Services\Mailer;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Everything Big Bright Day adds to the application, from ONE place.
 *
 * The casino platform's own bootstrap files stay untouched: the route file,
 * the `verify.bbd` middleware alias and the two services are all named here.
 * Its line in `bootstrap/providers.php` is the only existing backend file this
 * feature edits — the arrangement `app/Perfume` used until it was removed on
 * 2026-12-30, and the one `app/BonusTemplates` uses.
 *
 * ── THE MIGRATIONS ARE NOT LOADED FROM HERE, DELIBERATELY ─────────────────
 *
 * `app/Perfume` registered its own migration folder with `loadMigrationsFrom`,
 * and when that provider was deleted its twenty migrations became invisible to
 * `php artisan migrate` in the same commit. This feature's migrations live in
 * the DEFAULT `database/migrations` folder instead, so production running
 * `php artisan migrate` and nothing else cannot miss them, and deleting this
 * provider could never silently unregister a schema.
 */
class BigBrightDayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Singletons: both are stateless and the Announcer is resolved once
        // per request at most.
        $this->app->singleton(Mailer::class);
        $this->app->singleton(Announcer::class);
    }

    public function boot(): void
    {
        /*
         * `verify.bbd` runs AFTER `verify.site` and asserts which site
         * answered. Every one of the thirty-odd sites in this network holds a
         * valid key, so without it a casino site's key would open the events
         * company's subscribe endpoint.
         */
        /*
         * Laravel auto-discovers app/Console/Commands only, and everything
         * this feature owns lives under app/BigBrightDay — so its commands
         * are named here or `schedule:list` shows nothing.
         */
        if ($this->app->runningInConsole()) {
            $this->commands([SendEventReminders::class]);
        }

        Route::aliasMiddleware('verify.bbd', VerifyBigBrightDaySite::class);

        /*
         * `name('bbd.')` is NOT cosmetic — it is what lets the app cache its
         * routes at all. Laravel refuses to serialize two routes sharing a
         * name, and names like `events.index` are the kind the casino admin
         * already owns. Every route in this file carries its own `bbd.` name
         * for that reason; a container that caches routes on boot fails to
         * start otherwise, which is how `app/Perfume` learned it.
         */
        $this->loadRoutesFrom(base_path('routes/bigbrightday.php'));
    }
}
