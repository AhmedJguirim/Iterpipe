<?php

use App\Support\Benchmark\BenchmarkDatabase;

/**
 * Puts the app on a target the benchmark guard allows, with every host of the config on a closed port: nothing here
 * opens a connection, and one opened by mistake would reach no server.
 */
function useAllowedBenchmarkTarget(string $environment): string
{
    $database = $environment === 'benchmark' ? 'srw-crm-bench' : (string) config('database.connections.pgsql.database');

    app()->instance('env', $environment);
    config([
        'database.connections.pgsql.database' => $database,
        'database.connections.pgsql.host' => '127.0.0.1',
        'database.connections.pgsql.port' => '1',
        'queue.default' => 'sync',
        'queue.long_running_connection' => 'sync',
    ]);

    return $database;
}

test('a redirecting setting is refused and named without its value', function (string $environment, string $key, string|array $value) {
    $database = useAllowedBenchmarkTarget($environment);

    expect(BenchmarkDatabase::isSafeTarget())->toBeTrue();

    config(["database.connections.pgsql.{$key}" => $value]);

    expect(BenchmarkDatabase::isSafeTarget())->toBeFalse()
        ->and(BenchmarkDatabase::describeTarget())->toBe("{$environment}, pgsql/{$database}, queue sync/sync, but the connection sets '{$key}', which can point it at another database: unset DB_URL and check config/database.php");
})->with([
    'benchmark' => 'benchmark',
    'testing' => 'testing',
])->with([
    'a URL to another database' => ['url', 'pgsql://u:s3cretpw@127.0.0.1:1/other-db-probe'],
    'a URL that names the benchmark one' => ['url', 'pgsql://u:s3cretpw@127.0.0.1:1/srw-crm-bench'],
    'a database hidden in the query' => ['url', 'pgsql://127.0.0.1:1/srw-crm-bench?database=other-db-probe'],
    'a blank URL that Laravel still uses' => ['url', ' '],
    'a read connection' => ['read', ['database' => 'other-db-probe']],
    'a write connection' => ['write', ['database' => 'other-db-probe']],
    'another database to connect through' => ['connect_via_database', 'other-db-probe'],
    'a direct endpoint' => ['direct', ['database' => 'other-db-probe']],
]);

test('a URL that Laravel ignores is accepted', function (?string $url) {
    useAllowedBenchmarkTarget('benchmark');
    config(['database.connections.pgsql.url' => $url]);

    expect(BenchmarkDatabase::isSafeTarget())->toBeTrue()
        ->and(BenchmarkDatabase::describeTarget())->toBe('benchmark, pgsql/srw-crm-bench, queue sync/sync');
})->with([
    'no URL' => [null],
    'an empty URL' => [''],
    'a zero' => ['0'],
]);

test('a default connection that does not exist is refused without an error', function () {
    useAllowedBenchmarkTarget('benchmark');
    config(['database.default' => 'missing']);

    try {
        expect(BenchmarkDatabase::isSafeTarget())->toBeFalse()
            ->and(BenchmarkDatabase::describeTarget())->toBe('benchmark, missing/, queue sync/sync');
    } finally {
        config(['database.default' => 'pgsql']);
    }
});
