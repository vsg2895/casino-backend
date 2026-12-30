<?php

declare(strict_types=1);

namespace App\BigBrightDay\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One event Big Bright Day is putting on.
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string $type
 * @property string|null $description
 * @property Carbon $starts_at
 * @property string|null $venue
 * @property string|null $image_path
 * @property string $status
 * @property Carbon|null $announced_at
 */
class BbdEvent extends Model
{
    use SoftDeletes;

    public const string STATUS_DRAFT = 'draft';

    public const string STATUS_PUBLISHED = 'published';

    public const string STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const array STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_CANCELLED];

    /**
     * WHAT THE PUBLIC SITE MAY SEE.
     *
     * A cancelled event stays visible on purpose. People have the date in
     * their calendar because this company emailed it to them; an event that
     * simply disappeared would leave them turning up to a field. Only `draft`
     * is private.
     *
     * @var list<string>
     */
    public const array PUBLIC_STATUSES = [self::STATUS_PUBLISHED, self::STATUS_CANCELLED];

    protected $fillable = [
        'title',
        'slug',
        'type',
        'description',
        'starts_at',
        'venue',
        'image_path',
        'status',
    ];

    /*
     * `announced_at` is NOT fillable. It is written by the announcement
     * controller when the mail actually goes out, and a request that could set
     * it could make the admin claim an announcement that never left.
     */

    protected function casts(): array
    {
        return [
            'starts_at'    => 'datetime',
            'announced_at' => 'datetime',
        ];
    }

    /** @return HasMany<BbdEmailLog, $this> */
    public function emailLogs(): HasMany
    {
        return $this->hasMany(BbdEmailLog::class, 'bbd_event_id');
    }

    /**
     * What the public listing shows: not a draft, and not already over.
     *
     * `>= now` on the START, not the end — this table stores no end time, and
     * an event is worth showing on the day it happens.
     *
     * @param  Builder<BbdEvent>  $query
     * @return Builder<BbdEvent>
     */
    public function scopePubliclyUpcoming(Builder $query): Builder
    {
        return $query
            ->whereIn('status', self::PUBLIC_STATUSES)
            ->where('starts_at', '>=', Carbon::now())
            ->orderBy('starts_at');
    }

    /**
     * Whether this event may be announced by email at all.
     *
     * A draft has not been decided and a cancelled event is not news anybody
     * subscribed for — the cancellation itself is, but that is a different
     * message this feature does not yet send, and sending the ANNOUNCEMENT for
     * one would tell people to come.
     */
    public function isAnnounceable(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && $this->starts_at->isFuture();
    }

    /**
     * Whether an `Event` JSON-LD block may be emitted for this one.
     *
     * schema.org requires a location, so an event whose venue is still "to be
     * confirmed" gets no structured data rather than a block naming a place
     * that does not exist. A cancelled event is excluded here too: the correct
     * markup for one is `eventStatus: EventCancelled`, which is worth adding
     * when there is a cancellation flow, and a plain `Event` would be a lie.
     */
    public function hasStructuredData(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && $this->venue !== null
            && trim($this->venue) !== '';
    }

    /**
     * A slug that is unique, derived from the title, and never reused.
     *
     * The slug is in the public path and in every link this company emails, so
     * once an event is published its slug is permanent — the admin may edit
     * the title afterwards without the URL moving under a reader who has it
     * bookmarked.
     */
    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'event';
        $slug = $base;
        $n = 2;

        while (
            static::withTrashed()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn (Builder $q): Builder => $q->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }
}
