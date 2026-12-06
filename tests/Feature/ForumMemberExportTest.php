<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ForumUser;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * `GET forum-members/export` — the Users screen as a file, CSV or .xlsx.
 *
 * The thing worth pinning is not the writers, which {@see \App\Support\CsvExport}
 * and {@see \App\Support\XlsxExport} own, but the promise the buttons make: the file is EXACTLY the rows the
 * filters match, across every page. An export that quietly ignored a filter
 * would be discovered only after somebody had mailed the wrong people from it,
 * so each filter gets a test of its own.
 *
 * Second: what must never be in the file. These rows carry a password hash and
 * a remember token, and a visitor list that leaks either is a breach rather
 * than an export.
 */
class ForumMemberExportTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private const string URL = '/api/v1/admin/forum-members/export';

    private Site $site;

    /** Sign in lazily, so the one test about an anonymous caller can skip it. */
    private bool $signedIn = false;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-03 09:00:00');

        [$this->site] = $this->siteWithKey(['forum_enabled' => true, 'accounts_enabled' => true]);
    }

    private function asAdmin(): void
    {
        if (! $this->signedIn) {
            $this->actingAsAdmin();
            $this->signedIn = true;
        }
    }

    /** @param  array<string, mixed>  $columns  written straight to the row; most are not fillable */
    private function member(string $name, string $email, array $columns = []): ForumUser
    {
        $member = ForumUser::create([
            'site_id'      => $this->site->id,
            'display_name' => $name,
            'email'        => $email,
            'password'     => bcrypt('secret-password'),
        ]);

        $member->forceFill([
            'slug'   => str($name)->slug()->value(),
            'status' => ForumUser::STATUS_ACTIVE,
            ...$columns,
        ])->save();

        return $member->refresh();
    }

    /** The file as text. A streamed download has to be run to produce a body. */
    private function csv(string $query = ''): string
    {
        $this->asAdmin();

        $response = $this->get(self::URL . $query);
        $response->assertOk();

        return $response->streamedContent();
    }

    /** @return list<string> the data rows, header and trailing blank dropped */
    private function rows(string $query = ''): array
    {
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $this->csv($query)))));
        array_shift($lines);

        return $lines;
    }

    // ── The file itself ─────────────────────────────────────────────────────

    public function test_it_downloads_a_csv_with_the_member_on_one_row(): void
    {
        $this->member('Vladimir', 'vladimir@example.test', [
            'email_verified_at'    => Carbon::parse('2026-10-21 09:31:00'),
            'created_at'           => Carbon::parse('2026-10-21 09:27:00'),
            'last_seen_at'         => Carbon::parse('2026-12-01 18:04:00'),
            'posts_count'          => 9,
            'approved_posts_count' => 7,
        ]);

        $this->asAdmin();
        $response = $this->get(self::URL);

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('attachment;', (string) $response->headers->get('content-disposition'));
        // Dated, so two exports taken a week apart do not overwrite each other
        // in the operator's downloads folder.
        $this->assertStringContainsString('forum-users-2026-12-03.csv', (string) $response->headers->get('content-disposition'));

        $csv = $response->streamedContent();

        $this->assertStringContainsString('Name,Email,Role,Status', $csv);
        $this->assertStringContainsString('Vladimir,vladimir@example.test,user,active', $csv);
        // UTC, in a shape a spreadsheet sorts. The screen renders local time;
        // a file does not know who will open it.
        //
        // Quoted because fputcsv() encloses any field containing a space —
        // the headings "Confirmed at (UTC)" and the rest are quoted for the
        // same reason. Still valid CSV, and every spreadsheet unquotes it.
        $this->assertStringContainsString('"2026-10-21 09:31","2026-10-21 09:27","2026-12-01 18:04"', $csv);
        $this->assertStringContainsString('7,9', $csv);
    }

    public function test_a_timestamp_that_never_happened_is_empty_rather_than_a_dash(): void
    {
        // A spreadsheet can sort and filter an empty cell; it cannot do either
        // with a word sitting in a date column.
        $this->member('Nora', 'nora@example.test', [
            'email_verified_at' => null,
            'last_seen_at'      => null,
        ]);

        $this->assertStringContainsString('Nora,nora@example.test,user,active,,', $this->csv());
    }

    public function test_it_never_writes_a_password_hash_or_a_token(): void
    {
        $member = $this->member('Vladimir', 'vladimir@example.test');
        $member->forceFill(['remember_token' => 'remember-me-token-value'])->save();

        $csv = $this->csv();

        $this->assertStringNotContainsString('remember-me-token-value', $csv);
        $this->assertStringNotContainsString((string) $member->password, $csv);
        $this->assertStringNotContainsString('$2y$', $csv);
    }

    // ── It exports what the filters match ───────────────────────────────────

    public function test_the_search_filter_narrows_the_file(): void
    {
        $this->member('Vladimir', 'vladimir@example.test');
        $this->member('Nora', 'nora@example.test');

        $rows = $this->rows('?search=nora');

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('nora@example.test', $rows[0]);
    }

    public function test_the_status_filter_narrows_the_file(): void
    {
        $this->member('Active one', 'active@example.test');
        $this->member('Banned one', 'banned@example.test', ['status' => ForumUser::STATUS_BANNED]);

        $rows = $this->rows('?status=banned');

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('banned@example.test', $rows[0]);
    }

    public function test_the_role_filter_narrows_the_file(): void
    {
        $this->member('Plain', 'plain@example.test');
        $this->member('Mod', 'mod@example.test', ['role' => ForumUser::ROLE_MODERATOR]);

        $rows = $this->rows('?role=moderator');

        $this->assertCount(1, $rows);
        $this->assertStringContainsString('mod@example.test', $rows[0]);
    }

    public function test_the_verified_filter_narrows_the_file_both_ways(): void
    {
        $this->member('Confirmed', 'confirmed@example.test', ['email_verified_at' => Carbon::now()->subDay()]);
        $this->member('Pending', 'pending@example.test', ['email_verified_at' => null]);

        $confirmed = $this->rows('?verified=1');
        $this->assertCount(1, $confirmed);
        $this->assertStringContainsString('confirmed@example.test', $confirmed[0]);

        // The other half of the same filter: `verified=0` is a selection, not
        // the absence of one, so it must not fall through to everybody.
        $pending = $this->rows('?verified=0');
        $this->assertCount(1, $pending);
        $this->assertStringContainsString('pending@example.test', $pending[0]);
    }

    public function test_no_filters_export_every_member(): void
    {
        $this->member('One', 'one@example.test');
        $this->member('Two', 'two@example.test', ['status' => ForumUser::STATUS_BANNED]);
        $this->member('Three', 'three@example.test', ['role' => ForumUser::ROLE_MODERATOR]);

        $this->assertCount(3, $this->rows());
    }

    public function test_it_exports_past_the_first_page_of_the_listing(): void
    {
        /*
         * The promise the button makes: the file is the whole matching set,
         * not the 25 rows being looked at. The listing is simple-paginated, so
         * this is the one place where "everything" has to be true.
         */
        for ($i = 1; $i <= 30; $i++) {
            $this->member('Member ' . $i, 'member' . $i . '@example.test');
        }

        $this->assertCount(30, $this->rows());
    }

    // ── The workbook ────────────────────────────────────────────────────────

    /**
     * A workbook's text, and the sheet XML on its own.
     *
     * BOTH parts are read, and the file is deleted afterwards. OpenSpout
     * writes INLINE strings by default, so `xl/sharedStrings.xml` is empty
     * here — an assertion against that file alone passes for text that is not
     * in the workbook at all, which is the one way these tests could lie.
     *
     * @return array{0: string, 1: string}  [sheet xml, sheet xml + shared strings]
     */
    private function workbookText(string $path): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $strings = (string) $zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        @unlink($path);

        return [$sheet, $sheet . $strings];
    }

    public function test_xlsx_downloads_a_workbook_with_the_same_name_and_columns(): void
    {
        $this->asAdmin();
        $this->member('Vladimir', 'vladimir@example.test', [
            'email_verified_at'    => Carbon::parse('2026-10-21 09:31:00'),
            'posts_count'          => 9,
            'approved_posts_count' => 7,
        ]);

        $response = $this->get(self::URL . '?format=xlsx');
        $response->assertOk();

        $this->assertStringContainsString(
            'spreadsheetml.sheet',
            (string) $response->headers->get('content-type'),
        );
        $this->assertStringContainsString('forum-users-2026-12-03.xlsx', (string) $response->headers->get('content-disposition'));

        // An .xlsx is a zip. Reading it back is the only honest way to assert
        // what is in a binary file, and it also proves the writer closed it:
        // a truncated workbook opens as "file is corrupt", not as empty.
        $path = tempnam(sys_get_temp_dir(), 'members') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $this->assertSame('PK', substr((string) file_get_contents($path), 0, 2));

        [$xml, $text] = $this->workbookText($path);

        foreach (['Name', 'Email', 'Confirmed at (UTC)', 'Posts accepted', 'Ban reason', 'Site'] as $heading) {
            $this->assertStringContainsString($heading, $text);
        }

        $this->assertStringContainsString('vladimir@example.test', $text);
        $this->assertStringContainsString('2026-10-21 09:31', $text);
        // The counts are written as numbers, not text, so a spreadsheet can
        // sum and sort them without anyone retyping the column.
        $this->assertMatchesRegularExpression('/<v>7<\/v>/', $xml);
    }

    public function test_the_workbook_honours_the_filters_too(): void
    {
        $this->asAdmin();
        $this->member('Plain', 'plain@example.test');
        $this->member('Mod', 'mod@example.test', ['role' => ForumUser::ROLE_MODERATOR]);

        $path = tempnam(sys_get_temp_dir(), 'members') . '.xlsx';
        file_put_contents($path, $this->get(self::URL . '?format=xlsx&role=moderator')->assertOk()->streamedContent());

        [, $text] = $this->workbookText($path);

        $this->assertStringContainsString('mod@example.test', $text);
        $this->assertStringNotContainsString('plain@example.test', $text);
    }

    public function test_an_unknown_format_is_refused_rather_than_quietly_a_csv(): void
    {
        // A caller that asked for a workbook and got a .csv back finds out in
        // a parser, not on a screen.
        $this->asAdmin();
        $this->member('Vladimir', 'vladimir@example.test');

        $this->getJson(self::URL . '?format=pdf')
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');
    }

    public function test_no_format_is_still_the_csv(): void
    {
        $this->asAdmin();
        $this->member('Vladimir', 'vladimir@example.test');

        $this->get(self::URL)
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }

    public function test_an_unknown_filter_value_is_refused_rather_than_ignored(): void
    {
        // Same validator as the listing and the count. A junk status that
        // filtered nothing would hand back a file of EVERYONE under a name
        // that says otherwise.
        $this->asAdmin();
        $this->member('Vladimir', 'vladimir@example.test');

        $this->getJson(self::URL . '?status=deleted')
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_it_requires_an_admin_session(): void
    {
        $this->member('Vladimir', 'vladimir@example.test');

        // A visitor list behind a bearer token is the whole point of the
        // download helper on the client: never signed in here, so the endpoint
        // has to refuse rather than stream.
        $this->getJson(self::URL)->assertUnauthorized();
    }
}
