<?php

use App\Models\Activity;
use App\Models\Company;
use App\Models\Deal;
use Database\Seeders\VolumeBenchmarkSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Runs the company merge benchmark and returns its exit code and output.
 *
 * @return array{int, string}
 */
function runCompanyMergeBenchmark(string $options = ''): array
{
    $code = Artisan::call(trim("bench:company-merge {$options}"));

    return [$code, Artisan::output()];
}

/**
 * @return array<string, int>
 */
function companyMergeBenchmarkCounts(): array
{
    return [
        'companies' => DB::table('companies')->count(),
        'activities' => DB::table('contact_activities')->count(),
        'deals' => DB::table('deals')->count(),
        'links' => DB::table('company_contact')->count(),
        'merged' => DB::table('companies')->whereNotNull('merged_into_id')->count(),
        'trashed' => DB::table('companies')->whereNotNull('deleted_at')->count(),
        'bench' => DB::table('companies')->where('name', 'like', 'Bench %')->count(),
    ];
}

function companyMergeBenchmarkRefusal(string $environment, string $database, string $queue, string $longRunning): string
{
    return "Refusing to run the company merge benchmark: it runs only with --env=benchmark on the srw-crm-bench database with sync queues (found {$environment}, pgsql/{$database}, queue {$queue}/{$longRunning}). Run php artisan config:clear and check .env.benchmark.";
}

test('a run on the test database times the merge and saves nothing', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(50);
    $before = companyMergeBenchmarkCounts();

    [$code, $output] = runCompanyMergeBenchmark('--rows=20 --runs=2');

    expect($code)->toBe(0)
        ->and($output)->toMatch('/\|\s*20\s*\|\s*16\s*\|\s*4\s*\|\s*2\s*\|/')
        ->and($output)->toContain('Merge median ms')->toContain('Queries per merge')->toContain('Nothing was saved: every run was rolled back.')
        ->and(companyMergeBenchmarkCounts())->toBe($before)
        ->and(Company::withoutGlobalScopes()->where('name', 'Bench survivor')->count())->toBe(0);
});

test('the rows of the loser are really built and moved before the rollback', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(50);

    [$code, $output] = runCompanyMergeBenchmark('--rows=10 --runs=1');

    preg_match('/\|\s*10\s*\|\s*8\s*\|\s*2\s*\|\s*1\s*\|\s*\d+\s*\|\s*\d+\s*\|\s*\d+\s*\|\s*\d+\s*\|\s*(\d+)\s*\|/', $output, $match);

    expect($code)->toBe(0)->and($match)->not->toBeEmpty()->and((int) $match[1])->toBeGreaterThan(10);
});

test('two sizes give two rows', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(50);

    [$code, $output] = runCompanyMergeBenchmark('--rows=10 --rows=30 --runs=1');

    expect($code)->toBe(0)
        ->and($output)->toMatch('/^\|\s*10\s*\|/m')
        ->and($output)->toMatch('/^\|\s*30\s*\|/m');
});

test('a run against anything but the benchmark or test database is refused and writes nothing', function (string $environment, string $database, string $queue, string $longRunning) {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    $before = companyMergeBenchmarkCounts();
    app()->instance('env', $environment);
    config([
        'database.connections.pgsql.database' => $database,
        'queue.default' => $queue,
        'queue.long_running_connection' => $longRunning,
    ]);
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    [$code, $output] = runCompanyMergeBenchmark('--rows=10');

    expect($code)->toBe(1)
        ->and($output)->toContain(companyMergeBenchmarkRefusal($environment, $database, $queue, $longRunning))
        ->and($queries)->toBe(0)
        ->and($output)->not->toContain('Nothing was saved');

    config(['database.connections.pgsql.database' => 'srw-crm-test']);
    app()->instance('env', 'testing');

    expect(companyMergeBenchmarkCounts())->toBe($before);
})->with([
    'local on dev' => ['local', 'srw-crm', 'sync', 'sync'],
    'benchmark env on dev database' => ['benchmark', 'srw-crm', 'sync', 'sync'],
    'redis queue' => ['benchmark', 'srw-crm-bench', 'redis', 'redis'],
    'production on the bench database' => ['production', 'srw-crm-bench', 'sync', 'sync'],
]);

test('the benchmark pair is let through', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    app()->instance('env', 'benchmark');
    config(['database.connections.pgsql.database' => 'srw-crm-bench']);

    [$code, $output] = runCompanyMergeBenchmark('--rows=10 --runs=1');

    expect($code)->toBe(0)->and($output)->toContain('Nothing was saved');
});

test('without a benchmark organization it stops with a plain line', function () {
    [$code, $output] = runCompanyMergeBenchmark('--rows=10');

    expect($code)->toBe(1)
        ->and($output)->toContain('No benchmark organization found (owner bench-owner@bench.invalid). Seed it first with php artisan --env=benchmark db:seed --class=VolumeBenchmarkSeeder --no-interaction.')
        ->and($output)->not->toContain('Nothing was saved');
});

test('out-of-range sizes are refused before any query', function (string $options) {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    [$code, $output] = runCompanyMergeBenchmark($options);

    expect($code)->toBe(1)
        ->and($output)->toContain('--rows takes whole numbers from 1 to 50000 and --runs from 1 to 10.')
        ->and($queries)->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count() + Deal::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'zero rows' => ['--rows=0'],
    'too many rows' => ['--rows=50001'],
    'letters' => ['--rows=abc'],
    'negative' => ['--rows=-5'],
    'padded' => ['"--rows= 5"'],
    'decimal' => ['--rows=1.5'],
    'zero runs' => ['--rows=10 --runs=0'],
    'too many runs' => ['--rows=10 --runs=11'],
    'a huge number' => ['--rows=99999999999999999999'],
    'one valid and one bad size' => ['--rows=10 --rows=0'],
]);

test('a redirected connection stops the company merge benchmark before any query', function (string $key, string|array $value) {
    app()->instance('env', 'benchmark');
    config([
        'database.connections.pgsql.database' => 'srw-crm-bench',
        'database.connections.pgsql.host' => '127.0.0.1',
        'database.connections.pgsql.port' => '1',
        "database.connections.pgsql.{$key}" => $value,
    ]);
    $output = '';
    $code = null;

    $queries = queryCountOf(function () use (&$code, &$output): void {
        [$code, $output] = runCompanyMergeBenchmark('--rows=10');
    });

    expect($code)->toBe(1)
        ->and($output)->toContain(companyMergeBenchmarkRefusal('benchmark', 'srw-crm-bench', 'sync', "sync, but the connection sets '{$key}', which can point it at another database: unset DB_URL and check config/database.php"))
        ->and($output)->not->toContain('s3cretpw')->not->toContain('other-db-probe')
        ->and($queries)->toBe(0);
})->with([
    'url' => ['url', 'pgsql://u:s3cretpw@127.0.0.1:1/other-db-probe'],
    'read' => ['read', ['host' => '127.0.0.1', 'port' => '1', 'database' => 'other-db-probe']],
    'write' => ['write', ['host' => '127.0.0.1', 'port' => '1', 'database' => 'other-db-probe']],
    'connect_via_database' => ['connect_via_database', 'other-db-probe'],
    'direct' => ['direct', ['host' => '127.0.0.1', 'port' => '1', 'database' => 'other-db-probe']],
]);
