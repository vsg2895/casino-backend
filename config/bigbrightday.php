<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Big Bright Day — the event organisation company (app/BigBrightDay)
|--------------------------------------------------------------------------
|
| bigbrightday.com was a casino affiliate site until 2026-12-30 and is now an
| events company. Everything it needs is here, in a file of its own, so the
| casino platform's own config is untouched.
|
| THE MAILER IS DELIBERATELY NOT ONE OF THE CASINO MAILERS. Those five
| transports carry affiliate marketing; this list consented to event emails
| from one named company. Sharing a sending identity between the two would put
| both reputations in one bucket and make a complaint about one land on the
| other. It is built on demand from the credentials below (see Services\Mailer)
| rather than added to config/mail.php, so no existing file changes.
|
*/

return [

    /*
     * WHICH registered site may call these public endpoints.
     *
     * The public routes still go through `VerifySiteAccess` — the platform
     * rule has no exceptions — so they are addressed by slug and carry a site
     * key like every other public call. That alone would let ANY site's key
     * open them, which is why `verify.bbd` additionally checks the resolved
     * site against this value.
     *
     * In config and not in code: "never hardcode a slug" is about resolving a
     * tenant from the request, which is what the middleware does. This is the
     * one statement of which tenant this feature belongs to, in the one place
     * an operator can change it without a deploy.
     */
    'site_slug' => env('BBD_SITE_SLUG', 'bigbrightday'),

    /*
     * The company, as it must appear in the footer of every email.
     *
     * TODO before launch: these are LEFT EMPTY ON PURPOSE. The design says
     * "Registered company name: to be added" and the brief forbids inventing
     * one. An email that names no company is a worse problem than a blank
     * admin field, so `Mailer::assertIdentityComplete()` refuses to send while
     * either of the first two is empty rather than posting a nameless message.
     */
    'company' => [
        'name'    => env('BBD_COMPANY_NAME', ''),
        'address' => env('BBD_COMPANY_ADDRESS', ''),
        'email'   => env('BBD_CONTACT_EMAIL', ''),
    ],

    /*
     * The sending identity. The address MUST be at bigbrightday.com — the
     * brief requires it, and SPF/DKIM make it a deliverability rule rather
     * than a preference: a From domain that does not match the authenticated
     * sending domain is the "sends, no error, never arrives" failure this
     * platform has already been bitten by once.
     */
    'from' => [
        'address' => env('BBD_MAIL_FROM', 'events@bigbrightday.com'),
        'name'    => env('BBD_MAIL_FROM_NAME', 'Big Bright Day'),
    ],

    /*
     * Its own SMTP credentials, separate from every casino mailer.
     * Empty host = not configured, and the feature then refuses to send
     * instead of silently falling back to a casino transport.
     */
    'smtp' => [
        'host'       => env('BBD_MAIL_HOST', ''),
        'port'       => (int) env('BBD_MAIL_PORT', 587),
        'username'   => env('BBD_MAIL_USERNAME', ''),
        'password'   => env('BBD_MAIL_PASSWORD', ''),
        'encryption' => env('BBD_MAIL_ENCRYPTION', 'tls'),
        'timeout'    => 30,
    ],

    /*
     * The public site, used to build verify and unsubscribe links. Those links
     * are the only way somebody can act on a message, so a wrong value here is
     * a list nobody can leave — which is why it is asserted at send time too.
     */
    'site_url' => rtrim((string) env('BBD_SITE_URL', 'https://bigbrightday.com'), '/'),

    /*
     * The interest buckets, from the design's own subscribe form. The public
     * validator, the admin filter and the announcement filter all read THIS
     * list, so the three cannot drift apart.
     */
    'interests' => ['Public', 'Family', 'Music', 'Business'],

    /*
     * Announcements are queued in chunks. 200 is a batch small enough that one
     * failure costs little and large enough that a 5,000-address list is 25
     * jobs rather than 5,000. They go on `low`, the bulk queue, so a
     * transactional confirmation on `high` is never stuck behind a blast.
     */
    'chunk'   => 200,
    'queues'  => [
        'transactional' => 'high',
        'bulk'          => 'low',
    ],

    /*
     * How long a verify link stays usable. Long enough to survive a holiday,
     * short enough that a token found in an old inbox years later is dead.
     */
    'verify_ttl_days' => 30,
];
