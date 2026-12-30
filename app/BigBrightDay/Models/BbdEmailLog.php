<?php

declare(strict_types=1);

namespace App\BigBrightDay\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * One message this feature sent — and the thing that stops it sending twice.
 *
 * @property int $id
 * @property int $bbd_subscriber_id
 * @property int|null $bbd_event_id
 * @property string $kind
 * @property string $status
 * @property string|null $error
 * @property Carbon|null $sent_at
 */
class BbdEmailLog extends Model
{
    public const string KIND_CONFIRM = 'confirm';

    public const string KIND_ANNOUNCEMENT = 'announcement';

    public const string KIND_REMINDER = 'reminder';

    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_FAILED = 'failed';

    protected $fillable = [
        'bbd_subscriber_id',
        'bbd_event_id',
        'kind',
        'status',
        'error',
        'sent_at',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /** @return BelongsTo<BbdSubscriber, $this> */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(BbdSubscriber::class, 'bbd_subscriber_id');
    }

    /** @return BelongsTo<BbdEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(BbdEvent::class, 'bbd_event_id');
    }

    /**
     * CLAIM THE RIGHT TO SEND, or return null because somebody else holds it.
     *
     * Written BEFORE the message leaves, and the uniqueness is the database's
     * rather than a read. A read — "has this person had this one?" — has a
     * race in it that two workers draining one chunk hit every time: both
     * look, both see nothing, both send. Winning the INSERT is the claim.
     *
     * A row left `failed` is cleared first, which is what releases the claim
     * after a provider outage. That is the post-verification stream's rule and
     * is chosen for the same reason: one bad afternoon at a mail provider must
     * not silently cost somebody the only announcement they were due. The
     * bonus stream does the opposite and keeps its claim; both are deliberate,
     * and this list is small and consent-based, which makes a retry cheap and
     * a silent miss expensive.
     */
    public static function claim(int $subscriberId, ?int $eventId, string $kind): ?self
    {
        static::query()
            ->where('bbd_subscriber_id', $subscriberId)
            ->where('bbd_event_id', $eventId)
            ->where('kind', $kind)
            ->where('status', self::STATUS_FAILED)
            ->delete();

        try {
            return static::create([
                'bbd_subscriber_id' => $subscriberId,
                'bbd_event_id'      => $eventId,
                'kind'              => $kind,
                'status'            => self::STATUS_QUEUED,
            ]);
        } catch (QueryException) {
            // The unique index refused it: somebody already holds this
            // (person, event, kind). That is the NORMAL outcome of a retry and
            // of two overlapping runs, and there is nothing left to do.
            return null;
        }
    }

    public function markSent(): void
    {
        $this->forceFill([
            'status'  => self::STATUS_SENT,
            'error'   => null,
            'sent_at' => Carbon::now(),
        ])->save();
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            // Truncated: a provider stack trace in a column nobody reads whole
            // is how a log table becomes the biggest one in the database.
            'error'  => mb_substr($error, 0, 1000),
        ])->save();
    }
}
