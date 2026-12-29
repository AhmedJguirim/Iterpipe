<?php

namespace App\Filament\Resources\Deals\Tables;

use App\Enums\DealStatus;
use App\Exceptions\DealNoLongerExists;
use App\Filament\Actions\ExportDealsAction;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Support\Filters\CreatedDateFilter;
use App\Filament\Support\Filters\OptionSelectFilter;
use App\Filament\Support\Filters\RecordKeySelectFilter;
use App\Filament\Support\Filters\ReportSliceFilter;
use App\Filament\Support\NullsLastSort;
use App\Filament\Support\RecordKeyField;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Services\Deals\DefaultPipeline;
use App\Services\Owners\AssignmentNotices;
use App\Services\Owners\OwnerOptions;
use App\Support\LocalTime;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DealsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['owner.organizations', 'companyWithTrashed', 'pipelineStage', 'latestStageChange']))
            ->columns([
                TextColumn::make('title')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('contact.name')
                    ->label('Contact')
                    ->placeholder('No contact')
                    ->url(fn (Deal $record): ?string => $record->contact
                        ? ContactResource::getUrl('view', ['record' => $record->contact])
                        : null),

                TextColumn::make('company_id')
                    ->label('Company')
                    ->state(fn (Deal $record): ?string => $record->companyLabel())
                    ->placeholder('No company')
                    ->url(fn (Deal $record): ?string => $record->companyWithTrashed
                        ? CompanyResource::getUrl('edit', ['record' => $record->companyWithTrashed])
                        : null),

                TextColumn::make('owner_id')
                    ->label('Deal owner')
                    ->state(fn (Deal $record): ?string => $record->ownerLabel())
                    ->placeholder('No owner'),

                TextColumn::make('value')
                    ->money(fn (): string => CurrentOrganization::find()?->currencyCode() ?? 'USD', decimalPlaces: 2)
                    ->placeholder('—')
                    ->sortable(query: NullsLastSort::column('value')),

                TextColumn::make('pipelineStage.name')
                    ->label('Stage')
                    ->badge()
                    ->color(fn (Deal $record): ?string => $record->pipelineStage?->color)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(PipelineStage::query()->select('position')->whereColumn('pipeline_stages.id', 'deals.pipeline_stage_id'), $direction)),

                TextColumn::make('time_in_stage')
                    ->label('Time in stage')
                    ->state(fn (Deal $record): ?string => $record->timeInStageForHumans())
                    ->placeholder('—'),

                TextColumn::make('status')
                    ->badge()
                    ->sortable(),

                TextColumn::make('expected_close_date')
                    ->label('Expected Close')
                    ->date()
                    ->placeholder('—')
                    ->sortable(query: NullsLastSort::column('expected_close_date')),

                TextColumn::make('created_at')
                    ->label('Created At')
                    ->dateTime('M j, Y')
                    ->sortable(),
            ])
            ->filters([
                RecordKeySelectFilter::make('pipeline_stage_id')
                    ->label('Stage')
                    ->options(fn (): array => DefaultPipeline::stageOptions(CurrentOrganization::get()->id))
                    ->multiple(),

                OptionSelectFilter::make('status')
                    ->options(DealStatus::class),

                RecordKeySelectFilter::make('contact_id')
                    ->label('Contact')
                    ->relationship('contact', 'name')
                    ->searchable()
                    ->preload(),

                RecordKeySelectFilter::make('company_id')
                    ->label('Company')
                    ->relationship('company', 'name')
                    ->searchable()
                    ->preload(),

                RecordKeySelectFilter::make('owner_id')
                    ->label('Deal owner')
                    ->options(fn (): array => OwnerOptions::forFilter(Deal::class))
                    ->searchable(),

                ReportSliceFilter::make(),

                Filter::make('closed_between')
                    ->label('Closed Date')
                    ->schema([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('until')->label('Until'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        /** @var Builder<Deal> $query */
                        return $query->closedBetween(
                            LocalTime::boundedFilterDate($data['from'] ?? null),
                            LocalTime::boundedFilterDate($data['until'] ?? null),
                        );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        foreach (['from' => 'Closed from', 'until' => 'Closed until'] as $bound => $label) {
                            $date = LocalTime::boundedFilterDate($data[$bound] ?? null);

                            if ($date === null) {
                                continue;
                            }

                            $indicators[] = Indicator::make($label.' '.CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('M j, Y'))->removeField($bound);
                        }

                        $from = LocalTime::boundedFilterDate($data['from'] ?? null);
                        $until = LocalTime::boundedFilterDate($data['until'] ?? null);

                        if ($from !== null && $until !== null && $from > $until) {
                            $indicators[] = Indicator::make('From is after Until — no deal can match')->color('warning');
                        }

                        return $indicators;
                    }),

                CreatedDateFilter::make('deal'),

                Filter::make('closing_this_week')
                    ->label('Closing This Week')
                    ->query(function (Builder $query): Builder {
                        /** @var Builder<Deal> $query */
                        return $query->closingThisWeek();
                    }),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('assignOwner')
                        ->authorize('updateAny')
                        ->authorizeIndividualRecords('update')
                        ->label('Assign owner')
                        ->icon(Heroicon::OutlinedUserCircle)
                        ->modalHeading('Assign owner')
                        ->modalSubmitActionLabel('Assign')
                        ->schema([
                            RecordKeyField::select('owner_id')
                                ->label('Deal owner')
                                ->options(fn (): array => OwnerOptions::forForm(null))
                                ->in(fn (): array => array_keys(OwnerOptions::forForm(null)))
                                ->searchable()
                                ->placeholder('No owner'),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            $ownerId = filled($data['owner_id'] ?? null) ? (int) $data['owner_id'] : null;
                            $gone = 0;

                            app(AssignmentNotices::class)->grouped(function () use ($records, $ownerId, &$gone): void {
                                $records->each(function (Deal $deal) use ($ownerId, &$gone): void {
                                    try {
                                        $deal->update(['owner_id' => $ownerId]);
                                    } catch (DealNoLongerExists) {
                                        $gone++;
                                    }
                                });
                            });

                            $count = $records->count() - $gone;
                            $noun = Str::plural('deal', $count);

                            $notification = Notification::make()
                                ->title(NotificationText::plain(match (true) {
                                    $count === 0 => 'No deal was changed',
                                    $ownerId === null => "Removed the owner of {$count} {$noun}",
                                    default => "Assigned {$count} {$noun} to ".OwnerOptions::forForm(null)[$ownerId],
                                }))
                                ->status($count === 0 ? 'warning' : 'success');

                            if ($gone > 0) {
                                $notification->body(NotificationText::plain($gone === 1
                                    ? '1 deal no longer exists and was skipped.'
                                    : "{$gone} deals no longer exist and were skipped."));
                            }

                            $notification->send();
                        })
                        ->deselectRecordsAfterCompletion(),

                    ExportDealsAction::forSelection(),

                    DeleteBulkAction::make()->authorizeIndividualRecords(),
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('No deals yet')
            ->emptyStateDescription('Create your first deal to start tracking your pipeline.');
    }
}
