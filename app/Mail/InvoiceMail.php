<?php

namespace App\Mail;

use App\Enums\ActivityType;
use App\Enums\EmailDirection;
use App\Enums\InvoiceStatus;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Jobs\Middleware\WithTenantContext;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Invoices\InvoicePdf;
use App\Support\Mail\EmailSuppression;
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
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Throwable;

/**
 * The invoice mail (FEAT-186): the server-rendered invoice PDF to one address, sent by a member of the organization.
 * The queued payload holds ids and the user's text only (no model: a tenant model restored in a worker has no tenant
 * context) and is encrypted. At delivery everything is read again inside the organization, and a delivery that is no
 * longer allowed ends as a cancelled ledger row with a reason, never as a failing job. A row that left `queued` is
 * never sent twice. A delivered mail logs an Email activity on the billing contact, the company billed and the deal. A delivery that ends not
 * sent or failed tells its sender in the bell, without the address.
 */
final class InvoiceMail extends Mailable implements ShouldBeEncrypted, ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public const int MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;

    private ?OutboundEmail $email = null;

    private ?Invoice $invoice = null;

    private ?Organization $organization = null;

    private ?User $sender = null;

    private string $pdfBytes = '';

    public function __construct(
        public int $outboundEmailId,
        public int $organizationId,
        public string $subjectLine,
        public string $messageText,
    ) {}

    /**
     * @return list<WithTenantContext>
     */
    public function middleware(): array
    {
        return [new WithTenantContext($this->organizationId)];
    }

    /**
     * Re-checked when the queued mail is delivered, in this order: the ledger row is still queued, the organization,
     * the invoice and the sender's membership still stand, the address is not suppressed, the PDF fits, the global
     * budget allows it.
     *
     * @param  Factory|Mailer  $mailer
     */
    public function send($mailer): ?SentMessage
    {
        $email = OutboundEmail::query()->find($this->outboundEmailId);

        if ($email === null || $email->status !== OutboundEmailStatus::Queued) {
            return null;
        }

        $organization = Organization::query()->find($this->organizationId);

        if ($organization === null) {
            return $this->cancel($email, OutboundEmail::REASON_ORGANIZATION_DELETED);
        }

        $invoice = $email->invoice;

        if ($invoice === null) {
            return $this->cancel($email, OutboundEmail::REASON_INVOICE_MISSING);
        }

        if ($invoice->status === InvoiceStatus::Cancelled) {
            return $this->cancel($email, OutboundEmail::REASON_INVOICE_CANCELLED);
        }

        $sender = $email->sender;

        if ($sender === null || ! $organization->hasMember($sender)) {
            return $this->cancel($email, OutboundEmail::REASON_SENDER_NOT_MEMBER);
        }

        if (EmailSuppression::suppressingContact($this->organizationId, $email->recipient_email) !== null) {
            return $this->cancel($email, OutboundEmail::REASON_SUPPRESSED);
        }

        $this->pdfBytes = InvoicePdf::make($invoice)->output();

        if (strlen($this->pdfBytes) > self::MAX_ATTACHMENT_BYTES) {
            return $this->cancel($email, OutboundEmail::REASON_ATTACHMENT_TOO_LARGE);
        }

        $this->email = $email;
        $this->invoice = $invoice;
        $this->organization = $organization;
        $this->sender = $sender;

        $sent = parent::send($mailer);

        if ($sent === null) {
            return $this->cancel($email, OutboundEmail::REASON_BUDGET);
        }

        $email->update([
            'status' => OutboundEmailStatus::Sent,
            'sent_at' => now(),
            'provider_message_id' => $sent->getMessageId(),
        ]);

        $this->logActivity($invoice, $email, $sender);

        return $sent;
    }

    /**
     * After the last attempt: runs without the tenant middleware, so the row is read for its organization. The
     * exception is never logged here, it can quote the address.
     */
    public function failed(Throwable $exception): void
    {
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
            from: new Address(config('mail.from.address'), $this->organization->name),
            to: [$this->email->recipient_email],
            replyTo: [new Address($this->sender->email, $this->sender->name)],
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        $paragraphs = preg_split('/\R{2,}/', trim($this->messageText)) ?: [];

        return new Content(
            markdown: 'emails.invoice',
            with: [
                'paragraphs' => array_values(array_filter(array_map('trim', $paragraphs), fn (string $paragraph): bool => $paragraph !== '')),
                'invoiceNumber' => $this->invoice->invoice_number,
                'organizationName' => $this->organization->name,
            ],
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdfBytes, InvoicePdf::fileName($this->invoice))
                ->withMime('application/pdf'),
        ];
    }

    /**
     * Writes the Email activity of a delivered mail (FEAT-114) on the billing contact (left out when it is deleted), the
     * company billed (even a deleted one) and the invoice's deal, through the model so the segment resync is queued. Nothing is
     * written when no link is left. The mail has already left and its ledger row is final, so a failure here is reported
     * and never fails the job.
     */
    private function logActivity(Invoice $invoice, OutboundEmail $email, User $sender): void
    {
        rescue(function () use ($invoice, $email, $sender): void {
            $contactId = $invoice->contact_id === null
                ? null
                : Contact::forOrganization($invoice->organization_id)->whereKey($invoice->contact_id)->value('id');

            if ($contactId === null && $invoice->company_id === null && $invoice->deal_id === null) {
                return;
            }

            Activity::create([
                'organization_id' => $invoice->organization_id,
                'contact_id' => $contactId,
                'company_id' => $invoice->company_id,
                'deal_id' => $invoice->deal_id,
                'user_id' => $sender->id,
                'type' => ActivityType::Email,
                'email_direction' => EmailDirection::Sent,
                'occurred_at' => now(),
                'subject' => "Invoice {$invoice->invoice_number} sent by email",
                'notes' => "Sent to {$email->recipient_email} with the invoice PDF attached.",
            ]);
        });
    }

    private function cancel(OutboundEmail $email, string $reason): null
    {
        $email->update([
            'status' => OutboundEmailStatus::Cancelled,
            'status_reason' => $reason,
        ]);

        $this->notifySender($email);

        return null;
    }

    /**
     * Tells the sender in the bell that the row just ended not sent or failed (FEAT-188): only a sender who still
     * exists and is still a member of the organization, never the recipient's address, and a notification that cannot
     * be written is reported and never fails the job or touches the ledger row.
     */
    private function notifySender(OutboundEmail $email): void
    {
        rescue(fn () => app(TenantContext::class)->run($this->organizationId, function () use ($email): void {
            $organization = Organization::query()->find($this->organizationId);
            $sender = $email->sender_id === null ? null : User::query()->find($email->sender_id);

            if ($organization === null || $sender === null || ! $organization->hasMember($sender)) {
                return;
            }

            $invoice = Invoice::query()->find($email->invoice_id);
            $failed = $email->status === OutboundEmailStatus::Failed;

            $notification = Notification::make()
                ->title(NotificationText::plain($invoice === null ? 'An invoice was not emailed' : "Invoice {$invoice->invoice_number} was not emailed"))
                ->body(NotificationText::plain($email->statusReasonText() ?? 'The email was not sent.'));

            $failed ? $notification->danger() : $notification->warning();

            if ($invoice !== null) {
                $notification->actions([
                    Action::make('viewInvoice')
                        ->label('View invoice')
                        ->url(InvoiceResource::getUrl('view', ['record' => $invoice], tenant: $organization)),
                ]);
            }

            $notification->sendToDatabase($sender);
        }));
    }
}
