<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Actions\ExportReportTableAction;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Services\Reports\RevenueByClient;
use App\Support\Reports\DashboardFilters;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Number;

/**
 * Reports page table of the revenue collected per client in the page's period, net of tax, each client's share, and what it
 * still owes today, tax included (see RevenueByClient). It follows the period and owner filters and is not discovered onto the dashboard:
 * only the Reports page lists it.
 */
class RevenueByClientWidget extends TableWidget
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
        $phrase = $filters->period->phrase();
        $rows = RevenueByClient::forPeriod($filters->period, $filters->ownerId, $filters->slice);
        $top = array_values($rows)[0] ?? null;
        $total = $rows['total'] ?? null;

        $sentence = $top !== null && ! $top['is_total'] && $top['collected'] > 0 && $total !== null && $total['collected'] > 0
            ? 'Top client: '.$top['client'].', '.$top['share'].' of the revenue collected '.$phrase.'. '
            : '';

        return $table
            ->heading('Revenue by client')
            ->description($filters->describe($sentence.'Revenue collected '.$phrase.', net of tax (payments minus refunds, without the tax they include), and the balance still owed today, tax included, by client. An invoice counts for the company it is billed to, else for the company of its deal, else for its contact\'s company when the contact has exactly one, else for the contact.'))
            ->records(fn (): array => $rows)
            ->paginated(false)
            ->emptyStateHeading('No revenue')
            ->emptyStateDescription('No money was collected '.$phrase.' and no invoice is unpaid.')
            ->headerActions([
                ExportReportTableAction::make(
                    'revenue-by-client',
                    'revenue by client',
                    $filters,
                    fn (): array => $this->exportSheet($rows, $currency),
                ),
            ])
            ->columns([
                TextColumn::make('client')
                    ->label('Client')
                    ->description(fn (array $record): ?string => $record['kind'])
                    ->weight(fn (array $record): ?FontWeight => $record['is_total'] ? FontWeight::Bold : null),
                TextColumn::make('collected')
                    ->label('Collected (net of tax)')
                    ->alignEnd()
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('share')
                    ->label('Share')
                    ->alignEnd(),
                TextColumn::make('outstanding')
                    ->label('Outstanding (tax incl.)')
                    ->alignEnd()
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
            ]);
    }

    /**
     * The export file of the table: the rows as the table shows them, money as plain numbers with the currency in the header.
     *
     * @param  array<string, array{client: string, kind: ?string, is_total: bool, collected: float, share: string, outstanding: float}>  $rows
     * @return array{headers: list<string>, rows: list<list<string|int|float>>}
     */
    private function exportSheet(array $rows, string $currency): array
    {
        return [
            'headers' => ['Client', 'Type', "Collected net of tax ({$currency})", 'Share', "Outstanding tax incl. ({$currency})"],
            'rows' => array_values(array_map(fn (array $row): array => [
                $row['client'],
                $row['kind'] ?? '',
                round($row['collected'], 2),
                $row['share'],
                round($row['outstanding'], 2),
            ], $rows)),
        ];
    }
}
