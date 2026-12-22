<?php

namespace App\Filament\Resources\RecurringInvoices\Tables;

use App\Enums\Currency;
use App\Enums\RecurringInvoiceState;
use App\Exceptions\RecurringInvoiceRefused;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\RecurringInvoice;
use App\Services\Invoices\RecurringInvoiceGenerator;
use App\Services\Invoices\RecurringInvoices;
use App\Support\NotificationText;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RecurringInvoicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company.name')
                    ->label('Company')
                    ->placeholder('—')
                    ->searchable()
                    ->formatStateUsing(fn (RecurringInvoice $record): ?string => self::partyLabel($record->company))
                    ->url(fn (RecurringInvoice $record): ?string => $record->company
                        ? CompanyResource::getUrl('edit', ['record' => $record->company])
                        : null),

                TextColumn::make('contact.name')
                    ->label('Contact')
                    ->placeholder('—')
                    ->searchable()
                    ->formatStateUsing(fn (RecurringInvoice $record): ?string => self::partyLabel($record->contact))
                    ->url(fn (RecurringInvoice $record): ?string => $record->contact
                        ? ContactResource::getUrl('view', ['record' => $record->contact])
                        : null)
                    ->openUrlInNewTab(),

                TextColumn::make('deal.title')
                    ->label('Deal')
                    ->placeholder('—')
                    ->url(fn (RecurringInvoice $record): ?string => $record->deal
                        ? DealResource::getUrl('view', ['record' => $record->deal])
                        : null),

                TextColumn::make('amount')
                    ->label('Amount')
                    ->state(fn (RecurringInvoice $record): float => $record->totalCents() / 100)
                    ->money(fn (RecurringInvoice $record): Currency => $record->currency, decimalPlaces: 2),

                TextColumn::make('day_of_month')
                    ->label('Every month on')
                    ->formatStateUsing(fn (int $state): string => "Day {$state}")
                    ->sortable(),

                TextColumn::make('next_issue_on')
                    ->label('Next draft')
                    ->state(fn (RecurringInvoice $record): ?CarbonInterface => in_array(self::stateOf($record), [RecurringInvoiceState::Paused, RecurringInvoiceState::Finished], true)
                        ? null
                        : $record->next_issue_on)
                    ->date()
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('ends_on')
                    ->label('Ends')
                    ->date()
                    ->placeholder('—'),

                TextColumn::make('invoices_created')
                    ->label('Created')
                    ->formatStateUsing(fn (RecurringInvoice $record): string => $record->max_invoices === null
                        ? (string) $record->invoices_created
                        : "{$record->invoices_created} of {$record->max_invoices}"),

                TextColumn::make('state')
                    ->label('State')
                    ->state(fn (RecurringInvoice $record): RecurringInvoiceState => self::stateOf($record))
                    ->badge()
                    ->description(fn (RecurringInvoice $record): ?string => in_array(self::stateOf($record), [RecurringInvoiceState::Blocked, RecurringInvoiceState::Paused], true)
                        ? app(RecurringInvoiceGenerator::class)->blockedReason($record)
                        : null),
            ])
            ->recordActions([
                self::pauseAction(),
                self::resumeAction(),
                self::deleteAction(),
            ])
            ->defaultSort('next_issue_on')
            ->emptyStateHeading('No recurring invoices yet')
            ->emptyStateDescription('Open an invoice and choose Make recurring to create the same draft every month.');
    }

    private static function pauseAction(): Action
    {
        return Action::make('pause')
            ->authorize('update')
            ->label('Pause')
            ->icon(Heroicon::OutlinedPauseCircle)
            ->color('gray')
            ->visible(fn (RecurringInvoice $record): bool => in_array(self::stateOf($record), [RecurringInvoiceState::Active, RecurringInvoiceState::Blocked], true))
            ->requiresConfirmation()
            ->modalHeading('Pause this recurring invoice?')
            ->modalDescription('No draft is created while it is paused. The paused months are skipped when you resume.')
            ->action(function (RecurringInvoice $record): void {
                if (! app(RecurringInvoices::class)->pause($record)) {
                    self::notChanged(RecurringInvoices::GONE_MESSAGE);

                    return;
                }

                Notification::make()->success()->title('Recurring invoice paused')->send();
            });
    }

    private static function resumeAction(): Action
    {
        return Action::make('resume')
            ->authorize('update')
            ->label('Resume')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('gray')
            ->visible(fn (RecurringInvoice $record): bool => self::stateOf($record) === RecurringInvoiceState::Paused)
            ->requiresConfirmation()
            ->modalHeading('Resume this recurring invoice?')
            ->modalDescription('The months it was paused are skipped. It continues with the next matching day.')
            ->action(function (RecurringInvoice $record): void {
                try {
                    $template = app(RecurringInvoices::class)->resume($record);
                } catch (RecurringInvoiceRefused $exception) {
                    self::notChanged($exception->getMessage());

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Recurring invoice resumed')
                    ->body(NotificationText::plain(self::resumedText($template)))
                    ->send();
            });
    }

    private static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->authorize('delete')
            ->modalHeading('Delete this recurring invoice?')
            ->modalDescription('No more drafts are created. The invoices already created are kept.')
            ->successNotificationTitle('Recurring invoice deleted')
            ->failureNotification(self::notChangedNotification(RecurringInvoices::GONE_MESSAGE))
            ->using(function (RecurringInvoice $record, DeleteAction $action): bool {
                try {
                    return app(RecurringInvoices::class)->delete($record);
                } catch (RecurringInvoiceRefused $exception) {
                    $action->failureNotification(self::notChangedNotification($exception->getMessage()));

                    return false;
                }
            });
    }

    private static function notChanged(string $reason): void
    {
        self::notChangedNotification($reason)->send();
    }

    private static function notChangedNotification(string $reason): Notification
    {
        return Notification::make()
            ->danger()
            ->title('Recurring invoice not changed')
            ->body(NotificationText::plain($reason));
    }

    /**
     * What happens next, after a resume.
     */
    private static function resumedText(RecurringInvoice $template): string
    {
        return match (self::stateOf($template)) {
            RecurringInvoiceState::Finished => 'No invoice is left to create.',
            RecurringInvoiceState::Blocked => (string) app(RecurringInvoiceGenerator::class)->blockedReason($template),
            default => 'Next draft: '.$template->next_issue_on->format('M j, Y').'.',
        };
    }

    private static function stateOf(RecurringInvoice $template): RecurringInvoiceState
    {
        return app(RecurringInvoices::class)->stateOf($template);
    }

    /**
     * The name of the contact or company, with " (deleted)" when it was deleted since.
     */
    private static function partyLabel(Contact|Company|null $party): ?string
    {
        if ($party === null) {
            return null;
        }

        return $party->name.($party->trashed() ? ' (deleted)' : '');
    }
}
