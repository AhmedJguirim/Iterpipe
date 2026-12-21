<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Actions\ExportReportTableAction;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Services\Reports\Receivables;
use App\Support\LocalTime;
use App\Support\Reports\DashboardFilters;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Number;

/**
 * Reports page table of the unpaid balance per client as of today, by aging bucket, tax included (see
 * `Receivables::byClient()`). It follows the owner filter, not the period, and is not discovered onto the dashboard.
 */
class ReceivablesByClientWidget extends TableWidget
{
    use InteractsWithPageFilters;
    use ResolvesReadableTableRecordKeys;
    use SanitizesTableSearch;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $currency = CurrentOrganization::find()?->currencyCode() ?? 'USD';
        $filters = DashboardFilters::fromPageFilters($this->pageFilters);
        $today = LocalTime::todayDate();
        $rows = Receivables::byClient($today, $filters->ownerId, $filters->slice);

        return $table
            ->heading('Receivables by client')
            ->description($filters->describe('Unpaid invoices as of today, tax included, by client and by how late they are. The period filter does not apply, a balance is a position today; the owner filter keeps the invoices that member created. An invoice counts for the company it is billed to, else for the company of its deal, else for its contact\'s company when the contact has exactly one, else for the contact.'))
            ->records(fn (): array => $rows)
            ->paginated(false)
            ->emptyStateHeading('No unpaid invoices')
            ->emptyStateDescription('No sent, partially paid or overdue invoice is waiting for payment.')
            ->headerActions([
                ExportReportTableAction::make(
                    'receivables-by-client',
                    'receivables by client',
                    $filters,
                    fn (): array => $this->exportSheet($rows, $currency),
                    asOfDate: $today,
                ),
            ])
            ->columns([
                TextColumn::make('client')
                    ->label('Client')
                    ->description(fn (array $record): ?string => $record['kind'])
                    ->weight(fn (array $record): ?FontWeight => $record['is_total'] ? FontWeight::Bold : null),
                TextColumn::make('invoices')
                    ->label('Invoices')
                    ->alignEnd(),
                TextColumn::make('not_due')
                    ->label('Not due yet')
                    ->alignEnd()
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('days_1_30')
                    ->label('1–30 days late')
                    ->alignEnd()
                    ->color(fn (float $state): ?string => $state > 0 ? 'danger' : null)
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('days_31_60')
                    ->label('31–60 days late')
                    ->alignEnd()
                    ->color(fn (float $state): ?string => $state > 0 ? 'danger' : null)
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('days_61_90')
                    ->label('61–90 days late')
                    ->alignEnd()
                    ->color(fn (float $state): ?string => $state > 0 ? 'danger' : null)
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('over_90')
                    ->label('Over 90 days late')
                    ->alignEnd()
                    ->color(fn (float $state): ?string => $state > 0 ? 'danger' : null)
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('total')
                    ->label('Total')
                    ->alignEnd()
                    ->weight(FontWeight::Bold)
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
            ]);
    }

    /**
     * The export file of the table: the rows as the table shows them, money as plain numbers with the currency in the header.
     *
     * @param  array<string, array{client: string, kind: ?string, is_total: bool, invoices: int, not_due: float, days_1_30: float, days_31_60: float, days_61_90: float, over_90: float, total: float}>  $rows
     * @return array{headers: list<string>, rows: list<list<string|int|float>>}
     */
    private function exportSheet(array $rows, string $currency): array
    {
        return [
            'headers' => ['Client', 'Type', 'Invoices', "Not due yet ({$currency})", "1–30 days late ({$currency})", "31–60 days late ({$currency})", "61–90 days late ({$currency})", "Over 90 days late ({$currency})", "Total ({$currency})"],
            'rows' => array_values(array_map(fn (array $row): array => [
                $row['client'],
                $row['kind'] ?? '',
                $row['invoices'],
                round($row['not_due'], 2),
                round($row['days_1_30'], 2),
                round($row['days_31_60'], 2),
                round($row['days_61_90'], 2),
                round($row['over_90'], 2),
                round($row['total'], 2),
            ], $rows)),
        ];
    }
}
