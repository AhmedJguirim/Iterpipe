<?php

namespace App\Services\Contacts;

use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Mail\ContactMail;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\User;
use App\Support\Mail\ContactMailAttachments;
use App\Support\Mail\ContactMailBody;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * The server-side entry point that queues a rich-text mail to a contact's address (FEAT-176, FEAT-190: the body is checked and sanitised here): writes the ledger row,
 * then queues `ContactMail`, which re-reads everything in the organization at delivery. The recipient is always the
 * contact's own email, never a caller-supplied address. It checks neither suppression nor the caps up front (the
 * caller refuses with messages; delivery re-checks suppression). Attached files (FEAT-193) are checked again here
 * (type from content, size, count), copied to the private disk under server-built names before anything is written, and
 * deleted again if queuing fails; the temporary uploads are deleted once the mail is queued.
 */
final class ContactEmails
{
    public const int MAX_SUBJECT_LENGTH = 200;

    public const int MAX_MESSAGE_LENGTH = 10000;

    public const int MAX_CC = 5;

    /**
     * The caller scans the attachments first (`ContactMailAttachments::scanProblem()`, FEAT-199).
     *
     * @param  list<Contact>  $ccContacts  the contacts to copy (Cc): their own addresses are read here, never supplied
     * @param  list<TemporaryUploadedFile>  $attachments  the uploads to attach, checked here with `ContactMailAttachments::problem()`
     *
     * @throws InvalidArgumentException when the contact's address is not one bare address, the subject or message is not valid, or the deal is not in the contact's organization or not the contact's deal, or the company is not in the contact's organization or not linked to the contact, or a Cc contact is not valid (more than `MAX_CC`, another organization, the To contact, merged, deleted, an address the app cannot mail, a repeated address, or not reachable: not linked to the company, to the deal's company, or sharing no live company with the contact), or an attachment is not valid (see `ContactMailAttachments::problem()`, also a file already deleted)
     * @throws AuthorizationException when the sender is not a member of the contact's organization, or the organization is not on the paid plan (FEAT-241, read fresh from the database)
     */
    public function queue(Contact $contact, User $sender, string $subject, string $message, ?Deal $deal = null, ?Company $company = null, array $ccContacts = [], array $attachments = []): OutboundEmail
    {
        $recipient = mb_strtolower(trim((string) $contact->email));
        $subject = trim($subject);
        $message = trim($message);

        $this->validate($recipient, $subject, $message);

        if ($deal !== null && ($deal->organization_id !== $contact->organization_id || $deal->contact_id !== $contact->id)) {
            throw new InvalidArgumentException('Invalid deal.');
        }

        if ($company !== null && ($company->organization_id !== $contact->organization_id || ! $company->contacts()->withoutGlobalScope('organization')->whereKey($contact->id)->exists())) {
            throw new InvalidArgumentException('Invalid company.');
        }

        $ccAddresses = $this->validateCc($contact, $recipient, $deal, $company, $ccContacts);

        throw_unless($contact->organization?->hasMember($sender) === true, AuthorizationException::class);
        throw_unless(Organization::query()->find($contact->organization_id)?->isPaid() === true, AuthorizationException::class);

        if (ContactMailAttachments::problem($attachments) !== null) {
            throw new InvalidArgumentException('Invalid attachments.');
        }

        $stored = ContactMailAttachments::store($contact->organization_id, $attachments);

        try {
            $email = $this->writeAndQueue($contact, $sender, $recipient, $subject, $message, $deal, $company, $ccContacts, $ccAddresses, $stored);
        } catch (Throwable $exception) {
            ContactMailAttachments::delete($contact->organization_id, $stored);

            throw $exception;
        }

        foreach ($attachments as $attachment) {
            rescue(fn (): mixed => $attachment->delete());
        }

        return $email;
    }

    /**
     * Writes the ledger row and its Cc rows in one transaction, then queues the mail.
     *
     * @param  list<Contact>  $ccContacts
     * @param  list<string>  $ccAddresses
     * @param  list<array{path: string, name: string, mime: string}>  $stored
     */
    private function writeAndQueue(Contact $contact, User $sender, string $recipient, string $subject, string $message, ?Deal $deal, ?Company $company, array $ccContacts, array $ccAddresses, array $stored): OutboundEmail
    {
        $email = DB::transaction(function () use ($contact, $sender, $recipient, $ccContacts, $ccAddresses): OutboundEmail {
            $email = OutboundEmail::create([
                'organization_id' => $contact->organization_id,
                'sender_id' => $sender->id,
                'contact_id' => $contact->id,
                'invoice_id' => null,
                'kind' => OutboundEmailKind::Contact,
                'recipient_email' => $recipient,
                'status' => OutboundEmailStatus::Queued,
            ]);

            foreach ($ccContacts as $index => $ccContact) {
                OutboundEmailCc::create([
                    'organization_id' => $contact->organization_id,
                    'outbound_email_id' => $email->id,
                    'contact_id' => $ccContact->id,
                    'recipient_email' => $ccAddresses[$index],
                ]);
            }

            return $email;
        });

        Mail::queue(new ContactMail($email->id, $contact->organization_id, $subject, ContactMailBody::sanitize($message), $deal?->getKey(), $company?->getKey(), $stored));

        return $email;
    }

    /**
     * Whether the address is one bare address the app can mail: no whitespace, comma, semicolon or angle bracket
     * (the contact form's email rule also accepts a quoted local part such as `"a b"@example.com`), valid by RFC and
     * at most 254 characters. The address is trimmed and lower-cased first, as `queue()` does.
     */
    public static function isSendableAddress(?string $email): bool
    {
        $address = mb_strtolower(trim((string) $email));

        return $address !== ''
            && preg_match('/[\s,;<>]/', $address) === 0
            && Validator::make(['recipient' => $address], ['recipient' => ['required', 'string', 'max:254', 'email:rfc']])->passes();
    }

    /**
     * @param  list<Contact>  $ccContacts
     * @return list<string> the trimmed, lower-cased address of each Cc contact, in order
     *
     * @throws InvalidArgumentException
     */
    private function validateCc(Contact $contact, string $recipient, ?Deal $deal, ?Company $company, array $ccContacts): array
    {
        if (count($ccContacts) > self::MAX_CC) {
            throw new InvalidArgumentException('Invalid cc.');
        }

        $addresses = [];
        $seen = [$recipient => true];

        foreach ($ccContacts as $ccContact) {
            $address = mb_strtolower(trim((string) $ccContact->email));

            if (
                $ccContact->organization_id !== $contact->organization_id
                || $ccContact->id === $contact->id
                || $ccContact->isMerged()
                || $ccContact->trashed()
                || ! self::isSendableAddress($address)
                || isset($seen[$address])
                || ! $this->ccIsReachable($contact, $ccContact, $deal, $company)
            ) {
                throw new InvalidArgumentException('Invalid cc.');
            }

            $seen[$address] = true;
            $addresses[] = $address;
        }

        return $addresses;
    }

    /**
     * Whether the Cc contact can be copied from this context: linked to the company when one is given, else to the
     * deal's live company when a deal is given, else sharing a live company with the contact. A deleted or merged
     * company never makes a Cc reachable.
     */
    private function ccIsReachable(Contact $contact, Contact $ccContact, ?Deal $deal, ?Company $company): bool
    {
        if ($company !== null) {
            return $company->contacts()->withoutGlobalScope('organization')->whereKey($ccContact->id)->exists();
        }

        $companies = Company::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $contact->organization_id);

        if ($deal !== null) {
            return $deal->company_id !== null
                && $companies
                    ->whereKey($deal->company_id)
                    ->whereHas('contacts', fn (Builder $query): Builder => $query->withoutGlobalScope('organization')->whereKey($ccContact->id))
                    ->exists();
        }

        return $companies
            ->whereHas('contacts', fn (Builder $query): Builder => $query->withoutGlobalScope('organization')->whereKey($contact->id))
            ->whereHas('contacts', fn (Builder $query): Builder => $query->withoutGlobalScope('organization')->whereKey($ccContact->id))
            ->exists();
    }

    private function validate(string $recipient, string $subject, string $message): void
    {
        if (! self::isSendableAddress($recipient)) {
            throw new InvalidArgumentException('Invalid recipient.');
        }

        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT_LENGTH || preg_match('/[\r\n]/', $subject) === 1) {
            throw new InvalidArgumentException('Invalid subject.');
        }

        if (ContactMailBody::problem($message) !== null) {
            throw new InvalidArgumentException('Invalid message.');
        }
    }
}
