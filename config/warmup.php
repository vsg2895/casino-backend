<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Email warmup
|--------------------------------------------------------------------------
|
| Settings for the warmup list and its send. Literals, not env() lookups:
| nothing here belongs in .env, and the mailer in particular is a correctness
| constraint rather than a per-environment preference.
|
*/

return [

    /*
    | The mailer warmup ALWAYS sends through.
    |
    | Pinned to the .env SMTP transport on purpose, rather than following
    | config('mail.admin_mailer') like the admin test buttons do. Warmup exists
    | to build the reputation of THIS mailbox — the credentials in MAIL_HOST /
    | MAIL_USERNAME / MAIL_PASSWORD. Routing it through SendGrid or Mailgun
    | would warm those providers' shared infrastructure instead and quietly
    | defeat the entire feature, so flipping MAIL_ADMIN_MAILER must not drag
    | warmup along with it.
    |
    | Must name a mailer defined in config/mail.php.
    */
    'mailer' => 'smtp',

    /*
    |--------------------------------------------------------------------------
    | Sending rate — a ROLLING window, not a delay between messages
    |--------------------------------------------------------------------------
    |
    | The ceiling a warmup run may never exceed: at most `max_emails` messages
    | in ANY `window_seconds` stretch, counted across every worker.
    |
    | This is not the same thing as pausing between messages. A fixed delay
    | spaces sends out but bounds nothing — two workers each waiting six seconds
    | send twenty a minute between them, and a backlog released after a stall
    | goes out with no pause at all. A rolling window bounds the stretch itself,
    | which is what a receiving mail host actually measures.
    |
    | Env-overridable because the right number is a property of the mailbox being
    | warmed and of how far through its schedule it is — an operator setting, not
    | a code constant. Enforced by App\Services\Mail\WarmupRateLimiter.
    |
    | There is deliberately NO value that switches the limit off: zero or a
    | negative number falls back to the defaults below. The limiter exists to
    | protect a mailbox's reputation, and a typo in .env must not be able to
    | disable that quietly.
    |
    | CAPPED AT 8. The operator's rule is "7–8 a minute, never more", so
    | WarmupRateLimiter::MAX_EMAILS_CEILING clamps whatever is configured here:
    | the env var can LOWER the rate, never raise it past the ceiling. An older
    | .env still carrying WARMUP_EMAILS_PER_MINUTE=10 therefore sends 8.
    | Lowering it makes each batch take longer in wall-clock time, which
    | `send_timeout` below is sized against — read the note there first.
    |
    | PACED, as well as capped. The window alone lets a whole minute's quota go
    | out in a burst and then sit idle — eight messages in two seconds is exactly
    | the pattern a receiving host scores as bulk. `min_interval_seconds` is the
    | gap every send must keep from the previous one, the way SendGrid and Brevo
    | smooth a warming IP: with 8 per 60 s it is 7.5 s, so a minute holds 7 or 8
    | evenly spaced messages. Null derives it as window / max_emails; 0 turns the
    | spacing off and leaves only the window.
    */
    'rate_limit' => [

        'max_emails' => (int) env('WARMUP_EMAILS_PER_MINUTE', 8),

        'window_seconds' => (int) env('WARMUP_RATE_LIMIT_WINDOW_SECONDS', 60),

        // Empty or non-numeric = derive it. A bare `WARMUP_MIN_INTERVAL_SECONDS=`
        // must not read as 0, which would switch the spacing off.
        'min_interval_seconds' => is_numeric(env('WARMUP_MIN_INTERVAL_SECONDS'))
            ? (float) env('WARMUP_MIN_INTERVAL_SECONDS')
            : null,

        /*
        | THE DAILY CEILING, on top of the per-minute window.
        |
        | The hosting provider bounds outgoing SMTP two ways — a connection rate
        | and a daily total — and the rolling window above only answers the
        | first. At 4 a minute a day could still carry 5,760 messages, so
        | without this the provider's own limit would be the one that stopped
        | the mail, which it does by refusing connections mid-campaign.
        |
        | Counted in the SAME cache store and under the SAME lock as the window,
        | per sending account, so every worker shares one total. The day is
        | UTC (config('app.timezone')), so the counter rolls at 00:00 UTC.
        |
        | WHAT HAPPENS AT THE CEILING: nothing fails and nothing is dropped. A
        | batch stops where it is and re-queues the addresses it did not reach
        | for just after midnight — the same hand-off the per-invocation time
        | budget already uses, pointed at tomorrow instead of at once.
        |
        | Zero or a negative number falls back to the default, like the rate
        | above: there is deliberately no value that switches the cap off.
        */
        'max_per_day' => (int) env('WARMUP_EMAILS_PER_DAY', 5000),

        /*
        | EVERY OTHER SENDING ACCOUNT.
        |
        | The two numbers above are the .ENV SMTP MAILBOX'S — the hosting
        | provider's limits on that one cPanel/mailcow account. They are not
        | facts about email, and applying them to a provider that does not
        | share them is a real cost: the .env SendGrid key carries the Bonus
        | Template campaigns and the post-verification offer, and SendGrid
        | accepts thousands an hour. Throttling it to the SMTP mailbox's rate
        | makes those campaigns take days for no reason, and lowering
        | WARMUP_EMAILS_PER_MINUTE for the SMTP server used to halve them
        | silently along with it.
        |
        | So: an account whose transport is the .env SMTP mailer gets the
        | numbers above; a stored SendGrid key, the .env SendGrid key, a
        | Mailgun credential and a stored SMTP server on another host get
        | these. A stored SMTP server on the SAME host as MAIL_HOST is the
        | same mailbox and keeps the numbers above — see
        | App\Support\Mail\SendingAccount.
        |
        | `max_per_day` of 0 means NO daily ceiling, which is the default here:
        | these providers police their own quotas and bill for the overage, and
        | inventing a second ceiling on top would stop a campaign the operator
        | has already paid for. That is the opposite of the SMTP mailbox, where
        | 0 falls back to the default — there, a missing ceiling is a mailbox
        | getting itself blocked.
        |
        | The pacing still applies: `max_emails` here is a real rolling window,
        | so no provider sees a burst either.
        */
        'other_accounts' => [

            'max_emails' => (int) env('OTHER_ACCOUNTS_PER_MINUTE', 8),

            'max_per_day' => (int) env('OTHER_ACCOUNTS_PER_DAY', 0),

        ],

    ],

    /*
    | The "Custom HTML" template: a subject and an HTML body typed in the send
    | dialog and stored on the run (`warmup_sends.custom_subject` /
    | `custom_html`), instead of a site's stored template.
    |
    | `max_html_bytes` bounds what the API accepts. Gmail clips a message body
    | past ~102 KB behind a "View entire message" link — the preview warns at
    | `clip_warning_bytes` — and anything far beyond that is a paste mistake, not
    | an email.
    */
    'custom' => [

        'max_subject_length' => 255,

        'max_html_bytes' => 500_000,

        'clip_warning_bytes' => 102_000,

    ],

    // Addresses per queued send job. Sending is sequential and network-bound,
    // so this is the granularity of failure and retry.
    'send_batch_size' => 100,

    // Rows per database round-trip while streaming the selection. Decoupled from
    // send_batch_size for the same reason the promotion sender decouples them: a
    // long list costs few queries while the dispatched jobs stay small and
    // quickly retryable.
    'read_chunk' => 500,

    // Seconds the fan-out may run while streaming addresses and queueing batches.
    // MUST stay below the queue connection's `retry_after` (config/queue.php), or
    // a slow fan-out is handed to a second worker and addresses are queued twice.
    'fan_out_timeout' => 900,

    /*
    | Seconds a single warmup batch may run.
    |
    | MUST stay below the queue connection's `retry_after` (config/queue.php), or
    | a slow batch gets handed to a second worker and the same addresses are
    | mailed twice.
    |
    | Since the rate limit above exists, this is no longer a ceiling on how long
    | a batch of `send_batch_size` addresses takes — at 8 per minute, 100
    | addresses need roughly 12.5 minutes of wall clock, far past any safe
    | timeout. The batch job therefore treats this value as a TIME BUDGET: when
    | the budget is nearly spent it re-queues whatever addresses are left as
    | another batch of the same run and returns cleanly, instead of being killed
    | mid-flight and retried — which would re-send everything it had already
    | delivered. So this number controls how much a single job invocation gets
    | through, not how much the run gets through.
    */
    'send_timeout' => 240,

    /*
    | Attempts buffered in memory before being flushed to `warmup_send_recipients`.
    |
    | This is the crash window: if a worker is killed mid-batch, at most this many
    | delivered addresses lack a history row. Lower = safer, at one extra INSERT
    | per this many recipients. Matches the promotion pipeline's
    | `promotions.history_flush_size` so both audit trails behave the same way.
    */
    'history_flush_size' => 25,

    /*
    | Cooldown offered by default when the admin switches off "send to every
    | address". One day is the mildest useful setting: it only prevents mailing
    | the same seed address twice in one day, which no real mailbox does.
    |
    | The permitted RANGE is not configurable — it is a product rule and lives on
    | WarmupSend::MIN_COOLDOWN_DAYS / MAX_COOLDOWN_DAYS so the validator, the API
    | and the admin input all read one source.
    */
    'default_cooldown_days' => 1,

    /*
    | The ONE site warmup sends as.
    |
    | Warmup exists to build the reputation of a single sending mailbox, and the
    | operator warms it through one brand only — so this is pinned rather than
    | chosen per run. The admin shows it read-only and the API does not accept a
    | site at all, which means a stale admin bundle cannot send as a different
    | brand either.
    |
    | A slug rather than an id, so it survives a reseed (ids move, slugs do not),
    | and env-overridable so the choice stays an operator setting instead of a
    | brand name baked into the code. If it names no active site the send fails
    | loudly: rendering some other brand's template would put the wrong branding
    | in real inboxes, which is worse than not sending.
    |
    | Fsozbet since 2026-11-05 (was crogambline). An environment that still sets
    | WARMUP_SITE_SLUG=crogambline keeps sending as Crogambline until that line
    | is changed or removed.
    */
    'site_slug' => env('WARMUP_SITE_SLUG', 'fsozbet'),

];
