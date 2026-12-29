<?php

namespace App\Filament\Resources\Deals\Pages;

use App\Enums\DealStatus;
use App\Exceptions\DealNoLongerExists;
use App\Filament\Actions\LogActivityAction;
use App\Filament\Actions\QuickTaskAction;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Schemas\DealForm;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Filament\Resources\Deals\Widgets\DealDetailsWidget;
use App\Filament\Resources\Deals\Widgets\DealInvoicesWidget;
use App\Filament\Resources\Deals\Widgets\DealStageHistoryWidget;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\AbilityCheck;
use App\Filament\Support\DealGoneNotification;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Quote;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * @method Deal getRecord()
 */
class ViewDeal extends Page
{
    use InteractsWithRecord;

    protected static string $resource = DealResource::class;

    protected string $view = 'filament.resources.deals.pages.view-deal';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string
    {
        return (string) $this->getRecord()->title;
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 3;
    }

    protected function getFooterWidgets(): array
    {
        return [
            DealDetailsWidget::class,
            DealInvoicesWidget::class,
            DealActivityFeed::class,
            DealStageHistoryWidget::class,
        ];
    }

    public function getBreadcrumbs(): array
    {
        $record = $this->getRecord();
        $breadcrumbs = [
            DealResource::getUrl('index') => 'Pipeline',
        ];

        if ($record->contact) {
            $breadcrumbs[ContactResource::getUrl('view', ['record' => $record->contact])] = $record->contact->name;
        } else {
            $breadcrumbs[] = 'No Contact';
        }

        $breadcrumbs[] = $record->title;

        return $breadcrumbs;
    }

    protected function getHeaderActions(): array
    {
        $isOpen = fn (): bool => $this->getRecord()->status === DealStatus::Open;

        return [
            QuickTaskAction::makeForDeal('quickTask')
                ->label('Quick Task')
                ->color('primary'),

            SendContactEmailAction::forDeal(),

            LogActivityAction::forDeal(),

            Action::make('createInvoice')
                ->authorize(AbilityCheck::for('create', Invoice::class))
                ->label('Create Invoice')
                ->icon(Heroicon::OutlinedDocumentCurrencyDollar)
                ->color('gray')
                ->url(fn (): string => InvoiceResource::getUrl('create', [
                    'deal' => $this->getRecord()->getKey(),
                ])),

            Action::make('createQuote')
                ->authorize(AbilityCheck::for('create', Quote::class))
                ->label('Create Quote')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->url(fn (): string => QuoteResource::getUrl('create', [
                    'deal' => $this->getRecord()->getKey(),
                ])),

            Action::make('moveToWon')
                ->authorize('update')
                ->label('Move to Won')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->color('success')
                ->visible($isOpen)
                ->requiresConfirmation()
                ->modalHeading('Move deal to Won?')
                ->modalDescription('This will close the deal as Won and set the won date to now.')
                ->modalSubmitActionLabel('Yes, mark as won')
                ->action(function (): void {
                    try {
                        DealStageMover::move($this->getRecord(), DefaultPipeline::stageOfType($this->getRecord()->organization_id, DealStatus::Won));
                    } catch (DealNoLongerExists) {
                        $this->leaveDeletedDeal();

                        return;
                    }

                    Notification::make()
                        ->title('Deal moved to Won')
                        ->success()
                        ->send();

                    $this->dispatch('dealUpdated');
                }),

            Action::make('moveToLost')
                ->authorize('update')
                ->label('Move to Lost')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible($isOpen)
                ->schema(DealForm::lostReasonFields())
                ->modalWidth(Width::Medium)
                ->modalHeading('Move deal to Lost?')
                ->modalDescription('This will close the deal as Lost and set the lost date to now.')
                ->modalSubmitActionLabel('Yes, mark as lost')
                ->action(function (array $data): void {
                    try {
                        DealStageMover::moveToLost($this->getRecord(), $data['lost_reason_id'] ?? null, $data['lost_reason_note'] ?? null);
                    } catch (DealNoLongerExists) {
                        $this->leaveDeletedDeal();

                        return;
                    }

                    Notification::make()
                        ->title('Deal moved to Lost')
                        ->success()
                        ->send();

                    $this->dispatch('dealUpdated');
                }),

            EditAction::make()
                ->record(fn (): Model => $this->getRecord()),
        ];
    }

    private function leaveDeletedDeal(): void
    {
        DealGoneNotification::send();
        $this->redirect(DealResource::getUrl('index'));
    }
}
