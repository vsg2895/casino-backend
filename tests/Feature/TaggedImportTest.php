<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailgunReceiver;
use App\Models\MailgunReceiverImport;
use App\Models\MailgunSuppression;
use App\Models\ReceiverTag;
use App\Models\WarmupEmail;
use App\Services\MailgunReceiverImportService;
use App\Services\WarmupImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Applying tags while importing a list.
 *
 * THE DECISION WORTH PINNING: an import tags every address in the file that
 * ends up on the list — the new ones AND the ones already there. Re-uploading
 * a file to label a batch you already hold is the obvious thing an operator
 * will do, and tagging only the new addresses would build a half-complete
 * audience that looks complete.
 *
 * Suppressed addresses are the exception: refused at the door, never tagged.
 */
class TaggedImportTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    /** @return array{0: string, 1: string} */
    private function csv(string ...$rows): array
    {
        $path = tempnam(sys_get_temp_dir(), 'tagged') . '.csv';
        file_put_contents($path, "Email\n" . implode("\n", $rows) . "\n");

        return [$path, 'csv'];
    }

    /** @param list<int> $tagIds */
    private function receiverImport(array $tagIds): MailgunReceiverImport
    {
        return MailgunReceiverImport::create([
            'filename' => 'list.csv',
            'path'     => 'imports/list.csv',
            'status'   => 'queued',
            'tag_ids'  => $tagIds,
        ]);
    }

    /** @return list<string> the addresses carrying $tag, on the Mailgun list */
    private function taggedEmails(ReceiverTag $tag): array
    {
        return MailgunReceiver::query()
            ->taggedWithAny([$tag->id])
            ->pluck('email')
            ->sort()
            ->values()
            ->all();
    }

    // ── Custom Receivers ────────────────────────────────────────────────────

    public function test_an_import_tags_the_addresses_it_writes(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('Black Friday');
        [$path, $ext] = $this->csv('one@example.com', 'two@example.com');

        app(MailgunReceiverImportService::class)->import($this->receiverImport([$tag->id]), $path, $ext);
        unlink($path);

        $this->assertSame(['one@example.com', 'two@example.com'], $this->taggedEmails($tag));
    }

    public function test_an_import_also_tags_addresses_that_were_already_on_the_list(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('Black Friday');
        MailgunReceiver::create(['email' => 'already@example.com', 'source' => 'manual']);

        [$path, $ext] = $this->csv('already@example.com', 'new@example.com');
        $summary = app(MailgunReceiverImportService::class)
            ->import($this->receiverImport([$tag->id]), $path, $ext);
        unlink($path);

        // Not imported — nothing about the row changed and it is still counted
        // as a duplicate — but it IS labelled, which is the point of the
        // re-upload.
        $this->assertSame(1, $summary['imported']);
        $this->assertSame(1, $summary['duplicates']);
        $this->assertSame(['already@example.com', 'new@example.com'], $this->taggedEmails($tag));
    }

    public function test_a_suppressed_address_is_not_tagged(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('Black Friday');
        MailgunSuppression::create(['email' => 'blocked@example.com', 'reason' => 'unsubscribed']);

        [$path, $ext] = $this->csv('blocked@example.com', 'fine@example.com');
        $summary = app(MailgunReceiverImportService::class)
            ->import($this->receiverImport([$tag->id]), $path, $ext);
        unlink($path);

        // Tagging it would put it in an audience it can never be mailed from
        // — a number that makes an operator think the campaign is broken.
        $this->assertSame(1, $summary['suppressed']);
        $this->assertSame(['fine@example.com'], $this->taggedEmails($tag));
    }

    public function test_an_import_with_no_tags_writes_no_links(): void
    {
        [$path, $ext] = $this->csv('one@example.com', 'two@example.com');

        app(MailgunReceiverImportService::class)->import($this->receiverImport([]), $path, $ext);
        unlink($path);

        // Exactly the import that ran before this feature existed.
        $this->assertSame(2, MailgunReceiver::count());
        $this->assertSame(0, DB::table('receiver_taggables')->count());
    }

    public function test_several_tags_are_all_applied(): void
    {
        $vip = ReceiverTag::findOrCreateNamed('VIP');
        $black = ReceiverTag::findOrCreateNamed('Black Friday');

        [$path, $ext] = $this->csv('one@example.com');
        app(MailgunReceiverImportService::class)
            ->import($this->receiverImport([$vip->id, $black->id]), $path, $ext);
        unlink($path);

        $this->assertSame(['one@example.com'], $this->taggedEmails($vip));
        $this->assertSame(['one@example.com'], $this->taggedEmails($black));
        $this->assertSame(2, DB::table('receiver_taggables')->count());
    }

    public function test_importing_the_same_tagged_file_twice_is_free(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('Black Friday');

        foreach (range(1, 2) as $_) {
            [$path, $ext] = $this->csv('one@example.com', 'two@example.com');
            app(MailgunReceiverImportService::class)->import($this->receiverImport([$tag->id]), $path, $ext);
            unlink($path);
        }

        // insertOrIgnore against the unique key: a second run is not an error
        // and does not double the links.
        $this->assertSame(2, DB::table('receiver_taggables')->count());
    }

    // ── Warmup ──────────────────────────────────────────────────────────────

    public function test_a_warmup_import_tags_its_file(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('Seed batch 3');
        WarmupEmail::create(['email' => 'already@example.com']);

        [$path, $ext] = $this->csv('already@example.com', 'new@example.com');
        $summary = app(WarmupImportService::class)->import($path, $ext, [$tag->id]);
        unlink($path);

        $this->assertSame(1, $summary['imported']);

        $tagged = WarmupEmail::query()->taggedWithAny([$tag->id])->pluck('email')->sort()->values()->all();

        // Same rule as the receiver lists: the whole file, not just the new
        // rows. insertOrIgnore returns a count and no ids, which is why this
        // is resolved by email afterwards.
        $this->assertSame(['already@example.com', 'new@example.com'], $tagged);
    }

    public function test_a_warmup_import_with_no_tags_writes_no_links(): void
    {
        [$path, $ext] = $this->csv('one@example.com');
        app(WarmupImportService::class)->import($path, $ext);
        unlink($path);

        $this->assertSame(1, WarmupEmail::count());
        $this->assertSame(0, DB::table('receiver_taggables')->count());
    }

    // ── the upload endpoints ────────────────────────────────────────────────

    public function test_the_receiver_upload_records_the_chosen_tags_on_the_import_row(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();
        $tag = ReceiverTag::findOrCreateNamed('Black Friday');

        $this->postJson('/api/v1/admin/mailgun-receivers/import', [
            'file'    => \Illuminate\Http\UploadedFile::fake()->createWithContent('list.csv', "Email\none@example.com\n"),
            'tag_ids' => [$tag->id],
        ])->assertAccepted();

        // The upload and the processing are two requests; the choice has to
        // survive the gap.
        $this->assertSame([$tag->id], MailgunReceiverImport::sole()->tagIds());
    }

    public function test_an_unknown_tag_is_refused_at_upload(): void
    {
        Storage::fake('local');
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/mailgun-receivers/import', [
            'file'    => \Illuminate\Http\UploadedFile::fake()->createWithContent('list.csv', "Email\none@example.com\n"),
            'tag_ids' => [9999],
        ])->assertStatus(422)->assertJsonValidationErrors('tag_ids.0');
    }
}
