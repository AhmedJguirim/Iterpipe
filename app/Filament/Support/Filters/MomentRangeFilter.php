<?php

namespace App\Filament\Support\Filters;

use App\Support\LocalTime;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;

/**
 * A range filter of a list on a timestamp column: records whose moment falls between two local days (organization
 * timezone, end inclusive), the rule of the dashboard "new …" stats (BUG-74).
 */
final class MomentRangeFilter
{
    public static function make(string $name, string $label, string $column, string $fromLabel, string $untilLabel, string $recordNoun): Filter
    {
        return Filter::make($name)
            ->label($label)
            ->schema([
                DatePicker::make('from')->label('From'),
                DatePicker::make('until')->label('Until'),
            ])
            ->query(function (Builder $query, array $data) use ($column): Builder {
                $from = LocalTime::boundedFilterDate($data['from'] ?? null);
                $until = LocalTime::boundedFilterDate($data['until'] ?? null);
                $qualified = $query->qualifyColumn($column);

                return $query
                    ->when($from !== null, fn (Builder $builder): Builder => $builder->where($qualified, '>=', LocalTime::dayBounds($from)[0]))
                    ->when($until !== null, fn (Builder $builder): Builder => $builder->where($qualified, '<=', LocalTime::dayBounds($until)[1]));
            })
            ->indicateUsing(function (array $data) use ($fromLabel, $untilLabel, $recordNoun): array {
                $indicators = [];

                foreach (['from' => $fromLabel, 'until' => $untilLabel] as $bound => $boundLabel) {
                    $date = LocalTime::boundedFilterDate($data[$bound] ?? null);

                    if ($date === null) {
                        continue;
                    }

                    $indicators[] = Indicator::make($boundLabel.' '.CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('M j, Y'))->removeField($bound);
                }

                $from = LocalTime::boundedFilterDate($data['from'] ?? null);
                $until = LocalTime::boundedFilterDate($data['until'] ?? null);

                if ($from !== null && $until !== null && $from > $until) {
                    $indicators[] = Indicator::make('From is after Until — no '.$recordNoun.' can match')->color('warning');
                }

                return $indicators;
            });
    }
}
