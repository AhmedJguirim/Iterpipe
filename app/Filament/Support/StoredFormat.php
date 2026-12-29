<?php

namespace App\Filament\Support;

use Closure;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Model;

/**
 * The format check of a phone or URL input. A value already stored in another format, by an import for example, passes
 * only while it is unchanged, so the record can still be saved.
 */
final class StoredFormat
{
    /** @param  Closure(?Model): mixed  $storedValue  the value the edited record stores for this input */
    public static function phone(TextInput $input, Closure $storedValue): TextInput
    {
        return $input
            ->tel()
            ->regex(fn (TextInput $component, mixed $state, ?Model $record): ?string => $state === $storedValue($record) ? null : $component->getTelRegex());
    }

    /** @param  Closure(?Model): mixed  $storedValue  the value the edited record stores for this input */
    public static function url(TextInput $input, Closure $storedValue): TextInput
    {
        return $input
            ->type('url')
            ->rule('url', fn (mixed $state, ?Model $record): bool => $state !== $storedValue($record));
    }
}
