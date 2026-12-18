<?php

namespace App\Support\Calendar;

use Carbon\CarbonInterface;

/**
 * Text rules of an iCalendar file (RFC 5545): value escaping, line folding and date-times.
 */
class IcsText
{
    /**
     * Escape a text value: line breaks become `\n`, control characters are dropped, and backslash, semicolon and comma are escaped, so a value can never start a new calendar line.
     */
    public static function escape(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $value) ?? '';

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $value);
    }

    /**
     * Fold a content line into physical lines of at most 75 octets, never splitting a UTF-8 character.
     * Every continuation starts with one space, which counts in its 75.
     */
    public static function fold(string $line): string
    {
        $pieces = [];
        $current = '';

        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > 75) {
                $pieces[] = $current;
                $current = ' ';
            }

            $current .= $char;
        }

        $pieces[] = $current;

        return implode("\r\n", $pieces);
    }

    /** A moment as a UTC date-time with a `Z` suffix, for example `20261220T143000Z`. */
    public static function dateTime(CarbonInterface $moment): string
    {
        return $moment->copy()->utc()->format('Ymd\THis\Z');
    }
}
