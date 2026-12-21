<?php

namespace App\Filament\Support\Filters;

use App\Support\Reports\ReportSlice;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The "Slice" filter of the deals list: the deals linked to a contact in one segment, tag or company type, the rule of
 * the Reports page slice (a deal without a contact, or with a deleted one, is in no slice). The value is forged input:
 * only a slice of the current organization (see `ReportSlice::fromFilterValue()`) narrows the list, anything else is
 * ignored. It is not an `OptionSelectFilter`: that one checks the value against the group names of grouped options.
 */
final class ReportSliceFilter
{
    public static function make(): Filter
    {
        return Filter::make('slice')
            ->label('Slice')
            ->schema([
                Select::make('value')
                    ->label('Slice')
                    ->placeholder('All deals')
                    ->options(fn (): array => ReportSlice::options())
                    ->searchable()
                    ->noOptionsMessage('No segment, tag or company type yet.')
                    ->helperText('Shows only the deals linked to a contact in this segment, tag or company type.')
                    ->formatStateUsing(fn (mixed $state): ?string => ReportSlice::fromFilterValue($state)?->filterValue()),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $slice = ReportSlice::fromFilterValue($data['value'] ?? null);

                return $slice === null ? $query : $slice->constrainThroughContact($query);
            })
            ->indicateUsing(function (array $data): array {
                $slice = ReportSlice::fromFilterValue($data['value'] ?? null);

                return $slice === null ? [] : [Indicator::make($slice->label())->removeField('value')];
            });
    }
}
