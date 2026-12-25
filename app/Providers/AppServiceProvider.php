<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\CasinoReview;
use App\Models\Category;
use App\Models\CmsPage;
use App\Models\ForumArticle;
use App\Models\ForumPost;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Observers\{CasinoObserver, ForumArticleObserver, ForumPostObserver};
use App\Observers\Search\{BonusCategorySearchObserver, CasinoReviewSearchObserver, CasinoSearchObserver, CategorySearchObserver,
CmsPageSearchObserver, SpecialOfferSearchObserver};
use App\Observers\SiteForumFlagObserver;
use App\Policies\CmsPagePolicy;
use App\Repositories\CmsPageRepository;
use App\Repositories\Contracts\CmsPageRepositoryInterface;
use App\Services\Mail\Transport\{MailgunApiTransport, SendgridClickTrackingClient};
use App\Services\Mail\WarmupRateLimiter;
use App\Support\Mail\SendingAccount;
use App\Support\Seo\SeoResolver;
use App\Services\SiteContentResolver;
use App\Services\VisitorIpResolver;
use App\Models\CasinoSiteContent;
use App\Models\SpecialOfferSiteContent;
use App\Models\OfferPageText;
use App\Observers\SiteContentObserver;
use App\Observers\OfferPageTextObserver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Sendgrid\Transport\SendgridTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CmsPageRepositoryInterface::class, CmsPageRepository::class);

        /*
         * SCOPED, or SeoResolver's per-request memo never memoises anything.
         *
         * The resources call `app(SeoResolver::class)` once per row. Unbound,
         * that built a fresh resolver with an empty memo every time, so a listing
         * of 26 offers ran the same `seo_templates` lookup 26 times. Scoped means
         * one resolver per HTTP request, forgotten between queue jobs, so a long
         * worker never keeps a template the admin has since changed.
         */
        $this->app->scoped(SeoResolver::class);

        // Per-request memo of per-site content rows — see SiteContentResolver.
        $this->app->scoped(SiteContentResolver::class);
    }

    public function boot(): void
    {
        /*
         * Lazy-loading DETECTION, outside production only.
         *
         * Logged, never thrown: a custom violation handler replaces Eloquent's
         * exception, so no request or test outcome changes — an N+1 that slips
         * into a resource or listing simply leaves a warning naming the model
         * and relation. Production keeps lazy loading untouched.
         */
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::handleLazyLoadingViolationUsing(static function (Model $model, string $relation): void {
            Log::warning('Lazy loaded ['.$relation.'] on ['.$model::class.'].');
        });

        /*
         * Slow-request WARNING, every environment.
         *
         * Fires once per request (once per job: the queue worker resets the
         * total after each one) when the time spent in the database passes the
         * threshold. It only logs, so no outcome changes, which is why it may run
         * in production too.
         *
         * The ROUTE PATTERN is logged, never the URL: verify and unsubscribe
         * tokens travel in the path, and those are secrets that must not reach a
         * log. No SQL or bindings either, for the same reason (subscriber emails).
         */
        $slowQueryThreshold = (int) config('database.slow_query_threshold_ms');
        if ($slowQueryThreshold > 0) {
            DB::whenQueryingForLongerThan($slowQueryThreshold, function (Connection $connection) use ($slowQueryThreshold): void {
                // A matched route means HTTP; artisan and queue workers have none.
                $request = $this->app->make('request');
                $route = $request->route();

                Log::warning('Slow database work in one request', [
                    'total_ms'     => round($connection->totalQueryDuration(), 1),
                    'threshold_ms' => $slowQueryThreshold,
                    'connection'   => $connection->getName(),
                    'route'        => $route !== null
                        ? $request->method() . ' ' . $route->uri()
                        : 'console: ' . ($_SERVER['argv'][1] ?? '?'),
                ]);
            });
        }

        /*
         * Silently-discarded attribute DETECTION, outside production only.
         *
         * `fill()` drops any key missing from `$fillable` without a word, which
         * is how a UniOne key rotation once kept its old verification: the reset
         * went through fill() and both columns were quietly thrown away. This
         * logs the dropped keys instead, and the attributes are still dropped,
         * exactly as before.
         *
         * The rethrow is load-bearing. Once a handler is registered, Eloquent
         * calls it INSTEAD of throwing for a totally guarded model too, so
         * without it that MassAssignmentException would turn into a silent
         * discard. Rethrowing keeps that path byte-identical.
         */
        if (! $this->app->isProduction()) {
            Model::preventSilentlyDiscardingAttributes();
            Model::handleDiscardedAttributeViolationUsing(static function (Model $model, array $keys, MassAssignmentException $exception): void {
                if ($model->totallyGuarded()) {
                    throw $exception;
                }

                Log::warning('Discarded non-fillable ['.implode(', ', $keys).'] on ['.$model::class.'].');
            });
        }

        /*
         * Forum posting.
         *
         * FOUR independent windows, and they are independent on purpose. A
         * single limiter keyed on one thing is trivially defeated: per-account
         * alone loses to a botnet registering accounts, per-IP alone loses to a
         * single member on a shared office address being silenced by a
         * colleague.
         *
         * The per-minute limits stop a burst; the per-hour limits stop a slow
         * grind that never trips a per-minute window. Each `by()` key is
         * distinct, because limiters sharing a key share a counter and every
         * request then costs two hits — the same bug already documented on the
         * subscribe limiter below, where a 5/minute limit actually admitted
         * three.
         */
        /*
         * ── EVERY LIMITER BELOW KEYS ON visitorKey(), NOT $request->ip() ───
         *
         * These endpoints are called by a site's Next.js server on a visitor's
         * behalf, through Cloudflare. `$request->ip()` therefore resolves to
         * the SAME address for every visitor on that site — the Cloudflare
         * edge — so each limit below was not "per visitor" but "per SITE":
         * `forum-register` admitted ten registrations A DAY across the whole
         * domain, and the seventh person to sign in within a minute was
         * refused because six strangers had.
         *
         * The numbers are unchanged. Only the key is, to the address the site
         * states for the visitor it is serving — believed under the same
         * trusted-proxy rule as everywhere else, so a direct caller is still
         * keyed on their own unforgeable peer address and cannot mint keys by
         * rotating a header. See VisitorIpResolver::throttleKey().
         */
        $visitorKey = static fn ($request): string => app(VisitorIpResolver::class)->throttleKey($request);

        RateLimiter::for('forum-post', static function ($request) use ($visitorKey): array {
            $memberId = $request->user()?->id ?? 'guest';
            $ip = $visitorKey($request);

            return [
                Limit::perMinute(3)->by("forum-post-min:{$memberId}"),
                Limit::perHour(30)->by("forum-post-hour:{$memberId}"),
                // Wider than the per-account limits: a household or an office
                // behind one address is normal, a hundred posts an hour from it
                // is not.
                Limit::perMinute(10)->by("forum-post-ip-min:{$ip}"),
                Limit::perHour(100)->by("forum-post-ip-hour:{$ip}"),
            ];
        });

        /*
         * Registration, keyed on IP alone — there is no account yet.
         *
         * Tight, because a registration is what a spam operation needs before it
         * can do anything else, and a real person registers once.
         */
        RateLimiter::for('forum-register', static fn ($request): array => [
            Limit::perMinute(2)->by('forum-register-min:'.$visitorKey($request)),
            Limit::perDay(10)->by('forum-register-day:'.$visitorKey($request)),
        ]);

        /*
         * Sign in. Tight, IP-keyed, and the endpoint answers a bad address and
         * a bad password with one generic message, so it cannot be used to
         * enumerate accounts — the same shape as the admin login limiter.
         *
         * A NAMED limiter rather than the inline `throttle:6,1` it replaces,
         * purely so the key can be the visitor's: an inline throttle keys on
         * `$request->ip()`, which on this endpoint is one address shared by
         * everybody on the site. Six sign-ins a minute for an entire domain is
         * not a brute-force defence, it is an outage.
         */
        RateLimiter::for('forum-login', static fn ($request): array => [
            Limit::perMinute(6)->by('forum-login:'.$visitorKey($request)),
        ]);

        /*
         * Google sign-in. Looser than the password form because there is no
         * secret here to guess — the ID token either verifies against Google
         * or it does not. Named for the same reason as the limiter above.
         */
        RateLimiter::for('forum-google', static fn ($request): array => [
            Limit::perMinute(12)->by('forum-google:'.$visitorKey($request)),
        ]);

        /*
         * Reporting. Generous per account — a reader working through a spam
         * flood is doing us a favour — and capped per IP so the queue itself
         * cannot be flooded.
         */
        RateLimiter::for('forum-report', static function ($request) use ($visitorKey): array {
            $who = $request->user()?->id ?? $visitorKey($request);

            return [
                Limit::perMinute(10)->by("forum-report-min:{$who}"),
                Limit::perHour(60)->by("forum-report-hour:{$who}"),
            ];
        });

        /*
         * Public newsletter subscribe limiter.
         *
         * ONE named limiter returning TWO limits, rather than two stacked
         * `throttle:` middlewares. Stacking them looks equivalent and is not:
         * both derive their cache key from the same route signature + IP, so
         * they share a counter and every request costs TWO hits — the measured
         * effect was a 5/minute limit that actually admitted three.
         *
         * The distinct `by()` keys here keep the two windows independent.
         *
         * Keyed on IP because the endpoint is unauthenticated, and throttled at
         * all because it now spends a paid SendGrid validation credit per new
         * address — `verify.site` does no rate limiting of its own.
         */
        RateLimiter::for('subscribe', static fn ($request): array => [
            Limit::perMinute(5)->by('subscribe-min:'.$visitorKey($request)),
            Limit::perHour(20)->by('subscribe-hour:'.$visitorKey($request)),
        ]);

        /*
         * The subscribe form's country preselect.
         *
         * Keyed on the VISITOR, like every other public limit here, because
         * the caller is the site's Next.js server and keying on that would put
         * a whole domain in one bucket.
         *
         * Looser than `subscribe` because this is a read a page makes once on
         * load and it is usually free — Cloudflare's own header answers most
         * calls without buying anything, and a bought answer is cached per
         * address for seven days. Tight enough that a script cannot turn one
         * site key into a month of ipinfo credits: 10 a minute is far more
         * than a person browsing generates and far less than a drain needs.
         */
        RateLimiter::for('visitor-country', static fn ($request): array => [
            Limit::perMinute(10)->by('visitor-country-min:'.$visitorKey($request)),
            Limit::perHour(60)->by('visitor-country-hour:'.$visitorKey($request)),
        ]);

        /*
         * Forum counters.
         *
         * Registered here rather than with an attribute on the model so the
         * ordering is explicit: ForumArticleObserver recomputes a category from
         * its articles, and ForumPostObserver has already refreshed the article
         * by the time it asks for that. See ForumCounters for why every write is
         * an atomic SQL expression.
         */
        ForumPost::observe(ForumPostObserver::class);
        ForumArticle::observe(ForumArticleObserver::class);

        // Keeps the /forum → /reviews redirect from shadowing the community
        // forum once a site enables it. See the redirect's migration.
        Site::observe(SiteForumFlagObserver::class);

        Casino::observe(CasinoObserver::class);
        // Per-site content overrides flush only their own site's caches.
        CasinoSiteContent::observe(SiteContentObserver::class);
        SpecialOfferSiteContent::observe(SiteContentObserver::class);
        // The offer page's editable copy, same reasoning: scoped to one site
        // (and optionally one casino), so only that site's offer caches go.
        OfferPageText::observe(OfferPageTextObserver::class);

        // Search index sync. Separate observers from CasinoObserver on purpose:
        // that one owns cache invalidation and Next.js revalidation, this one
        // owns `search_index`. Merging them would couple two independent
        // concerns and make a search bug able to break page revalidation.
        //
        // NOTE: pivot writes (casino_site, casino_category) fire no model
        // events, so those are hooked explicitly in the two admin controllers
        // that perform them — see CasinoController and
        // CasinoSiteAttachmentController.
        Casino::observe(CasinoSearchObserver::class);
        SpecialOffer::observe(SpecialOfferSearchObserver::class);
        Category::observe(CategorySearchObserver::class);
        BonusCategory::observe(BonusCategorySearchObserver::class);
        CasinoReview::observe(CasinoReviewSearchObserver::class);
        CmsPage::observe(CmsPageSearchObserver::class);

        Gate::policy(CmsPage::class, CmsPagePolicy::class);

        /*
         * ONE password policy, for every place a password is set: the reset
         * flow and the change-password screen both call Password::defaults().
         *
         * Until now defaults() was never configured, which means it was Laravel's
         * bare min(8) — an eight-character all-lowercase password was accepted on
         * the reset form. This is a super-admin account for six live domains.
         *
         * `uncompromised()` checks the password against the HaveIBeenPwned
         * corpus using k-anonymity: only the first five characters of the SHA-1
         * are sent, never the password. It is PRODUCTION-ONLY because it makes an
         * outbound HTTPS call — in tests that would be slow and flaky, and on a
         * dev box offline it would block work.
         */
        Password::defaults(static function (): Password {
            $rule = Password::min(12)->mixedCase()->numbers()->symbols();

            return app()->isProduction() ? $rule->uncompromised() : $rule;
        });

        // The reset link must land in the ADMIN SPA, not on an API route.
        // Laravel's default builds a URL against APP_URL, which here is the
        // headless API — following it would 404 and the reset would look broken
        // rather than merely misconfigured. FRONTEND_URL already names the panel.
        //
        // Defined once and used BOTH by createUrlUsing (kept, so anything else
        // asking the notification for a URL still gets the right one) and by the
        // toMailUsing callback below, which builds its own message and would
        // otherwise have to repeat this.
        $resetUrl = static function (object $notifiable, string $token): string {
            $base = rtrim((string) config('app.frontend_url'), '/');

            return $base.'/reset-password?'.http_build_query([
                'token' => $token,
                // Carried in the link because the reset form must submit the
                // address the token was issued for; the broker verifies the pair.
                'email' => $notifiable->getEmailForPasswordReset(),
            ]);
        };

        ResetPassword::createUrlUsing($resetUrl);

        /*
         * Send the reset over the .env SMTP credentials, explicitly.
         *
         * Laravel's ResetPassword notification has no mailer of its own, so it
         * uses `mail.default` — env('MAIL_MAILER', 'log'). On a box where that
         * is unset, every reset link is written to storage/logs and NEVER SENT:
         * no error, no bounce, and an admin locked out with no way back in.
         * Where it is 'sendgrid', the reset leaves over the Web API instead of
         * the SMTP credentials.
         *
         * Naming the mailer here makes admin account recovery independent of
         * whatever transport the public mail happens to be using.
         */
        ResetPassword::toMailUsing(static function (object $notifiable, string $token) use ($resetUrl): MailMessage {
            $minutes = config('auth.passwords.users.expire', 60);

            // Counted against the mailbox's send limits, never delayed by them:
            // this goes out through the same server as the campaigns, so it has
            // to be in the totals, but an admin locked out cannot wait for a
            // rolling window. Same rule as the "Send test" buttons —
            // App\Http\Controllers\Concerns\SendsAdminTestEmail.
            app(WarmupRateLimiter::class)
                ->forAccount(SendingAccount::forMailer((string) config('mail.password_reset_mailer')))
                ->record();

            return (new MailMessage)
                ->mailer((string) config('mail.password_reset_mailer'))
                ->subject('Reset your '.config('app.name').' password')
                ->line('You are receiving this email because a password reset was requested for your admin account.')
                ->action('Reset password', $resetUrl($notifiable, $token))
                ->line("This link expires in {$minutes} minutes.")
                ->line('If you did not request a reset, no action is needed — your password stays unchanged.');
        });

        // Native SendGrid HTTP API transport (not the SMTP relay). Used by the
        // `sendgrid` mailer (config('mail.public_mailer')) so public verification
        // emails are sent via the SendGrid Web API with the API key directly.
        // Admin + promotion mail deliver over .env SMTP instead
        // (config('mail.admin_mailer')).
        Mail::extend('sendgrid', function (array $config) {
            // The HTTP client is wrapped so a single message can switch SendGrid
            // click tracking off from its own headers — see
            // {@see SendgridClickTrackingClient}. The wrapper is a no-op for every
            // message that does not carry the marker, so the other streams on this
            // mailer are unaffected and keep following the account settings.
            return (new SendgridTransportFactory(
                client: new SendgridClickTrackingClient(HttpClient::create()),
            ))->create(
                new Dsn('sendgrid+api', 'default', $config['key'] ?? config('services.sendgrid.key')),
            );
        });

        // Native Mailgun HTTP API transport. Registered the same way as the
        // SendGrid one above, and used only by per-credential mailers built at
        // runtime by MailgunTransportProvider (mail.mailers.mailgun_key_{id}) —
        // so nothing about the existing SMTP or SendGrid paths changes.
        //
        // Hand-rolled on symfony/http-client rather than symfony/mailgun-mailer,
        // which is not installed; see MailgunApiTransport for why the MIME
        // endpoint is used.
        Mail::extend('mailgun', function (array $config) {
            return new MailgunApiTransport(
                HttpClient::create(),
                (string) ($config['domain'] ?? config('services.mailgun.domain', '')),
                (string) ($config['key'] ?? config('services.mailgun.secret', '')),
                (string) ($config['region'] ?? config('services.mailgun.region', MailgunApiTransport::REGION_US)),
            );
        });
    }
}
