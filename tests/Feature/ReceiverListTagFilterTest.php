<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailgunReceiver;
use App\Models\ReceiverTag;
use App\Models\SendgridReceiver;
use App\Models\WarmupEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The tag filter on the list screens — `?tag_ids[]=` and `?untagged=1`.
 *
 * Both Custom Receivers lists and warmup, because all three carry the same
 * tags, read them through the same trait and apply them with the same scope.
 *
 * This is the screen an operator checks a tag selection on before pointing a
 * schedule at it, so it goes through the SAME scope the schedule resolver uses
 * ({@see \App\Models\Concerns\HasReceiverTags::scopeInTagSelection()}). What is
 * worth pinning here is therefore not the SQL — `ReceiverTagAudienceTest` owns
 * that — but the endpoint contract:
 *
 *   1. No selection filters NOTHING. A filter that quietly narrowed the list it
 *      is reporting would make "Receivers 0" the first thing an operator sees.
 *   2. "No tags" is a selection of its own, not an empty one, and it is OR'd
 *      with any ids beside it.
 *   3. The listing and the COUNT agree. They are two queries behind one badge;
 *      a filter applied to one and not the other is how the pager and the
 *      number on screen start contradicting each other.
 */
class ReceiverListTagFilterTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private const string LIST = '/api/v1/admin/mailgun-receivers';

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    private function tag(string $name): ReceiverTag
    {
        return ReceiverTag::create(['name' => $name]);
    }

    private function receiver(string $email, ReceiverTag ...$tags): MailgunReceiver
    {
        $receiver = MailgunReceiver::create([
            'email'  => $email,
            'source' => MailgunReceiver::SOURCE_MANUAL,
        ]);

        if ($tags !== []) {
            MailgunReceiver::tagMany([(int) $receiver->id], array_map(
                static fn (ReceiverTag $tag): int => (int) $tag->id,
                $tags,
            ));
        }

        return $receiver;
    }

    /**
     * The addresses the screen shows under these query parameters, sorted — and
     * an assertion that its COUNT badge reports the same set.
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

    public function test_no_selection_shows_the_whole_list(): void
    {
        $tag = $this->tag('Warmup_Test');
        $this->receiver('tagged@example.com', $tag);
        $this->receiver('plain@example.com');

        $this->assertSame(['plain@example.com', 'tagged@example.com'], $this->listed([]));
    }

    public function test_a_tag_shows_only_the_addresses_carrying_it(): void
    {
        $tag = $this->tag('Warmup_Test');
        $other = $this->tag('VIP');
        $this->receiver('tagged@example.com', $tag);
        $this->receiver('elsewhere@example.com', $other);
        $this->receiver('plain@example.com');

        $this->assertSame(
            ['tagged@example.com'],
            $this->listed(['tag_ids' => [$tag->id]]),
        );
    }

    public function test_untagged_alone_shows_only_the_addresses_with_no_tag(): void
    {
        // The audience tag ids cannot name: every address that predates tagging
        // carries none, and no tag means "the rest".
        $tag = $this->tag('Warmup_Test');
        $this->receiver('tagged@example.com', $tag);
        $this->receiver('plain-a@example.com');
        $this->receiver('plain-b@example.com');

        $this->assertSame(
            ['plain-a@example.com', 'plain-b@example.com'],
            $this->listed(['untagged' => 1]),
        );
    }

    public function test_untagged_beside_a_tag_shows_both_sets(): void
    {
        $tag = $this->tag('Warmup_Test');
        $other = $this->tag('VIP');
        $this->receiver('tagged@example.com', $tag);
        $this->receiver('elsewhere@example.com', $other);
        $this->receiver('plain@example.com');

        $this->assertSame(
            ['plain@example.com', 'tagged@example.com'],
            $this->listed(['untagged' => 1, 'tag_ids' => [$tag->id]]),
        );
    }

    public function test_an_address_tagged_with_anything_is_not_untagged(): void
    {
        // "No tags" means no link at all — not "none of the tags I picked".
        $picked = $this->tag('Warmup_Test');
        $other = $this->tag('VIP');
        $this->receiver('two-tags@example.com', $picked, $other);
        $this->receiver('other-only@example.com', $other);

        $this->assertSame([], $this->listed(['untagged' => 1]));
    }

    // ── Query-string handling ───────────────────────────────────────────────

    public function test_tag_ids_may_arrive_comma_separated(): void
    {
        // What a hand-written link tends to look like.
        $a = $this->tag('A');
        $b = $this->tag('B');
        $this->receiver('a@example.com', $a);
        $this->receiver('b@example.com', $b);
        $this->receiver('plain@example.com');

        $this->assertSame(
            ['a@example.com', 'b@example.com'],
            $this->listed(['tag_ids' => $a->id . ',' . $b->id]),
        );
    }

    public function test_an_unparseable_tag_filter_shows_everything_rather_than_failing(): void
    {
        /*
         * Lenient like every other filter on this listing: a stale or
         * hand-edited link shows more rows than intended, never a 422 on a
         * screen whose job is to show the list. `-1` is the admin's pseudo id
         * for "No tags", which travels as its own flag and never as an id.
         */
        $this->receiver('plain@example.com');

        $this->assertSame(['plain@example.com'], $this->listed(['tag_ids' => 'nonsense']));
        $this->assertSame(['plain@example.com'], $this->listed(['tag_ids' => [-1, 0]]));
    }

    public function test_the_filter_combines_with_the_other_filters(): void
    {
        // AND across different filters, OR within the tag picker — the same
        // reading every other list screen in the admin has.
        $tag = $this->tag('Warmup_Test');
        $this->receiver('hit@example.com', $tag);
        $this->receiver('miss@example.com', $tag);

        $this->assertSame(
            ['hit@example.com'],
            $this->listed(['tag_ids' => [$tag->id], 'search' => 'hit@']),
        );
    }

    // ── Warmup, the third taggable list ─────────────────────────────────────

    public function test_the_warmup_screen_filters_by_tag_and_by_no_tag(): void
    {
        /*
         * Warmup is one of the three global lists a schedule can narrow by
         * tag, so its screen needs the same filter — read by the same trait
         * and applied by the same scope. Its EXPORT runs through the same
         * builder, which the next test pins.
         */
        $tag = $this->tag('Seed_Batch');
        $tagged = WarmupEmail::create(['email' => 'seed-tagged@example.com']);
        WarmupEmail::tagMany([(int) $tagged->id], [(int) $tag->id]);
        WarmupEmail::create(['email' => 'seed-plain@example.com']);

        $warmup = fn (array $query): array => collect(
            $this->getJson('/api/v1/admin/warmup-emails?' . http_build_query($query))->assertOk()->json('data'),
        )->pluck('email')->sort()->values()->all();

        $this->assertSame(
            ['seed-plain@example.com', 'seed-tagged@example.com'],
            $warmup([]),
        );
        $this->assertSame(['seed-tagged@example.com'], $warmup(['tag_ids' => [$tag->id]]));
        $this->assertSame(['seed-plain@example.com'], $warmup(['untagged' => 1]));

        // The badge over the table reads the same filter.
        $this->getJson('/api/v1/admin/warmup-emails/count?' . http_build_query(['untagged' => 1]))
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_the_warmup_export_holds_what_the_filter_shows(): void
    {
        // The file follows the screen. An export that ignored the picker
        // would hand back the whole seed list under a name that says
        // otherwise.
        $tag = $this->tag('Seed_Batch');
        $tagged = WarmupEmail::create(['email' => 'seed-tagged@example.com']);
        WarmupEmail::tagMany([(int) $tagged->id], [(int) $tag->id]);
        WarmupEmail::create(['email' => 'seed-plain@example.com']);

        $path = tempnam(sys_get_temp_dir(), 'warmup') . '.xlsx';
        file_put_contents(
            $path,
            $this->get('/api/v1/admin/warmup-emails/export?' . http_build_query(['tag_ids' => [$tag->id]]))
                ->assertOk()
                ->streamedContent(),
        );

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        // Sheet XML and shared strings both: OpenSpout writes inline strings,
        // so an assertion against sharedStrings.xml alone would pass for text
        // that is not in the workbook at all.
        $text = (string) $zip->getFromName('xl/worksheets/sheet1.xml')
            . (string) $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        @unlink($path);

        $this->assertStringContainsString('seed-tagged@example.com', $text);
        $this->assertStringNotContainsString('seed-plain@example.com', $text);
    }

    // ── The lists stay separate ─────────────────────────────────────────────

    public function test_a_tag_shared_with_the_other_list_does_not_leak_into_it(): void
    {
        /*
         * One tag can label addresses on both lists — the tags are global,
         * the links are polymorphic. Each screen must still show only its own
         * table, which is what the morph key in the subquery is for.
         */
        $tag = $this->tag('Warmup_Test');
        $this->receiver('mailgun@example.com', $tag);

        $sendgrid = SendgridReceiver::create([
            'email'  => 'sendgrid@example.com',
            'source' => SendgridReceiver::SOURCE_MANUAL,
        ]);
        SendgridReceiver::tagMany([(int) $sendgrid->id], [(int) $tag->id]);

        $this->assertSame(['mailgun@example.com'], $this->listed(['tag_ids' => [$tag->id]]));

        $this->getJson('/api/v1/admin/sendgrid-receivers?' . http_build_query(['tag_ids' => [$tag->id]]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'sendgrid@example.com');
    }
}
