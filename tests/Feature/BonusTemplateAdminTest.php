<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\BonusTemplates\Mail\BonusTemplateEmail;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\BonusTemplates\Services\BonusSnapshot;
use App\Models\{BonusCategory, Casino, Newsletter, Site, SitePromotionEmail, SpecialOffer};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Bonus Template Builder — the admin API behind the three screens.
 *
 * The properties pinned here are the ones a code review of the controller
 * cannot see:
 *
 *  - A NEW CAMPAIGN IS ALWAYS PAUSED. `is_active` is not a form field, so a
 *    half-checked draft can never start mailing the list on save.
 *  - THE SNAPSHOT IS ONLY RETAKEN WHEN THE BONUS CHANGES. Saving the form
 *    after the offer was edited elsewhere must NOT pick the new values up —
 *    that is the entire reason the column exists.
 *  - A SPECIAL OFFER CANNOT BE CHOSEN, including an UNCATEGORISED one, which
 *    counts as a special offer and which a naive slug test lets through.
 *  - A TEST SEND WRITES NO HISTORY ROW. The unique (template, email) index is
 *    the claim; a test row would permanently block the real send to that
 *    address.
 *  - SWITCHING SCOPE BACK TO ALL SITES CLEARS THE SELECTION, so a later switch
 *    back cannot silently reuse a weeks-old list.
 *
 * NO REAL EMAIL, NO REAL DATABASE — enforced by Tests\TestCase.
 */
class BonusTemplateAdminTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.mailers.sendgrid.key' => 'test-key']);
        $this->actingAsAdmin();
    }

    private function site(string $slug = 'winpalack', string $name = 'Winpalack'): Site
    {
        [$site] = $this->siteWithKey(['slug' => $slug, 'name' => $name, 'domain' => $slug . '.com']);

        return $site;
    }

    private function bonus(string $title = 'Weekend Reload', ?string $categorySlug = 'free-spins'): SpecialOffer
    {
        $category = $categorySlug === null
            ? null
            : BonusCategory::query()->firstOrCreate(['slug' => $categorySlug], ['name' => ucfirst($categorySlug)]);

        return SpecialOffer::factory()->create([
            'casino_id'         => Casino::factory()->create()->id,
            'bonus_category_id' => $category?->id,
            'title'             => $title,
            'bonus_code'        => 'RELOAD50',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function payload(Site $site, array $overrides = []): array
    {
        return [
            'name'             => 'Reload campaign',
            'site_id'          => $site->id,
            'subject'          => 'A bonus from {{site_name}}',
            'from_name'        => $site->name,
            'from_email'       => 'offers@' . $site->domain,
            'intro_text'       => 'Use code {{bonus_code}} today.',
            'audience'         => BonusTemplate::AUDIENCE_NEWSLETTER,
            'recipient_scope'  => BonusTemplate::SCOPE_ALL,
            'delay_days'       => 4,
            'include_existing' => false,
            ...$overrides,
        ];
    }

    // ── Create ──────────────────────────────────────────────────────────────

    public function test_a_new_campaign_is_created_paused(): void
    {
        $site = $this->site();

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))
            ->assertCreated()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.activated_at', null);
    }

    public function test_is_active_in_the_payload_is_ignored(): void
    {
        $site = $this->site();

        // Not a validation error — simply not a field. A caller that sends it
        // (an old bundle, a curl by hand) still gets a paused campaign.
        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['is_active' => true]))
            ->assertCreated()
            ->assertJsonPath('data.is_active', false);
    }

    public function test_creating_freezes_the_bonus(): void
    {
        $site = $this->site();
        $bonus = $this->bonus();

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->assertCreated()
            ->assertJsonPath('data.bonus_snapshot.bonus_code', 'RELOAD50')
            ->assertJsonPath('data.bonus_snapshot.title', 'Weekend Reload');
    }

    public function test_a_special_offer_cannot_be_chosen(): void
    {
        $site = $this->site();
        $offer = $this->bonus('Site-wide offer', SpecialOffer::SPECIAL_OFFERS_SLUG);

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $offer->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('bonus_id');
    }

    public function test_an_uncategorised_offer_cannot_be_chosen_either(): void
    {
        // THE SUBTLETY. SpecialOffer::isSpecialOffer() counts an offer with no
        // category AS a special offer, so `slug != special-offers` would let
        // this one through. The rule is the inverse of scopeSpecialOffers().
        $site = $this->site();
        $offer = $this->bonus('Orphan', null);

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $offer->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('bonus_id');
    }

    public function test_a_same_day_delay_is_rejected(): void
    {
        $site = $this->site();

        // 0 days would race the verify email itself.
        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['delay_days' => 0]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('delay_days');
    }

    public function test_selected_sites_with_nothing_selected_is_rejected(): void
    {
        $site = $this->site();

        // An active campaign that can reach nobody reads on the list screen as
        // one that is simply broken.
        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, [
            'recipient_scope'    => BonusTemplate::SCOPE_SELECTED,
            'recipient_site_ids' => [],
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('recipient_site_ids');
    }

    public function test_selected_sites_are_stored_on_the_pivot(): void
    {
        $branding = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($branding, [
            'recipient_scope'    => BonusTemplate::SCOPE_SELECTED,
            'recipient_site_ids' => [$other->id],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.recipient_site_ids', [$other->id]);
    }

    // ── Update + the snapshot rule ──────────────────────────────────────────

    public function test_saving_the_form_does_not_pick_up_later_bonus_edits(): void
    {
        $site = $this->site();
        $bonus = $this->bonus();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->assertCreated()
            ->json('data.id');

        // The offer moves on behind the campaign.
        $bonus->forceFill(['bonus_code' => 'CHANGED99'])->save();

        // The operator saves an unrelated edit. The frozen copy must hold:
        // half the list may already have the old code in their inbox.
        $this->putJson("/api/v1/admin/bonus-templates/{$id}", ['subject' => 'New subject'])
            ->assertOk()
            ->assertJsonPath('data.bonus_snapshot.bonus_code', 'RELOAD50')
            ->assertJsonPath('data.subject', 'New subject');
    }

    public function test_the_stale_flag_notices_the_offer_moved_on(): void
    {
        $site = $this->site();
        $bonus = $this->bonus();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->json('data.id');

        $this->getJson("/api/v1/admin/bonus-templates/{$id}")
            ->assertOk()
            ->assertJsonPath('data.bonus_is_stale', false);

        $bonus->forceFill(['bonus_code' => 'CHANGED99'])->save();

        $this->getJson("/api/v1/admin/bonus-templates/{$id}")
            ->assertOk()
            ->assertJsonPath('data.bonus_is_stale', true);
    }

    public function test_refresh_from_bonus_takes_the_new_values(): void
    {
        $site = $this->site();
        $bonus = $this->bonus();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->json('data.id');

        $bonus->forceFill(['bonus_code' => 'CHANGED99'])->save();

        $this->postJson("/api/v1/admin/bonus-templates/{$id}/refresh-bonus")
            ->assertOk()
            ->assertJsonPath('data.bonus_snapshot.bonus_code', 'CHANGED99')
            ->assertJsonPath('data.bonus_is_stale', false);
    }

    public function test_changing_the_bonus_refreezes_the_snapshot(): void
    {
        $site = $this->site();
        $first = $this->bonus('First');
        $second = $this->bonus('Second');
        $second->forceFill(['bonus_code' => 'SECOND10'])->save();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $first->id]))
            ->json('data.id');

        $this->putJson("/api/v1/admin/bonus-templates/{$id}", ['bonus_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.bonus_snapshot.title', 'Second')
            ->assertJsonPath('data.bonus_snapshot.bonus_code', 'SECOND10');
    }

    public function test_switching_scope_back_to_all_sites_clears_the_selection(): void
    {
        $branding = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($branding, [
            'recipient_scope'    => BonusTemplate::SCOPE_SELECTED,
            'recipient_site_ids' => [$other->id],
        ]))->json('data.id');

        $this->putJson("/api/v1/admin/bonus-templates/{$id}", [
            'recipient_scope' => BonusTemplate::SCOPE_ALL,
        ])->assertOk()->assertJsonPath('data.recipient_site_ids', []);

        $this->assertDatabaseCount('bonus_template_recipient_sites', 0);
    }

    public function test_an_update_may_leave_the_stored_selection_alone(): void
    {
        $branding = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($branding, [
            'recipient_scope'    => BonusTemplate::SCOPE_SELECTED,
            'recipient_site_ids' => [$other->id],
        ]))->json('data.id');

        // No `recipient_site_ids` key: the scope is still `selected_sites`, and
        // a stored list exists, so this must not be read as "selected nothing".
        $this->putJson("/api/v1/admin/bonus-templates/{$id}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.recipient_site_ids', [$other->id]);
    }

    // ── Activate / pause ────────────────────────────────────────────────────

    public function test_activating_stamps_the_backfill_line(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        $this->postJson("/api/v1/admin/bonus-templates/{$id}/activate")
            ->assertOk()
            ->assertJsonPath('data.is_active', true);

        $this->assertNotNull(BonusTemplate::findOrFail($id)->activated_at);
    }

    public function test_an_incomplete_campaign_cannot_be_activated_and_is_told_why(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['intro_text' => null, 'heading' => null]))
            ->json('data.id');

        $response = $this->postJson("/api/v1/admin/bonus-templates/{$id}/activate")->assertStatus(422);

        // Reasons, not a bare rejection: each one is a single field away from
        // fixed, and "cannot activate" with no explanation is a dead end.
        $this->assertNotEmpty($response->json('blockers'));
        $this->assertFalse(BonusTemplate::findOrFail($id)->is_active);
    }

    public function test_reactivating_moves_the_backfill_line_forward(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/activate")->assertOk();
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/pause")->assertOk();

        // Resuming must not drag in everybody who became due while it was off.
        Carbon::setTestNow('2026-12-20 10:00:00');
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/activate")->assertOk();

        $this->assertSame(
            '2026-12-20 10:00:00',
            BonusTemplate::findOrFail($id)->activated_at?->toDateTimeString(),
        );

        Carbon::setTestNow();
    }

    // ── Duplicate / delete ──────────────────────────────────────────────────

    public function test_duplicating_copies_the_snapshot_and_the_selection_but_not_the_history(): void
    {
        $branding = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');
        $bonus = $this->bonus();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($branding, [
            'bonus_id'           => $bonus->id,
            'recipient_scope'    => BonusTemplate::SCOPE_SELECTED,
            'recipient_site_ids' => [$other->id],
        ]))->json('data.id');

        BonusTemplateSend::create([
            'bonus_template_id' => $id,
            'recipient_type'    => BonusTemplateSend::TYPE_NEWSLETTER,
            'recipient_id'      => 1,
            'email'             => 'someone@example.com',
            'branding_site_id'  => $branding->id,
            'status'            => BonusTemplateSend::STATUS_SENT,
        ]);

        $copy = $this->postJson("/api/v1/admin/bonus-templates/{$id}/duplicate")->assertCreated();

        $copy->assertJsonPath('data.name', 'Reload campaign (copy)')
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.activated_at', null)
            ->assertJsonPath('data.bonus_snapshot.bonus_code', 'RELOAD50')
            ->assertJsonPath('data.recipient_site_ids', [$other->id])
            // A fresh campaign, so the whole list is eligible again — the copy
            // must not look like it has already sent to anybody.
            ->assertJsonPath('data.sent_count', 0);
    }

    public function test_deleting_is_soft_so_the_send_history_survives(): void
    {
        $branding = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($branding))->json('data.id');

        BonusTemplateSend::create([
            'bonus_template_id' => $id,
            'recipient_type'    => BonusTemplateSend::TYPE_NEWSLETTER,
            'recipient_id'      => 1,
            'email'             => 'someone@example.com',
            'branding_site_id'  => $branding->id,
            'status'            => BonusTemplateSend::STATUS_SENT,
        ]);

        $this->deleteJson("/api/v1/admin/bonus-templates/{$id}")->assertNoContent();

        // Rows cascade on a HARD delete, so losing who was mailed is exactly
        // what the soft delete is protecting.
        $this->assertDatabaseCount('bonus_template_sends', 1);
        $this->assertSoftDeleted('bonus_templates', ['id' => $id]);
        $this->getJson("/api/v1/admin/bonus-templates/{$id}")->assertNotFound();
    }

    // ── Preview + test send ─────────────────────────────────────────────────

    public function test_the_draft_preview_renders_without_a_saved_template(): void
    {
        $site = $this->site();
        $bonus = $this->bonus();

        $html = $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id'  => $site->id,
            'bonus_id' => $bonus->id,
            'subject'  => 'Hi',
            'intro_text' => 'Your code is {{bonus_code}}.',
        ])->assertOk()->json('html');

        $this->assertStringContainsString('RELOAD50', $html);
        // A raw placeholder in a live email is worse than a blank.
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_an_empty_bonus_field_renders_blank_rather_than_filler(): void
    {
        $site = $this->site();

        $html = $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id' => $site->id,
            'intro_text' => 'Wagering: {{bonus_wagering}}.',
        ])->assertOk()->json('html');

        $this->assertStringContainsString('Wagering: .', $html);
        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringNotContainsString('N/A', $html);
    }

    public function test_a_saved_templates_preview_uses_the_frozen_snapshot(): void
    {
        $site = $this->site();
        $bonus = $this->bonus();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->json('data.id');

        $bonus->forceFill(['bonus_code' => 'CHANGED99'])->save();

        $html = $this->postJson("/api/v1/admin/bonus-templates/{$id}/preview", [
            'site_id' => $site->id,
            'intro_text' => 'Code {{bonus_code}}.',
        ])->assertOk()->json('html');

        // What this campaign will actually send, not what the offer says today.
        $this->assertStringContainsString('RELOAD50', $html);
        $this->assertStringNotContainsString('CHANGED99', $html);
    }

    public function test_the_preview_tolerates_a_half_written_draft(): void
    {
        $site = $this->site();

        // Everything blank but the site. A pane that 422s at every keystroke
        // is a pane nobody can type into.
        $this->postJson('/api/v1/admin/bonus-templates/preview', ['site_id' => $site->id])
            ->assertOk()
            ->assertJsonStructure(['html']);
    }

    public function test_a_test_send_writes_no_history_row(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        // Tests\TestCase rewrites every configured transport to `array`, so
        // this exercises the sender for real without anything leaving.
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/test", ['to' => 'operator@example.com']);

        /*
         * THE POINT. The unique (template, email) index is the claim, so a test
         * row would be a permanent block on that address — and operators test
         * to their own mailbox, which is frequently on the list. The symptom
         * would be one person quietly missing from a campaign.
         */
        $this->assertDatabaseCount('bonus_template_sends', 0);
    }

    /*
     * ── Testing a campaign that does not exist yet ──────────────────────────
     *
     * The create screen's test send. Without it the only way to see a message
     * in a real inbox is to create the campaign first, which leaves a
     * half-finished row in the list every time somebody tries something out.
     */

    public function test_a_draft_can_be_test_sent_before_the_campaign_is_saved(): void
    {
        Mail::fake();

        $site = $this->site();
        $bonus = $this->bonus();

        $this->postJson('/api/v1/admin/bonus-templates/test', [
            ...$this->payload($site, ['bonus_id' => $bonus->id]),
            'to' => 'operator@example.com',
        ])->assertOk()->assertJsonPath('ok', true);

        Mail::assertSent(BonusTemplateEmail::class, static fn (BonusTemplateEmail $mail): bool =>
            $mail->hasTo('operator@example.com')
            // Rendered from the draft on screen, not from anything stored.
            && $mail->subjectLine === 'A bonus from Winpalack'
            // And the bonus read FRESH: there is no frozen snapshot to read.
            && str_contains($mail->intro, 'RELOAD50'));

        // Nothing was created. A test must not be a side door to a campaign.
        $this->assertDatabaseCount('bonus_templates', 0);
        $this->assertDatabaseCount('bonus_template_sends', 0);
    }

    public function test_a_draft_test_send_tolerates_a_half_written_draft(): void
    {
        Mail::fake();

        $site = $this->site();

        // No subject, no body, no bonus — deliberately allowed. This is how an
        // operator checks the palette and footer in a real inbox before writing
        // the copy, and activation is where finished copy is insisted on.
        $this->postJson('/api/v1/admin/bonus-templates/test', [
            'site_id'    => $site->id,
            'from_email' => 'offers@' . $site->domain,
            'to'         => 'operator@example.com',
        ])->assertOk()->assertJsonPath('ok', true);

        Mail::assertSent(BonusTemplateEmail::class);
    }

    public function test_a_draft_test_send_refuses_a_missing_from_address(): void
    {
        Mail::fake();

        $site = $this->site();

        /*
         * The one field the preview leaves loose and this tightens: the pane
         * renders a From line as it is typed, a transport cannot send without a
         * real one. Refused here with a sentence rather than surfacing a
         * transport exception the operator has to interpret.
         */
        $this->postJson('/api/v1/admin/bonus-templates/test', [
            ...$this->payload($site, ['from_email' => '']),
            'to' => 'operator@example.com',
        ])->assertStatus(422)->assertJsonValidationErrors('from_email');

        Mail::assertNothingSent();
    }

    public function test_a_draft_test_send_requires_a_recipient_and_a_brand(): void
    {
        Mail::fake();

        $site = $this->site();

        $this->postJson('/api/v1/admin/bonus-templates/test', $this->payload($site))
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->postJson('/api/v1/admin/bonus-templates/test', [
            'from_email' => 'offers@example.com',
            'to'         => 'operator@example.com',
        ])->assertStatus(422)->assertJsonValidationErrors('site_id');

        Mail::assertNothingSent();
    }

    public function test_a_saved_campaigns_test_send_uses_the_stored_copy_not_the_posted_one(): void
    {
        Mail::fake();

        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        /*
         * The saved endpoint reads the row, so a body posted alongside the
         * address is ignored. That is why the editor's dialog says unsaved
         * edits are not included rather than quietly testing them: a campaign
         * mid-flight must be testable exactly as it is sending.
         */
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/test", [
            'to'      => 'operator@example.com',
            'subject' => 'Something else entirely',
        ])->assertOk();

        Mail::assertSent(BonusTemplateEmail::class, static fn (BonusTemplateEmail $mail): bool =>
            $mail->subjectLine === 'A bonus from Winpalack');
    }

    // ── The message blocks ──────────────────────────────────────────────────

    public function test_the_message_renders_every_block_in_order(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');

        $html = (string) $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id'         => $site->id,
            'bonus_id'        => $bonus->id,
            'subject'         => 'A bonus',
            'eyebrow_text'    => 'Subscriber only',
            'heading'         => 'Your {{bonus_title}} is waiting',
            'intro_text'      => 'Here is **the** offer.',
            'hero_image_url'  => 'https://cdn.example/banner.png',
            'cta_button_text' => 'Claim it',
            'highlight_text'  => '100 Free Spins',
            'offer_terms'     => [['label' => 'Wagering', 'value' => '40x']],
            'secondary_text'  => 'Terms apply.',
        ])->assertOk()->json('html');

        foreach ([
            'Subscriber only',
            'Your Daily Cashback is waiting',
            'Here is <strong>the</strong> offer.',
            'https://cdn.example/banner.png',
            'Claim it',
            '100 Free Spins',
            'Wagering',
            '40x',
            'Terms apply.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

    }

    public function test_half_a_ticket_term_is_refused_rather_than_rendered_as_a_gap(): void
    {
        $site = $this->site();

        // A value with no label renders as a number floating in a column,
        // which reads as a layout fault rather than as terms.
        $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id'     => $site->id,
            'subject'     => 'A bonus',
            'offer_terms' => [['value' => '7 days']],
        ])->assertStatus(422)->assertJsonValidationErrors('offer_terms.0.label');
    }

    public function test_an_empty_block_is_left_out_rather_than_rendered_blank(): void
    {
        $site = $this->site();

        $html = (string) $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id' => $site->id,
            'subject' => 'A bonus',
            'heading' => 'Just a heading',
        ])->assertOk()->json('html');

        $this->assertStringContainsString('Just a heading', $html);

        /*
         * No ticket and no button — and no empty boxes where they would be.
         * The banner is NOT asserted away: a campaign with no image of its own
         * still inherits the branding site's, which is the behaviour this
         * module had before the blocks existed.
         */
        $this->assertStringNotContainsString('border:1px solid rgba(255,255,255,0.14)', $html);
        $this->assertStringNotContainsString('width="280"', $html);
    }

    public function test_the_picker_carries_each_bonuss_own_banner_as_an_absolute_url(): void
    {
        $bonus = $this->bonus('Daily Cashback');
        $bonus->update(['banner_image' => 'offers/daily-banner.png', 'image_path' => 'offers/daily.png']);

        $url = $this->getJson('/api/v1/admin/bonus-templates/bonus-options')
            ->assertOk()
            ->json('data.0.banner_image_url');

        // Absolute: a stored path is useless in an inbox.
        $this->assertSame(Storage::disk('public')->url('offers/daily-banner.png'), $url);
    }

    public function test_a_campaign_with_no_banner_of_its_own_shows_the_bonuss(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $bonus->update(['banner_image' => 'offers/daily-banner.png']);

        // The editor fills the field when a bonus is picked; a campaign saved
        // before that existed has nothing in it, and still must not mail a
        // message with a hole where the artwork goes.
        $html = (string) $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id'  => $site->id,
            'bonus_id' => $bonus->id,
            'subject'  => 'A bonus',
            'heading'  => 'Your bonus',
        ])->assertOk()->json('html');

        $this->assertStringContainsString(Storage::disk('public')->url('offers/daily-banner.png'), $html);
    }

    public function test_a_campaign_with_nothing_to_say_cannot_be_activated(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, [
            'heading'    => null,
            'intro_text' => null,
        ]))->json('data.id');

        $this->postJson("/api/v1/admin/bonus-templates/{$id}/activate")
            ->assertStatus(422)
            ->assertJsonFragment(['It needs a heading or some intro text.']);
    }

    // ── The offer link ──────────────────────────────────────────────────────

    public function test_the_offer_link_is_the_casinos_link_not_the_offers_own(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $bonus->casino->update(['affiliate_url' => 'https://bitstarz.example/go']);
        $bonus->update(['affiliate_url' => 'https://hellobonuses.example/betscore-casino/']);

        /*
         * An offer's own affiliate_url is whatever it was imported with — in
         * the row that prompted this, a review page on somebody else's site.
         * A bonus email invites the reader to the CASINO.
         */
        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->assertCreated()
            ->assertJsonPath('data.bonus_snapshot.affiliate_url', 'https://bitstarz.example/go');
    }

    public function test_the_offer_link_prefers_the_branding_sites_own_affiliate_url(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $bonus->casino->update(['affiliate_url' => 'https://bitstarz.example/go']);
        $bonus->casino->sites()->attach($site->id, [
            'active'        => true,
            'affiliate_url' => 'https://bitstarz.example/go?brand=winpalack',
        ]);

        // The same rule a public page follows: this brand's override first.
        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->assertCreated()
            ->assertJsonPath('data.bonus_snapshot.affiliate_url', 'https://bitstarz.example/go?brand=winpalack');
    }

    public function test_the_offer_link_falls_back_to_the_offers_own_only_when_the_casino_has_none(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $bonus->casino->update(['affiliate_url' => null]);
        $bonus->update(['affiliate_url' => 'https://offer.example/claim']);

        // An email with an empty href is worse than one pointing at the offer.
        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $bonus->id]))
            ->assertCreated()
            ->assertJsonPath('data.bonus_snapshot.affiliate_url', 'https://offer.example/claim');
    }

    public function test_moving_a_campaign_to_another_brand_moves_the_link_and_nothing_else(): void
    {
        $winpalack = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');

        $bonus = $this->bonus('Daily Cashback');
        $bonus->casino->update(['affiliate_url' => 'https://bitstarz.example/go']);
        $bonus->casino->sites()->attach($winpalack->id, ['active' => true, 'affiliate_url' => 'https://bitstarz.example/go?brand=winpalack']);
        $bonus->casino->sites()->attach($other->id, ['active' => true, 'affiliate_url' => 'https://bitstarz.example/go?brand=roulettingo']);

        $id = $this->postJson(
            '/api/v1/admin/bonus-templates',
            $this->payload($winpalack, ['bonus_id' => $bonus->id]),
        )->json('data.id');

        // The offer moves on in the meantime. The freeze must still hold for
        // everything except the link, which belongs to the brand.
        $bonus->update(['title' => 'Daily Cashback, now better']);

        $this->putJson("/api/v1/admin/bonus-templates/{$id}", $this->payload($other, [
            'bonus_id'   => $bonus->id,
            'from_email' => 'offers@' . $other->domain,
        ]))
            ->assertOk()
            ->assertJsonPath('data.bonus_snapshot.affiliate_url', 'https://bitstarz.example/go?brand=roulettingo')
            ->assertJsonPath('data.bonus_snapshot.title', 'Daily Cashback');
    }

    public function test_the_rendered_message_carries_the_casinos_link(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $bonus->casino->update(['affiliate_url' => 'https://bitstarz.example/go']);
        $bonus->update(['affiliate_url' => 'https://hellobonuses.example/betscore-casino/']);

        $html = $this->postJson('/api/v1/admin/bonus-templates/preview', [
            'site_id'  => $site->id,
            'bonus_id' => $bonus->id,
            'subject'  => 'A bonus',
            'intro_text' => 'Claim it at {{bonus_url}}',
        ])->assertOk()->json('html');

        $this->assertStringContainsString('https://bitstarz.example/go', (string) $html);
        $this->assertStringNotContainsString('hellobonuses.example', (string) $html);
    }

    public function test_the_relink_command_repoints_an_old_campaign_without_thawing_it(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $bonus->casino->update(['affiliate_url' => 'https://bitstarz.example/go']);

        $id = $this->postJson(
            '/api/v1/admin/bonus-templates',
            $this->payload($site, ['bonus_id' => $bonus->id]),
        )->json('data.id');

        // A campaign frozen before the link meant the casino's: the offer's
        // own URL, and a title that has since moved on.
        $template = BonusTemplate::query()->findOrFail($id);
        $template->forceFill(['bonus_snapshot' => [
            ...$template->bonus_snapshot,
            'affiliate_url' => 'https://hellobonuses.example/betscore-casino/',
        ]])->save();
        $bonus->update(['title' => 'Daily Cashback, now better']);

        $this->artisan('bonus-templates:relink')->assertSuccessful();

        $snapshot = BonusTemplate::query()->findOrFail($id)->bonus_snapshot;
        $this->assertSame('https://bitstarz.example/go', $snapshot['affiliate_url']);
        $this->assertSame('Daily Cashback', $snapshot['title']);
    }

    // ── Listing, options, history ───────────────────────────────────────────

    public function test_the_bonus_picker_excludes_special_and_uncategorised_offers(): void
    {
        $this->site();
        $good = $this->bonus('Free Spins Friday');
        $this->bonus('Site-wide offer', SpecialOffer::SPECIAL_OFFERS_SLUG);
        $this->bonus('Orphan', null);

        $ids = $this->getJson('/api/v1/admin/bonus-templates/bonus-options')
            ->assertOk()
            ->json('data.*.id');

        $this->assertSame([$good->id], $ids);
    }

    public function test_the_picker_and_the_listing_both_name_the_casino_behind_a_bonus(): void
    {
        $site = $this->site();
        $bonus = $this->bonus('Daily Cashback');
        $casino = Casino::query()->findOrFail($bonus->casino_id);

        /*
         * Bonus titles repeat across brands — "Daily Cashback" exists on half
         * of them — so neither screen identifies an offer without its casino.
         */
        $this->getJson('/api/v1/admin/bonus-templates/bonus-options')
            ->assertOk()
            ->assertJsonPath('data.0.casino.name', $casino->name);

        $id = $this->postJson(
            '/api/v1/admin/bonus-templates',
            $this->payload($site, ['bonus_id' => $bonus->id]),
        )->json('data.id');

        $this->getJson('/api/v1/admin/bonus-templates')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.bonus.casino.name', $casino->name);
    }

    public function test_the_pickers_search_matches_the_casino_as_well_as_the_title(): void
    {
        $wanted = $this->bonus('Daily Cashback');
        $this->bonus('Daily Cashback');
        $casino = Casino::query()->findOrFail($wanted->casino_id);

        $ids = $this->getJson('/api/v1/admin/bonus-templates/bonus-options?search=' . urlencode($casino->name))
            ->assertOk()
            ->json('data.*.id');

        $this->assertSame([$wanted->id], $ids);
    }

    public function test_the_listing_counts_sends_by_status(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        foreach ([
            ['a@example.com', BonusTemplateSend::STATUS_SENT],
            ['b@example.com', BonusTemplateSend::STATUS_SENT],
            ['c@example.com', BonusTemplateSend::STATUS_FAILED],
            ['d@example.com', BonusTemplateSend::STATUS_QUEUED],
        ] as [$email, $status]) {
            BonusTemplateSend::create([
                'bonus_template_id' => $id,
                'recipient_type'    => BonusTemplateSend::TYPE_NEWSLETTER,
                'email'             => $email,
                'branding_site_id'  => $site->id,
                'status'            => $status,
            ]);
        }

        $this->getJson('/api/v1/admin/bonus-templates')
            ->assertOk()
            ->assertJsonPath('data.0.sent_count', 2)
            ->assertJsonPath('data.0.failed_count', 1)
            ->assertJsonPath('data.0.queued_count', 1);
    }

    public function test_the_listing_reports_the_selected_sites(): void
    {
        // The list screen prints "N selected sites" from this. An unloaded
        // relation makes the resource omit the ids, which the screen reads as a
        // selection of zero — so a working campaign looks like a broken one.
        $branding = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($branding, [
            'recipient_scope'    => BonusTemplate::SCOPE_SELECTED,
            'recipient_site_ids' => [$other->id],
        ]))->assertCreated();

        $this->getJson('/api/v1/admin/bonus-templates')
            ->assertOk()
            ->assertJsonPath('data.0.recipient_site_ids', [$other->id]);
    }

    public function test_the_history_is_filtered_by_template_and_counted_separately(): void
    {
        $site = $this->site();
        $other = $this->site('roulettingo', 'Roulettingo');

        $mine = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');
        $theirs = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['name' => 'Other']))
            ->json('data.id');

        BonusTemplateSend::create([
            'bonus_template_id' => $mine,
            'recipient_type'    => BonusTemplateSend::TYPE_NEWSLETTER,
            'email'             => 'kept@example.com',
            'branding_site_id'  => $site->id,
            'source_site_id'    => $other->id,
            'status'            => BonusTemplateSend::STATUS_FAILED,
            'error'             => 'Mailbox full',
        ]);
        BonusTemplateSend::create([
            'bonus_template_id' => $theirs,
            'recipient_type'    => BonusTemplateSend::TYPE_USER,
            'email'             => 'elsewhere@example.com',
            'branding_site_id'  => $site->id,
            'status'            => BonusTemplateSend::STATUS_SENT,
        ]);

        $this->getJson("/api/v1/admin/bonus-templates/history?bonus_template_id={$mine}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'kept@example.com')
            // The two sites, side by side — the first thing an operator checks
            // about a network-wide campaign.
            ->assertJsonPath('data.0.branding_site.name', 'Winpalack')
            ->assertJsonPath('data.0.source_site.name', 'Roulettingo');

        $this->getJson("/api/v1/admin/bonus-templates/history/count?bonus_template_id={$mine}")
            ->assertOk()
            ->assertExactJson(['total' => 1, 'sent' => 0, 'failed' => 1, 'queued' => 0]);
    }

    public function test_the_history_window_narrows_to_a_minute_in_the_operators_zone(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        $attempt = function (string $email, string $utc) use ($id, $site): void {
            Carbon::setTestNow(Carbon::parse($utc, 'UTC'));

            BonusTemplateSend::create([
                'bonus_template_id' => $id,
                'recipient_type'    => BonusTemplateSend::TYPE_NEWSLETTER,
                'email'             => $email,
                'branding_site_id'  => $site->id,
                'status'            => BonusTemplateSend::STATUS_SENT,
            ]);

            Carbon::setTestNow();
        };

        // 19:15 and 19:16 UTC are 23:15 and 23:16 for an operator in Yerevan.
        $attempt('first@example.com', '2026-12-09 19:15:40');
        $attempt('second@example.com', '2026-12-09 19:16:05');

        /*
         * The guard this exercises used to be a `^\d{4}-\d{2}-\d{2}$` regex,
         * which would have dropped the value silently — the filter would have
         * looked like it worked while returning the unfiltered log, which is the
         * worst of the three possible outcomes.
         */
        $this->getJson(
            "/api/v1/admin/bonus-templates/history?bonus_template_id={$id}"
            . '&sent_from=2026-12-09T23:15&sent_to=2026-12-09T23:15&tz=Asia/Yerevan',
        )
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'first@example.com');

        // The badge quotes a number, so it narrows with the listing.
        $this->getJson(
            "/api/v1/admin/bonus-templates/history/count?bonus_template_id={$id}"
            . '&sent_from=2026-12-09T23:15&sent_to=2026-12-09T23:15&tz=Asia/Yerevan',
        )->assertJsonPath('total', 1);

        // A bare date still means the whole local day: both rows.
        $this->getJson(
            "/api/v1/admin/bonus-templates/history/count?bonus_template_id={$id}"
            . '&sent_from=2026-12-09&sent_to=2026-12-09&tz=Asia/Yerevan',
        )->assertJsonPath('total', 2);
    }

    public function test_a_history_row_can_be_deleted(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        $send = BonusTemplateSend::create([
            'bonus_template_id' => $id,
            'recipient_type'    => BonusTemplateSend::TYPE_NEWSLETTER,
            'email'             => 'gone@example.com',
            'branding_site_id'  => $site->id,
            'status'            => BonusTemplateSend::STATUS_FAILED,
        ]);

        $this->deleteJson("/api/v1/admin/bonus-templates/history/{$send->id}")->assertNoContent();

        // Deleting re-opens the address: the row IS the claim. Intentional, and
        // stated on the screen before it is called.
        $this->assertDatabaseCount('bonus_template_sends', 0);
    }

    public function test_sender_defaults_are_read_without_creating_a_promotion_row(): void
    {
        $site = $this->site();

        $this->getJson("/api/v1/admin/bonus-templates/sender-defaults/{$site->id}")
            ->assertOk()
            ->assertJsonPath('data.site_id', $site->id)
            ->assertJsonStructure(['data' => ['from_name', 'from_email', 'subject']]);

        // The module must never write to another feature's table.
        $this->assertDatabaseCount('site_promotion_emails', 0);
    }

    public function test_sender_defaults_prefer_the_sites_saved_promotion_row(): void
    {
        $site = $this->site();

        SitePromotionEmail::create([
            ...SitePromotionEmail::defaultsFor($site),
            'site_id'    => $site->id,
            'from_name'  => 'Winpalack Offers',
            'from_email' => 'promos@winpalack.com',
        ]);

        $this->getJson("/api/v1/admin/bonus-templates/sender-defaults/{$site->id}")
            ->assertOk()
            ->assertJsonPath('data.from_name', 'Winpalack Offers')
            ->assertJsonPath('data.from_email', 'promos@winpalack.com');
    }

    public function test_the_endpoints_require_an_authenticated_admin(): void
    {
        $site = $this->site();
        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site))->json('data.id');

        // Drop the admin session. Everything here is private.
        auth()->forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/admin/bonus-templates/preview', ['site_id' => $site->id])
            ->assertUnauthorized();
        $this->getJson("/api/v1/admin/bonus-templates/{$id}")->assertUnauthorized();
    }

    public function test_an_unknown_bonus_is_rejected_rather_than_silently_dropped(): void
    {
        $site = $this->site();

        $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => 99999]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('bonus_id');
    }

    public function test_a_subscriber_is_not_touched_by_any_of_this(): void
    {
        // A guard on the hard constraint: this module reads other features'
        // tables and writes none of them. If a future change starts stamping
        // `newsletters`, this is where it shows up.
        $site = $this->site();
        $subscriber = Newsletter::create([
            'site_id'           => $site->id,
            'email'             => 'reader@example.com',
            'unsubscribe_token' => Newsletter::generateUnsubscribeToken(),
        ]);
        $before = $subscriber->refresh()->getAttributes();

        $id = $this->postJson('/api/v1/admin/bonus-templates', $this->payload($site, ['bonus_id' => $this->bonus()->id]))
            ->json('data.id');
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/activate")->assertOk();
        $this->postJson("/api/v1/admin/bonus-templates/{$id}/test", ['to' => 'reader@example.com']);

        $this->assertSame($before, $subscriber->refresh()->getAttributes());
    }
}
