<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Purpose-specific Mailers — two transports
    |--------------------------------------------------------------------------
    |
    | Every outbound flow and the transport it uses:
    |
    |  - "admin_test_mailer"  The admin "Send test" buttons (subscription /
    |                     verify / promotion). PINNED to .env SMTP — see the
    |                     entry below for why it is not admin_mailer.
    |
    |  - "admin_mailer"   The SMTP branch of a scheduled promotion campaign, i.e.
    |                     a schedule whose provider is 'smtp'. Routed through the
    |                     .env MAIL_* config so it goes out from the operator's
    |                     own mail server.
    |                     (Back-compat: honours the old MAIL_TEST_MAILER.)
    |
    |  - "public_mailer"  Verification emails sent when a VISITOR subscribes on a
    |                     public site (modal / form). Routed through the native
    |                     SendGrid Web API transport (SENDGRID_API_KEY) with a
    |                     per-site From domain (see below).
    |                     (Back-compat: honours the old MAIL_NEWSLETTER_MAILER.)
    |
    | Two flows deliberately do NOT read any value here:
    |
    |  - Scheduled promotion campaigns choose their transport PER SCHEDULE —
    |    SMTP, a stored SendGrid key, or a stored Mailgun credential — resolved
    |    at send time by App\Services\Mail\PromotionMailerFactory. This is a
    |    product decision, not an oversight: the .env SMTP mailbox is a cPanel
    |    account that cannot carry a 50k-recipient campaign, which is the whole
    |    reason the stored-credential providers exist. Do not "simplify" this
    |    into a single transport.
    |
    |  - Warmup sends are pinned to SMTP by config/warmup.php, because their
    |    purpose is to build the reputation of that specific mailbox.
    |
    */

    'admin_mailer' => env('MAIL_ADMIN_MAILER', env('MAIL_TEST_MAILER', env('MAIL_MAILER', 'smtp'))),

    /*
    |--------------------------------------------------------------------------
    | Password reset mailer
    |--------------------------------------------------------------------------
    |
    | Pinned to the .env SMTP credentials, and DELIBERATELY NOT chained to
    | MAIL_MAILER like the mailers above.
    |
    | Laravel's ResetPassword notification otherwise sends on `mail.default`,
    | which is env('MAIL_MAILER', 'log'). That gives two silent failures:
    |
    |   - MAIL_MAILER unset  -> the reset link is written to storage/logs and
    |                           never sent. No error, no bounce; the admin just
    |                           never receives it and cannot get back in.
    |   - MAIL_MAILER=sendgrid -> the reset goes out over the SendGrid Web API
    |                           instead of the SMTP credentials, from whatever
    |                           sender that key is authenticated for.
    |
    | Admin account recovery must not depend on which transport the PUBLIC mail
    | happens to be using this week, so it names its own.
    */
    'password_reset_mailer' => env('MAIL_PASSWORD_RESET_MAILER', 'smtp'),

    /*
    | The mailer the admin "Send test" buttons ALWAYS use.
    |
    | A literal, not an env() lookup, and deliberately separate from
    | admin_mailer. A test button exists to prove the operator's own SMTP server
    | accepts and delivers a template; if MAIL_ADMIN_MAILER were ever pointed at
    | SendGrid, every "Send test" would silently start proving something else,
    | and a genuinely broken SMTP setup would keep reporting success.
    |
    | Must name a mailer defined in `mailers` below.
    */
    'admin_test_mailer' => 'smtp',

    'public_mailer' => env('MAIL_PUBLIC_MAILER', env('MAIL_NEWSLETTER_MAILER', 'sendgrid')),

    /*
    | Which site's promotion template seeds a Mailgun credential's receiver
    | message.
    |
    | The receiver settings modal opens with the fields already filled from this
    | site's Promotion Email, so an operator starts from the approved design and
    | copy rather than from a blank form. Nothing is written until they save, and
    | every field stays editable — this is a starting point, not a binding.
    |
    | An env() and not a literal because the answer is an operational choice that
    | differs per environment, and because the alternative — naming a slug in
    | code — is exactly the hardcoding the project forbids. Unset falls back to
    | the first active site, so a fresh install still opens with a real template.
    */
    'receiver_template_site' => env('MAILGUN_RECEIVER_TEMPLATE_SITE'),

    /*
    | "From" address for public (SendGrid) verification emails.
    |
    | Current production reality: only ONE domain is authenticated in SendGrid
    | (winpalack.com), so ALL verification emails — no matter which site the
    | visitor subscribed on — must be sent FROM that single verified address so
    | they pass SPF/DKIM and actually deliver. Set MAIL_PUBLIC_FROM_ADDRESS to
    | that verified mailbox (e.g. noreply@winpalack.com). The display NAME still
    | reflects the subscribing site (the template's from_name), and the links in
    | the email body still point at that site's own real domain.
    |
    | Per-site fallback (for later, once each domain is authenticated in SendGrid
    | separately): leave MAIL_PUBLIC_FROM_ADDRESS empty and the From domain is
    | resolved dynamically per site (see App\Support\Mail\SiteSender):
    |   1. an explicit MAIL_SITE_FROM_DOMAINS override for the site's slug
    |   2. the site's own registered `domain`
    |   3. the MAIL_PUBLIC_FROM_DOMAIN fallback
    */
    'public_from_address' => env('MAIL_PUBLIC_FROM_ADDRESS', 'noreply@winpalack.com'),

    'public_from_local_part' => env('MAIL_PUBLIC_FROM_LOCAL_PART', 'noreply'),

    'public_from_domain' => env('MAIL_PUBLIC_FROM_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'example.com'),

    // Optional explicit slug→domain overrides, e.g.
    // MAIL_SITE_FROM_DOMAINS="idevaffiliation:idevaffiliation.com,winpalack:winpalack.com"
    'site_from_domains' => collect(explode(',', (string) env('MAIL_SITE_FROM_DOMAINS', '')))
        ->filter()
        ->mapWithKeys(function (string $pair): array {
            [$slug, $domain] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
            return $slug !== '' && $domain !== '' ? [$slug => $domain] : [];
        })
        ->all(),

    // Double opt-in is ON for EVERY site: a new subscriber starts unverified
    // (pending) and only becomes verified when they click the emailed link.
    // This list is the OPT-OUT — slugs here skip verification and are auto-
    // verified on subscribe. Empty by default, so all sites require the click.
    // Comma-separated env override (MAIL_AUTO_VERIFY_SLUGS).
    'auto_verify_slugs' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MAIL_AUTO_VERIFY_SLUGS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            /*
             * Seconds one SMTP operation may hang. NOT null.
             *
             * null hands the socket to PHP's `default_socket_timeout` — 60 s on
             * a stock build, and unbounded on some. That mattered once sending
             * became paced: a batch stops taking new addresses when its time
             * budget is nearly spent, and the budget can only hold back a
             * reserve for the send already in flight if that send has a known
             * worst case. With no timeout here the reserve was a guess, and a
             * batch that overran was KILLED by its job timeout and retried —
             * re-sending every address it had already delivered.
             *
             * 20 s is past any healthy exchange with this mailbox (the whole
             * conversation is milliseconds on a working link) and well inside
             * the reserve PacedDelivery holds back, which is computed from this
             * value. Raising it means raising the reserve, which buys fewer
             * messages per job invocation; the two move together on purpose.
             *
             * A real network stall now surfaces as one failed address in the
             * history after 20 s, which is what it is, instead of a worker
             * parked on a dead socket.
             */
            'timeout' => (int) env('MAIL_SMTP_TIMEOUT', 20),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        /*
         * Native SendGrid Web API transport (NOT the SMTP relay). Sends
         * subscription/newsletter emails for ALL sites via the SendGrid HTTP API
         * using the API key directly. The `sendgrid` transport is registered in
         * AppServiceProvider::boot() via the symfony/sendgrid-mailer bridge.
         * Isolated from the default mailer so admin "send test" mail (SMTP) is
         * unaffected.
         */
        'sendgrid' => [
            'transport' => 'sendgrid',
            'key' => env('SENDGRID_API_KEY'),
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
