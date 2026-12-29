<?php

namespace App\Filament\Support;

use App\Support\TextLengthLimit;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

/**
 * The maximum length of a form input, checked on the server only, so the browser never cuts what the user types.
 */
final class LimitedLength
{
    /**
     * Refuses a value above the maximum, unless it is the longer value the edited record already stores, which is then
     * written back as it is stored.
     *
     * @param  Closure(?Model): mixed  $storedValue  the value the edited record stores for this input
     */
    public static function apply(TextInput|Textarea $input, int $max, Closure $storedValue): TextInput|Textarea
    {
        return $input
            ->rules([fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($max, $storedValue, $record): void {
                if (TextLengthLimit::isExceeded($value, $max, $storedValue($record))) {
                    $fail('The :attribute field must not be greater than '.number_format($max).' characters.');
                }
            }])
            ->dehydrateStateUsing(fn (mixed $state, ?Model $record): mixed => TextLengthLimit::keptValue($state, $max, $storedValue($record)));
    }
}
