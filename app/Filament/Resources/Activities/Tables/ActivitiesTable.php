<?php

namespace App\Filament\Resources\Activities\Tables;

use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\EmailDirection;
use App\Enums\MeetingResult;
use App\Filament\Actions\ChangeActivityActions;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Support\Filters\MomentRangeFilter;
use App\Filament\Support\Filters\OptionSelectFilter;
use App\Filament\Support\Filters\RecordKeySelectFilter;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Owners\OwnerOptions;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ActivitiesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user.organizations', 'linkedContact', 'linkedCompany', 'deal']))
            ->columns(self::columns())
            ->filters(self::filters())
            ->defaultSort('occurred_at', 'desc')
            ->stackedOnMobile()
            ->recordUrl(null)
            ->recordActions([
                ChangeActivityActions::configureEdit(
                    Action::make('editActivity')
                        ->authorize('update')
                        ->label('Edit')
                        ->icon(Heroicon::OutlinedPencilSquare)
                        ->color('gray'),
                    self::leaveEmptyPage(...),
                ),
                ChangeActivityActions::configureDelete(
                    Action::make('deleteActivity')
                        ->authorize('delete')
                        ->label('Delete')
                        ->icon(Heroicon::OutlinedTrash),
                    self::leaveEmptyPage(...),
                ),
            ])
            ->emptyStateIcon(Heroicon::OutlinedChatBubbleLeftRight)
            ->emptyStateHeading(fn (Table $table): string => self::isNarrowed($table) ? 'No activities match these filters' : 'No activities yet')
            ->emptyStateDescription(fn (Table $table): string => self::isNarrowed($table)
                ? 'Try adjusting or clearing the filters.'
                : 'Log a call, meeting or note from a contact, company or deal page.');
    }

    /**
     * On a phone a card shows the activity, when it happened, its type, its author and one linked record: the contact,
     * else the deal, else the company.
     *
     * @return list<TextColumn>
     */
    private static function columns(): array
    {
        return [
            TextColumn::make('subject')
                ->label('Activity')
                ->state(fn (Activity $record): ?string => filled($record->subject) ? $record->subject : $record->type->getLabel())
                ->limit(60)
                ->description(fn (Activity $record): ?string => filled($record->notes) ? Str::limit($record->notes, 120) : null)
                ->searchable(['subject', 'notes']),

            TextColumn::make('occurred_at')
                ->label('When')
                ->dateTime('M j, Y g:i A')
                ->sortable(),

            TextColumn::make('type')
                ->badge()
                ->sortable(),

            TextColumn::make('contact_id')
                ->label('Contact')
                ->state(fn (Activity $record): ?string => $record->contactLabel())
                ->placeholder('—')
                ->url(fn (Activity $record): ?string => $record->linkedContact === null
                    ? null
                    : ContactResource::getUrl('view', ['record' => $record->linkedContact]))
                ->visibleFrom(fn (?Activity $record): ?string => $record !== null && $record->contact_id === null ? 'sm' : null),

            TextColumn::make('deal.title')
                ->label('Deal')
                ->placeholder('—')
                ->url(fn (Activity $record): ?string => $record->deal === null
                    ? null
                    : DealResource::getUrl('view', ['record' => $record->deal]))
                ->visibleFrom(fn (?Activity $record): ?string => $record !== null && ($record->contact_id !== null || $record->deal_id === null) ? 'sm' : null),

            TextColumn::make('company_id')
                ->label('Company')
                ->state(fn (Activity $record): ?string => $record->companyLabel())
                ->placeholder('—')
                ->url(fn (Activity $record): ?string => $record->linkedCompany !== null && CompanyResource::canEdit($record->linkedCompany)
                    ? CompanyResource::getUrl('edit', ['record' => $record->linkedCompany])
                    : null)
                ->visibleFrom(fn (?Activity $record): ?string => $record !== null && ($record->contact_id !== null || $record->deal_id !== null) ? 'sm' : null),

            TextColumn::make('user_id')
                ->label('Logged by')
                ->state(fn (Activity $record): ?string => $record->authorLabel())
                ->placeholder('No author'),

            TextColumn::make('type_detail')
                ->label('Result')
                ->state(fn (Activity $record): CallResult|MeetingResult|EmailDirection|null => $record->typeDetail())
                ->badge()
                ->placeholder('—')
                ->toggleable()
                ->visibleFrom('sm'),

            TextColumn::make('outcome')
                ->badge()
                ->placeholder('—')
                ->toggleable()
                ->visibleFrom('sm'),

            TextColumn::make('duration_minutes')
                ->label('Duration')
                ->suffix(' min')
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true)
                ->visibleFrom('sm'),
        ];
    }

    /**
     * Deleted contacts and companies are offered, because their activities are listed; merged ones are not, their
     * activities moved to the record that survived. The company filter follows the rule of the company's own feed.
     *
     * @return list<Filter|OptionSelectFilter|RecordKeySelectFilter>
     */
    private static function filters(): array
    {
        return [
            OptionSelectFilter::make('type')
                ->options(ActivityType::class)
                ->multiple(),

            RecordKeySelectFilter::make('user_id')
                ->label('Logged by')
                ->options(fn (): array => OwnerOptions::forFilter(Activity::class, 'user_id'))
                ->searchable(),

            Filter::make('no_author')
                ->label('No author')
                ->query(fn (Builder $query): Builder => $query->whereNull($query->qualifyColumn('user_id'))),

            MomentRangeFilter::make('occurred_between', 'Date', 'occurred_at', 'From', 'Until', 'activity'),

            RecordKeySelectFilter::make('contact_id')
                ->label('Contact')
                ->relationship('linkedContact', 'name', fn (Builder $query): Builder => $query->whereNull('contacts.merged_into_id'))
                ->getOptionLabelFromRecordUsing(fn (Contact $record): string => Activity::linkedName($record))
                ->searchable()
                ->preload(),

            RecordKeySelectFilter::make('deal_id')
                ->label('Deal')
                ->relationship('deal', 'title')
                ->searchable()
                ->preload(),

            RecordKeySelectFilter::make('company_id')
                ->label('Company')
                ->relationship('linkedCompany', 'name', fn (Builder $query): Builder => $query->whereNull('companies.merged_into_id'))
                ->getOptionLabelFromRecordUsing(fn (Company $record): string => Activity::linkedName($record))
                ->searchable()
                ->preload()
                ->query(function (Builder $query, array $data): Builder {
                    /** @var Builder<Activity> $query */
                    return filled($data['value'] ?? null) ? $query->concerningCompany((int) $data['value']) : $query;
                })
                ->modifyFormFieldUsing(fn (Select $field): Select => $field->helperText('Includes the activities of its deals and contacts.')),
        ];
    }

    private static function isNarrowed(Table $table): bool
    {
        return $table->isFiltered() || $table->hasSearch();
    }

    /**
     * Goes back one page when an edit or a delete leaves the current one without rows.
     */
    private static function leaveEmptyPage(ListActivities $livewire): void
    {
        $livewire->flushCachedTableRecords();

        if ($livewire->getTablePage() > 1 && $livewire->getTableRecords()->isEmpty()) {
            $livewire->previousPage($livewire->getTablePaginationPageName());
            $livewire->flushCachedTableRecords();
        }
    }
}
