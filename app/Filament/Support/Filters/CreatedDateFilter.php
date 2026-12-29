<?php

namespace App\Filament\Support\Filters;

use Filament\Tables\Filters\Filter;

/**
 * The "Created Date" range filter of a list: records created between two local days (organization timezone, end
 * inclusive), the rule of the dashboard "new …" stats (BUG-74).
 */
final class CreatedDateFilter
{
    public static function make(string $recordNoun): Filter
    {
        return MomentRangeFilter::make('created_between', 'Created Date', 'created_at', 'Created from', 'Created until', $recordNoun);
    }
}
