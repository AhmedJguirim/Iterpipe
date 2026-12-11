<?php

namespace App\Filament\Support;

use App\Filament\Support\StateCasts\RecordKeyIsReadable;
use App\Filament\Support\StateCasts\RecordKeysAreList;
use Closure;
use Filament\Forms\Components\Field;

/**
 * Puts the app's forged-value guards ahead of the rules Filament adds itself.
 *
 * Filament 5.12 adds rules in `setUp()` (a Select's `prohibited`, the "textual state" rule of text inputs) that run
 * before a `configureUsing()` callback. With `bail`, Filament's rule would fail first and the guards would never run, so
 * nothing would be written to the security log (SEC-64, SEC-65). This reaches into Filament's protected `$rules`
 * property (`CanBeValidated.php:40`); the forged-value tests (`ForgedValueSecurityLogTest`, `ForgedRecordKeyFieldsTest`,
 * `ForgedFormFieldArraysTest`) fail if a Filament update changes it (REF-60).
 */
final class FieldRules
{
    /**
     * Inserts the rules after the guards already inserted at the front and before every other rule, so the guards keep
     * their registration order.
     *
     * @template TField of Field
     *
     * @param  TField  $field
     * @param  array<int, mixed>  $rules
     * @return TField
     */
    public static function prependGuard(Field $field, array $rules, bool|Closure $condition = true): Field
    {
        (function () use ($rules, $condition): void {
            $position = 0;

            foreach ($this->rules as [$rule]) {
                if (! FieldRules::isGuard($rule)) {
                    break;
                }

                $position++;
            }

            array_splice($this->rules, $position, 0, [[$rules, $condition]]);
        })->call($field);

        return $field;
    }

    /**
     * Whether a stored rule entry is one of the app's forged-value guards.
     */
    public static function isGuard(mixed $rule): bool
    {
        if (! is_array($rule)) {
            return false;
        }

        foreach ($rule as $item) {
            if ($item instanceof SingleValueFieldState || $item instanceof RecordKeyIsReadable || $item instanceof RecordKeysAreList) {
                return true;
            }
        }

        return false;
    }
}
