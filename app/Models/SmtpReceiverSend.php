<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One delivery attempt to one receiver through one SMTP credential.
 *
 * Twin of {@see MailgunReceiverSend}. Its unique index
 * (smtp_credential_id, mailgun_receiver_id, sent_on) guards this channel against
 * a retried job or a second worker mailing the same person twice in a day.
 *
 * The CROSS-channel guard is not here — it is `receiver_daily_claims`, which
 * both senders must win before they send.
 */
class SmtpReceiverSend extends Model
{
    /**
     * Written BEFORE the send, promoted to `sent` once the transport accepts.
     *
     * The row has to exist before the attempt — its unique (credential,
     * receiver, day) index is the duplicate guard — so a row left behind by a
     * killed worker is unavoidable. What it must not do is claim a delivery
     * that was never attempted, which is what `sent` from the start did.
     * A `pending` row older than a few minutes is a crashed attempt.
     */
    public const string STATUS_PENDING = 'pending';

    public const string STATUS_SENT = 'sent';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_SKIPPED = 'skipped';

    /** @var list<string> */
    public const array STATUSES = [self::STATUS_PENDING, self::STATUS_SENT, self::STATUS_FAILED, self::STATUS_SKIPPED];

    protected $fillable = [
        'smtp_credential_id',
        'mailgun_receiver_id',
        'email',
        'status',
        'error',
        'sent_at',
        'sent_on',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'sent_on' => 'date'];
    }

    public function credential(): BelongsTo
    {
        return $this->belongsTo(SmtpCredential::class, 'smtp_credential_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(MailgunReceiver::class, 'mailgun_receiver_id');
    }
}
