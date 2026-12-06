<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EmailSchedule;
use App\Models\MailgunReceiver;
use App\Models\ReceiverTag;
use App\Models\ScheduleSendHistory;
use App\Models\SendgridReceiver;
use App\Models\Site;
use App\Models\Unsubscribe;
use App\Models\WarmupEmail;
use App\Services\ScheduleRecipientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Tags on the three global lists, and the audience they produce.
 *
 * THE PROMISE THIS FILE EXISTS TO PIN: a schedule with no tags mails exactly
 * who it mailed before tags existed, and an untagged address is reachable by
 * every campaign. Everything else here is the narrowing itself.
 */
class ReceiverTagAudienceTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private function schedule(Site $site, string $audience, array $attrs = []): EmailSchedule
    {
        return EmailSchedule::create([
            'site_id'       => $site->id,
            'name'          => 'Tagged blast',
            'audience'      => $audience,
            'limit'         => 100,
            'cooldown_days' => 1,
            'frequency'     => EmailSchedule::FREQ_DAILY,
            'time'          => '03:00',
            'active'        => true,
            ...$attrs,
        ]);
    }

    private function receiver(string $email): MailgunReceiver
    {
        return MailgunReceiver::create(['email' => $email, 'source' => 'manual']);
    }

    /** @return list<string> the audience, sorted so assertions read plainly */
    private function audience(EmailSchedule $schedule): array
    {
        return app(ScheduleRecipientService::class)
            ->query($schedule->fresh())
            ->pluck('email')
            ->sort()
            ->values()
            ->all();
    }

    // ── the compatibility promise ───────────────────────────────────────────

    public function test_a_schedule_with_no_tags_mails_the_whole_list(): void
    {
        [$site] = $this->siteWithKey();
        $tag = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('tagged@example.test')->tags()->attach($tag->id);
        $this->receiver('untagged@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);

        // The whole point: an address nobody tagged is not second-class, and a
        // campaign nobody tagged reaches everyone it always did.
        $this->assertSame(
            ['tagged@example.test', 'untagged@example.test'],
            $this->audience($schedule)
        );
    }

    public function test_clearing_the_tags_puts_the_whole_list_back(): void
    {
        [$site] = $this->siteWithKey();
        $tag = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('tagged@example.test')->tags()->attach($tag->id);
        $this->receiver('untagged@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);
        $schedule->tags()->sync([$tag->id]);

        $this->assertSame(['tagged@example.test'], $this->audience($schedule));

        $schedule->tags()->sync([]);

        $this->assertSame(
            ['tagged@example.test', 'untagged@example.test'],
            $this->audience($schedule)
        );
    }

    // ── "no tags" as an audience of its own ─────────────────────────────────

    /**
     * The set that tag ids cannot name.
     *
     * Every address that predates tagging carries none, and there is no tag
     * meaning "the rest" — so without this flag an operator who imports one
     * batch under a tag has no way to mail EVERYONE ELSE.
     */
    public function test_include_untagged_alone_mails_only_the_addresses_with_no_tag(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('vip@example.test')->tags()->attach($vip->id);
        $this->receiver('plain@example.test');
        $this->receiver('other@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, [
            'include_untagged' => true,
        ]);

        $this->assertSame(
            ['other@example.test', 'plain@example.test'],
            $this->audience($schedule)
        );
    }

    /** OR, like every other selection in this control: untagged PLUS that tag. */
    public function test_include_untagged_beside_a_tag_mails_both_sets(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');
        $black = ReceiverTag::findOrCreateNamed('Black Friday');

        $this->receiver('vip@example.test')->tags()->attach($vip->id);
        $this->receiver('black@example.test')->tags()->attach($black->id);
        $this->receiver('plain@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, [
            'include_untagged' => true,
        ]);
        $schedule->tags()->sync([$vip->id]);

        // Not black@: it carries a tag, and not the one chosen.
        $this->assertSame(
            ['plain@example.test', 'vip@example.test'],
            $this->audience($schedule)
        );
    }

    /** An address carrying two tags is still tagged, so "no tags" must miss it. */
    public function test_include_untagged_skips_an_address_tagged_with_anything_at_all(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');
        $black = ReceiverTag::findOrCreateNamed('Black Friday');

        $this->receiver('both@example.test')->tags()->attach([$vip->id, $black->id]);
        $this->receiver('plain@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, [
            'include_untagged' => true,
        ]);

        $this->assertSame(['plain@example.test'], $this->audience($schedule));
    }

    /** Off is the state every schedule written before this carries. */
    public function test_include_untagged_defaults_to_off_and_changes_nothing(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('vip@example.test')->tags()->attach($vip->id);
        $this->receiver('plain@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);

        $this->assertFalse($schedule->fresh()->includesUntagged());
        $this->assertSame(
            ['plain@example.test', 'vip@example.test'],
            $this->audience($schedule)
        );
    }

    // ── the narrowing ───────────────────────────────────────────────────────

    public function test_a_tag_narrows_the_audience_to_the_addresses_carrying_it(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');
        $black = ReceiverTag::findOrCreateNamed('Black Friday');

        $this->receiver('vip@example.test')->tags()->attach($vip->id);
        $this->receiver('black@example.test')->tags()->attach($black->id);
        $this->receiver('plain@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);
        $schedule->tags()->sync([$vip->id]);

        $this->assertSame(['vip@example.test'], $this->audience($schedule));
    }

    public function test_several_tags_mean_ANY_of_them_not_all(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');
        $black = ReceiverTag::findOrCreateNamed('Black Friday');

        $this->receiver('vip@example.test')->tags()->attach($vip->id);
        $this->receiver('black@example.test')->tags()->attach($black->id);
        $this->receiver('plain@example.test');

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);
        $schedule->tags()->sync([$vip->id, $black->id]);

        // ALL would make a two-tag selection almost always empty, which is a
        // trap rather than a feature.
        $this->assertSame(['black@example.test', 'vip@example.test'], $this->audience($schedule));
    }

    public function test_an_address_carrying_two_chosen_tags_is_offered_once(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');
        $black = ReceiverTag::findOrCreateNamed('Black Friday');

        $this->receiver('both@example.test')->tags()->attach([$vip->id, $black->id]);

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);
        $schedule->tags()->sync([$vip->id, $black->id]);

        // A JOIN through the pivot would return this person twice — mailing
        // them twice and spending two of the run's slots on one address.
        $this->assertSame(['both@example.test'], $this->audience($schedule));
        $this->assertSame(1, app(ScheduleRecipientService::class)->count($schedule->fresh()));
    }

    public function test_the_two_receiver_lists_do_not_see_each_others_tagged_rows(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('mailgun@example.test')->tags()->attach($vip->id);
        SendgridReceiver::create(['email' => 'sendgrid@example.test', 'source' => 'manual'])
            ->tags()->attach($vip->id);

        // Same tag, same id — only the morph key keeps them apart.
        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);
        $schedule->tags()->sync([$vip->id]);

        $this->assertSame(['mailgun@example.test'], $this->audience($schedule));
    }

    public function test_warmup_is_taggable_too(): void
    {
        [$site] = $this->siteWithKey();
        $seed = ReceiverTag::findOrCreateNamed('Seed batch 3');

        WarmupEmail::create(['email' => 'warm-in@example.test'])->tags()->attach($seed->id);
        WarmupEmail::create(['email' => 'warm-out@example.test']);

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_WARMUP);
        $schedule->tags()->sync([$seed->id]);

        $this->assertSame(['warm-in@example.test'], $this->audience($schedule));
    }

    // ── tags are not a licence ──────────────────────────────────────────────

    public function test_a_tag_cannot_reach_someone_the_cooldown_is_resting(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('rested@example.test')->tags()->attach($vip->id);
        $this->receiver('fresh@example.test')->tags()->attach($vip->id);

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, ['cooldown_days' => 30]);
        $schedule->tags()->sync([$vip->id]);

        ScheduleSendHistory::record([[
            'email_schedule_id' => $schedule->id,
            'schedule_name'     => 'Tagged blast',
            'site_id'           => $site->id,
            'audience'          => EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS,
            'recipient_id'      => null,
            'email'             => 'rested@example.test',
            'template'          => EmailSchedule::TEMPLATE_PROMOTION,
            'provider'          => 'smtp',
            'credential_id'     => null,
            'credential_label'  => 'SMTP (.env)',
            'from_address'      => 'hi@example.test',
            'status'            => 'sent',
            'error'             => null,
        ]]);

        // A tag only ever SUBTRACTS. It cannot add back someone every other
        // rule says must not be mailed today.
        $this->assertSame(['fresh@example.test'], $this->audience($schedule));
    }

    public function test_a_tag_cannot_reach_someone_who_opted_out_of_the_site(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        $this->receiver('gone@example.test')->tags()->attach($vip->id);
        $this->receiver('here@example.test')->tags()->attach($vip->id);

        /*
         * Through the model, not a hand-built insert: `type` and
         * `unsubscribed_at` are both NOT NULL, and a raw insert here went on
         * missing them until the schema rejected it. Unsubscribe::record() is
         * what the unsubscribe endpoints call, so this fixture cannot drift
         * from the row a real opt-out writes.
         *
         * The stream is arbitrary on purpose: ScheduleRecipientService::excludeOptedOut()
         * is deliberately NOT scoped to a type — opting out of one stream stops
         * them all — and picking the promotion stream here is simply the one
         * this schedule sends.
         */
        Unsubscribe::record($site->id, 'gone@example.test', Unsubscribe::TYPE_PROMOTION);

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS);
        $schedule->tags()->sync([$vip->id]);

        $this->assertSame(['here@example.test'], $this->audience($schedule));
    }

    public function test_the_count_per_run_applies_to_the_tagged_set(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        foreach (range(1, 5) as $n) {
            $this->receiver("vip{$n}@example.test")->tags()->attach($vip->id);
        }
        foreach (range(1, 5) as $n) {
            $this->receiver("plain{$n}@example.test");
        }

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_MAILGUN_RECEIVERS, ['limit' => 3]);
        $schedule->tags()->sync([$vip->id]);

        // 3 of the FIVE tagged, never 3 of the ten. Filtering happens before
        // the cap, which is what makes `limit` mean "this many that may
        // actually be mailed".
        $this->assertSame(3, app(ScheduleRecipientService::class)->count($schedule->fresh()));

        $sample = app(ScheduleRecipientService::class)->sample($schedule->fresh(), 10);
        $this->assertCount(3, $sample);
        foreach ($sample as $row) {
            $this->assertStringStartsWith('vip', (string) $row->email);
        }
    }

    public function test_newsletters_ignore_a_tag_selection_entirely(): void
    {
        [$site] = $this->siteWithKey();
        $vip = ReceiverTag::findOrCreateNamed('VIP');

        \App\Models\Newsletter::create(['site_id' => $site->id, 'email' => 'sub@example.test']);

        $schedule = $this->schedule($site, EmailSchedule::AUDIENCE_NEWSLETTERS);
        // A row that still carries tags after being switched to newsletters —
        // validation refuses the pair, so this is the backstop for data that
        // already exists.
        $schedule->tags()->sync([$vip->id]);

        $this->assertSame([], $schedule->fresh()->tagIds());
        $this->assertSame(['sub@example.test'], $this->audience($schedule));
    }

    // ── the tag model itself ────────────────────────────────────────────────

    public function test_two_spellings_of_one_name_are_one_tag(): void
    {
        $first = ReceiverTag::findOrCreateNamed('Black Friday');
        $second = ReceiverTag::findOrCreateNamed('  black   friday ');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('black-friday', $first->slug);
        $this->assertSame(1, ReceiverTag::count());
    }

    public function test_tagging_the_same_address_twice_writes_one_link(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('VIP');
        $receiver = $this->receiver('once@example.test');

        $this->assertSame(1, MailgunReceiver::tagMany([$receiver->id], [$tag->id]));
        $this->assertSame(0, MailgunReceiver::tagMany([$receiver->id], [$tag->id]));
        $this->assertSame(1, DB::table('receiver_taggables')->count());
    }

    public function test_the_link_stores_a_short_key_not_a_class_name(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('VIP');
        $this->receiver('keyed@example.test')->tags()->attach($tag->id);
        WarmupEmail::create(['email' => 'warm@example.test'])->tags()->attach($tag->id);

        // A class name here would make a namespace change a data migration.
        $this->assertSame(
            ['mailgun_receiver', 'warmup_email'],
            DB::table('receiver_taggables')->distinct()->orderBy('taggable_type')->pluck('taggable_type')->all()
        );
    }

    public function test_deleting_a_tag_leaves_every_address_on_its_list(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('VIP');
        $this->receiver('kept@example.test')->tags()->attach($tag->id);

        $tag->delete();

        // A tag is a label on a list, never a list of its own.
        $this->assertSame(1, MailgunReceiver::count());
        $this->assertSame(0, DB::table('receiver_taggables')->count());
    }

    public function test_deleting_a_warmup_address_takes_its_links_with_it(): void
    {
        $tag = ReceiverTag::findOrCreateNamed('VIP');
        $warm = WarmupEmail::create(['email' => 'warm@example.test']);
        $warm->tags()->attach($tag->id);

        $warm->delete();

        // No foreign key can do this — the link points at three tables.
        $this->assertSame(0, DB::table('receiver_taggables')->count());
    }

    public function test_deleting_a_receiver_takes_its_tag_links_with_it(): void
    {
        /*
         * This test used to assert the opposite for a SOFT delete — links kept
         * until forceDelete(), so restoring a row restored it whole. The
         * receiver lists stopped soft-deleting on 2026-12-06
         * (`drop_soft_deletes_from_receiver_lists`), so there is no recoverable
         * state left for a link to survive into, and delete() is now final.
         *
         * HasReceiverTags still BRANCHES on the SoftDeletes trait and binds
         * `forceDeleted` instead when it is present. The branch is dead today
         * and deliberately kept, so a list that ever gains soft deletes back
         * cannot lose its tags on a recoverable delete — which is why this
         * test now pins the live half of it rather than being deleted.
         */
        $tag = ReceiverTag::findOrCreateNamed('VIP');
        $receiver = $this->receiver('gone@example.test');
        $receiver->tags()->attach($tag->id);

        $receiver->delete();

        // No foreign key can do this — the link points at three tables.
        $this->assertSame(0, MailgunReceiver::count());
        $this->assertSame(0, DB::table('receiver_taggables')->count());
    }
}
