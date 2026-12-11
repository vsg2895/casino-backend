<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ApplyOperatorVerifyCopy;
use App\Models\Newsletter;
use App\Models\OperatorSetting;
use App\Models\Site;
use App\Models\SiteVerifyEmail;
use App\Models\Unsubscribe;
use App\Models\User;
use App\Services\VerifyEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The operator — the parent brand behind every site — and what it changes about
 * the verify email.
 *
 * Three things are pinned here that nothing else pins:
 *
 *  1. PER-SITE BRANDING SURVIVES. The sender, the header and {{site_name}} still
 *     name the brand somebody subscribed to. This whole feature is worthless if
 *     it quietly turns every email into a Winpalack email.
 *  2. THE VERIFY LINK IS THE OPERATOR'S, ON EVERY SITE. Button and fallback
 *     alike, and built from the operator row rather than from the site — the
 *     one thing a reader of the old code would expect to be per-site.
 *  3. NO RAW PLACEHOLDER EVER REACHES A RECIPIENT. A template written before
 *     these placeholders existed, and a line switched off, must both render
 *     clean — never `{{operator_line}}`, and never a dangling comma where an
 *     empty address used to be.
 *
 * NO REAL EMAIL, NO REAL DATABASE — enforced by Tests\TestCase.
 */
class OperatorVerifyEmailTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    /** A site whose own domain is deliberately NOT the operator's. */
    private function brandSite(string $slug = 'betpulsehq', string $name = 'Betpulsehq'): Site
    {
        [$site] = $this->siteWithKey(['slug' => $slug, 'name' => $name, 'domain' => $slug . '.com']);

        return $site;
    }

    private function render(Site $site, ?SiteVerifyEmail $template = null): string
    {
        return app(VerifyEmailService::class)
            ->previewMail($site, ($template ?? $site->verifyEmailOrDefault())->refresh(), 'fan@example.com')
            ->render();
    }

    // ── The settings row itself ─────────────────────────────────────────────

    public function test_the_operator_row_materialises_with_defaults_and_stays_one_row(): void
    {
        $first = OperatorSetting::current();

        $this->assertSame('Winpalack', $first->operator_name);
        $this->assertSame('winpalack.com', $first->operator_domain);
        // Empty on purpose: an invented postal address is worse than none.
        $this->assertSame('', $first->address());
        $this->assertTrue($first->operator_line_enabled);

        $this->assertSame($first->id, OperatorSetting::current()->id);
        $this->assertSame(1, OperatorSetting::query()->count());
    }

    public function test_a_pasted_url_is_reduced_to_a_host_when_the_link_is_built(): void
    {
        $operator = OperatorSetting::current();
        $operator->update(['operator_domain' => 'https://Winpalack.com/verify/']);

        $this->assertSame('Winpalack.com', $operator->domain());
        $this->assertSame('https://Winpalack.com/verify/abc', $operator->verifyUrl('abc'));
    }

    public function test_an_emptied_name_or_domain_falls_back_rather_than_breaking_the_link(): void
    {
        $operator = OperatorSetting::current();
        $operator->update(['operator_name' => '   ', 'operator_domain' => '']);

        // `https:///verify/x` is not a link, in the one email that exists to be
        // clicked, so neither field may ever resolve to nothing.
        $this->assertSame('Winpalack', $operator->name());
        $this->assertSame('https://winpalack.com/verify/x', $operator->verifyUrl('x'));
    }

    // ── The operated-by line: network switch and per-site override ──────────

    public function test_the_line_follows_the_network_switch_while_a_site_inherits(): void
    {
        $site = $this->brandSite();
        $operator = OperatorSetting::current();

        $this->assertSame(Site::OPERATOR_LINE_INHERIT, $site->operatorLineMode());
        $this->assertSame('Betpulsehq is operated by Winpalack.', $operator->lineFor($site));

        $operator->update(['operator_line_enabled' => false]);
        $this->assertSame('', $operator->lineFor($site));
    }

    public function test_a_site_can_pin_the_line_against_the_network_either_way(): void
    {
        $site = $this->brandSite();
        $operator = OperatorSetting::current();

        $operator->update(['operator_line_enabled' => false]);
        $site->update(['operator_line_mode' => Site::OPERATOR_LINE_ON]);
        $this->assertSame('Betpulsehq is operated by Winpalack.', $operator->lineFor($site->refresh()));

        $operator->update(['operator_line_enabled' => true]);
        $site->update(['operator_line_mode' => Site::OPERATOR_LINE_OFF]);
        $this->assertSame('', $operator->lineFor($site->refresh()));
    }

    public function test_an_unrecognised_mode_inherits_rather_than_silently_switching_off(): void
    {
        $site = $this->brandSite();
        // A legacy row, or a value nothing in the code writes any more. Dropping
        // a required identity line on the strength of it would be the worst of
        // the available answers.
        $site->forceFill(['operator_line_mode' => 'whatever'])->save();

        $this->assertSame(Site::OPERATOR_LINE_INHERIT, $site->refresh()->operatorLineMode());
        $this->assertTrue(OperatorSetting::current()->lineEnabledFor($site));
    }

    // ── The verify link ─────────────────────────────────────────────────────

    public function test_every_site_advertises_the_operators_verify_url_twice(): void
    {
        $site = $this->brandSite();
        $html = $this->render($site);

        // Three times, which is what the layout actually emits: the button's
        // href, the fallback's href, and the fallback's visible text — a
        // recipient who distrusts the button can read where it goes.
        $this->assertSame(3, substr_count($html, 'https://winpalack.com/verify/'));

        // And NOT the site's own domain, which is what it used to be.
        $this->assertStringNotContainsString('betpulsehq.com/verify/', $html);
    }

    public function test_changing_the_operator_domain_moves_every_sites_verify_link(): void
    {
        OperatorSetting::current()->update(['operator_domain' => 'network.example']);

        $html = $this->render($this->brandSite());

        $this->assertStringContainsString('https://network.example/verify/', $html);
        $this->assertStringNotContainsString('winpalack.com/verify/', $html);
    }

    public function test_the_unsubscribe_link_stays_on_the_site_that_mailed_them(): void
    {
        $site = $this->brandSite();
        $template = $site->verifyEmailOrDefault();

        // Opting out is about the list that mailed you, and that is this site's
        // own list — only the verify link moved.
        $this->assertStringContainsString(
            $site->frontendBaseUrl() . '/unsubscribe/',
            $template->unsubscribeUrl($site, 'tok'),
        );
    }

    // ── Per-site branding survives ──────────────────────────────────────────

    public function test_the_sender_and_the_header_still_name_the_site(): void
    {
        $site = $this->brandSite();
        $template = $site->verifyEmailOrDefault();

        $mail = app(VerifyEmailService::class)->previewMail($site, $template, 'fan@example.com');
        $html = $mail->render();

        // The From name is the site's, not the operator's.
        $this->assertSame('Betpulsehq', $mail->envelope()->from?->name);
        // And the body introduces the site.
        $this->assertStringContainsString('Betpulsehq', $html);
        $this->assertStringContainsString('activate your <strong>Betpulsehq</strong> subscription', $html);
    }

    // ── The new copy ────────────────────────────────────────────────────────

    public function test_the_network_paragraph_and_the_footer_name_the_operator(): void
    {
        $operator = OperatorSetting::current();
        $operator->update(['operator_address' => '12 Example Road, London, W1A 1AA']);

        $html = $this->render($this->brandSite());

        /*
         * WHO OPERATES THE BRAND, in the body copy — not only in the small
         * print at the bottom. It used to read "Betpulsehq is part of the
         * Winpalack network", which describes a relationship without saying
         * who answers for the mail.
         */
        $this->assertStringContainsString('Betpulsehq is operated by Winpalack.', $html);
        $this->assertStringContainsString('selected by Winpalack', $html);
        $this->assertStringContainsString('Winpalack, 12 Example Road, London, W1A 1AA', $html);
        $this->assertStringContainsString('© ' . now()->year . ' Winpalack. All rights reserved.', $html);
    }

    public function test_the_invented_placeholder_address_is_gone_from_the_defaults(): void
    {
        $site = $this->brandSite();

        $this->assertStringNotContainsString(
            '123 Example Street',
            implode(' ', array_map('strval', SiteVerifyEmail::defaultsFor($site))),
        );
        $this->assertStringNotContainsString('123 Example Street', $this->render($site));
    }

    public function test_an_empty_address_leaves_no_dangling_comma(): void
    {
        // The identity line joins two placeholders with a literal comma, and the
        // address is empty until somebody fills it in. "Winpalack, " in a
        // CAN-SPAM line reads as a truncated record.
        $html = $this->render($this->brandSite());

        $this->assertStringContainsString('Winpalack', $html);
        $this->assertStringNotContainsString('Winpalack, &nbsp;', $html);
        $this->assertStringNotContainsString('Winpalack,<', $html);
        $this->assertStringNotContainsString('Winpalack, <', $html);
    }

    public function test_the_site_name_is_no_longer_glued_in_front_of_the_address(): void
    {
        OperatorSetting::current()->update(['operator_address' => '12 Example Road']);

        $html = $this->render($this->brandSite());

        // It used to render "Betpulsehq, <address>", which claimed the brand was
        // the entity at the operator's address.
        $this->assertStringNotContainsString('Betpulsehq, 12 Example Road', $html);
        $this->assertStringContainsString('Winpalack, 12 Example Road', $html);
    }

    // ── Nothing leaks ───────────────────────────────────────────────────────

    public function test_a_switched_off_line_renders_nothing_rather_than_the_placeholder(): void
    {
        OperatorSetting::current()->update(['operator_line_enabled' => false]);
        $site = $this->brandSite();

        // Put the placeholder somewhere a template author plausibly would.
        $site->verifyEmailOrDefault()->update(['footer_note' => 'Note. {{operator_line}}']);

        $html = $this->render($site);

        $this->assertStringNotContainsString('{{operator_line}}', $html);
        $this->assertStringNotContainsString('is operated by', $html);
        $this->assertStringContainsString('Note.', $html);
    }

    public function test_a_template_predating_these_placeholders_renders_with_no_raw_braces(): void
    {
        $site = $this->brandSite();
        // Exactly the old copy, including the address that used to be hardcoded.
        $site->verifyEmailOrDefault()->update([
            'offer_text'     => 'This makes sure we send your offers to the right inbox.',
            'postal_address' => '123 Example Street, City 00000, Country',
            'copyright_text' => '© {{year}} {{site_name}}. All rights reserved.',
        ]);

        $html = $this->render($site);

        $this->assertStringNotContainsString('{{', $html);
        // Untouched: an operator who wants the old wording keeps it.
        $this->assertStringContainsString('123 Example Street', $html);
        $this->assertStringContainsString('© ' . now()->year . ' Betpulsehq.', $html);
    }

    public function test_the_new_placeholders_all_resolve(): void
    {
        OperatorSetting::current()->update([
            'operator_domain'  => 'winpalack.com',
            'operator_address' => '12 Example Road',
        ]);
        $site = $this->brandSite();
        $site->verifyEmailOrDefault()->update([
            'footer_note' => '{{operator_name}} / {{operator_domain}} / {{operator_address}} / {{site_contact_email}}',
        ]);

        $html = $this->render($site);

        $this->assertStringContainsString(
            'Winpalack / winpalack.com / 12 Example Road / info@betpulsehq.com',
            $html,
        );
    }

    // ── The admin endpoints ─────────────────────────────────────────────────

    public function test_the_operator_screen_reads_and_writes_the_row(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/admin/operator')
            ->assertOk()
            ->assertJsonPath('data.operator_name', 'Winpalack')
            ->assertJsonPath('data.operator_domain', 'winpalack.com');

        $this->putJson('/api/v1/admin/operator', [
            'operator_name'    => 'Winpalack Group',
            'operator_address' => '12 Example Road, London',
        ])
            ->assertOk()
            ->assertJsonPath('data.operator_name', 'Winpalack Group')
            ->assertJsonPath('data.resolved.operator_line_sample', 'Example Site is operated by Winpalack Group.');

        $this->assertSame('12 Example Road, London', OperatorSetting::current()->address());
    }

    public function test_a_url_in_the_domain_field_is_rejected_with_a_reason(): void
    {
        Sanctum::actingAs(User::factory()->create());

        // Silently stripping it at render time is right; silently accepting it
        // at save time hides a field the operator has misunderstood.
        $this->putJson('/api/v1/admin/operator', ['operator_domain' => 'https://winpalack.com/'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('operator_domain');

        $this->putJson('/api/v1/admin/operator', ['operator_domain' => 'not a domain'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('operator_domain');
    }

    public function test_the_operator_screen_needs_an_admin(): void
    {
        $this->getJson('/api/v1/admin/operator')->assertStatus(401);
        $this->putJson('/api/v1/admin/operator', ['operator_name' => 'X'])->assertStatus(401);
    }

    public function test_a_sites_override_is_exposed_and_savable(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $site = $this->brandSite();

        $this->getJson('/api/v1/admin/sites/' . $site->id)
            ->assertOk()
            ->assertJsonPath('data.operator_line_mode', 'inherit');

        $this->putJson('/api/v1/admin/sites/' . $site->id, ['operator_line_mode' => 'off'])
            ->assertOk()
            ->assertJsonPath('data.operator_line_mode', 'off');

        $this->putJson('/api/v1/admin/sites/' . $site->id, ['operator_line_mode' => 'maybe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('operator_line_mode');
    }

    // ── The public verify endpoint ──────────────────────────────────────────

    private function subscriber(Site $site, bool $verified = false): Newsletter
    {
        return Newsletter::create([
            'site_id'           => $site->id,
            'email'             => 'fan@example.com',
            'verified'          => $verified,
            'verified_at'       => $verified ? now()->subDay() : null,
            'unsubscribe_token' => Newsletter::generateUnsubscribeToken(),
        ]);
    }

    public function test_verifying_reports_the_status_and_the_subscribers_own_brand(): void
    {
        $site = $this->brandSite();
        $subscriber = $this->subscriber($site);

        // The landing page is ONE page serving the whole network, so it cannot
        // name the brand unless the API says which it is.
        $this->postJson('/api/v1/verify/' . $subscriber->unsubscribe_token)
            ->assertOk()
            ->assertJsonPath('status', 'verified')
            ->assertJsonPath('site_name', 'Betpulsehq')
            ->assertJsonPath('site_slug', 'betpulsehq');

        $this->assertTrue($subscriber->refresh()->verified);
    }

    public function test_a_second_click_says_already_verified_and_does_not_move_the_timestamp(): void
    {
        $site = $this->brandSite();
        $subscriber = $this->subscriber($site);

        $this->postJson('/api/v1/verify/' . $subscriber->unsubscribe_token)->assertOk();
        $first = $subscriber->refresh()->verified_at;

        $this->postJson('/api/v1/verify/' . $subscriber->unsubscribe_token)
            ->assertOk()
            ->assertJsonPath('status', 'already_verified')
            // The post-verification promotion's delay is measured from here, so
            // a re-click must not restart it — the trigger is unchanged.
            ->assertJsonPath('bonus_email_expected', false);

        $this->assertEquals($first, $subscriber->refresh()->verified_at);
    }

    public function test_an_unknown_token_is_invalid_and_names_no_site(): void
    {
        $this->postJson('/api/v1/verify/' . str_repeat('a', 64))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('status', 'invalid')
            ->assertJsonPath('site_name', null)
            ->assertJsonPath('site_slug', null);

        // A token of the wrong length never reaches the index, and answers the
        // same way.
        $this->postJson('/api/v1/verify/short')
            ->assertOk()
            ->assertJsonPath('status', 'invalid');
    }

    public function test_the_verify_endpoint_never_returns_an_address(): void
    {
        $subscriber = $this->subscriber($this->brandSite());

        $body = $this->postJson('/api/v1/verify/' . $subscriber->unsubscribe_token)->assertOk()->content();

        // The brand is fair game for whoever holds the token; the address and
        // the token itself are not.
        $this->assertStringNotContainsString('fan@example.com', $body);
        $this->assertStringNotContainsString($subscriber->unsubscribe_token, $body);
    }

    // ── The migration command ───────────────────────────────────────────────

    public function test_the_dry_run_diffs_and_writes_nothing_at_all(): void
    {
        Storage::fake('local');
        $site = $this->brandSite();
        $site->verifyEmailOrDefault()->update(['offer_text' => 'Old wording.']);

        $this->artisan('verify-emails:apply-operator-copy --dry-run')
            ->expectsOutputToContain('betpulsehq')
            ->expectsOutputToContain('Old wording.')
            ->assertSuccessful();

        $this->assertSame('Old wording.', $site->verifyEmailOrDefault()->refresh()->offer_text);
        // Not even a backup: a dry run that writes a file is not a dry run.
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_applying_backs_up_first_and_rewrites_only_the_copy(): void
    {
        Storage::fake('local');
        $site = $this->brandSite();
        $template = $site->verifyEmailOrDefault();
        $template->update([
            'offer_text'   => 'Old wording.',
            'from_name'    => 'Betpulsehq Team',
            'from_email'   => 'verify@betpulsehq.com',
            'subject'      => 'Confirm for Betpulsehq',
            'accent_color' => '#111111',
        ]);

        $this->artisan('verify-emails:apply-operator-copy --force')->assertSuccessful();

        $fresh = $template->refresh();

        // The copy moved …
        $this->assertStringContainsString('{{operator_line}}', (string) $fresh->offer_text);
        $this->assertSame('{{operator_name}}, {{operator_address}}', $fresh->postal_address);
        // … and the per-site identity did not. This is the whole point.
        $this->assertSame('Betpulsehq Team', $fresh->from_name);
        $this->assertSame('verify@betpulsehq.com', $fresh->from_email);
        $this->assertSame('Confirm for Betpulsehq', $fresh->subject);
        $this->assertSame('#111111', $fresh->accent_color);

        // A backup of the rows AS THEY WERE, written before anything changed.
        $files = Storage::disk('local')->allFiles();
        $this->assertCount(1, $files);
        $backup = (string) Storage::disk('local')->get($files[0]);
        $this->assertStringContainsString('Old wording.', $backup);
        $this->assertStringContainsString('site_verify_emails', $backup);
    }

    public function test_a_second_run_finds_nothing_to_change(): void
    {
        Storage::fake('local');
        $this->brandSite();

        $this->artisan('verify-emails:apply-operator-copy --force')->assertSuccessful();
        $this->artisan('verify-emails:apply-operator-copy --dry-run')
            ->expectsOutputToContain('Nothing to change')
            ->assertSuccessful();
    }

    public function test_the_command_owns_only_copy_fields(): void
    {
        // A guard on the list itself: adding `from_email` or a colour here would
        // overwrite per-site identity on every run, which is the one thing this
        // command must never do.
        foreach (['from_name', 'from_email', 'subject', 'accent_color', 'footer_text_color', 'contact_email'] as $field) {
            $this->assertNotContains($field, ApplyOperatorVerifyCopy::FIELDS);
        }
    }
}
