<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailgunReceiver;
use App\Models\MailgunSuppression;
use App\Models\ReceiverTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

class MailgunReceiverBulkTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private function receiver(string $email, array $attrs = []): MailgunReceiver
    {
        $receiver = MailgunReceiver::create(['email' => $email, 'source' => MailgunReceiver::SOURCE_MANUAL]);
        $receiver->forceFill($attrs)->save();

        return $receiver;
    }

    public function test_bulk_returns_422_for_an_action_other_than_delete(): void
    {
        $this->actingAsAdmin();
        $receiver = $this->receiver('a@example.test');

        $this->postJson('/api/v1/admin/mailgun-receivers/bulk', ['action' => 'deactivate', 'ids' => [$receiver->id]])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'The selected action is invalid.',
                'errors' => ['action' => ['The selected action is invalid.']],
            ]);

        $this->assertDatabaseHas('mailgun_receivers', ['id' => $receiver->id]);
    }

    /**
     * Bulk delete is PERMANENT, and only over the ids given.
     *
     * It used to soft-delete, and the row it left behind still held the unique
     * index on `email` — so the importer counted it as a duplicate while this
     * screen's listing and COUNT both hid it. "Gone" on this screen has to mean
     * gone from the table, or an operator cannot clear a list and re-upload it.
     */
    public function test_bulk_delete_permanently_removes_only_the_given_receivers(): void
    {
        $this->actingAsAdmin();
        $gone = $this->receiver('gone@example.test');
        $kept = $this->receiver('kept@example.test');

        $this->postJson('/api/v1/admin/mailgun-receivers/bulk', ['action' => 'delete', 'ids' => [$gone->id, 999]])
            ->assertOk()
            ->assertExactJson(['affected' => 1]);

        $this->assertDatabaseMissing('mailgun_receivers', ['id' => $gone->id]);
        $this->assertDatabaseHas('mailgun_receivers', ['id' => $kept->id]);
    }

    /**
     * The deleted address can be imported again — the point of the whole change.
     */
    public function test_a_deleted_address_is_free_for_a_later_import(): void
    {
        $this->actingAsAdmin();
        $gone = $this->receiver('gone@example.test');

        $this->postJson('/api/v1/admin/mailgun-receivers/bulk', ['action' => 'delete', 'ids' => [$gone->id]])
            ->assertOk();

        // No row holds `gone@example.test` any more, so nothing reports it as a
        // duplicate and nothing collides on the unique index.
        $this->assertSame(0, MailgunReceiver::where('email', 'gone@example.test')->count());

        $again = $this->receiver('gone@example.test');

        $this->assertNotSame($gone->id, $again->id);
    }

    /**
     * A bulk delete writes no models, so it fires no `deleted` event and the
     * per-row tag cascade never runs. `receiver_taggables` is polymorphic and
     * has no FK to cascade either, so without the purger's explicit cleanup
     * every link would outlive its address.
     */
    public function test_bulk_delete_drops_the_tag_links(): void
    {
        $this->actingAsAdmin();
        $gone = $this->receiver('tagged@example.test');
        $kept = $this->receiver('kept@example.test');

        $tag = ReceiverTag::create(['name' => 'Warmup Test']);
        MailgunReceiver::tagMany([$gone->id, $kept->id], [$tag->id]);

        $this->postJson('/api/v1/admin/mailgun-receivers/bulk', ['action' => 'delete', 'ids' => [$gone->id]])
            ->assertOk();

        $this->assertDatabaseMissing('receiver_taggables', [
            'taggable_type' => 'mailgun_receiver',
            'taggable_id'   => $gone->id,
        ]);
        $this->assertDatabaseHas('receiver_taggables', [
            'taggable_type' => 'mailgun_receiver',
            'taggable_id'   => $kept->id,
        ]);
    }

    /**
     * An opt-out must outlive the row it was recorded on. `unsubscribed_at`
     * lives on the receiver, so a permanent delete would destroy the record of
     * that person's decision — and the address, now free, would be mailable
     * again on the next import. It is carried to the shared suppression list,
     * which scopeNotSuppressed() reads for both lists.
     */
    public function test_bulk_delete_preserves_an_opt_out_as_a_suppression(): void
    {
        $this->actingAsAdmin();
        $optedOut = $this->receiver('optedout@example.test', ['unsubscribed_at' => now()]);
        $active   = $this->receiver('active@example.test');

        $this->postJson('/api/v1/admin/mailgun-receivers/bulk', [
            'action' => 'delete',
            'ids'    => [$optedOut->id, $active->id],
        ])->assertOk();

        $this->assertDatabaseHas('mailgun_suppressions', [
            'email'  => 'optedout@example.test',
            'reason' => MailgunSuppression::REASON_UNSUBSCRIBE,
        ]);
        $this->assertDatabaseMissing('mailgun_suppressions', ['email' => 'active@example.test']);
    }

    /** The single-row Delete button is the same rule as the bulk one. */
    public function test_destroy_permanently_removes_the_receiver(): void
    {
        $this->actingAsAdmin();
        $receiver = $this->receiver('one@example.test');

        $this->deleteJson('/api/v1/admin/mailgun-receivers/' . $receiver->id)
            ->assertNoContent();

        $this->assertDatabaseMissing('mailgun_receivers', ['id' => $receiver->id]);
    }

    public function test_reset_sends_returns_422_when_clear_errors_is_not_boolean(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/mailgun-receivers/reset-sends', ['clear_errors' => 'maybe'])
            ->assertUnprocessable()
            ->assertExactJson([
                'message' => 'The clear errors field must be true or false.',
                'errors' => ['clear_errors' => ['The clear errors field must be true or false.']],
            ]);
    }

    public function test_reset_sends_clears_send_state_but_keeps_errors_by_default(): void
    {
        $this->actingAsAdmin();
        $receiver = $this->receiver('a@example.test', ['last_sent_at' => now(), 'sent_count' => 3, 'last_error' => 'Bounced']);

        $this->postJson('/api/v1/admin/mailgun-receivers/reset-sends')
            ->assertOk()
            ->assertExactJson(['affected' => 1]);

        $receiver->refresh();
        $this->assertNull($receiver->last_sent_at);
        $this->assertSame(0, (int) $receiver->sent_count);
        $this->assertSame('Bounced', $receiver->last_error);
    }

    public function test_reset_sends_also_clears_errors_when_asked(): void
    {
        $this->actingAsAdmin();
        $receiver = $this->receiver('a@example.test', ['last_sent_at' => now(), 'sent_count' => 3, 'last_error' => 'Bounced']);

        $this->postJson('/api/v1/admin/mailgun-receivers/reset-sends', ['clear_errors' => true])->assertOk();

        $this->assertNull($receiver->fresh()->last_error);
    }
}
