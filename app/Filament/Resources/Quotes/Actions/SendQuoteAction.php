<?php

namespace App\Filament\Resources\Quotes\Actions;

use App\Enums\QuoteStatus;
use App\Exceptions\QuoteStatusRefused;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteEmails;
use App\Services\Quotes\QuoteStatuses;
use App\Support\Mail\BillingMailLimits;
use App\Support\Mail\EmailSuppression;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Send" on the quote View page (FEAT-231): queues the quote PDF to one address through `QuoteEmails`, like the invoice
 * mail. Needs the `changeStatus` ability; a Draft becomes Sent in the same transaction. Every refusal is a
 * notification that writes and counts nothing. The window says how many quote emails are left today (FEAT-242); when
 * none are left it has no Send button and explains how to send the quote without the app, but the refusal that counts
 * is the `BillingMailLimits::claim()` in `send()`.
 */
class SendQuoteAction
{
    private const array SENDABLE = [QuoteStatus::Draft, QuoteStatus::Sent, QuoteStatus::Accepted];

    public static function make(): Action
    {
        return Action::make('sendQuote')
            ->authorize('changeStatus')
            ->label('Send')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('primary')
            ->visible(fn (Quote $record): bool => in_array($record->status, self::SENDABLE, true))
            ->modalHeading(fn (Quote $record): string => 'Send quote '.$record->quote_number)
            ->modalDescription(fn (Quote $record): string => self::description($record))
            ->modalSubmitActionLabel('Send')
            ->modalSubmitAction(fn (Quote $record): ?bool => self::blockedText($record) !== null ? false : null)
            ->modalCancelActionLabel(fn (Quote $record): string => self::blockedText($record) !== null ? 'Close' : 'Cancel')
            ->schema([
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
                    ->maxLength(QuoteEmails::MAX_SUBJECT_LENGTH)
                    ->rules(['not_regex:/[\r\n]/'])
                    ->validationMessages(['not_regex' => 'The subject must be one line.']),
                Textarea::make('message')
                    ->label('Message')
                    ->rows(8)
                    ->maxLength(QuoteEmails::MAX_MESSAGE_LENGTH),
            ])
            ->fillForm(fn (Quote $record): array => self::defaults($record))
            ->action(fn (Quote $record, array $data, Action $action) => self::send($record, $data, $action));
    }

    /**
     * The text of the Send window: the usual description and how many emails are left, or, when none can be sent, the
     * refusal and how to send the quote without the app. Reads the counters, writes nothing.
     */
    private static function description(Quote $record): string
    {
        $blocked = self::blockedText($record);

        if ($blocked !== null) {
            return $blocked;
        }

        return 'The PDF of the quote is attached. Replies go to your email address.'
            .($record->status === QuoteStatus::Draft ? ' The quote is marked as sent.' : '')
            .(self::missesBillingEmail($record) ? ' Add a billing email on the company to fill in the To field next time.' : '')
            .' '.self::limits($record)->leftText();
    }

    /**
     * The refusal plus the advice when no quote email can be sent now, null when one can.
     */
    private static function blockedText(Quote $record): ?string
    {
        $refusal = self::limits($record)->refusal();

        return $refusal === null ? null : $refusal.' '.BillingMailLimits::sendItYourself($record->status === QuoteStatus::Draft);
    }

    private static function limits(Quote $record): BillingMailLimits
    {
        /** @var User $user */
        $user = auth()->user();

        return BillingMailLimits::quotes($record->organization, $user);
    }

    /**
     * Whether the quote is for a company but neither its contact nor the company has an email to prefill "To" with.
     */
    private static function missesBillingEmail(Quote $quote): bool
    {
        return $quote->company !== null
            && blank($quote->contact?->email)
            && blank($quote->company->billing_email);
    }

    /**
     * The prefill of the Send modal (a wording the user can change; nothing of it is stored).
     *
     * @return array<string, string|null>
     */
    private static function defaults(Quote $quote): array
    {
        $contactName = $quote->contact?->name;
        $validUntil = $quote->valid_until?->format('M j, Y');

        return [
            'recipient' => $quote->contact?->email ?? $quote->company?->billing_email,
            'subject' => "Quote {$quote->quote_number} from {$quote->organization->name}",
            'message' => ($contactName !== null ? "Hello {$contactName}," : 'Hello,')
                ."\n\nPlease find attached quote {$quote->quote_number}".($validUntil !== null ? ", valid until {$validUntil}" : '').".\n\nKind regards,\n".auth()->user()->name,
        ];
    }

    /**
     * Sends the quote PDF to one address. The quote is read again and refused, with a notification and nothing written
     * or counted, when its status no longer allows sending, it has no total, the address is marked "Do not email" or a
     * mail cap is reached. Otherwise a Draft becomes Sent (on the locked row) and the mail is queued in one
     * transaction; the counters are given back if that fails. Authorization is the action's `changeStatus` check,
     * re-run by Filament when the action is called.
     *
     * @param  array<string, mixed>  $data
     */
    private static function send(Quote $record, array $data, Action $action): void
    {
        $quote = $record->refresh();
        /** @var User $user */
        $user = auth()->user();
        $recipient = (string) $data['recipient'];

        if (! in_array($quote->status, self::SENDABLE, true)) {
            self::refuse('Quote not sent', 'This quote is '.mb_strtolower((string) $quote->status->getLabel()).'. Move it back to Draft before sending it.');

            return;
        }

        if (bccomp((string) $quote->amount, '0', 2) <= 0) {
            self::refuse('Quote not sent', 'This quote has a total of 0. Add a priced line before sending it.');

            return;
        }

        $suppressing = EmailSuppression::suppressingContact($quote->organization_id, $recipient);

        if ($suppressing !== null) {
            SecurityLog::refusal('quote_mail.refused', ['quote_id' => $quote->getKey(), 'reason' => 'suppressed']);
            self::refuse('Quote not sent', EmailSuppression::refusalMessage($suppressing));

            return;
        }

        $limits = BillingMailLimits::quotes($quote->organization, $user);
        $refusal = $limits->claim();

        if ($refusal !== null) {
            SecurityLog::refusal('quote_mail.refused', ['quote_id' => $quote->getKey(), 'reason' => 'limit']);
            self::refuse('Too many quote emails', $refusal.' '.BillingMailLimits::sendItYourself($quote->status === QuoteStatus::Draft));

            return;
        }

        try {
            DB::transaction(function () use ($quote, $user, $data, $recipient): void {
                if ($quote->status === QuoteStatus::Draft) {
                    app(QuoteStatuses::class)->change($quote, QuoteStatus::Sent);
                }

                app(QuoteEmails::class)->queue($quote, $user, $recipient, (string) $data['subject'], (string) ($data['message'] ?? ''));
            });
        } catch (QuoteStatusRefused $exception) {
            $limits->release();
            self::refuse('Quote not sent', $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            $limits->release();

            throw $exception;
        }

        Notification::make()
            ->success()
            ->title('Quote sent')
            ->body(NotificationText::plain('It is on its way to '.mb_strtolower(trim($recipient)).'.'))
            ->send();

        $action->redirect(QuoteResource::getUrl('view', ['record' => $quote]));
    }

    private static function refuse(string $title, string $body): void
    {
        Notification::make()->danger()->title(NotificationText::plain($title))->body(NotificationText::plain($body))->send();
    }
}
