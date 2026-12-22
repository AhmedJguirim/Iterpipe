<?php

namespace App\Filament\Resources\RecurringInvoices\Pages;

use App\Exceptions\RecurringInvoiceRefused;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Filament\Support\BillingDocumentFields;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Services\Invoices\RecurringInvoices;
use App\Support\NotificationText;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * @method RecurringInvoice getRecord()
 */
class EditRecurringInvoice extends EditRecord
{
    protected static string $resource = RecurringInvoiceResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * Fills the lines of the template. A deal that is gone, or is not one of the template's contact, is left empty: it
     * is not among the options and would block every save.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        $data['lines'] = $record->lines->map(fn (RecurringInvoiceLine $line): array => [
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price' => $line->unit_price,
            'tax_rate' => $line->tax_rate,
        ])->values()->all();

        if ($record->deal === null || $record->contact_id === null || $record->deal->contact_id !== $record->contact_id) {
            $data['deal_id'] = null;
        }

        return $data;
    }

    /**
     * The service is the only writer. It works on its own locked copy, as this page's record already carries the
     * foreign keys the relationship selects set on it; the record then takes the stored row.
     *
     * @param  RecurringInvoice  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $stored = app(RecurringInvoices::class)->update(
                $record,
                Arr::except($data, 'lines'),
                BillingDocumentFields::linesForService($data['lines'] ?? []),
            );
        } catch (RecurringInvoiceRefused $exception) {
            Notification::make()
                ->danger()
                ->title('Recurring invoice not saved')
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            throw new Halt;
        }

        $record->setRawAttributes($stored->getAttributes(), true);

        foreach (['contact', 'company', 'deal', 'lines'] as $relation) {
            $record->unsetRelation($relation);
        }

        return $record;
    }

    protected function getSavedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('Recurring invoice saved')
            ->body(NotificationText::plain(app(RecurringInvoices::class)->nextStepText($this->getRecord())));
    }
}
