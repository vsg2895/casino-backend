<?php

declare(strict_types=1);

namespace Tests\Feature\BigBrightDay;

use App\BigBrightDay\Models\BbdEnquiry;
use App\BigBrightDay\Models\BbdSubscriber;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\RecipientFinder;
use App\Models\Newsletter;
use App\Models\Site;
use App\Services\Promotions\VerificationRecipientFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * ══════════════════════════════════════════════════════════════════════════
 *  THE TEST THIS WHOLE FEATURE EXISTS TO MAKE PASSABLE.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * Big Bright Day's subscribers consented to event emails from one named
 * company and to nothing else. The brief is absolute about it: they must
 * never be included in Promotion, Promotion After Verification, Warmup or any
 * other site's sending.
 *
 * ── WHY A SEPARATE TABLE AND NOT A FLAG ───────────────────────────────────
 *
 * `VerificationRecipientFinder::newsletters()` carries NO `site_id` condition
 * at all — every verified row in `newsletters`, whichever site it belongs to,
 * is a candidate for the post-verification promotion, which is a
 * Winpalack-branded casino offer by construction. `BonusTemplate::SCOPE_ALL`
 * — the DEFAULT in the campaign editor — reaches every site for the same
 * reason.
 *
 * So an events subscriber sitting in `newsletters` would have received casino
 * marketing automatically, with nobody choosing it, the first time either
 * sweep ran. Adding exclusions to those two finders would have meant changing
 * casino sending logic — which this work is forbidden to touch — and would
 * leave one `WHERE` clause standing between a consent promise and a breach.
 *
 * A separate table makes it STRUCTURAL: no casino query names `bbd_*`, so no
 * edit to those queries can reach these addresses. These tests assert that
 * rather than trusting it.
 */
class BbdIsolationTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->site] = $this->siteWithKey(['slug' => 'bigbrightday', 'domain' => 'bigbrightday.test']);
    }

    /** A confirmed, mailable Big Bright Day subscriber. */
    private function eventSubscriber(string $email = 'events-only@example.com'): BbdSubscriber
    {
        $row = BbdSubscriber::create([
            'email'        => $email,
            'interests'    => ['Family', 'Music'],
            'consent_text' => 'Yes, email me about new and upcoming Big Bright Day events.',
            'consent_at'   => Carbon::now()->subDays(30),
        ]);

        $row->confirm();

        return $row->fresh();
    }

    // ── The post-verification promotion ─────────────────────────────────────

    public function test_the_post_verification_sweep_never_sees_an_event_subscriber(): void
    {
        $this->eventSubscriber();

        // The delay this stream would use, with its window wide open.
        $due = app(VerificationRecipientFinder::class)->dueForDelay(0, 500, Carbon::now());

        $this->assertSame([], $due, 'the finder reads newsletters and forum_users, never bbd_subscribers');
    }

    /*
     * THE CONTROL. The same sweep DOES find an ordinary newsletter subscriber
     * on the same site — which is what proves the assertion above is about
     * the table and not about an empty fixture.
     */
    public function test_but_it_does_find_an_ordinary_newsletter_subscriber(): void
    {
        $this->eventSubscriber();

        $n = Newsletter::create(['site_id' => $this->site->id, 'email' => 'casino@example.com']);
        $n->forceFill(['verified' => true, 'verified_at' => Carbon::now()->subHour()])->save();

        $due = app(VerificationRecipientFinder::class)->dueForDelay(0, 500, Carbon::now());

        $this->assertCount(1, $due);
        $this->assertSame('casino@example.com', $due[0]->person->email);
    }

    // ── Bonus templates ─────────────────────────────────────────────────────

    public function test_an_all_sites_bonus_campaign_never_reaches_an_event_subscriber(): void
    {
        $this->eventSubscriber();

        $template = BonusTemplate::create([
            'name'            => 'Network-wide',
            'site_id'         => $this->site->id,
            'recipient_scope' => BonusTemplate::SCOPE_ALL,
            'delay_days'      => 1,
            'include_existing' => true,
            'subject'         => 'A bonus',
            'from_name'       => 'Winpalack',
            'from_email'      => 'offers@example.test',
        ]);

        $found = app(RecipientFinder::class)->dueForDelay(
            collect([$template]),
            1,
            500,
            Carbon::now(),
        );

        $this->assertSame([], $found, 'SCOPE_ALL means every SITE, not every table');
    }

    // ── Scheduled promotions ────────────────────────────────────────────────

    public function test_no_casino_sending_table_can_join_to_the_event_list(): void
    {
        $this->eventSubscriber('shared@example.com');

        /*
         * The same ADDRESS on both lists is the hard case: one human, two
         * separate acts of consent. The casino streams must still see only
         * their own row, and the events list only its own.
         */
        $n = Newsletter::create(['site_id' => $this->site->id, 'email' => 'shared@example.com']);
        $n->forceFill(['verified' => true, 'verified_at' => Carbon::now()->subHour()])->save();

        $due = app(VerificationRecipientFinder::class)->dueForDelay(0, 500, Carbon::now());

        $this->assertCount(1, $due, 'one recipient, from newsletters');
        // The event list is untouched by anything the casino sweep does.
        $this->assertSame(1, BbdSubscriber::query()->mailable()->count());
    }

    // ── The schema itself ───────────────────────────────────────────────────

    /*
     * A STRUCTURAL assertion rather than a behavioural one, and the most
     * durable of the lot: it fails the day somebody adds a foreign key from a
     * casino table to this one, which is how the two lists would start to be
     * joinable in the first place.
     */
    public function test_the_event_tables_have_no_relationship_to_any_casino_table(): void
    {
        /*
         * WRITTEN FOR BOTH DRIVERS ON PURPOSE. The suite runs on SQLite and
         * production is MySQL, and a test that skips on the driver it is
         * actually run with is a test that never runs — which, for the most
         * durable assertion here, would be the worst place to have one.
         */
        $pairs = DB::connection()->getDriverName() === 'mysql'
            ? $this->foreignKeysMysql()
            : $this->foreignKeysSqlite();

        foreach ($pairs as [$from, $column, $to]) {
            $touchesBbd = str_starts_with($from, 'bbd_') || str_starts_with($to, 'bbd_');

            if (! $touchesBbd) {
                continue;
            }

            // A key either stays inside the module or it is the thing that
            // would make the two lists joinable. There is no third case.
            $this->assertStringStartsWith('bbd_', $from, "{$from}.{$column} -> {$to}");
            $this->assertStringStartsWith('bbd_', $to, "{$from}.{$column} -> {$to}");
        }

        $this->assertNotEmpty($pairs, 'the introspection returned nothing, so it proved nothing');
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function foreignKeysMysql(): array
    {
        $rows = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME
               FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE()
                AND REFERENCED_TABLE_NAME IS NOT NULL',
        );

        return array_map(
            static fn (object $r): array => [
                (string) $r->TABLE_NAME,
                (string) $r->COLUMN_NAME,
                (string) $r->REFERENCED_TABLE_NAME,
            ],
            $rows,
        );
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function foreignKeysSqlite(): array
    {
        $tables = DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        $out = [];

        foreach ($tables as $t) {
            $name = (string) $t->name;

            foreach (DB::select("PRAGMA foreign_key_list('" . str_replace("'", "''", $name) . "')") as $fk) {
                $out[] = [$name, (string) $fk->from, (string) $fk->table];
            }
        }

        return $out;
    }

    // ── Enquiries are not a list ────────────────────────────────────────────

    public function test_an_enquiry_subscribes_nobody(): void
    {
        BbdEnquiry::create([
            'name'       => 'Ada',
            'email'      => 'ada@example.com',
            'event_type' => 'Wedding',
            'message'    => 'Roughly 80 guests.',
        ]);

        // The form promises this to the reader in as many words, and the way
        // it stays true is that nothing in any sending path reads this table.
        $this->assertSame(0, BbdSubscriber::query()->count());
        $this->assertSame(0, Newsletter::query()->count());
    }
}
