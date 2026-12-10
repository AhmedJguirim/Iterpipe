<?php

namespace App\Services\Quotes;

use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Mail\QuoteMail;
use App\Models\Contact;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * The server-side entry point that queues a quote mail to one address (FEAT-231): writes the ledger row, then
 * queues `QuoteMail`, which re-reads everything in the organization at delivery. It checks neither suppression nor
 * the daily caps up front (the caller refuses with messages; delivery re-checks suppression).
 */
final class QuoteEmails
{
    public const int MAX_SUBJECT_LENGTH = 200;

    public const int MAX_MESSAGE_LENGTH = 5000;

    /**
     * @throws InvalidArgumentException when the recipient is not one bare address, or the subject or message is not valid
     * @throws AuthorizationException when the sender is not a member of the quote's organization
     */
    public function queue(Quote $quote, User $sender, string $recipient, string $subject, string $message): OutboundEmail
    {
        $recipient = mb_strtolower(trim($recipient));
        $subject = trim($subject);

        $this->validate($recipient, $subject, $message);

        throw_unless($quote->organization?->hasMember($sender) === true, AuthorizationException::class);

        $email = OutboundEmail::create([
            'organization_id' => $quote->organization_id,
            'sender_id' => $sender->id,
            'contact_id' => Contact::withTrashed()
                ->forOrganization($quote->organization_id)
                ->where('email', $recipient)
                ->value('id'),
            'invoice_id' => null,
            'quote_id' => $quote->id,
            'kind' => OutboundEmailKind::Quote,
            'recipient_email' => $recipient,
            'status' => OutboundEmailStatus::Queued,
        ]);

        Mail::queue(new QuoteMail($email->id, $quote->organization_id, $subject, $message));

        return $email;
    }

    private function validate(string $recipient, string $subject, string $message): void
    {
        $bareAddress = preg_match('/[\s,;<>]/', $recipient) === 0
            && Validator::make(['recipient' => $recipient], ['recipient' => ['required', 'string', 'max:254', 'email:rfc']])->passes();

        if (! $bareAddress) {
            throw new InvalidArgumentException('Invalid recipient.');
        }

        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT_LENGTH || preg_match('/[\r\n]/', $subject) === 1) {
            throw new InvalidArgumentException('Invalid subject.');
        }

        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            throw new InvalidArgumentException('Invalid message.');
        }
    }
}
