<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendNewsletterWelcomeEmail;
use App\Mail\NewsletterSubscribedMail;
use App\Models\Newsletter;
use App\Models\Site;
use App\Models\SiteEmailTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

class SubscriptionEmailTemplateTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.sendgrid.from_domain', 'mail.test');
    }

    // ── Admin template management ─────────────────────────────────────────

    public function test_admin_show_auto_creates_default_template(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->getJson("/api/v1/admin/sites/{$site->id}/email-template")
            ->assertOk()
            ->assertJsonPath('data.site_id', $site->id)
            ->assertJsonPath('data.header_title', 'Subscription Confirmed')
            ->assertJsonPath('data.from_domain', 'mail.test');

        $this->assertDatabaseCount('site_email_templates', 1);
    }

    // -- The call-to-action button ----------------------------------------

    /** @return array<string, mixed> */
    private function buttonPayload(array $overrides = []): array
    {
        return array_merge(SiteEmailTemplate::defaultsFor(new Site(['name' => 'T'])), [
            'button_text'      => 'Claim your {{site_name}} bonus',
            'button_url'       => 'https://example.com/offer',
            'button_color'     => '#0e8f4f',
            'button_font_size' => 18,
        ], $overrides);
    }

    public function test_button_renders_with_its_colour_size_label_and_link(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->putJson("/api/v1/admin/sites/{$site->id}/email-template", $this->buttonPayload())
            ->assertOk();

        $html = $this->renderTemplate($site);

        $this->assertStringContainsString('href="https://example.com/offer"', $html);
        $this->assertStringContainsString('bgcolor="#0e8f4f"', $html);
        $this->assertStringContainsString('font-size:18px', $html);
        // The label goes through placeholder substitution like any other copy.
        //
        // e() the name, don't interpolate it raw: the factory's company names
        // include apostrophes ("Rath-O'Kon"), which the template escapes to
        // `&#039;` — so a raw expectation passed or failed depending on which
        // name faker happened to pick.
        $this->assertStringContainsString('Claim your '.e($site->name).' bonus', $html);
    }

    public function test_half_a_button_renders_nothing(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        // A label with nowhere to go is a dead control, so it is not drawn.
        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/email-template",
            $this->buttonPayload(['button_url' => null])
        )->assertOk();

        $this->assertStringNotContainsString('padding:14px 28px', $this->renderTemplate($site));
    }

    public function test_button_label_colour_is_derived_for_contrast(): void
    {
        $template = new SiteEmailTemplate();

        // Dark brand colour -> white label; light one -> black. Both clear 4.5:1.
        $template->button_color = '#4f1d96';
        $this->assertSame('#ffffff', $template->buttonTextColor());

        $template->button_color = '#ffe45c';
        $this->assertSame('#000000', $template->buttonTextColor());

        // Unparseable input must not produce an invisible label.
        $template->button_color = 'not-a-colour';
        $this->assertSame('#ffffff', $template->buttonTextColor());
    }

    public function test_button_falls_back_to_the_accent_colour_and_16px(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/email-template",
            $this->buttonPayload(['button_color' => null, 'button_font_size' => null])
        )->assertOk();

        $html = $this->renderTemplate($site);

        $this->assertStringContainsString('bgcolor="#4f1d96"', $html);
        $this->assertStringContainsString('font-size:16px', $html);
    }

    public function test_a_non_http_scheme_is_rejected_and_never_rendered(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        // Rejected at validation -- a button is the most clicked thing in an
        // email, so `javascript:` must not even be storable.
        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/email-template",
            $this->buttonPayload(['button_url' => 'javascript:alert(1)'])
        )->assertStatus(422)->assertJsonValidationErrors('button_url');

        // And dropped again at render, in case one ever got in another way.
        $template = SiteEmailTemplate::firstOrCreate(
            ['site_id' => $site->id],
            SiteEmailTemplate::defaultsFor($site)
        );
        $template->forceFill([
            'button_text' => 'Go',
            'button_url'  => 'javascript:alert(1)',
        ])->save();

        $this->assertSame('', $template->fresh()->render(['site_name' => $site->name])['button_url']);
    }

    public function test_button_label_is_escaped(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/email-template",
            $this->buttonPayload(['button_text' => '<script>bad</script>'])
        )->assertOk();

        $this->assertStringNotContainsString('<script>bad', $this->renderTemplate($site));
    }

    public function test_button_font_size_is_bounded(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->putJson("/api/v1/admin/sites/{$site->id}/email-template", $this->buttonPayload(['button_font_size' => 4]))
            ->assertStatus(422)->assertJsonValidationErrors('button_font_size');

        $this->putJson("/api/v1/admin/sites/{$site->id}/email-template", $this->buttonPayload(['button_font_size' => 99]))
            ->assertStatus(422)->assertJsonValidationErrors('button_font_size');
    }

    public function test_live_preview_shows_the_button_before_it_is_saved(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        /*
         * A DIFFERENT CODE PATH from the saved template, and the one an
         * operator meets first. The preview builds an UNSAVED
         * SiteEmailTemplate straight from the validated payload, so the button
         * helpers have to work on a model that was never persisted — which is
         * exactly the kind of thing that works in a test against ->save() and
         * then renders nothing in the panel.
         */
        $response = $this->postJson(
            "/api/v1/admin/sites/{$site->id}/email-template/preview",
            $this->buttonPayload()
        )->assertOk();

        $html = $response->json('html');

        $this->assertStringContainsString('href="https://example.com/offer"', $html);
        $this->assertStringContainsString('bgcolor="#0e8f4f"', $html);
        $this->assertStringContainsString('font-size:18px', $html);

        // Nothing was written: a preview must not create or mutate a template.
        $this->assertDatabaseMissing('site_email_templates', ['button_url' => 'https://example.com/offer']);
    }

    /** Render the site's stored template the way the mailer does. */
    private function renderTemplate(Site $site): string
    {
        $template = SiteEmailTemplate::where('site_id', $site->id)->firstOrFail();
        $data = $template->render(['site_name' => $site->name, 'year' => '2026']);

        return view('mail.newsletter.subscribed', [
            't'              => $data,
            'accent'         => $data['accent_color'],
            'unsubscribeUrl' => 'https://example.com/u/abc',
            'logoUrl'        => null,
            'siteName'       => $site->name,
            'siteUrl'        => 'https://example.com',
        ])->render();
    }

    public function test_admin_can_update_template(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $payload = $this->validPayload(['heading' => 'Welcome aboard!']);

        $this->putJson("/api/v1/admin/sites/{$site->id}/email-template", $payload)
            ->assertOk()
            ->assertJsonPath('data.heading', 'Welcome aboard!');

        $this->assertDatabaseHas('site_email_templates', [
            'site_id' => $site->id,
            'heading' => 'Welcome aboard!',
        ]);
    }

    public function test_from_email_accepts_any_valid_address(): void
    {
        // The from-domain lock was removed (SMTP era) so previews/saves no longer
        // break when the configured domain drifts; any valid address is accepted.
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/email-template",
            $this->validPayload(['from_email' => 'offers@some-other-domain.com']),
        )->assertOk()->assertJsonPath('data.from_email', 'offers@some-other-domain.com');
    }

    public function test_from_email_must_be_a_valid_email(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->putJson(
            "/api/v1/admin/sites/{$site->id}/email-template",
            $this->validPayload(['from_email' => 'not-an-email']),
        )->assertStatus(422)->assertJsonValidationErrorFor('from_email');
    }

    public function test_preview_renders_html_without_persisting(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        $this->postJson(
            "/api/v1/admin/sites/{$site->id}/email-template/preview",
            $this->validPayload(['header_title' => 'Totally Custom Title']),
        )->assertOk()
            ->assertJsonPath('html', fn (string $html): bool => str_contains($html, 'Totally Custom Title'));

        // Preview must not write.
        $this->assertDatabaseMissing('site_email_templates', ['header_title' => 'Totally Custom Title']);
    }

    public function test_template_endpoints_require_auth(): void
    {
        [$site] = $this->siteWithKey();

        $this->getJson("/api/v1/admin/sites/{$site->id}/email-template")->assertUnauthorized();
    }

    // ── Sending uses the per-site template ────────────────────────────────

    public function test_welcome_job_sends_verify_email_via_sendgrid(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey();
        $site->verifyEmailOrDefault();

        $newsletter = Newsletter::create(['site_id' => $site->id, 'email' => 'fan@example.com']);

        (new SendNewsletterWelcomeEmail($site->id, 'fan@example.com'))
            ->handle(app(\App\Services\VerifyEmailService::class));

        Mail::assertSent(\App\Mail\VerifyEmailMail::class, function (\App\Mail\VerifyEmailMail $mail) use ($newsletter): bool {
            return $mail->hasTo('fan@example.com')
                // Verify link carries the subscriber's subscription token.
                && str_contains($mail->verifyUrl, (string) $newsletter->unsubscribe_token);
        });
    }

    public function test_welcome_email_is_skipped_when_verify_template_inactive(): void
    {
        Mail::fake();
        [$site] = $this->siteWithKey();
        $site->verifyEmailOrDefault()->update(['active' => false]);
        Newsletter::create(['site_id' => $site->id, 'email' => 'fan@example.com']);

        (new SendNewsletterWelcomeEmail($site->id, 'fan@example.com'))
            ->handle(app(\App\Services\VerifyEmailService::class));

        Mail::assertNothingSent();
    }

    // ── Unsubscribe ───────────────────────────────────────────────────────

    public function test_subscriber_can_unsubscribe_with_token(): void
    {
        [$site, $key] = $this->siteWithKey();
        $newsletter = Newsletter::create(['site_id' => $site->id, 'email' => 'bye@example.com']);

        $this->postJson(
            $this->publicBase($site) . '/newsletter/unsubscribe',
            ['token' => $newsletter->unsubscribe_token],
            $this->siteHeaders($key),
        )->assertOk()->assertJson(['ok' => true]);

        // Per-stream opt-out is recorded; the subscriber row is NOT deleted.
        $this->assertDatabaseHas('unsubscribes', [
            'site_id' => $site->id,
            'email'   => 'bye@example.com',
            'type'    => 'subscription',
        ]);
        $this->assertNotSoftDeleted('newsletters', ['id' => $newsletter->id]);
    }

    public function test_unsubscribe_is_idempotent_for_unknown_token(): void
    {
        [$site, $key] = $this->siteWithKey();

        $this->postJson(
            $this->publicBase($site) . '/newsletter/unsubscribe',
            ['token' => str_repeat('a', 64)],
            $this->siteHeaders($key),
        )->assertOk()->assertJson(['ok' => true]);

        // Unknown token records nothing (never reveals list membership).
        $this->assertDatabaseCount('unsubscribes', 0);
    }

    public function test_unsubscribe_token_is_scoped_to_its_site(): void
    {
        [$siteA] = $this->siteWithKey();
        [$siteB, $keyB] = $this->siteWithKey();
        $newsletter = Newsletter::create(['site_id' => $siteA->id, 'email' => 'x@example.com']);

        // Using site B's key with site A's token must not record an opt-out.
        $this->postJson(
            $this->publicBase($siteB) . '/newsletter/unsubscribe',
            ['token' => $newsletter->unsubscribe_token],
            $this->siteHeaders($keyB),
        )->assertOk();

        $this->assertDatabaseCount('unsubscribes', 0);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function validPayload(array $overrides = []): array
    {
        return [
            'from_name'         => 'Idev Affiliation',
            'from_email'        => 'offers@mail.test',
            'subject'           => 'Thanks for subscribing to {{site_name}} offers',
            'header_title'      => 'Subscription Confirmed',
            'header_subtitle'   => 'Thanks for joining.',
            'heading'           => 'Thank you for subscribing!',
            'intro_text'        => "You're all set.",
            'offer_text'        => 'Your **bonus** is on the way.',
            'spam_notice'       => 'Check your spam folder.',
            'footer_note'       => 'You subscribed at {{site_name}}.',
            'unsubscribe_label' => 'Unsubscribe',
            'copyright_text'    => '© {{year}} {{site_name}}.',
            'accent_color'      => '#4f46e5',
            'active'            => true,
            ...$overrides,
        ];
    }
}
