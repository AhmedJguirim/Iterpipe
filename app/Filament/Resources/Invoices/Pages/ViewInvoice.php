<?php

namespace App\Filament\Resources\Invoices\Pages;

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Actions\MakeInvoiceRecurringAction;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Schemas\InvoiceForm;
use App\Filament\Resources\Invoices\Tables\InvoicesTable;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Invoices\InvoiceEmails;
use App\Support\Mail\BillingMailLimits;
use App\Support\Mail\EmailSuppression;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * @method Invoice getRecord()
 */
class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadPdf')
                ->authorize('view')
                ->label('Download PDF')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('invoices.pdf', $this->getRecord()))
                ->openUrlInNewTab(),

            Action::make('markAsSent')
                ->authorize('changeStatus')
                ->label('Mark as Sent')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('info')
                ->visible(fn (): bool => $this->getRecord()->status === InvoiceStatus::Draft)
                ->schema(fn (): array => $this->issuesInForeignCurrency()
                    ? [InvoiceForm::exchangeRateField(fn (): string => '1 '.$this->getRecord()->currency->value.' =')->required()]
                    : [])
                ->fillForm(fn (): array => [
                    'exchange_rate' => Invoice::trimExchangeRate($this->getRecord()->exchange_rate) ?? Invoice::latestExchangeRate($this->getRecord()->currency),
                ])
                ->modalDescription(fn (): ?string => $this->issuesInForeignCurrency()
                    ? 'The exchange rate is frozen once the invoice is sent.'
                    : null)
                ->modalSubmitActionLabel('Mark as Sent')
                ->action(function (array $data): void {
                    $this->getRecord()->update([
                        'status' => InvoiceStatus::Sent,
                    ] + ($this->issuesInForeignCurrency() ? ['exchange_rate' => $data['exchange_rate']] : []));
                }),

            Action::make('sendInvoice')
                ->authorize('changeStatus')
                ->label('Send')
                ->icon(Heroicon::OutlinedEnvelope)
                ->color('primary')
                ->visible(fn (): bool => $this->getRecord()->status !== InvoiceStatus::Cancelled)
                ->modalHeading(fn (): string => 'Send invoice '.$this->getRecord()->invoice_number)
                ->modalDescription(fn (): string => $this->sendInvoiceDescription())
                ->modalSubmitActionLabel('Send')
                ->modalSubmitAction(fn (): ?bool => $this->sendInvoiceBlockedText() !== null ? false : null)
                ->modalCancelActionLabel(fn (): string => $this->sendInvoiceBlockedText() !== null ? 'Close' : 'Cancel')
                ->schema(fn (): array => [
                    TextInput::make('recipient')
                        ->label('To')
                        ->required()
                        ->email()
                        ->maxLength(254)
                        ->rules(['email:rfc', 'not_regex:/[\s,;<>]/'])
                        ->validationMessages(['not_regex' => 'Enter one email address.']),
                    TextInput::make('subject')
                        ->label('Subject')
                        ->required()
                        ->maxLength(InvoiceEmails::MAX_SUBJECT_LENGTH)
                        ->rules(['not_regex:/[\r\n]/'])
                        ->validationMessages(['not_regex' => 'The subject must be one line.']),
                    Textarea::make('message')
                        ->label('Message')
                        ->rows(8)
                        ->maxLength(InvoiceEmails::MAX_MESSAGE_LENGTH),
                    ...($this->sendsDraftInForeignCurrency()
                        ? [InvoiceForm::exchangeRateField(fn (): string => '1 '.$this->getRecord()->currency->value.' =')->required()]
                        : []),
                ])
                ->fillForm(fn (): array => $this->sendInvoiceDefaults())
                ->action(fn (array $data) => $this->sendInvoice($data)),

            InvoicesTable::recordPaymentAction(),

            InvoicesTable::recordRefundAction(),

            Action::make('cancelInvoice')
                ->authorize('cancel')
                ->label('Cancel Invoice')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Cancel invoice?')
                ->modalDescription('This will mark the invoice as cancelled.')
                ->modalSubmitActionLabel('Yes, cancel invoice')
                ->visible(fn (): bool => ! in_array($this->getRecord()->status, [InvoiceStatus::Cancelled, InvoiceStatus::Paid], true))
                ->action(function (): void {
                    $from = $this->getRecord()->status;

                    $this->getRecord()->update([
                        'status' => InvoiceStatus::Cancelled,
                        'paid_at' => null,
                    ]);

                    if ($from !== InvoiceStatus::Cancelled) {
                        SecurityLog::warning('invoice.cancelled', auth()->user(), [
                            'invoice_id' => $this->getRecord()->getKey(),
                            'from_status' => $from->value,
                            'source' => 'action',
                        ]);
                    }
                }),

            MakeInvoiceRecurringAction::make(),

            EditAction::make(),
        ];
    }

    /**
     * Whether the invoice bills a company but neither its contact nor the company has an email to prefill "To" with.
     */
    private function missesBillingEmail(): bool
    {
        $invoice = $this->getRecord();

        return $invoice->company !== null
            && blank($invoice->contact?->email)
            && blank($invoice->company->billing_email);
    }

    /**
     * The text of the Send window (FEAT-242): the usual description and how many emails are left, or, when none can be
     * sent, the refusal and how to send the invoice without the app. Reads the counters, writes nothing.
     */
    private function sendInvoiceDescription(): string
    {
        $blocked = $this->sendInvoiceBlockedText();

        if ($blocked !== null) {
            return $blocked;
        }

        return 'The PDF of the invoice is attached. Replies go to your email address.'
            .($this->sendsDraftInForeignCurrency() ? ' The exchange rate is frozen once the invoice is sent.' : '')
            .($this->missesBillingEmail() ? ' Add a billing email on the company to fill in the To field next time.' : '')
            .' '.$this->invoiceMailLimits()->leftText();
    }

    /**
     * The refusal plus the advice when no invoice email can be sent now, null when one can.
     */
    private function sendInvoiceBlockedText(): ?string
    {
        $refusal = $this->invoiceMailLimits()->refusal();

        return $refusal === null ? null : $refusal.' '.BillingMailLimits::sendItYourself($this->getRecord()->status === InvoiceStatus::Draft);
    }

    private function invoiceMailLimits(): BillingMailLimits
    {
        /** @var User $user */
        $user = auth()->user();

        return BillingMailLimits::invoices($this->getRecord()->organization, $user);
    }

    /**
     * The prefill of the Send modal (a wording the user can change; nothing of it is stored).
     *
     * @return array<string, string|null>
     */
    private function sendInvoiceDefaults(): array
    {
        $invoice = $this->getRecord();
        $contactName = $invoice->contact?->name;

        return [
            'recipient' => $invoice->contact?->email ?? $invoice->company?->billing_email,
            'subject' => "Invoice {$invoice->invoice_number} from {$invoice->organization->name}",
            'message' => ($contactName !== null ? "Hello {$contactName}," : 'Hello,')
                ."\n\nPlease find attached invoice {$invoice->invoice_number}.\n\nKind regards,\n".auth()->user()->name,
            'exchange_rate' => Invoice::trimExchangeRate($invoice->exchange_rate) ?? Invoice::latestExchangeRate($invoice->currency),
        ];
    }

    /**
     * Sends the invoice PDF to one address (FEAT-114). The invoice is read again and refused, with a notification and
     * nothing written, when it is cancelled, has no total, the address is marked "Do not email" or a mail cap is
     * reached. Otherwise a Draft becomes Sent and the mail is queued in one transaction; the counters are given back
     * if that fails. Authorization is the action's `changeStatus` check, re-run by Filament when the action is called.
     *
     * @param  array<string, mixed>  $data
     */
    private function sendInvoice(array $data): void
    {
        $invoice = $this->getRecord()->refresh();
        /** @var User $user */
        $user = auth()->user();
        $recipient = (string) $data['recipient'];

        if ($invoice->status === InvoiceStatus::Cancelled) {
            $this->refuseInvoiceMail('Invoice not sent', 'This invoice is cancelled. Reopen it before sending it.');

            return;
        }

        if (bccomp((string) $invoice->amount, '0', 2) <= 0) {
            $this->refuseInvoiceMail('Invoice not sent', 'This invoice has a total of 0. Add a priced line before sending it.');

            return;
        }

        $sendsRate = $this->sendsDraftInForeignCurrency();

        if ($sendsRate && ! isset($data['exchange_rate'])) {
            $this->refuseInvoiceMail('Invoice not sent', 'The invoice changed while this window was open. Close it and open Send again.');

            return;
        }

        $suppressing = EmailSuppression::suppressingContact($invoice->organization_id, $recipient);

        if ($suppressing !== null) {
            SecurityLog::refusal('invoice_mail.refused', ['invoice_id' => $invoice->getKey(), 'reason' => 'suppressed']);
            $this->refuseInvoiceMail('Invoice not sent', EmailSuppression::refusalMessage($suppressing));

            return;
        }

        $limits = BillingMailLimits::invoices($invoice->organization, $user);
        $refusal = $limits->claim();

        if ($refusal !== null) {
            SecurityLog::refusal('invoice_mail.refused', ['invoice_id' => $invoice->getKey(), 'reason' => 'limit']);
            $this->refuseInvoiceMail('Too many invoice emails', $refusal.' '.BillingMailLimits::sendItYourself($invoice->status === InvoiceStatus::Draft));

            return;
        }

        try {
            DB::transaction(function () use ($invoice, $user, $data, $recipient, $sendsRate): void {
                if ($invoice->status === InvoiceStatus::Draft) {
                    $invoice->update(['status' => InvoiceStatus::Sent] + ($sendsRate ? ['exchange_rate' => $data['exchange_rate']] : []));
                }

                app(InvoiceEmails::class)->queue($invoice, $user, $recipient, (string) $data['subject'], (string) ($data['message'] ?? ''));
            });
        } catch (Throwable $exception) {
            $limits->release();

            throw $exception;
        }

        Notification::make()
            ->success()
            ->title('Invoice sent')
            ->body(NotificationText::plain('It is on its way to '.mb_strtolower(trim($recipient)).'.'))
            ->send();
    }

    private function refuseInvoiceMail(string $title, string $body): void
    {
        Notification::make()->danger()->title(NotificationText::plain($title))->body(NotificationText::plain($body))->send();
    }

    /**
     * Whether Send has to ask for (and freeze) the exchange rate: a Draft in another currency than the organization's.
     */
    private function sendsDraftInForeignCurrency(): bool
    {
        return $this->getRecord()->status === InvoiceStatus::Draft && $this->issuesInForeignCurrency();
    }

    /**
     * Whether the invoice is in another currency than the organization's, so sending it needs an exchange rate.
     */
    private function issuesInForeignCurrency(): bool
    {
        return $this->getRecord()->currency->value !== BillingDocumentFields::homeCurrencyCode();
    }
}
