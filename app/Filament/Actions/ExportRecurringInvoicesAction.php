<?php

namespace App\Filament\Actions;

use App\Filament\Actions\Concerns\QueuesExports;
use App\Jobs\ExportRecurringInvoicesJob;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;

/**
 * The "Export" button of the recurring invoices list: everything the table shows (search and sort applied, across all
 * pages), queued as an `ExportRecurringInvoicesJob`. For admins and the owner.
 */
class ExportRecurringInvoicesAction
{
    use QueuesExports;

    public static function forList(): Action
    {
        return Action::make('exportRecurringInvoices')
            ->authorize('export')
            ->label('Export')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading('Export recurring invoices')
            ->modalDescription('Exports the recurring invoices the list shows now, across all pages.')
            ->schema([self::exportFormatField()])
            ->action(function (array $data, HasTable $livewire): void {
                $ids = $livewire->getFilteredSortedTableQuery()
                    ->pluck('recurring_invoices.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                self::queueExport($ids, self::exportFormatOf($data), 'recurring-invoices', ExportRecurringInvoicesJob::class);
            });
    }
}
