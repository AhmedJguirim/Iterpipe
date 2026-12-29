<?php

namespace App\Mail;

use App\Enums\ActivityType;
use App\Enums\EmailDirection;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Contacts\ContactResource;
use App\Jobs\Middleware\WithTenantContext;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\User;
use App\Support\Mail\ContactMailAttachments;
use App\Support\Mail\ContactMailBody;
use App\Support\Mail\EmailSuppression;
use App\Support\Mail\MailSenders;
use App\Support\NotificationText;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The rich-text mail a member sends to a contact from the contact's page (FEAT-176, body FEAT-190: the queued HTML is
 * sanitised on queue and again on render, with a plain-text part). Like `InvoiceMail`, the queued
 * payload holds ids and the user's text only (no model) and is encrypted; at delivery everything is read again inside
 * the organization, and a delivery that is no longer allowed ends as a cancelled ledger row with a reason, never as a
 * failing job. A row that left `queued` is never sent twice. A delivered mail logs an Email activity on the contact, linked to the deal (FEAT-189) or the company (FEAT-194) it was sent from when that deal or company still exists; a deleted deal or company never cancels the mail. A
 * delivery that ends not sent or failed tells its sender in the bell, without the address.
 *
 * Copied (Cc) contacts (FEAT-195) are read from the ledger's Cc rows at delivery, never from the payload. Each is
 * re-checked there (deleted or merged, address changed, "Do not email"): one that fails is dropped with a reason on its
 * row, the mail still goes to the To contact and the other Cc, and the sender is told in the bell which copies were
 * dropped. A delivered mail logs one Email activity per kept recipient.
 *
 * Attached files (FEAT-193) are named in the payload by path, display name and type, never as bytes: the files wait on
 * the private disk and go to the To contact and every kept Cc. A path that is not one this organization's
 * `ContactMailAttachments::store()` built, or a file that is gone, cancels the mail. The files are deleted as soon as
 * the ledger row is final (sent, cancelled or failed), never while a retry may still need them.
 */
final class ContactMail extends Mailable implements ShouldBeEncrypted, ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    private ?OutboundEmail $email = null;

    private ?Organization $organization = null;

    private ?User $sender = null;

    /**
     * @var list<string>
     */
    private array $ccAddresses = [];

    /**
     * Not promoted on purpose: a payload queued before FEAT-193 has no such property and unserialises with `[]`. Not
     * called `$attachments`: that is the parent `Mailable`'s own property.
     *
     * @var list<array{path: string, name: string, mime: string}>
     */
    public array $storedAttachments = [];

    /**
     * @param  list<array{path: string, name: string, mime: string}>  $attachments
     */
    public function __construct(
        public int $outboundEmailId,
        public int $organizationId,
        public string $subjectLine,
        public string $messageHtml,
        public ?int $dealId = null,
        public ?int $companyId = null,
        array $attachments = [],
    ) {
        $this->storedAttachments = $attachments;
    }

    /**
     * @return list<WithTenantContext>
     */
    public function middleware(): array
    {
        return [new WithTenantContext($this->organizationId)];
    }

    /**
     * Re-checked when the queued mail is delivered, in this order: the ledger row is still queued, the organization,
     * the contact (not deleted, not merged, same address) and the sender's membership still stand, the address is not
     * suppressed, the global budget allows it. Each Cc is checked after the To, and a failing Cc is dropped, never
     * cancelling the mail.
     *
     * @param  Factory|Mailer  $mailer
     */
    public function send($mailer): ?SentMessage
    {
        $email = OutboundEmail::query()->find($this->outboundEmailId);

        if ($email === null || $email->status !== OutboundEmailStatus::Queued) {
            $this->deleteAttachments();

            return null;
        }

        $organization = Organization::query()->find($this->organizationId);

        if ($organization === null) {
            return $this->cancel($email, OutboundEmail::REASON_ORGANIZATION_DELETED);
        }

        $contact = Contact::query()->find($email->contact_id);

        if ($contact === null || $contact->isMerged()) {
            return $this->cancel($email, OutboundEmail::REASON_CONTACT_UNAVAILABLE);
        }

        if (mb_strtolower(trim((string) $contact->email)) !== $email->recipient_email) {
            return $this->cancel($email, OutboundEmail::REASON_RECIPIENT_CHANGED);
        }

        $sender = $email->sender;

        if ($sender === null || ! $organization->hasMember($sender)) {
            return $this->cancel($email, OutboundEmail::REASON_SENDER_NOT_MEMBER);
        }

        if (EmailSuppression::suppressingContact($this->organizationId, $email->recipient_email) !== null) {
            return $this->cancel($email, OutboundEmail::REASON_SUPPRESSED);
        }

        if (! $this->attachmentsAreAvailable()) {
            return $this->cancel($email, OutboundEmail::REASON_ATTACHMENT_MISSING);
        }

        $keptCcContacts = $this->checkCcs($email);

        $this->email = $email;
        $this->organization = $organization;
        $this->sender = $sender;
        $this->ccAddresses = array_values(array_map(fn (OutboundEmailCc $cc): string => $cc->recipient_email, $keptCcContacts));

        $this->mailer = MailSenders::mailerFor(self::class);

        $sent = parent::send($mailer);

        if ($sent === null) {
            return $this->cancel($email, OutboundEmail::REASON_BUDGET);
        }

        $email->update([
            'status' => OutboundEmailStatus::Sent,
            'sent_at' => now(),
            'provider_message_id' => $sent->getMessageId(),
        ]);

        $this->deleteAttachments();

        $this->logActivity($contact, $sender);

        foreach ($keptCcContacts as $cc) {
            $this->logActivity($cc->contact, $sender);
        }

        $this->notifyDroppedCcs($email);

        return $sent;
    }

    /**
     * After the last attempt: runs without the tenant middleware, so the row is read for its organization. The
     * exception is never logged here, it can quote the address.
     */
    public function failed(Throwable $exception): void
    {
        $this->deleteAttachments();

        $email = OutboundEmail::forOrganization($this->organizationId)
            ->whereKey($this->outboundEmailId)
            ->where('status', OutboundEmailStatus::Queued)
            ->first();

        if ($email === null) {
            return;
        }

        $email->update([
            'status' => OutboundEmailStatus::Failed,
            'status_reason' => OutboundEmail::REASON_TRANSPORT,
        ]);

        $this->notifySender($email);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(MailSenders::fromAddress(self::class), $this->organization->name),
            to: [$this->email->recipient_email],
            cc: $this->ccAddresses,
            replyTo: [new Address($this->sender->email, $this->sender->name)],
            subject: $this->subjectLine,
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return array_values(array_map(
            fn (array $attachment): Attachment => Attachment::fromStorageDisk(ContactMailAttachments::DISK, $attachment['path'])
                ->as($attachment['name'])
                ->withMime($attachment['mime']),
            $this->storedAttachments,
        ));
    }

    public function content(): Content
    {
        $body = ContactMailBody::sanitize($this->messageHtml);

        return new Content(
            view: 'emails.contact-html',
            text: 'emails.contact-text',
            with: ['body' => $body, 'bodyText' => ContactMailBody::toText($body)],
        );
    }

    /**
     * Writes the Email activity of a delivered mail on the contact, through the model so the segment resync is
     * queued. The mail has already left and its ledger row is final, so a failure here is reported and never fails
     * the job.
     */
    private function logActivity(Contact $contact, User $sender): void
    {
        rescue(fn (): Activity => Activity::create([
            'organization_id' => $contact->organization_id,
            'contact_id' => $contact->id,
            'deal_id' => $this->dealId === null ? null : Deal::query()->whereKey($this->dealId)->value('id'),
            'company_id' => $this->companyId === null ? null : Company::query()->whereKey($this->companyId)->value('id'),
            'user_id' => $sender->id,
            'type' => ActivityType::Email,
            'email_direction' => EmailDirection::Sent,
            'occurred_at' => now(),
            'subject' => $this->subjectLine,
            'notes' => $this->notes(),
        ]));
    }

    /**
     * The text of the Email activity: the body as text and, when files were sent, a blank line and their names.
     */
    private function notes(): string
    {
        $notes = ContactMailBody::toText(ContactMailBody::sanitize($this->messageHtml));

        if ($this->storedAttachments === []) {
            return $notes;
        }

        return $notes."\n\nAttachments: ".implode(', ', array_column($this->storedAttachments, 'name'));
    }

    /**
     * Whether every attached file is one this organization's `ContactMailAttachments::store()` built and is still on
     * the disk.
     */
    private function attachmentsAreAvailable(): bool
    {
        foreach ($this->storedAttachments as $attachment) {
            if (! ContactMailAttachments::isStoredPath($this->organizationId, $attachment['path']) || ! Storage::disk(ContactMailAttachments::DISK)->exists($attachment['path'])) {
                return false;
            }
        }

        return true;
    }

    private function deleteAttachments(): void
    {
        ContactMailAttachments::delete($this->organizationId, $this->storedAttachments);
    }

    /**
     * Re-checks each Cc row that is not dropped yet and writes the reason on the ones that fail (a row dropped by an
     * earlier attempt stays dropped and is reported with the attempt that sends).
     *
     * @return list<OutboundEmailCc> the kept Cc rows, with their contact loaded
     */
    private function checkCcs(OutboundEmail $email): array
    {
        $kept = [];

        foreach ($email->ccs()->whereNull('dropped_reason')->orderBy('id')->get() as $cc) {
            $ccContact = $cc->contact_id === null ? null : Contact::query()->find($cc->contact_id);

            $reason = match (true) {
                $ccContact === null || $ccContact->isMerged() => OutboundEmail::REASON_CONTACT_UNAVAILABLE,
                mb_strtolower(trim((string) $ccContact->email)) !== $cc->recipient_email => OutboundEmail::REASON_RECIPIENT_CHANGED,
                EmailSuppression::suppressingContact($this->organizationId, $cc->recipient_email) !== null => OutboundEmail::REASON_SUPPRESSED,
                default => null,
            };

            if ($reason === null) {
                $cc->setRelation('contact', $ccContact);
                $kept[] = $cc;

                continue;
            }

            $cc->update(['dropped_reason' => $reason]);
        }

        return $kept;
    }

    /**
     * Tells the sender in the bell, once the mail has left, which copies were dropped: every dropped Cc row of the
     * ledger row, also those dropped by an earlier failed attempt (same guards as `notifySender()`). A deleted Cc
     * contact is still named; "A contact" only when the contact is gone.
     */
    private function notifyDroppedCcs(OutboundEmail $email): void
    {
        rescue(fn () => app(TenantContext::class)->run($this->organizationId, function () use ($email): void {
            $dropped = $email->ccs()->whereNotNull('dropped_reason')->with('contact')->orderBy('id')->get();

            if ($dropped->isEmpty()) {
                return;
            }

            $organization = Organization::query()->find($this->organizationId);
            $sender = $email->sender_id === null ? null : User::query()->find($email->sender_id);

            if ($organization === null || $sender === null || ! $organization->hasMember($sender)) {
                return;
            }

            $contact = $email->contact;

            $notification = Notification::make()
                ->warning()
                ->title(NotificationText::plain($contact === null ? 'An email to a contact was sent without some copies' : "Your email to {$contact->name} was sent without some copies"))
                ->body(NotificationText::plain($dropped->map(
                    fn (OutboundEmailCc $cc): string => ($cc->contact?->name ?? 'A contact').': '.(OutboundEmail::reasonText($cc->dropped_reason) ?? 'The email was not copied to them.'),
                )->implode(' ')));

            if ($contact !== null) {
                $notification->actions([
                    Action::make('viewContact')
                        ->label('View contact')
                        ->url(ContactResource::getUrl('view', ['record' => $contact], tenant: $organization)),
                ]);
            }

            $notification->sendToDatabase($sender);
        }));
    }

    private function cancel(OutboundEmail $email, string $reason): null
    {
        $this->deleteAttachments();

        $email->update([
            'status' => OutboundEmailStatus::Cancelled,
            'status_reason' => $reason,
        ]);

        $this->notifySender($email);

        return null;
    }

    /**
     * Tells the sender in the bell that the row just ended not sent or failed: only a sender who still exists and is
     * still a member of the organization, never the recipient's address, and a notification that cannot be written is
     * reported and never fails the job or touches the ledger row.
     */
    private function notifySender(OutboundEmail $email): void
    {
        rescue(fn () => app(TenantContext::class)->run($this->organizationId, function () use ($email): void {
            $organization = Organization::query()->find($this->organizationId);
            $sender = $email->sender_id === null ? null : User::query()->find($email->sender_id);

            if ($organization === null || $sender === null || ! $organization->hasMember($sender)) {
                return;
            }

            $contact = $email->contact;
            $failed = $email->status === OutboundEmailStatus::Failed;

            $notification = Notification::make()
                ->title(NotificationText::plain($contact === null ? 'An email to a contact was not sent' : "Your email to {$contact->name} was not sent"))
                ->body(NotificationText::plain($email->statusReasonText() ?? 'The email was not sent.'));

            $failed ? $notification->danger() : $notification->warning();

            if ($contact !== null) {
                $notification->actions([
                    Action::make('viewContact')
                        ->label('View contact')
                        ->url(ContactResource::getUrl('view', ['record' => $contact], tenant: $organization)),
                ]);
            }

            $notification->sendToDatabase($sender);
        }));
    }
}
