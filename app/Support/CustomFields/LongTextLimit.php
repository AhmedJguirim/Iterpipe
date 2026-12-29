<?php

namespace App\Support\CustomFields;

use App\Models\CompanyCustomField;
use App\Models\CustomField;

/**
 * The longest value a "Text Area" custom field takes, counted in characters, on forms, in bulk and in imports.
 *
 * A longer value already stored on a record passes only while it is unchanged, so the record can still be saved and
 * imported again without losing it. Outer spaces and `\r\n` versus `\n` don't count as a change.
 */
final class LongTextLimit
{
    public const int MAX_CHARACTERS = 10_000;

    public static function isExceeded(mixed $value, mixed $stored = null): bool
    {
        if (! is_string($value) || mb_strlen($value) <= self::MAX_CHARACTERS) {
            return false;
        }

        return ! is_string($stored) || self::comparable($value) !== self::comparable($stored);
    }

    /**
     * The value to write. A longer value that counts as unchanged is written as it is stored, not as it was sent, so
     * its line breaks and outer spaces stay.
     */
    public static function keptValue(mixed $value, mixed $stored): mixed
    {
        return self::isExceeded($value) && ! self::isExceeded($value, $stored) ? $stored : $value;
    }

    /** The row error of an imported cell, or null. It never holds the text. */
    public static function importError(CustomField|CompanyCustomField $field, string $column, mixed $value, mixed $stored = null): ?string
    {
        if ($field->type !== 'textarea' || ! self::isExceeded($value, $stored)) {
            return null;
        }

        return "The value of '{$column}' can't be longer than ".number_format(self::MAX_CHARACTERS).' characters.';
    }

    private static function comparable(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }
}
