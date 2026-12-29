<?php

namespace Tests;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\ParallelTesting;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    public const string TESTING_DATABASE = 'srw-crm-test';

    public const string NO_VITE_HOT_FILE = '/nonexistent/crm-tests/vite.hot';

    private const string SCHEMA_RESET_LOG = 'logs/parallel-schema-reset.log';

    /**
     * Creates the application and runs the safety guards right away, before the parallel callbacks and the
     * traits (`RefreshDatabase` would run `migrate:fresh` on whatever database is configured). It also clears the
     * trusted host patterns that Symfony keeps in a static, so a test that ran as production cannot refuse the next test's host. It also points the security log at memory (BUG-87). Every test connection is tagged with an
     * `application_name` naming the worker token and the process id, so a stray session can be traced to its run (BUG-102).
     */
    protected function refreshApplication(): void
    {
        SymfonyRequest::setTrustedHosts([]);

        parent::refreshApplication();

        config(['database.connections.pgsql.application_name' => self::connectionApplicationName(ParallelTesting::token(), (int) getmypid())]);

        $this->refuseRealMailOrQueue();
        $this->refuseNonTestingDatabase();
        $this->routeLogChannelsToMemory();
    }

    /**
     * Closes the stray sessions on the worker database before the traits (and so `RefreshDatabase`'s
     * `migrate:fresh`) run, so a process left over from an interrupted run cannot deadlock the schema drop (BUG-73).
     * When the first reset of a worker still hits a deadlock (`40P01`), the other sessions are written to
     * `storage/logs/parallel-schema-reset.log`, terminated again and the reset is retried once; a second failure is
     * recorded and rethrown unchanged (BUG-102).
     *
     * @return array<class-string, class-string>
     */
    protected function setUpTraits()
    {
        $this->closeStrayWorkerSessions();

        try {
            return parent::setUpTraits();
        } catch (QueryException $exception) {
            if (! $this->shouldRetryAfter($exception)) {
                throw $exception;
            }

            $this->recordSchemaResetDeadlock($exception, 1, storage_path(self::SCHEMA_RESET_LOG));
            $this->terminateOtherSessionsOnCurrentDatabase();

            try {
                return parent::setUpTraits();
            } catch (QueryException $second) {
                $this->recordSchemaResetDeadlock($second, 2, storage_path(self::SCHEMA_RESET_LOG));

                throw $second;
            }
        }
    }

    /**
     * The tag every test connection carries in `pg_stat_activity.application_name`: the parallel worker token and the
     * process id, or `serial` outside a parallel run (BUG-102).
     */
    private static function connectionApplicationName(string|false|null $token, int $pid): string
    {
        if (is_string($token) && $token !== '') {
            return 'crm-tests:w'.$token.':pid'.$pid;
        }

        return 'crm-tests:serial:pid'.$pid;
    }

    /**
     * Whether a failed schema reset is retried: only a deadlock (`40P01`) on the first reset of a worker database
     * (the same guard as the BUG-73 cleanup). Any other error is rethrown untouched (BUG-102).
     */
    private static function shouldRetrySchemaReset(string|int $sqlState, string $database, string|false|null $token, bool $migrated): bool
    {
        return $sqlState === '40P01' && self::shouldCloseStrayWorkerSessions($database, $token, $migrated);
    }

    private function shouldRetryAfter(QueryException $exception): bool
    {
        return self::shouldRetrySchemaReset(
            $exception->getCode(),
            (string) config('database.connections.pgsql.database'),
            ParallelTesting::token(),
            RefreshDatabaseState::$migrated,
        );
    }

    /**
     * Whether the sessions of other processes on the database must be closed before the schema reset: only for a
     * parallel worker database (`srw-crm-test_test_<n>`), and only while the reset is still to come. Never the base
     * testing database and never another database (BUG-73).
     */
    private static function shouldCloseStrayWorkerSessions(string $database, string|false|null $token, bool $migrated): bool
    {
        return ! $migrated
            && (bool) $token
            && preg_match('/^'.preg_quote(self::TESTING_DATABASE, '/').'_test_\d+\z/', $database) === 1;
    }

    /**
     * Terminates every other session on the current database, waiting up to 5 seconds for each one to exit so its
     * locks are gone before the schema drop. Returns how many sessions were targeted (BUG-73).
     */
    protected function terminateOtherSessionsOnCurrentDatabase(): int
    {
        return count(DB::select('select pg_terminate_backend(pid, 5000) from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid()'));
    }

    /**
     * Every other session on the current database with what is needed to trace it to a process (BUG-102).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function otherSessionsOnCurrentDatabase(): array
    {
        return array_map(
            fn (object $row): array => (array) $row,
            DB::select('select pid, application_name, client_addr::text as client_addr, client_port, backend_start, xact_start, state, wait_event_type, left(query, 200) as query from pg_stat_activity where datname = current_database() and pid <> pg_backend_pid() order by pid'),
        );
    }

    /**
     * Appends one JSON line to `$path` describing a failed schema reset and every other session on the database. It
     * never throws, so a failure to record cannot hide the real error (BUG-102).
     */
    protected function recordSchemaResetDeadlock(QueryException $exception, int $attempt, string $path): void
    {
        try {
            $line = json_encode([
                'at' => now('UTC')->toIso8601String(),
                'database' => config('database.connections.pgsql.database'),
                'token' => ParallelTesting::token(),
                'pid' => getmypid(),
                'application_name' => config('database.connections.pgsql.application_name'),
                'attempt' => $attempt,
                'error' => mb_substr(strtok($exception->getMessage(), "\n") ?: '', 0, 300),
                'sessions' => $this->otherSessionsOnCurrentDatabase(),
            ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

            if ($line !== false) {
                file_put_contents($path, $line.PHP_EOL, FILE_APPEND | LOCK_EX);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Runs the session cleanup for the first test of a parallel worker that uses `RefreshDatabase` (BUG-73).
     */
    private function closeStrayWorkerSessions(): void
    {
        if (! isset(class_uses_recursive(static::class)[RefreshDatabase::class])) {
            return;
        }

        $shouldClose = self::shouldCloseStrayWorkerSessions(
            (string) config('database.connections.pgsql.database'),
            ParallelTesting::token(),
            RefreshDatabaseState::$migrated,
        );

        if ($shouldClose) {
            $this->terminateOtherSessionsOnCurrentDatabase();
        }
    }

    /**
     * Stops the test run when it could reach a real mailer or a real queue (a cached config, an exported
     * MAIL_MAILER / QUEUE_CONNECTION, or a Resend key that leaked in from the `.env` file).
     *
     * @throws RuntimeException
     */
    private function refuseRealMailOrQueue(): void
    {
        $unsafe = $this->app->configurationIsCached()
            || config('mail.default') !== 'array'
            || filled(config('services.resend.key'))
            || filled(config('resend.api_key'))
            || filled(config('mail.mailers.smtp.password'))
            || filled(config('mail.secondary.mailer'))
            || filled(config('mail.mailers.secondary.password'))
            || config('queue.default') !== 'sync'
            || config('queue.long_running_connection') !== 'sync';

        if ($unsafe) {
            throw new RuntimeException('Refusing to run the tests: they could reach a real mailer or queue. Run php artisan config:clear and check phpunit.xml.');
        }
    }

    /**
     * Stops the test run unless the default connection is pgsql on the testing database (or a parallel worker
     * copy of it), so `migrate:fresh` can never reach the dev database. A URL, a read/write split,
     * `connect_via_database` or a `direct` endpoint is refused because Laravel would use it instead of the checked
     * name (BUG-145).
     *
     * @throws RuntimeException
     */
    private function refuseNonTestingDatabase(): void
    {
        $connection = config('database.connections.pgsql');

        $redirections = array_filter([
            'url' => (bool) ($connection['url'] ?? null),
            'read' => isset($connection['read']),
            'write' => isset($connection['write']),
            'connect_via_database' => isset($connection['connect_via_database']),
            'direct' => isset($connection['direct']),
        ]);

        if ($redirections !== []) {
            throw new RuntimeException(sprintf(
                "Refusing to run the tests: the pgsql connection sets '%s', which can point the tests at another database than '%s'. Unset DB_URL, run php artisan config:clear and check .env.testing and config/database.php.",
                array_key_first($redirections),
                self::TESTING_DATABASE,
            ));
        }

        $database = (string) config('database.connections.pgsql.database');

        $unsafe = config('database.default') !== 'pgsql'
            || preg_match('/^'.preg_quote(self::TESTING_DATABASE, '/').'(_test_\d+)?\z/', $database) !== 1;

        if ($unsafe) {
            throw new RuntimeException(sprintf(
                "Refusing to run the tests: the database '%s' is not the testing database '%s'. Run php artisan config:clear and check .env.testing and phpunit.xml.",
                config('database.default').'/'.$database,
                self::TESTING_DATABASE,
            ));
        }
    }

    /**
     * Points the security and mail logs at an in-memory handler so no test writes to the developer's storage/logs
     * (BUG-87); a test that needs a real daily file sets its own temp path.
     */
    private function routeLogChannelsToMemory(): void
    {
        foreach (['security', 'mail'] as $channel) {
            config(['logging.channels.'.$channel => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);

            Log::forgetChannel($channel);
        }
    }

    /**
     * Disables Vite for the test and makes the fake report "dev server not running" whatever `public/hot` holds.
     * The framework fake ignores `useHotFile()`, so without this `Vite::isRunningHot()` reads the developer's
     * real `public/hot` while `composer run dev` runs and the dev origin leaks into the CSP header (BUG-98).
     */
    protected function withoutVite(): static
    {
        parent::withoutVite();

        $path = self::NO_VITE_HOT_FILE;

        (fn () => $this->hotFile = $path)->call($this->app->make(Vite::class));

        return $this;
    }
}
