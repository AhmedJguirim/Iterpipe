<?php

namespace App\Filament\Widgets\Reports;

use App\Filament\Actions\ExportReportTableAction;
use App\Filament\Support\Concerns\ResolvesReadableTableRecordKeys;
use App\Filament\Support\Concerns\SanitizesTableSearch;
use App\Services\Reports\TeamActivity;
use App\Support\Reports\DashboardFilters;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;

/**
 * Table of what each member logged and closed in the page's period (see TeamActivity). It follows the period and owner
 * filters. It is not auto-discovered: the Reports page and the dashboard's "Data overview" tab list it.
 */
class TeamActivityWidget extends TableWidget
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

        return $table
            ->heading('Team activity')
            ->description($filters->describe('Per member, '.$filters->period->phrase().'. Activities count whether they are logged on a contact, a deal or a company. Overdue tasks are counted as of now; records with no owner are counted in the "No owner" row.'))
            ->records(fn (): array => TeamActivity::forPeriod($filters->period, $filters->ownerId, $filters->slice))
            ->paginated(false)
            ->headerActions([
                ExportReportTableAction::make(
                    'team-activity',
                    'team activity',
                    $filters,
                    fn (): array => $this->exportSheet($this->exportRowsFor($filters), $currency),
                )
                    ->authorize(fn (): bool => Gate::allows('exportTeamActivity', CurrentOrganization::find()))
                    ->modalDescription(fn (): string => Gate::allows('exportReports', CurrentOrganization::find())
                        ? ExportReportTableAction::periodModalText($filters)
                        : ($filters->slice === null
                            ? 'Exports your own row for the selected period. The owner filter does not apply.'
                            : 'Exports your own row for the selected period and slice. The owner filter does not apply.')),
            ])
            ->columns([
                TextColumn::make('member')
                    ->label('Member')
                    ->weight(fn (array $record): ?FontWeight => $record['is_total'] ? FontWeight::Bold : null),
                TextColumn::make('activities')
                    ->label('Activities')
                    ->alignEnd()
                    ->description(fn (array $record): ?string => $record['activities_breakdown'] !== '' ? $record['activities_breakdown'] : null),
                TextColumn::make('tasks_completed')
                    ->label('Tasks done')
                    ->alignEnd(),
                TextColumn::make('tasks_overdue')
                    ->label('Overdue tasks')
                    ->alignEnd(),
                TextColumn::make('deals_created')
                    ->label('New deals')
                    ->alignEnd(),
                TextColumn::make('deals_won')
                    ->label('Deals won')
                    ->alignEnd(),
                TextColumn::make('won_value')
                    ->label('Won value')
                    ->alignEnd()
                    ->formatStateUsing(fn (float $state): string => Number::currency($state, $currency, precision: 2)),
                TextColumn::make('win_rate')
                    ->label('Win rate')
                    ->alignEnd(),
            ]);
    }

    /**
     * The rows of the export, decided when the button is clicked: admins and the owner get what the table shows, a
     * member only their own row for the period (the owner id is the signed-in user's, never the page filter's).
     *
     * @return array<string, array{member: string, is_total: bool, activities: int, activities_breakdown: string, tasks_completed: int, tasks_overdue: int, deals_created: int, deals_won: int, won_value: float, deals_lost: int, win_rate: string}>
     */
    private function exportRowsFor(DashboardFilters $filters): array
    {
        if (Gate::allows('exportReports', CurrentOrganization::find())) {
            return TeamActivity::forPeriod($filters->period, $filters->ownerId, $filters->slice);
        }

        $userId = (int) auth()->id();

        return array_intersect_key(TeamActivity::forPeriod($filters->period, $userId, $filters->slice), ["user-{$userId}" => true]);
    }

    /**
     * The export file of the table: the rows as the table shows them, money as plain numbers with the currency in the header.
     *
     * @param  array<string, array{member: string, is_total: bool, activities: int, activities_breakdown: string, tasks_completed: int, tasks_overdue: int, deals_created: int, deals_won: int, won_value: float, deals_lost: int, win_rate: string}>  $rows
     * @return array{headers: list<string>, rows: list<list<string|int|float>>}
     */
    private function exportSheet(array $rows, string $currency): array
    {
        return [
            'headers' => ['Member', 'Activities', 'Activities by type', 'Tasks done', 'Overdue tasks', 'New deals', 'Deals won', "Won value ({$currency})", 'Win rate'],
            'rows' => array_values(array_map(fn (array $row): array => [
                $row['member'],
                $row['activities'],
                $row['activities_breakdown'],
                $row['tasks_completed'],
                $row['tasks_overdue'],
                $row['deals_created'],
                $row['deals_won'],
                round($row['won_value'], 2),
                $row['win_rate'],
            ], $rows)),
        ];
    }
}
