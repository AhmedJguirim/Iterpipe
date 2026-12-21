<?php

namespace App\Filament\Pages;

use App\Filament\Support\Concerns\HasReportFilters;
use App\Filament\Widgets\Reports\LeadSourcesWidget;
use App\Filament\Widgets\Reports\LostReasonsWidget;
use App\Filament\Widgets\Reports\ReceivablesByClientWidget;
use App\Filament\Widgets\Reports\RevenueByClientWidget;
use App\Filament\Widgets\Reports\SalesResultsWidget;
use App\Filament\Widgets\Reports\SalesVelocityWidget;
use App\Filament\Widgets\Reports\StageConversionWidget;
use App\Filament\Widgets\Reports\TeamActivityWidget;
use App\Filament\Widgets\Reports\TimeInStageWidget;
use App\Support\Reports\ReportSlice;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;

/**
 * The Reports page: a second dashboard with the same period and owner filter bar as the home dashboard, plus a "Slice" select, listing the
 * reports in six tabs, "Sales results" (won and lost deals compared with the previous period, and a chart of the lost
 * reasons), "Conversion" (how far the deals created in the period got through the pipeline), "Velocity" (the sales
 * velocity figure and how long deals stay in each stage), "Money" (the revenue by client and the receivables by client), "Sources" (new contacts and won deals by lead source) and "Team activity" (the
 * leaderboard). The widgets of a tab load lazily, so a hidden tab runs no query until it is opened. Every role can
 * open it; the panel home stays the dashboard because the page sorts after it in the navigation.
 */
class Reports extends BaseDashboard
{
    use HasReportFilters;

    protected static string $routePath = 'reports';

    protected static ?string $title = 'Reports';

    protected static ?int $navigationSort = -1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    /**
     * @return array<class-string>
     */
    public function getWidgets(): array
    {
        return [SalesResultsWidget::class, LostReasonsWidget::class, StageConversionWidget::class, SalesVelocityWidget::class, TimeInStageWidget::class, RevenueByClientWidget::class, ReceivablesByClientWidget::class, LeadSourcesWidget::class, TeamActivityWidget::class];
    }

    public function getWidgetsContentComponent(): Component
    {
        return Tabs::make('Reports')
            ->contained(false)
            ->persistTabInQueryString()
            ->tabs([
                Tab::make('Sales results')
                    ->key('sales-results')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([SalesResultsWidget::class, LostReasonsWidget::class])),
                Tab::make('Conversion')
                    ->key('conversion')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([StageConversionWidget::class])),
                Tab::make('Velocity')
                    ->key('velocity')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([SalesVelocityWidget::class, TimeInStageWidget::class])),
                Tab::make('Money')
                    ->key('money')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([RevenueByClientWidget::class, ReceivablesByClientWidget::class])),
                Tab::make('Sources')
                    ->key('sources')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([LeadSourcesWidget::class])),
                Tab::make('Team activity')
                    ->key('team-activity')
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([TeamActivityWidget::class])),
            ]);
    }

    /**
     * The "Slice" select: one segment, tag or company type. The state is cleaned when the form is filled, so a slice
     * remembered in the session that is gone (or forged in the URL) is emptied instead of being kept in the select.
     *
     * @return array<Component>
     */
    protected function extraReportFilters(): array
    {
        return [
            Select::make('slice')
                ->label('Slice')
                ->placeholder('All records')
                ->options(fn (): array => ReportSlice::options())
                ->searchable()
                ->noOptionsMessage('No segment, tag or company type yet.')
                ->helperText('Counts only the records linked to a contact in this segment, tag or company type.')
                ->formatStateUsing(fn (mixed $state): ?string => ReportSlice::fromFilterValue($state)?->filterValue()),
        ];
    }

    public function getColumns(): int|array
    {
        return 1;
    }
}
