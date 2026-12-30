<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Controllers\Admin;

use App\BigBrightDay\Mail\EventAnnouncedEmail;
use App\BigBrightDay\Mail\EventReminderEmail;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdEvent;
use App\BigBrightDay\Models\BbdSubscriber;
use App\BigBrightDay\Services\Announcer;
use App\BigBrightDay\Services\Mailer;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * "Announce event" — the one screen in this section that reaches real people
 * and cannot be undone.
 *
 * ── IT IS FOUR ENDPOINTS AND NOT ONE BUTTON, ON PURPOSE ────────────────────
 *
 * An operator pressing Announce is sending real mail to a consent-based list,
 * and the three things they need before pressing it are what the three read
 * endpoints give them: WHO it would reach, WHAT it would look like, and
 * whether it works at all. A single "send" endpoint would make the preview and
 * the count somebody else's problem, which is how a blast goes out with a
 * broken link in it.
 *
 *   GET  …/announcement  — recipient count, already-sent count, readiness
 *   POST …/preview       — the rendered message, as a reader sees it
 *   POST …/test          — one real send, to one address the operator names
 *   POST …/announce      — the blast, behind an explicit confirmation
 */
class AnnouncementController extends Controller
{
    public function __construct(
        private readonly Announcer $announcer,
        private readonly Mailer $mailer,
    ) {}

    /**
     * What the operator needs to see BEFORE the button is live.
     *
     * The counts come from `Announcer::eachRecipient()`, which is the same
     * method the send uses — a count that describes a different set from the
     * send is worse than no count at all.
     */
    public function show(BbdEvent $event, Request $request): JsonResponse
    {
        $kind = $this->kind($request);

        return response()->json([
            'event_id'        => $event->id,
            'kind'            => $kind,
            'announceable'    => $event->isAnnounceable(),
            'why_not'         => $this->whyNot($event),
            'recipient_count' => $this->announcer->recipientCount($event),
            'already_sent'    => $this->announcer->alreadySent($event, $kind),
            'announced_at'    => $event->announced_at?->toIso8601String(),

            /*
             * Whether the transport and the company identity are configured.
             * Surfaced on the screen rather than discovered as a failed queue
             * job: "nothing arrived" with the jobs reported as processed is
             * the hardest shape of this to diagnose, and the answer is
             * usually one empty .env line.
             */
            'mailer' => $this->mailer->readiness(),
        ]);
    }

    /**
     * Render the message without sending it.
     *
     * Rendered AGAINST A REAL SUBSCRIBER where one exists, because the footer
     * and the unsubscribe link are built from that person's token — a preview
     * with a dead link would hide exactly the kind of fault this screen is for.
     * With an empty list it falls back to an unsaved stand-in, which renders
     * the same except for a link that goes nowhere; the response says which
     * of the two the operator is looking at.
     */
    public function preview(BbdEvent $event, Request $request): JsonResponse
    {
        $kind = $this->kind($request);
        $sample = BbdSubscriber::query()->mailable()->first();

        $stand_in = $sample === null;

        if ($stand_in) {
            $sample = new BbdSubscriber([
                'email'        => 'reader@example.com',
                'interests'    => [$event->type],
                'consent_text' => 'Yes, email me about new and upcoming Big Bright Day events.',
                'consent_at'   => Carbon::now(),
            ]);
            $sample->verify_token = str_repeat('0', 64);
            $sample->unsubscribe_token = str_repeat('0', 64);
        }

        $message = $kind === BbdEmailLog::KIND_REMINDER
            ? new EventReminderEmail($event)
            : new EventAnnouncedEmail($event);

        try {
            $html = $message->forRecipient($sample)->render();
        } catch (Throwable $e) {
            return response()->json([
                'ok'      => false,
                'message' => 'The message could not be rendered: ' . $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'ok'               => true,
            'html'             => $html,
            'rendered_for'     => $stand_in ? null : $sample->email,
            'uses_stand_in'    => $stand_in,
            'subject'          => $message->envelope()->subject,
        ]);
    }

    /**
     * One real send, to one address the operator types.
     *
     * It goes through the SAME transport the blast uses, which is the whole
     * point: a test that succeeded through a different mailer would prove
     * nothing about the one that matters. It writes no log row and claims
     * nothing, so testing twice is free and a test never costs a subscriber
     * their copy.
     */
    public function test(BbdEvent $event, Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'kind'  => ['nullable', 'string'],
        ]);

        $kind = $this->kind($request);

        $target = new BbdSubscriber([
            'email'        => (string) $data['email'],
            'interests'    => [$event->type],
            'consent_text' => 'Test send from the admin.',
            'consent_at'   => Carbon::now(),
        ]);
        // Real-looking but unsaved: the unsubscribe link in a test must not be
        // able to remove a genuine subscriber.
        $target->verify_token = str_repeat('0', 64);
        $target->unsubscribe_token = str_repeat('0', 64);

        $message = $kind === BbdEmailLog::KIND_REMINDER
            ? new EventReminderEmail($event)
            : new EventAnnouncedEmail($event);

        try {
            $this->mailer->send($target, $message);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok'      => true,
            'message' => "Test sent to {$data['email']} through the Big Bright Day mailer.",
        ]);
    }

    /**
     * THE BLAST. Behind an explicit confirmation the client must send.
     *
     * `confirm: true` is required in the body rather than inferred from the
     * request existing. A destructive-in-effect action reachable by a stray
     * POST — a double submit, a replayed request, a curl someone pasted — is
     * one that will eventually be taken by accident, and this one cannot be
     * recalled once the queue starts draining.
     */
    public function announce(BbdEvent $event, Request $request): JsonResponse
    {
        $request->validate([
            'confirm' => ['required', 'accepted'],
            'kind'    => ['nullable', 'string'],
        ]);

        $kind = $this->kind($request);

        if (! $event->isAnnounceable()) {
            return response()->json([
                'ok'      => false,
                'message' => $this->whyNot($event) ?? 'This event cannot be announced.',
            ], 422);
        }

        $readiness = $this->mailer->readiness();

        if (! $readiness['ready']) {
            // Refused BEFORE anything is queued: thousands of jobs that will
            // each fail is a worse outcome than one honest error.
            return response()->json([
                'ok'       => false,
                'message'  => 'Big Bright Day cannot send yet.',
                'problems' => $readiness['problems'],
            ], 422);
        }

        $queued = $kind === BbdEmailLog::KIND_REMINDER
            ? $this->announcer->remind($event)
            : $this->announcer->announce($event);

        /*
         * Stamped only for the ANNOUNCEMENT, and only once. It is what the
         * list shows as "announced", and a reminder is not that. forceFill
         * because the column is deliberately not fillable — a request that
         * could set it could make the admin claim a send that never left.
         */
        if ($kind === BbdEmailLog::KIND_ANNOUNCEMENT && $event->announced_at === null) {
            $event->forceFill(['announced_at' => Carbon::now()])->save();
        }

        return response()->json([
            'ok'      => true,
            'queued'  => $queued,
            'message' => $queued === 0
                ? 'Nobody is due this message — everyone interested has already had it.'
                : "Queued {$queued} message(s). Anyone who already had this one is dropped by the send log.",
        ]);
    }

    /** `announcement` unless the caller explicitly asked for the reminder. */
    private function kind(Request $request): string
    {
        return $request->input('kind') === BbdEmailLog::KIND_REMINDER
            ? BbdEmailLog::KIND_REMINDER
            : BbdEmailLog::KIND_ANNOUNCEMENT;
    }

    /** Why this event cannot be announced, in words an operator can act on. */
    private function whyNot(BbdEvent $event): ?string
    {
        return match (true) {
            $event->status === BbdEvent::STATUS_DRAFT
                => 'This event is still a draft. Publish it first — a draft is not on the public site, so the link in the email would go nowhere.',
            $event->status === BbdEvent::STATUS_CANCELLED
                => 'This event is cancelled. Announcing it would tell people to come.',
            ! $event->starts_at->isFuture()
                => 'This event has already started.',
            default => null,
        };
    }
}
