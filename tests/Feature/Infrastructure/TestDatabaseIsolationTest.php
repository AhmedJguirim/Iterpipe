<?php

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

function refuseNonTestingDatabaseForTest(object $test): mixed
{
    return (new ReflectionMethod($test, 'refuseNonTestingDatabase'))->invoke($test);
}

test('the base test case accepts the testing database', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.database'))->toMatch('/^srw-crm-test(_test_\d+)?\z/')
        ->and(refuseNonTestingDatabaseForTest($this))->toBeNull();
});

test('phpunit.xml names the same testing database as the guard', function () {
    $xml = simplexml_load_file(base_path('phpunit.xml'));
    $values = [];

    foreach ($xml->php->env as $env) {
        $values[(string) $env['name']] = (string) $env['value'];
    }

    expect($values['DB_CONNECTION'])->toBe('pgsql')
        ->and($values['DB_DATABASE'])->toBe(TestCase::TESTING_DATABASE)
        ->and(TestCase::TESTING_DATABASE)->toBe('srw-crm-test');
});

test('the base test case refuses a database that is not the testing one', function (string $key, string $value, ?string $shown) {
    $shown ??= 'sqlite/'.config('database.connections.pgsql.database');
    $original = config($key);
    config([$key => $value]);

    $message = "Refusing to run the tests: the database '{$shown}' is not the testing database 'srw-crm-test'. Run php artisan config:clear and check .env.testing and phpunit.xml.";

    try {
        expect(fn () => refuseNonTestingDatabaseForTest($this))->toThrow(RuntimeException::class, $message);
    } finally {
        config([$key => $original]);
    }
})->with([
    'the dev database' => ['database.connections.pgsql.database', 'srw-crm', 'pgsql/srw-crm'],
    'a name that only starts like it' => ['database.connections.pgsql.database', 'srw-crm-test-copy', 'pgsql/srw-crm-test-copy'],
    'a name that only ends like it' => ['database.connections.pgsql.database', 'prod-srw-crm-test', 'pgsql/prod-srw-crm-test'],
    'a worker suffix without a number' => ['database.connections.pgsql.database', 'srw-crm-test_test_', 'pgsql/srw-crm-test_test_'],
    'a worker suffix that is not a number' => ['database.connections.pgsql.database', 'srw-crm-test_test_x', 'pgsql/srw-crm-test_test_x'],
    'a trailing newline' => ['database.connections.pgsql.database', "srw-crm-test\n", "pgsql/srw-crm-test\n"],
    'the framework default name' => ['database.connections.pgsql.database', 'laravel', 'pgsql/laravel'],
    'another default connection' => ['database.default', 'sqlite', null],
]);

test('the base test case accepts a parallel worker database', function () {
    config(['database.connections.pgsql.database' => 'srw-crm-test_test_3']);

    expect(refuseNonTestingDatabaseForTest($this))->toBeNull();
});

function redirectionRefusalMessage(string $key): string
{
    return "Refusing to run the tests: the pgsql connection sets '{$key}', which can point the tests at another database than 'srw-crm-test'. Unset DB_URL, run php artisan config:clear and check .env.testing and config/database.php.";
}

/**
 * The message the guard throws with the given config in place, or null when it accepts it. Nothing connects while
 * the config is changed, and the config is restored before returning.
 *
 * @param  array<string, mixed>  $overrides
 */
function guardRefusalWithConfig(object $test, array $overrides): ?string
{
    $originals = [];

    foreach (array_keys($overrides) as $key) {
        $originals[$key] = config($key);
    }

    config($overrides);

    try {
        refuseNonTestingDatabaseForTest($test);
    } catch (RuntimeException $exception) {
        return $exception->getMessage();
    } finally {
        config($originals);
    }

    return null;
}

test('the base test case refuses a redirected connection without showing its value', function (string $key, string|array $value) {
    expect(config('database.connections.pgsql.database'))->toMatch('/^srw-crm-test(_test_\d+)?\z/')
        ->and(guardRefusalWithConfig($this, ["database.connections.pgsql.{$key}" => $value]))->toBe(redirectionRefusalMessage($key));
})->with([
    'a URL to another database' => ['url', 'pgsql://u:s3cretpw@127.0.0.1:1/other-db-probe'],
    'a URL that names the testing one' => ['url', 'pgsql://u:s3cretpw@127.0.0.1:1/srw-crm-test'],
    'a database hidden in the query' => ['url', 'pgsql://127.0.0.1:1/srw-crm-test?database=other-db-probe'],
    'a URL without a database' => ['url', 'pgsql://127.0.0.1:1'],
    'a blank URL that Laravel still uses' => ['url', ' '],
    'a read connection' => ['read', ['database' => 'other-db-probe']],
    'a write connection' => ['write', ['database' => 'other-db-probe']],
    'another database to connect through' => ['connect_via_database', 'other-db-probe'],
    'a direct endpoint, used by migrate:fresh' => ['direct', ['database' => 'other-db-probe']],
]);

test('the base test case names the first redirection, before it looks at the database name', function (array $settings, string $named) {
    $overrides = ['database.connections.pgsql.database' => 'srw-crm-guard-probe'];

    foreach ($settings as $key) {
        $overrides["database.connections.pgsql.{$key}"] = 'pgsql://127.0.0.1:1/other-db-probe';
    }

    expect(guardRefusalWithConfig($this, $overrides))->toBe(redirectionRefusalMessage($named));
})->with([
    'every one of them' => [['direct', 'connect_via_database', 'write', 'read', 'url'], 'url'],
    'all but the URL' => [['direct', 'connect_via_database', 'write', 'read'], 'read'],
    'the last three' => [['direct', 'connect_via_database', 'write'], 'write'],
    'the last two' => [['direct', 'connect_via_database'], 'connect_via_database'],
]);

test('the base test case accepts a URL that Laravel ignores', function (?string $url) {
    expect(guardRefusalWithConfig($this, ['database.connections.pgsql.url' => $url]))->toBeNull();
})->with([
    'no URL' => [null],
    'an empty URL' => [''],
    'a zero' => ['0'],
]);

test('the guard stops a run with a DB_URL before RefreshDatabase connects, without showing the password', function () {
    $result = Process::path(base_path())
        ->env([
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => TestCase::TESTING_DATABASE,
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
            'DB_URL' => 'pgsql://u:s3cretpw@127.0.0.1:1/other-db-probe',
        ])
        ->run(['php', 'vendor/bin/pest', 'tests/Feature/Infrastructure/TestMailIsolationTest.php', '--filter=accepts the safe configuration']);

    $output = $result->output().$result->errorOutput();

    expect($result->exitCode())->not->toBe(0)
        ->and($output)->toContain("Refusing to run the tests: the pgsql connection sets 'url'")
        ->and($output)->not->toContain('SQLSTATE')
        ->and($output)->not->toContain('s3cretpw');
});

test('the guard stops a run pointed at another database before RefreshDatabase touches it', function () {
    $result = Process::path(base_path())
        ->env([
            'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => 'srw-crm-guard-probe',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '1',
            'DB_URL' => '',
        ])
        ->run(['php', 'vendor/bin/pest', 'tests/Feature/Infrastructure/TestMailIsolationTest.php', '--filter=accepts the safe configuration']);

    $output = $result->output().$result->errorOutput();

    expect($result->exitCode())->not->toBe(0)
        ->and($output)->toContain("Refusing to run the tests: the database 'pgsql/srw-crm-guard-probe' is not the testing database 'srw-crm-test'.")
        ->and($output)->not->toContain('SQLSTATE');
});

test('the guard stops a run with a cached config before RefreshDatabase touches the database', function () {
    $config = config()->all();
    $config['database']['connections']['pgsql']['host'] = '127.0.0.1';
    $config['database']['connections']['pgsql']['port'] = '1';
    $config['database']['connections']['pgsql']['url'] = null;
    $config['database']['connections']['pgsql']['database'] = TestCase::TESTING_DATABASE;

    $directory = sys_get_temp_dir().'/crm-cached-config-'.bin2hex(random_bytes(6));
    mkdir($directory);
    $cache = $directory.'/config.php';
    file_put_contents($cache, '<?php return '.var_export($config, true).';');

    try {
        $result = Process::path(base_path())
            ->env([
                'APP_CONFIG_CACHE' => $cache,
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '1',
                'DB_URL' => '',
            ])
            ->run(['php', 'vendor/bin/pest', 'tests/Feature/Infrastructure/TestMailIsolationTest.php', '--filter=accepts the safe configuration']);
    } finally {
        @unlink($cache);
        @rmdir($directory);
    }

    $output = $result->output().$result->errorOutput();

    expect($result->exitCode())->not->toBe(0)
        ->and($output)->toContain('Refusing to run the tests: they could reach a real mailer or queue.')
        ->and($output)->not->toContain('SQLSTATE')
        ->and(file_exists($cache))->toBeFalse()
        ->and(is_dir($directory))->toBeFalse();
});
