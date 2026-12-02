<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An operator-defined label on addresses of the three GLOBAL lists —
 * {@see MailgunReceiver}, {@see SendgridReceiver} and {@see WarmupEmail}.
 *
 * WHAT IT IS FOR: narrowing a scheduled campaign to part of a list without
 * splitting the list. An import of 20k addresses tagged `black-friday` can be
 * mailed on its own while the rest of the list carries on as before.
 *
 * NOT for the site's own newsletter subscribers. Those belong to a site and
 * already have one; the three lists here are global and carry no site, which
 * is exactly why they needed a way to be segmented at all.
 *
 * WHAT A TAG IS NOT: it is not consent and it is not a suppression. Tagging
 * changes WHO a campaign is offered to and nothing else — the opt-out list,
 * the shared suppression list, the per-day claim and the schedule's cooldown
 * all still apply on top, untouched. A tag can only ever make an audience
 * smaller.
 */
class ReceiverTag extends Model
{
    /**
     * The three lists a tag may be attached to, as their morph keys.
     *
     * Short strings, not class names: see the migration. The map is here so a
     * fourth list is one entry rather than a grep.
     *
     * @var array<string, class-string<Model>>
     */
    public const array TAGGABLES = [
        'mailgun_receiver'  => MailgunReceiver::class,
        'sendgrid_receiver' => SendgridReceiver::class,
        'warmup_email'      => WarmupEmail::class,
    ];

    public const int MAX_NAME_LENGTH = 64;

    protected $fillable = ['name', 'slug', 'description'];

    /**
     * Slug follows the name unless one was given explicitly.
     *
     * Not spatie/laravel-sluggable, which this project uses for Site and
     * Casino: those need slug history and uniqueness-with-suffix. A tag needs
     * the opposite — a COLLISION must surface as "that tag already exists"
     * rather than silently become `black-friday-2`, or an operator ends up
     * tagging half an import with a tag they did not mean to create.
     */
    protected static function booted(): void
    {
        static::saving(static function (ReceiverTag $tag): void {
            $slug = is_string($tag->slug) ? trim($tag->slug) : '';

            if ($slug === '') {
                $tag->slug = self::slugFor((string) $tag->name);
            }
        });
    }

    /** The canonical form of a tag name: what uniqueness is actually judged on. */
    public static function slugFor(string $name): string
    {
        return Str::limit(Str::slug(trim($name)), self::MAX_NAME_LENGTH, '');
    }

    /**
     * Find a tag by name, or create it.
     *
     * Keyed on the SLUG, so "Black Friday", "black friday" and "Black  Friday"
     * are one tag. Used by the tag CRUD and by nothing in the send path — a
     * campaign only ever references tags that already exist.
     */
    public static function findOrCreateNamed(string $name): self
    {
        $name = trim($name);

        return self::firstOrCreate(
            ['slug' => self::slugFor($name)],
            ['name' => Str::limit($name, self::MAX_NAME_LENGTH, '')],
        );
    }

    /** Addresses of one list carrying this tag. */
    public function taggedOn(string $morphKey): MorphToMany
    {
        $model = self::TAGGABLES[$morphKey] ?? MailgunReceiver::class;

        return $this->morphedByMany($model, 'taggable', 'receiver_taggables');
    }

    public function mailgunReceivers(): MorphToMany
    {
        return $this->morphedByMany(MailgunReceiver::class, 'taggable', 'receiver_taggables');
    }

    public function sendgridReceivers(): MorphToMany
    {
        return $this->morphedByMany(SendgridReceiver::class, 'taggable', 'receiver_taggables');
    }

    public function warmupEmails(): MorphToMany
    {
        return $this->morphedByMany(WarmupEmail::class, 'taggable', 'receiver_taggables');
    }

    /** Schedules that mail only this tag. */
    public function emailSchedules(): BelongsToMany
    {
        return $this->belongsToMany(EmailSchedule::class, 'email_schedule_receiver_tag');
    }

    /**
     * How many addresses carry this tag, per list.
     *
     * One grouped query over the link table rather than three counts, and it
     * reads the unique index from its leading column. Lists with no tagged
     * address are reported as 0 rather than omitted: an option that vanishes
     * when it empties is an option an operator cannot plan with.
     *
     * @param  list<int>  $tagIds
     * @return array<int, array<string, int>>  tag id => morph key => count
     */
    public static function countsFor(array $tagIds): array
    {
        $blank = array_fill_keys(array_keys(self::TAGGABLES), 0);
        $counts = array_fill_keys($tagIds, $blank);

        if ($tagIds === []) {
            return [];
        }

        $rows = DB::table('receiver_taggables')
            ->selectRaw('receiver_tag_id, taggable_type, COUNT(*) as total')
            ->whereIn('receiver_tag_id', $tagIds)
            ->groupBy('receiver_tag_id', 'taggable_type')
            ->get();

        foreach ($rows as $row) {
            $tagId = (int) $row->receiver_tag_id;
            $type = (string) $row->taggable_type;

            if (isset($counts[$tagId], $counts[$tagId][$type])) {
                $counts[$tagId][$type] = (int) $row->total;
            }
        }

        return $counts;
    }

    public function scopeAlphabetical(Builder $query): Builder
    {
        return $query->orderBy('name');
    }
}
