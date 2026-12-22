<?php

namespace App\Filament\Resources\Invoices\Actions;

use App\Enums\InvoiceStatus;
use App\Exceptions\RecurringInvoiceRefused;
use App\Filament\Support\AbilityCheck;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Invoices\RecurringInvoices;
use App\Support\LocalTime;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * "Make recurring" on the invoice page: asks for the day and the start and stores a monthly template copied from the
 * invoice (`App\Services\Invoices\RecurringInvoices`, which checks everything again on the locked invoice).
 */
class MakeInvoiceRecurringAction
{
    public static function make(): Action
    {
        return Action::make('makeRecurring')
            ->authorize(AbilityCheck::for('create', RecurringInvoice::class))
            ->label('Make recurring')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('gray')
            ->visible(fn (Invoice $record): bool => $record->status !== InvoiceStatus::Cancelled && $record->recurring_invoice_id === null)
            ->modalHeading('Make this invoice recurring?')
            ->modalDescription('A draft invoice with the same lines, tax and bill-to is created every month. Drafts are never sent automatically.')
            ->modalSubmitActionLabel('Make recurring')
            ->fillForm(fn (Invoice $record): array => [
                'day_of_month' => $record->issued_at->day,
                'starts_on' => app(RecurringInvoices::class)->earliestStart($record),
                'ends_on' => null,
                'max_invoices' => null,
            ])
            ->schema([
                TextInput::make('day_of_month')
                    ->label('Day of the month')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(31)
                    ->helperText('In a shorter month, the invoice is dated the last day of that month.'),
                DatePicker::make('starts_on')
                    ->label('Start on')
                    ->required()
                    ->minDate(fn (Invoice $record): string => app(RecurringInvoices::class)->earliestStart($record))
                    ->maxDate(fn (Invoice $record): string => app(RecurringInvoices::class)->latestStart($record))
                    ->validationMessages([
                        'after_or_equal' => fn (Invoice $record): string => RecurringInvoices::startTooEarlyMessage(app(RecurringInvoices::class)->earliestStart($record)),
                        'before_or_equal' => fn (Invoice $record): string => RecurringInvoices::startTooLateMessage(app(RecurringInvoices::class)->latestStart($record)),
                    ])
                    ->helperText('The first invoice is dated the first matching day on or after this date.'),
                DatePicker::make('ends_on')
                    ->label('End on (optional)')
                    ->afterOrEqual('starts_on')
                    ->maxDate(LocalTime::LATEST_FILTER_DATE)
                    ->validationMessages([
                        'after_or_equal' => 'The end date can\'t be before the start date.',
                        'before_or_equal' => 'Choose an earlier end date.',
                    ]),
                TextInput::make('max_invoices')
                    ->label('Number of invoices to create (optional)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(120)
                    ->helperText('This invoice is not counted.'),
            ])
            ->action(fn (Invoice $record, array $data, Action $action) => self::makeRecurring($record, $data, $action));
    }

    /**
     * @param  array{day_of_month: int|string, starts_on: string, ends_on: ?string, max_invoices: int|string|null}  $data
     */
    private static function makeRecurring(Invoice $record, array $data, Action $action): void
    {
        /** @var User $user */
        $user = auth()->user();

        try {
            $template = app(RecurringInvoices::class)->createFromInvoice(
                $record,
                $user,
                (int) $data['day_of_month'],
                (string) $data['starts_on'],
                filled($data['ends_on']) ? (string) $data['ends_on'] : null,
                filled($data['max_invoices']) ? (int) $data['max_invoices'] : null,
            );
        } catch (RecurringInvoiceRefused $exception) {
            Notification::make()
                ->danger()
                ->title('Invoice not made recurring')
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            $action->halt();

            return;
        }

        Notification::make()
            ->success()
            ->title('Recurring invoice created')
            ->body(NotificationText::plain('First draft: '.$template->next_issue_on->format('M j, Y').'. Drafts are never sent automatically.'))
            ->send();
    }
}
