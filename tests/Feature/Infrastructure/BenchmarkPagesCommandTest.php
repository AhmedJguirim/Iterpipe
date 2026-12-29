<?php

use App\Console\Commands\BenchmarkPagesCommand;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Reports;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\VolumeBenchmarkSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

/**
 * Runs the pages benchmark and returns its exit code and output.
 *
 * @return array{int, string}
 */
function runPagesBenchmark(?string $runs = null): array
{
    $code = Artisan::call('bench:pages', $runs === null ? [] : ['--runs' => $runs]);

    return [$code, Artisan::output()];
}

/**
 * The refusal line the pages benchmark prints for a given target.
 */
function pagesBenchmarkRefusal(string $environment, string $database, string $queue, string $longRunning): string
{
    return "Refusing to time the pages: it runs only with --env=benchmark on the srw-crm-bench database with sync queues (found {$environment}, pgsql/{$database}, queue {$queue}/{$longRunning}). Run php artisan config:clear and check .env.benchmark.";
}

/**
 * A regex for one row of a printed table: the first cell, then the given cell patterns.
 *
 * @param  list<string>  $cells
 */
function pagesBenchmarkRow(string $first, array $cells): string
{
    return '/\|\s*'.preg_quote($first, '/').'\s*\|\s*'.implode('\s*\|\s*', $cells).'\s*\|/';
}

const PAGES_BENCHMARK_FIXED_LABELS = [
    'Contacts list',
    'Contacts list, search "Bench Contact 05"',
    'Contacts list, status Lead',
    'Companies list',
    'Companies list, search "Bench Company 01"',
    'Deals list',
    'Deals list, search "Bench Deal 01"',
    'Deals list, status Open',
    'Deal board',
    'Tasks list',
    'Tasks list, overdue',
    'Invoices list',
    'Invoices list, overdue',
    'Dashboard (page shell)',
    'Reports (page shell)',
];

test('every page answers 200 and every widget is timed', function () {
    $organization = app(VolumeBenchmarkSeeder::class)->seedVolume(50);

    [$code, $output] = runPagesBenchmark('1');

    [$contacts, $companies, $deals, $activities, $busiest, $biggest, $dealWithMost] = app(TenantContext::class)->run($organization->id, fn (): array => [
        Contact::query()->count(), Company::query()->count(), Deal::query()->count(), Activity::query()->count(),
        Contact::query()->withCount('activities')->orderByDesc('activities_count')->orderBy('id')->firstOrFail(),
        Company::query()->withCount('contacts')->orderByDesc('contacts_count')->orderBy('id')->firstOrFail(),
        Deal::query()->withCount('activities')->orderByDesc('activities_count')->orderBy('id')->firstOrFail(),
    ]);

    expect($code)->toBe(0)
        ->and($output)->toContain("Benchmark Org (#{$organization->id}): {$contacts} contacts, {$companies} companies, {$deals} deals, {$activities} activities.")
        ->and($output)->toContain('signed in as bench-owner@bench.invalid (Owner).')
        ->and($output)->toContain('Times are server-side in one warm process: each row runs once untimed')
        ->and($output)->not->toContain('Widget errors:');

    foreach ([...PAGES_BENCHMARK_FIXED_LABELS, "Contact view: {$busiest->name}", "Company page: {$biggest->name}", "Deal view: {$dealWithMost->title}"] as $label) {
        expect($output)->toMatch(pagesBenchmarkRow($label, ['200', '\d+', '\d+', '[1-9]\d*', '\d+', '(yes|no)']));
    }

    $dashboard = app(Dashboard::class)->getWidgets();
    $reports = app(Reports::class)->getWidgets();

    foreach ($dashboard as $widget) {
        expect($output)->toMatch(pagesBenchmarkRow(class_basename($widget), ['Dashboard', '\d+', '\d+', '\d+', '\d+', '(yes|no)']));
    }

    foreach ($reports as $widget) {
        expect($output)->toMatch(pagesBenchmarkRow(class_basename($widget), ['Reports', '\d+', '\d+', '\d+', '\d+', '(yes|no)']));
    }

    $widgets = count($dashboard) + count($reports);

    expect($output)->toContain("Timed 18 pages and {$widgets} widgets, 1 runs each after one warm-up. Over 300 ms: ");
});

test('the timed runs do not log queries and the run leaves nothing behind', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    Event::fake([Login::class]);
    $loggedWhileQuerying = [];
    DB::listen(function () use (&$loggedWhileQuerying): void {
        $loggedWhileQuerying[] = DB::logging();
    });

    [$code] = runPagesBenchmark('2');

    expect($code)->toBe(0)
        ->and($loggedWhileQuerying)->toContain(true)
        ->and(end($loggedWhileQuerying))->toBeFalse()
        ->and(DB::logging())->toBeFalse()
        ->and(DB::getQueryLog())->toBe([])
        ->and(auth()->guard('web')->user())->toBeNull();

    Event::assertNotDispatched(Login::class);
});

test('the timed runs execute the given number of times after one warm-up', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, 'from "contacts"') && str_contains($query->sql, 'count(*)')) {
            $statements[] = $query->sql;
        }
    });

    [, $one] = runPagesBenchmark('1');
    $oneRun = count($statements);
    $statements = [];
    [, $three] = runPagesBenchmark('3');

    expect($one)->toContain('1 runs each after one warm-up')
        ->and($three)->toContain('3 runs each after one warm-up')
        ->and(count($statements))->toBeGreaterThan($oneRun);
});

test('an invalid --runs is refused before any query', function (string $runs) {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    $output = '';
    $code = null;

    $queries = queryCountOf(function () use ($runs, &$code, &$output): void {
        [$code, $output] = runPagesBenchmark($runs);
    });

    expect($code)->toBe(1)
        ->and($output)->toContain('The --runs option must be a whole number from 1 to 20.')
        ->and($output)->not->toContain('Timed')
        ->and($queries)->toBe(0);
})->with(['0', '21', 'abc', '2.5', '-1', ' 5', '5 ', '', '020', '1e1']);

test('without a benchmark organization it stops with a plain line', function () {
    [$code, $output] = runPagesBenchmark();

    expect($code)->toBe(1)
        ->and($output)->toContain('No benchmark organization found (owner bench-owner@bench.invalid). Seed it first with php artisan --env=benchmark db:seed --class=VolumeBenchmarkSeeder --no-interaction.')
        ->and($output)->not->toContain('Timed');
});

test('the benchmark pair is let through', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    app()->instance('env', 'benchmark');
    config(['database.connections.pgsql.database' => 'srw-crm-bench']);

    [$code, $output] = runPagesBenchmark('1');

    expect($code)->toBe(0)
        ->and($output)->toMatch(pagesBenchmarkRow('Contacts list', ['200', '\d+', '\d+', '[1-9]\d*', '\d+', '(yes|no)']));
});

test('a run against anything but the benchmark or test database is refused before any query', function (string $environment, string $database, string $queue, string $longRunning) {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    app()->instance('env', $environment);
    config([
        'database.connections.pgsql.database' => $database,
        'queue.default' => $queue,
        'queue.long_running_connection' => $longRunning,
    ]);
    $output = '';
    $code = null;

    $queries = queryCountOf(function () use (&$code, &$output): void {
        [$code, $output] = runPagesBenchmark();
    });

    expect($code)->toBe(1)
        ->and($output)->toContain(pagesBenchmarkRefusal($environment, $database, $queue, $longRunning))
        ->and($output)->not->toContain('Timed')
        ->and($queries)->toBe(0);
})->with([
    'local on dev' => ['local', 'srw-crm', 'sync', 'sync'],
    'benchmark env on dev database' => ['benchmark', 'srw-crm', 'sync', 'sync'],
    'testing env on dev database' => ['testing', 'srw-crm', 'sync', 'sync'],
    'testing env on the bench database' => ['testing', 'srw-crm-bench', 'sync', 'sync'],
    'redis queue' => ['benchmark', 'srw-crm-bench', 'redis', 'sync'],
    'redis long-running queue' => ['benchmark', 'srw-crm-bench', 'sync', 'redis-long'],
    'benchmark env on a bench dash lookalike' => ['benchmark', 'srw-crm-bench-old', 'sync', 'sync'],
]);

test('a cached configuration is refused before any query', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(20);
    app()->instance('env', 'benchmark');
    app()->instance('config_loaded_from_cache', true);
    config(['database.connections.pgsql.database' => 'srw-crm-bench']);
    $output = '';
    $code = null;

    $queries = queryCountOf(function () use (&$code, &$output): void {
        [$code, $output] = runPagesBenchmark();
    });

    expect($code)->toBe(1)
        ->and($output)->toContain('Refusing to time the pages')
        ->and($queries)->toBe(0);
});

test('a widget that cannot be rendered is a row and an error line, and the run goes on', function () {
    app(VolumeBenchmarkSeeder::class)->seedVolume(10);
    Livewire::partialMock()->shouldReceive('mount')->andThrow(new RuntimeException("boom\n   bad ".str_repeat('x', 200)));

    [$code, $output] = runPagesBenchmark('1');

    $widgets = count(app(Dashboard::class)->getWidgets()) + count(app(Reports::class)->getWidgets());

    expect($code)->toBe(0)
        ->and($output)->toMatch(pagesBenchmarkRow('KpiOverviewWidget', ['Dashboard', 'error', '-', '-', '-', '-']))
        ->and($output)->toMatch(pagesBenchmarkRow('SalesResultsWidget', ['Reports', 'error', '-', '-', '-', '-']))
        ->and($output)->toContain('Widget errors:')
        ->and($output)->toMatch('/^KpiOverviewWidget: boom bad x{100,}\.\.\.$/m')
        ->and($output)->toContain("Timed 18 pages and {$widgets} widgets, 1 runs each after one warm-up.");
});

test('the median is the lower median and the statement count and time come from the warm-up only', function () {
    $command = new BenchmarkPagesCommand;
    $measure = new ReflectionMethod($command, 'measure');
    $durations = [0, 20_000, 120_000, 70_000];
    $calls = 0;

    $measured = $measure->invoke($command, function () use (&$calls, $durations): int {
        $call = $calls++;
        DB::select('select 1');
        usleep($durations[$call]);

        return $call;
    }, 3);

    expect($measured['queries'])->toBe(1)
        ->and($measured['result'])->toBe(0)
        ->and($measured['medianMs'])->toBeBetween(68, 95)
        ->and($measured['maxMs'])->toBeBetween(118, 160)
        ->and($calls)->toBe(4)
        ->and(DB::logging())->toBeFalse();
});

test('a row is over 300 ms only above 300 ms', function (int $median, string $flag) {
    $command = new BenchmarkPagesCommand;

    expect((new ReflectionMethod($command, 'slowFlag'))->invoke($command, $median))->toBe($flag);
})->with([[299, 'no'], [300, 'no'], [301, 'yes']]);

test('a redirected connection stops the pages benchmark before any query', function (string $key, string|array $value) {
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
        [$code, $output] = runPagesBenchmark('1');
    });

    expect($code)->toBe(1)
        ->and($output)->toContain(pagesBenchmarkRefusal('benchmark', 'srw-crm-bench', 'sync', "sync, but the connection sets '{$key}', which can point it at another database: unset DB_URL and check config/database.php"))
        ->and($output)->not->toContain('s3cretpw')->not->toContain('other-db-probe')
        ->and($queries)->toBe(0);
})->with([
    'url' => ['url', 'pgsql://u:s3cretpw@127.0.0.1:1/other-db-probe'],
    'read' => ['read', ['host' => '127.0.0.1', 'port' => '1', 'database' => 'other-db-probe']],
    'write' => ['write', ['host' => '127.0.0.1', 'port' => '1', 'database' => 'other-db-probe']],
    'connect_via_database' => ['connect_via_database', 'other-db-probe'],
    'direct' => ['direct', ['host' => '127.0.0.1', 'port' => '1', 'database' => 'other-db-probe']],
]);
