<?php

namespace App\Support;

/**
 * The connection settings that make Laravel reach another database than the configured name. Every guard that trusts
 * that name (the benchmark tools and the test suite) refuses a connection carrying one of them.
 */
final class DatabaseRedirection
{
    /**
     * The first redirecting setting of a connection config, or null. `url` follows Laravel's own truthiness, so a
     * blank string counts and `null`, `''` and `'0'` do not.
     *
     * @param  array<string, mixed>|null  $connection
     */
    public static function firstSetting(?array $connection): ?string
    {
        return array_key_first(array_filter([
            'url' => (bool) ($connection['url'] ?? null),
            'read' => isset($connection['read']),
            'write' => isset($connection['write']),
            'connect_via_database' => isset($connection['connect_via_database']),
            'direct' => isset($connection['direct']),
        ]));
    }
}
