<?php

declare(strict_types=1);

namespace App\BigBrightDay\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One "Plan an event with us" submission.
 *
 * AN ENQUIRY IS NOT A SUBSCRIPTION. The form says so to the reader — "Sending
 * an enquiry does not subscribe you to event emails" — and nothing in this
 * feature's sending path reads this table. An address here may only ever be
 * replied to by a person.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $event_type
 * @property Carbon|null $preferred_date
 * @property string $message
 * @property Carbon|null $handled_at
 */
class BbdEnquiry extends Model
{
    protected $fillable = [
        'name',
        'email',
        'event_type',
        'preferred_date',
        'message',
        'ip',
        'user_agent',
    ];

    /**
     * The submitter's address and browser are kept for abuse handling only and
     * are never shown outside the admin, so they stay out of any resource that
     * might be reused.
     *
     * @var list<string>
     */
    protected $hidden = ['ip', 'user_agent'];

    protected function casts(): array
    {
        return [
            'preferred_date' => 'date',
            'handled_at'     => 'datetime',
        ];
    }

    /**
     * The admin list order: unanswered first, then newest.
     *
     * @param  Builder<BbdEnquiry>  $query
     * @return Builder<BbdEnquiry>
     */
    public function scopeForReview(Builder $query): Builder
    {
        return $query->orderByRaw('handled_at IS NOT NULL')->orderByDesc('id');
    }
}
