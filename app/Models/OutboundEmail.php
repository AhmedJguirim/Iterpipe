<?php

namespace App\Models;

use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\OutboundEmailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The sent-mail ledger (FEAT-186): one row per mail the app sends for an organization, with who sent it, to which
 * address and what became of it. It holds no subject and no body.
 */
class OutboundEmail extends Model
{
    /** @use HasFactory<OutboundEmailFactory> */
    use BelongsToOrganization, HasFactory;

    public const string REASON_INVOICE_MISSING = 'invoice_missing';

    public const string REASON_INVOICE_CANCELLED = 'invoice_cancelled';

    public const string REASON_ORGANIZATION_DELETED = 'organization_deleted';

    public const string REASON_SENDER_NOT_MEMBER = 'sender_not_member';

    public const string REASON_SUPPRESSED = 'suppressed';

    public const string REASON_ATTACHMENT_TOO_LARGE = 'attachment_too_large';

    public const string REASON_BUDGET = 'budget';

    public const string REASON_TRANSPORT = 'transport';

    public const string REASON_CONTACT_UNAVAILABLE = 'contact_unavailable';

    public const string REASON_RECIPIENT_CHANGED = 'recipient_changed';

    public const string REASON_ATTACHMENT_MISSING = 'attachment_missing';

    public const string REASON_QUOTE_MISSING = 'quote_missing';

    public const string REASON_QUOTE_CLOSED = 'quote_closed';

    public const string REASON_QUOTE_ATTACHMENT_TOO_LARGE = 'quote_attachment_too_large';

    protected $fillable = [
        'organization_id',
        'sender_id',
        'contact_id',
        'invoice_id',
        'quote_id',
        'kind',
        'recipient_email',
        'status',
        'status_reason',
        'provider_message_id',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => OutboundEmailKind::class,
            'status' => OutboundEmailStatus::class,
            'sent_at' => 'datetime',
        ];
    }

    /**
     * The sentence telling why the email did not leave, or null when there is no known reason (one wording for the
     * invoice's list and the sender's notification).
     */
    public function statusReasonText(): ?string
    {
        return self::reasonText($this->status_reason);
    }

    /**
     * The sentence for a reason code (a ledger row's `status_reason` or a Cc row's `dropped_reason`), or null when the
     * reason is not known.
     */
    public static function reasonText(?string $reason): ?string
    {
        return match ($reason) {
            self::REASON_INVOICE_MISSING => 'The invoice was deleted before the email left.',
            self::REASON_INVOICE_CANCELLED => 'The invoice was cancelled before the email left.',
            self::REASON_ORGANIZATION_DELETED => 'The organization was deleted before the email left.',
            self::REASON_SENDER_NOT_MEMBER => 'The sender was no longer a member of the organization.',
            self::REASON_SUPPRESSED => 'The address is marked "Do not email" on a contact.',
            self::REASON_ATTACHMENT_TOO_LARGE => 'The invoice PDF is larger than 5 MB.',
            self::REASON_BUDGET => 'The app had reached its email limit. Send it again later.',
            self::REASON_TRANSPORT => 'The mail server did not accept it. Check the address and send it again.',
            self::REASON_CONTACT_UNAVAILABLE => 'The contact was deleted or merged before the email left.',
            self::REASON_RECIPIENT_CHANGED => "The contact's email address changed before the email left. Check it and send again.",
            self::REASON_ATTACHMENT_MISSING => 'An attachment was no longer available when the email was due to leave. Send it again with the files.',
            self::REASON_QUOTE_MISSING => 'The quote was deleted before the email left.',
            self::REASON_QUOTE_CLOSED => 'The quote was moved back to Draft, declined or marked expired before the email left.',
            self::REASON_QUOTE_ATTACHMENT_TOO_LARGE => 'The quote PDF is larger than 5 MB.',
            default => null,
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /**
     * @return HasMany<OutboundEmailCc, $this>
     */
    public function ccs(): HasMany
    {
        return $this->hasMany(OutboundEmailCc::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<Quote, $this>
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }
}
