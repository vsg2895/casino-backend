<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailgunReceiver;
use App\Models\ReceiverTag;
use App\Models\ScheduleSendHistory;
use App\Models\SendgridReceiver;
use App\Models\Site;
use App\Models\WarmupEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Email History → Schedules: the Tags filter and the Tags column.
 *
 * A schedule can be narrowed to a tag, so the history has to be able to answer
 * for it — "who did the black-friday campaign actually reach" was previously
 * unanswerable on the one screen that knows what was sent.
 *
 * A history row is NOT itself taggable: it points at an address on one of the
 * three global lists through `audience` + `recipient_id`, and the tags are read
 * from there live. What these tests pin is therefore:
 *
 *   1. The same sentence every other tag picker in the admin reads — ANY of the
 *      chosen tags, "No tags" OR'd beside them, and NOTHING SELECTED FILTERS
 *      NOTHING. That last one is the compatibility promise of the screen.
 *   2. The audience is part of the question. One tag can label addresses on all
 *      three lists, and `recipient_id` 1 means a different person on each, so a
 *      filter that ignored the morph key would match across lists.
 *   3. The listing and the COUNT agree, because they are two queries behind one
 *      badge and one pager.
 *   4. The column shows what the filter matched on, so a selection is
 *      checkable on the rows themselves.
 */
class ScheduleHistoryTagFilterTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private const string LIST = '/api/v1/admin/schedule-history';

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-05 09:00:00');

        [$this->site] = $this->siteWithKey();
        $this->actingAsAdmin();
    }

    private function tag(string $name): ReceiverTag
    {
        return ReceiverTag::create(['name' => $name]);
    }

    /** A history row for an address on one of the taggable lists. */
    private function row(string $email, string $audience, ?int $recipientId): ScheduleSendHistory
    {
        return ScheduleSendHistory::create([
            'email_schedule_id' => null,
            'schedule_name'     => 'Weekly promo',
            'site_id'           => $this->site->id,
            'audience'          => $audience,
            'recipient_id'      => $recipientId,
            'email'             => $email,
            'template'          => 'promotion',
            'provider'          => 'smtp',
            'credential_label'  => 'SMTP (.env)',
            'status'            => ScheduleSendHistory::STATUS_SENT,
            'sent_at'           => Carbon::now(),
            'sent_date'         => Carbon::now()->toDateString(),
        ]);
    }

    /** A Mailgun receiver, its history row, and the tags it carries. */
    private function mailgunSend(string $email, ReceiverTag ...$tags): MailgunReceiver
    {
        $receiver = MailgunReceiver::create(['email' => $email, 'source' => MailgunReceiver::SOURCE_MANUAL]);

        if ($tags !== []) {
            MailgunReceiver::tagMany([(int) $receiver->id], array_map(
                static fn (ReceiverTag $tag): int => (int) $tag->id,
                $tags,
            ));
        }

        $this->row($email, 'mailgun_receivers', (int) $receiver->id);

        return $receiver;
    }

    /**
     * The addresses the screen lists under these parameters, sorted — and an
     * assertion that the COUNT badge reports the same set.
     *
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function listed(array $query): array
    {
        $emails = collect($this->getJson(self::LIST . '?' . http_build_query($query))
            ->assertOk()
            ->json('data'))
            ->pluck('email')
            ->sort()
            ->values()
            ->all();

        $this->getJson(self::LIST . '/count?' . http_build_query($query))
            ->assertOk()
            ->assertJsonPath('total', count($emails));

        return $emails;
    }

    // ── The four combinations an operator can pick ───────────────────────────

    public function test_no_selection_shows_the_whole_history(): void
    {
        $tag = $this->tag('Black Friday');
        $this->mailgunSend('tagged@example.test', $tag);
        $this->mailgunSend('plain@example.test');

        $this->assertSame(['plain@example.test', 'tagged@example.test'], $this->listed([]));
    }

    public function test_a_tag_shows_only_the_sends_to_addresses_carrying_it(): void
    {
        $tag = $this->tag('Black Friday');
        $other = $this->tag('VIP');
        $this->mailgunSend('tagged@example.test', $tag);
        $this->mailgunSend('elsewhere@example.test', $other);
        $this->mailgunSend('plain@example.test');

        $this->assertSame(['tagged@example.test'], $this->listed(['tag_ids' => [$tag->id]]));
    }

    public function test_two_tags_are_ored_not_anded(): void
    {
        // ANY, not ALL. A two-tag selection meaning "in both" would be almost
        // always empty, and a trap rather than a feature.
        $a = $this->tag('A');
        $b = $this->tag('B');
        $this->mailgunSend('a@example.test', $a);
        $this->mailgunSend('b@example.test', $b);
        $this->mailgunSend('plain@example.test');

        $this->assertSame(
            ['a@example.test', 'b@example.test'],
            $this->listed(['tag_ids' => [$a->id, $b->id]]),
        );
    }

    public function test_untagged_alone_shows_only_sends_to_addresses_with_no_tag(): void
    {
        $tag = $this->tag('Black Friday');
        $this->mailgunSend('tagged@example.test', $tag);
        $this->mailgunSend('plain-a@example.test');
        $this->mailgunSend('plain-b@example.test');

        $this->assertSame(
            ['plain-a@example.test', 'plain-b@example.test'],
            $this->listed(['untagged' => 1]),
        );
    }

    public function test_untagged_beside_a_tag_shows_both_sets(): void
    {
        $tag = $this->tag('Black Friday');
        $other = $this->tag('VIP');
        $this->mailgunSend('tagged@example.test', $tag);
        $this->mailgunSend('elsewhere@example.test', $other);
        $this->mailgunSend('plain@example.test');

        $this->assertSame(
            ['plain@example.test', 'tagged@example.test'],
            $this->listed(['untagged' => 1, 'tag_ids' => [$tag->id]]),
        );
    }

    public function test_an_address_tagged_with_anything_is_not_untagged(): void
    {
        // "No tags" means no link at all — not "none of the tags I picked".
        $picked = $this->tag('Black Friday');
        $other = $this->tag('VIP');
        $this->mailgunSend('two-tags@example.test', $picked, $other);
        $this->mailgunSend('other-only@example.test', $other);

        $this->assertSame([], $this->listed(['untagged' => 1]));
    }

    // ── What "untagged" has to cover besides an untagged address ─────────────

    public function test_a_newsletter_send_is_untagged_and_never_matches_a_tag(): void
    {
        /*
         * Subscribers belong to a site and are not taggable at all, so a
         * newsletter row can carry no tag by construction. It has to read as
         * untagged — otherwise "No tags" would hide rows that have none, which
         * is the opposite of what it says.
         */
        $tag = $this->tag('Black Friday');
        $this->mailgunSend('tagged@example.test', $tag);
        $this->row('subscriber@example.test', 'newsletters', 1);

        $this->assertSame(['subscriber@example.test'], $this->listed(['untagged' => 1]));
        $this->assertSame(['tagged@example.test'], $this->listed(['tag_ids' => [$tag->id]]));
    }

    public function test_a_row_without_a_recipient_id_is_untagged_rather_than_missing(): void
    {
        // Written by a batch from before `recipient_id` existed. There is
        // nothing to look up, so it has no tags — and a filter that dropped it
        // from BOTH halves would make the row unreachable.
        $this->row('orphan@example.test', 'mailgun_receivers', null);

        $this->assertSame(['orphan@example.test'], $this->listed(['untagged' => 1]));
    }

    public function test_a_deleted_address_reads_as_untagged(): void
    {
        /*
         * The documented limit of resolving tags LIVE: deleting an address
         * cascades its tag links away (HasReceiverTags), so its old sends stop
         * reporting the tag they went out under. Pinned deliberately — if this
         * ever has to become a send-time snapshot, this is the test that says
         * what changes.
         */
        $tag = $this->tag('Black Friday');
        $receiver = $this->mailgunSend('gone@example.test', $tag);

        $this->assertSame(['gone@example.test'], $this->listed(['tag_ids' => [$tag->id]]));

        $receiver->delete();

        $this->assertSame([], $this->listed(['tag_ids' => [$tag->id]]));
        $this->assertSame(['gone@example.test'], $this->listed(['untagged' => 1]));
    }

    // ── The audience is part of the question ─────────────────────────────────

    public function test_a_tag_shared_across_lists_matches_each_lists_own_sends(): void
    {
        /*
         * One tag labels addresses on all three lists — the tags are global and
         * the links are polymorphic. `recipient_id` 1 is a different person on
         * each list, so the morph key is what keeps a Mailgun send from
         * matching a SendGrid address's tag.
         */
        $tag = $this->tag('Black Friday');

        $this->mailgunSend('mailgun@example.test', $tag);

        $sendgrid = SendgridReceiver::create(['email' => 'sendgrid@example.test', 'source' => SendgridReceiver::SOURCE_MANUAL]);
        SendgridReceiver::tagMany([(int) $sendgrid->id], [(int) $tag->id]);
        $this->row('sendgrid@example.test', 'sendgrid_receivers', (int) $sendgrid->id);

        $warmup = WarmupEmail::create(['email' => 'warmup@example.test']);
        WarmupEmail::tagMany([(int) $warmup->id], [(int) $tag->id]);
        $this->row('warmup@example.test', 'warmup', (int) $warmup->id);

        $this->assertSame(
            ['mailgun@example.test', 'sendgrid@example.test', 'warmup@example.test'],
            $this->listed(['tag_ids' => [$tag->id]]),
        );
    }

    public function test_a_tag_on_another_list_does_not_match_an_untagged_address_with_the_same_id(): void
    {
        // The row points at Mailgun receiver #N; the tag is on SendGrid
        // receiver #N. Same id, different list, and the send must not match.
        $tag = $this->tag('Black Friday');

        $receiver = MailgunReceiver::create(['email' => 'mailgun@example.test', 'source' => MailgunReceiver::SOURCE_MANUAL]);
        $sendgrid = SendgridReceiver::create(['email' => 'sendgrid@example.test', 'source' => SendgridReceiver::SOURCE_MANUAL]);

        // Line the ids up, so a filter ignoring the morph key would pass.
        $sendgrid->forceFill(['id' => $receiver->id])->save();
        SendgridReceiver::tagMany([(int) $receiver->id], [(int) $tag->id]);

        $this->row('mailgun@example.test', 'mailgun_receivers', (int) $receiver->id);

        $this->assertSame([], $this->listed(['tag_ids' => [$tag->id]]));
        $this->assertSame(['mailgun@example.test'], $this->listed(['untagged' => 1]));
    }

    // ── Query-string handling, lenient like every other filter here ──────────

    public function test_tag_ids_may_arrive_comma_separated(): void
    {
        // What a hand-written or bookmarked link tends to look like.
        $a = $this->tag('A');
        $b = $this->tag('B');
        $this->mailgunSend('a@example.test', $a);
        $this->mailgunSend('b@example.test', $b);
        $this->mailgunSend('plain@example.test');

        $this->assertSame(
            ['a@example.test', 'b@example.test'],
            $this->listed(['tag_ids' => $a->id . ',' . $b->id]),
        );
    }

    public function test_an_unparseable_tag_filter_shows_everything_rather_than_failing(): void
    {
        // A log view answers with more rows than intended, never a 422. `-1` is
        // the admin's pseudo id for "No tags", which travels as its own flag.
        $this->mailgunSend('plain@example.test');

        $this->assertSame(['plain@example.test'], $this->listed(['tag_ids' => 'nonsense']));
        $this->assertSame(['plain@example.test'], $this->listed(['tag_ids' => [-1, 0]]));
    }

    public function test_the_tag_filter_combines_with_the_other_filters(): void
    {
        // AND across different filters, OR within the tag picker — the reading
        // every other list screen in the admin has.
        $tag = $this->tag('Black Friday');
        $this->mailgunSend('hit@example.test', $tag);
        $this->mailgunSend('miss@example.test', $tag);

        $this->assertSame(
            ['hit@example.test'],
            $this->listed(['tag_ids' => [$tag->id], 'search' => 'hit@']),
        );
    }

    // ── The column ──────────────────────────────────────────────────────────

    public function test_each_row_reports_its_recipients_tags_alphabetically(): void
    {
        $vip = $this->tag('VIP');
        $black = $this->tag('Black Friday');
        $this->mailgunSend('tagged@example.test', $vip, $black);

        $tags = $this->getJson(self::LIST)->assertOk()->json('data.0.tags');

        // Alphabetical, so two rows carrying the same tags read the same.
        $this->assertSame(['Black Friday', 'VIP'], array_column($tags, 'name'));
        $this->assertSame([$black->id, $vip->id], array_column($tags, 'id'));
        // The label only. A count of how many addresses carry a tag is a
        // question about the tag, and would publish here as a zero.
        $this->assertSame(['id', 'name', 'slug'], array_keys($tags[0]));
    }

    public function test_an_untagged_row_reports_an_empty_array_rather_than_omitting_the_field(): void
    {
        // The column renders a dash from this; a missing key would make the
        // client guess between "no tags" and "not loaded".
        $this->mailgunSend('plain@example.test');
        $this->row('subscriber@example.test', 'newsletters', 1);

        $rows = $this->getJson(self::LIST)->assertOk()->json('data');

        foreach ($rows as $row) {
            $this->assertArrayHasKey('tags', $row);
            $this->assertSame([], $row['tags']);
        }
    }

    public function test_the_whole_page_of_tags_costs_one_query(): void
    {
        /*
         * `recipient_id` points into one of three tables chosen by `audience`,
         * so there is no relation to eager-load and the resolution is a
         * hand-written grouped query. A per-row lookup would be invisible on a
         * seeded test and 50 queries on a real page.
         */
        $tag = $this->tag('Black Friday');

        for ($i = 1; $i <= 12; $i++) {
            $this->mailgunSend('fan' . $i . '@example.test', $tag);
        }

        $queries = [];
        \Illuminate\Support\Facades\DB::listen(static function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'receiver_taggables')) {
                $queries[] = $query->sql;
            }
        });

        $this->getJson(self::LIST)->assertOk()->assertJsonCount(12, 'data');

        $this->assertCount(1, $queries);
    }
}
