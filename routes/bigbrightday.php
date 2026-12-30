<?php

declare(strict_types=1);

use App\BigBrightDay\Http\Controllers\Admin\AnnouncementController;
use App\BigBrightDay\Http\Controllers\Admin\EnquiryController as AdminEnquiryController;
use App\BigBrightDay\Http\Controllers\Admin\EventController as AdminEventController;
use App\BigBrightDay\Http\Controllers\Admin\SubscriberController;
use App\BigBrightDay\Http\Controllers\Public\EnquiryController;
use App\BigBrightDay\Http\Controllers\Public\EventController;
use App\BigBrightDay\Http\Controllers\Public\SubscriptionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Big Bright Day — the events company's own public API
|--------------------------------------------------------------------------
|
| Registered by BigBrightDayServiceProvider, so routes/api.php is untouched.
|
| ── EVERY ROUTE IS RATE-LIMITED, AND THAT IS NOT THE DEFAULT ──────────────
|
| `VerifySiteAccess` does NOT throttle — the platform's own docs say so and
| the table in docs/API.md exists because of it. A new public write endpoint
| gets no limit unless one is declared, so every write here declares one.
|
| The limits key on the address `VisitorIpResolver` trusts, which is the
| visitor's own: without the site's `X-Visitor-IP` header the whole domain
| would share one bucket, and the seventh person to subscribe in a minute
| would be refused because six strangers had.
|
| ── THE TWO TOKEN ROUTES ARE POST-ONLY ────────────────────────────────────
|
| Mail clients prefetch links. A GET confirm would subscribe people who never
| pressed anything, and a GET unsubscribe would remove people who never asked
| — the exact reason `/api/v1/verify/{token}` and `/api/v1/unsubscribe/{token}`
| are POST-only on the casino side.
|
| `bbd/unsubscribe/{token}` is also the `List-Unsubscribe-Post` target, which
| arrives from a mailbox provider with no browser and no session, so it sits
| OUTSIDE the site-key group: a provider has no key to present. It is safe
| there because the token is the whole authorisation and the route reveals
| nothing — it answers 200 for any token, valid or not.
|
*/

Route::prefix('api/v1')->group(function (): void {

    /*
     * One-click unsubscribe, and the only route here outside the site-key
     * group. See the note above.
     */
    Route::post('bbd/unsubscribe/{token}', [SubscriptionController::class, 'unsubscribe'])
        ->middleware('throttle:30,1')
        ->where('token', '[0-9a-f]{64}')
        ->name('bbd.unsubscribe');

    Route::prefix('public/sites/{site}/bbd')
        ->middleware(['verify.site', 'verify.bbd'])
        ->group(function (): void {

            // Reads. Throttled too — these are uncached public endpoints and
            // the listing is the most-hit route on the site.
            Route::get('events', [EventController::class, 'index'])
                ->middleware('throttle:120,1')
                ->name('bbd.events.index');

            Route::get('events/{slug}', [EventController::class, 'show'])
                ->middleware('throttle:120,1')
                ->where('slug', '[a-z0-9-]+')
                ->name('bbd.events.show');

            /*
             * Writes. Tighter, and deliberately not identical: subscribing is
             * cheap to repeat honestly (somebody fixing a typo), while an
             * enquiry is a human writing a paragraph and five a minute from
             * one address is not a person.
             */
            Route::post('subscribe', [SubscriptionController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('bbd.subscribe');

            Route::post('verify/{token}', [SubscriptionController::class, 'verify'])
                ->middleware('throttle:20,1')
                ->where('token', '[0-9a-f]{64}')
                ->name('bbd.verify');

            Route::post('enquiry', [EnquiryController::class, 'store'])
                ->middleware('throttle:5,1')
                ->name('bbd.enquiry');
        });
});

/*
|--------------------------------------------------------------------------
| The admin section
|--------------------------------------------------------------------------
|
| `auth:sanctum`, like every other admin route — the same bearer token the
| rest of the panel uses, so there is no second way in.
|
| LITERAL SEGMENTS BEFORE THE RESOURCE. `count` and `export` share a prefix
| with `events/{event}` and `subscribers/{subscriber}`, and a route declared
| after the parameterised one is never reached: `/events/count` matches
| `/events/{event}` first and 404s looking for an event called "count". The
| platform's conventions name this explicitly because it has bitten before.
|
| THERE IS NO `POST subscribers`. Every row on that list carries the sentence
| its owner ticked; an address typed in by an operator has none, and a list
| whose consent can be manufactured from the admin is not a consent-based
| list. The brief's ban on importing casino subscribers is the same rule.
|
*/
Route::prefix('api/v1/admin/bbd')->middleware('auth:sanctum')->group(function (): void {

    // ── Events ──────────────────────────────────────────────────────────────
    Route::get('events/count', [AdminEventController::class, 'count'])->name('bbd.admin.events.count');

    Route::get('events', [AdminEventController::class, 'index'])->name('bbd.admin.events.index');
    Route::post('events', [AdminEventController::class, 'store'])->name('bbd.admin.events.store');
    Route::get('events/{event}', [AdminEventController::class, 'show'])->name('bbd.admin.events.show');
    Route::put('events/{event}', [AdminEventController::class, 'update'])->name('bbd.admin.events.update');
    Route::delete('events/{event}', [AdminEventController::class, 'destroy'])->name('bbd.admin.events.destroy');

    /*
     * Announce. Three reads and one write, so an operator sees who it reaches,
     * what it looks like and whether the mailer works BEFORE the irreversible
     * press. `announce` additionally demands `confirm: true` in the body.
     */
    Route::get('events/{event}/announcement', [AnnouncementController::class, 'show'])->name('bbd.admin.announcement');
    Route::post('events/{event}/preview', [AnnouncementController::class, 'preview'])->name('bbd.admin.announce.preview');
    Route::post('events/{event}/test', [AnnouncementController::class, 'test'])->name('bbd.admin.announce.test');
    Route::post('events/{event}/announce', [AnnouncementController::class, 'announce'])->name('bbd.admin.announce');

    // ── Subscribers ─────────────────────────────────────────────────────────
    Route::get('subscribers/count', [SubscriberController::class, 'count'])->name('bbd.admin.subscribers.count');
    Route::get('subscribers/export', [SubscriberController::class, 'export'])->name('bbd.admin.subscribers.export');

    Route::get('subscribers', [SubscriberController::class, 'index'])->name('bbd.admin.subscribers.index');
    Route::delete('subscribers/{subscriber}', [SubscriberController::class, 'destroy'])->name('bbd.admin.subscribers.destroy');

    // ── Enquiries ───────────────────────────────────────────────────────────
    Route::get('enquiries/count', [AdminEnquiryController::class, 'count'])->name('bbd.admin.enquiries.count');

    Route::get('enquiries', [AdminEnquiryController::class, 'index'])->name('bbd.admin.enquiries.index');
    Route::get('enquiries/{enquiry}', [AdminEnquiryController::class, 'show'])->name('bbd.admin.enquiries.show');
    Route::post('enquiries/{enquiry}/handled', [AdminEnquiryController::class, 'handled'])->name('bbd.admin.enquiries.handled');
    Route::delete('enquiries/{enquiry}', [AdminEnquiryController::class, 'destroy'])->name('bbd.admin.enquiries.destroy');
});
