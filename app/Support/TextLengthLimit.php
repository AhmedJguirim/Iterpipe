<?php

namespace App\Support;

use App\Models\CompanyCustomField;
use App\Models\CustomField;

/**
 * The longest value a custom field or a contact phone takes, counted in characters, on forms, in bulk and in imports.
 *
 * A longer value already stored on a record passes only while it is unchanged, so the record can still be saved and
 * imported again without losing it. Outer spaces and `\r\n` versus `\n` don't count as a change.
 */
final class TextLengthLimit
{
    public const int SHORT_TEXT = 255;

    public const int PHONE = 50;

    public const int LONG_TEXT = 10_000;

    /** The maximum of a custom field, or null when its length isn't checked here (an email has its own checks). */
    public static function forField(CustomField|CompanyCustomField $field): ?int
    {
        return match ($field->type) {
            'text', 'url' => self::SHORT_TEXT,
            'phone' => self::PHONE,
            'textarea' => self::LONG_TEXT,
            default => null,
        };
    }

    public static function isExceeded(mixed $value, ?int $max, mixed $stored = null): bool
    {
        if ($max === null || ! is_string($value) || mb_strlen($value) <= $max) {
            return false;
        }

        return ! is_string($stored) || self::comparable($value) !== self::comparable($stored);
    }

    /**
     * The value to write. A longer value that counts as unchanged is written as it is stored, not as it was sent, so
     * its line breaks and outer spaces stay.
     */
    public static function keptValue(mixed $value, ?int $max, mixed $stored): mixed
    {
        return self::isExceeded($value, $max) && ! self::isExceeded($value, $max, $stored) ? $stored : $value;
    }

    /** The row error of an imported cell, or null. It never holds the value. */
    public static function importError(string $column, mixed $value, ?int $max, mixed $stored = null): ?string
    {
        return self::isExceeded($value, $max, $stored)
            ? "The value of '{$column}' can't be longer than ".number_format((int) $max).' characters.'
            : null;
    }

    private static function comparable(string $text): string
    {
        return trim(str_replace("\r\n", "\n", $text));
    }
}
