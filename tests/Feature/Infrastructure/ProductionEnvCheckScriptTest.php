<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

const ENV_CHECK_COMMITTED_KEY = 'base64:Y29tbWl0dGVkLWtleS1jb21taXR0ZWQta2V5LTAwMDA=';
const ENV_CHECK_COMMITTED_PASSWORD = 'committed-db-password';

/**
 * @return array<int, string>
 */
function envCheckCreatedDirs(?string $add = null): array
{
    static $dirs = [];

    if ($add !== null) {
        $dirs[] = $add;
    }

    return $dirs;
}

/**
 * @return array<string, string>
 */
function envCheckSafeValues(): array
{
    return [
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_KEY' => 'base64:cHJvZHVjdGlvbi1rZXktcHJvZHVjdGlvbi1rZXktMDA=',
        'APP_URL' => 'https://crm.example.com',
        'DB_PASSWORD' => 'prod-db-password-2026',
        'SESSION_SECURE_COOKIE' => 'true',
        'SESSION_ENCRYPT' => 'true',
        'LOG_LEVEL' => 'warning',
        'LOG_STACK' => 'daily',
        'RESEND_WEBHOOK_SECRET' => 'whsec_prodsecret2026',
        'REDIS_PASSWORD' => 'prod-redis-password',
        'MAIL_MAILER' => 'smtp',
        'MAIL_HOST' => 'smtp.relay.example.net',
        'MAIL_PORT' => '587',
        'MAIL_REQUIRE_TLS' => 'true',
        'MAIL_USERNAME' => 'relay-user',
        'MAIL_PASSWORD' => 'relay-smtp-secret-2026',
        'MAIL_FROM_ADDRESS' => 'no-reply@iterpipe.com',
        'MAIL_DAILY_BUDGET' => '80',
        'MAIL_SECONDARY_MAILER' => 'secondary',
        'MAIL_SECONDARY_HOST' => 'smtp.second.example.net',
        'MAIL_SECONDARY_PORT' => '587',
        'MAIL_SECONDARY_REQUIRE_TLS' => 'true',
        'MAIL_SECONDARY_USERNAME' => 'second-user',
        'MAIL_SECONDARY_PASSWORD' => 'second-smtp-secret-2026',
        'MAIL_SECONDARY_DAILY_BUDGET' => '90',
        'MAIL_FOOTER_NAME' => '"Example Studio SARL"',
        'MAIL_FOOTER_ADDRESS' => '"12 Rue de Marseille, 1000 Tunis, Tunisia"',
        'MAIL_FOOTER_PHONE' => '"+216 70 000 000"',
        'MAIL_FOOTER_EMAIL' => 'contact@iterpipe.test',
        'MAIL_FOOTER_ABUSE_NAME' => '"Olga Owner"',
        'MAIL_FOOTER_ABUSE_CONTACT' => 'abuse@iterpipe.test',
    ];
}

/**
 * @param  array<string, string|null>  $changes  a null value removes the line
 * @param  array<int, string>  $extraLines  appended after the key lines, verbatim
 */
function envCheckDirectory(array $changes = [], array $extraLines = [], int $mode = 0600, bool $withExample = true): string
{
    $dir = sys_get_temp_dir().'/env-check-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    envCheckCreatedDirs($dir);

    $lines = [];
    foreach (array_merge(envCheckSafeValues(), $changes) as $key => $value) {
        if ($value !== null) {
            $lines[] = $key.'='.$value;
        }
    }

    file_put_contents($dir.'/.env', implode("\n", array_merge($lines, $extraLines))."\n");
    chmod($dir.'/.env', $mode);

    if ($withExample) {
        file_put_contents($dir.'/.env.example', 'APP_KEY='.ENV_CHECK_COMMITTED_KEY."\nDB_PASSWORD=".ENV_CHECK_COMMITTED_PASSWORD."\n");
    }

    return $dir;
}

/**
 * @return array{code: int, lines: array<int, string>, output: string}
 */
function envCheckRun(string $dir): array
{
    $result = Process::run(['bash', base_path('check-production-env.sh'), $dir]);
    $output = $result->output();

    return [
        'code' => $result->exitCode(),
        'lines' => explode("\n", trim($output)),
        'output' => $output,
    ];
}

function envCheckGit(string $dir, string ...$arguments): void
{
    Process::path($dir)->run(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', ...$arguments])->throw();
}

afterEach(function () {
    foreach (envCheckCreatedDirs() as $dir) {
        File::deleteDirectory($dir);
    }
});

const ENV_CHECK_LINES = [
    'debug' => 'FAIL  APP_DEBUG is on: error pages show stack traces and environment values. Set APP_DEBUG=false.',
    'key_empty' => 'FAIL  APP_KEY is empty. Run: php artisan key:generate',
    'key_committed' => 'FAIL  APP_KEY is a key committed in .env.example (public repository). Generate a new one with php artisan key:generate and do not keep the old one in APP_PREVIOUS_KEYS.',
    'previous_committed' => 'FAIL  APP_PREVIOUS_KEYS contains a key committed in .env.example (public repository). Remove it.',
    'password_committed' => 'FAIL  DB_PASSWORD is the password committed in .env.example (public repository). Change the database password.',
    'password_empty' => 'WARN  DB_PASSWORD is empty: make sure the database only accepts local connections.',
    'secure_cookie' => 'FAIL  SESSION_SECURE_COOKIE is not true: the session cookie is also sent over plain http. Set SESSION_SECURE_COOKIE=true.',
    'encrypt' => 'WARN  SESSION_ENCRYPT is not true: session data is stored unencrypted. Set SESSION_ENCRYPT=true (everyone is logged out once).',
    'log_level' => 'WARN  LOG_LEVEL is debug: logs grow fast and can hold request details. Set LOG_LEVEL=warning.',
    'log_single' => 'WARN  The log file is never rotated (single channel). Set LOG_STACK=daily.',
    'webhook' => 'FAIL  POST /resend/webhook accepts unsigned requests: set RESEND_WEBHOOK_SECRET (Resend dashboard), or RESEND_ROUTES=false while no webhook is used.',
    'git_history_prefix' => 'WARN  Could not read the git history of .env.example (git: ',
    'git_history_suffix' => '): keys committed earlier are not checked.',
    'proxies_star' => 'FAIL  TRUSTED_PROXIES contains "*", which the application ignores: list the addresses or ranges of your proxies, or remove the line when nginx runs on the same server.',
    'proxies_double_star' => 'FAIL  TRUSTED_PROXIES contains "**", which the application ignores: list the addresses or ranges of your proxies, or remove the line when nginx runs on the same server.',
    'proxies_remote_addr' => 'FAIL  TRUSTED_PROXIES contains "REMOTE_ADDR", which the application ignores: list the addresses or ranges of your proxies, or remove the line when nginx runs on the same server.',
    'queue_sync' => 'FAIL  QUEUE_CONNECTION is sync: mails, imports and exports then run inside the web request and time out, and mail links follow the address the visitor typed. Set QUEUE_CONNECTION=redis.',
    'long_queue_sync' => 'FAIL  QUEUE_LONG_RUNNING_CONNECTION is sync: imports and exports then run inside the web request and time out. Set QUEUE_LONG_RUNNING_CONNECTION=redis-long.',
    'redis' => 'WARN  REDIS_PASSWORD is empty: make sure Redis only listens on localhost or a private network.',
    'mail_none_prefix' => 'FAIL  MAIL_MAILER is "',
    'mail_none_suffix' => '": no mail leaves the server (password resets, invitations, alerts). Set MAIL_MAILER=smtp with your sending service, or its API mailer (resend, postmark, ses).',
    'mail_url' => 'FAIL  MAIL_URL is set: it overrides MAIL_HOST, MAIL_PORT and the credentials and cannot be checked. Remove it and set MAIL_HOST, MAIL_PORT, MAIL_USERNAME and MAIL_PASSWORD.',
    'mail_host_prefix' => 'FAIL  MAIL_HOST is "',
    'mail_host_suffix' => '", a local address: mail would go to a local catcher such as Mailpit, not to your sending service. Set the SMTP host of your sending service.',
    'mail_credentials' => 'FAIL  MAIL_USERNAME or MAIL_PASSWORD is empty: the sending service refuses unauthenticated mail. Set both from your sending service.',
    'mail_tls_prefix' => 'FAIL  MAIL_PORT is "',
    'mail_tls_suffix' => '" without TLS: mail and the SMTP password would cross the network unencrypted. Use port 465, or port 587 with MAIL_REQUIRE_TLS=true.',
    'mail_key_prefix' => 'FAIL  MAIL_MAILER is ',
    'mail_key_middle' => ' but ',
    'mail_key_suffix' => ' is empty: no mail can be sent. Set it from your sending service.',
    'mail_unsupported_prefix' => 'FAIL  MAIL_MAILER is "',
    'mail_unsupported_suffix' => '", which this check does not support: use smtp with your sending service, or its API mailer (resend, postmark, ses).',
    'mail_from' => 'FAIL  MAIL_FROM_ADDRESS is empty or the example address: mail would be refused or land in spam. Set the sender address of your domain, e.g. no-reply@iterpipe.com.',
    'mail_daily_prefix' => 'FAIL  MAIL_DAILY_BUDGET is "',
    'mail_daily_suffix' => '", not a positive whole number: task mail and invitations could use up the sending service\'s quota and stop password resets. Set it below the service\'s daily quota, e.g. MAIL_DAILY_BUDGET=80 for 100 mails a day.',
    'mail_hourly_prefix' => 'FAIL  MAIL_HOURLY_BUDGET is "',
    'antivirus_off_suffix' => ': Send email attachments, organization logos and import files would be accepted without a virus scan. Remove the line or set ANTIVIRUS_ENABLED=true, and install ClamAV with setup-antivirus.sh.',
    'antivirus_allow' => 'WARN  ANTIVIRUS_WHEN_UNAVAILABLE is allow: while ClamAV is down, Send email attachments, organization logos and import files are accepted without a virus scan (logged as contact_mail.attachment_not_scanned and file_upload.not_scanned). Remove the line to refuse them instead.',
    'mail_hourly_suffix' => '", not a whole number: the app reads it as no hourly budget. Set a whole number below the sending service\'s hourly quota, or 0 when it has none.',
    'second_empty' => 'WARN  MAIL_SECONDARY_MAILER is empty: quote emails and emails to contacts use the main sending service and its budget, the same as password resets. Set up a second sending service (see .env.example).',
    'second_same_prefix' => 'FAIL  MAIL_SECONDARY_MAILER is "',
    'second_same_suffix' => '", the same as MAIL_MAILER: the app then uses one sender and one budget. Use secondary with the MAIL_SECONDARY_ settings, or another API mailer (resend, postmark, ses).',
    'second_account' => 'FAIL  MAIL_SECONDARY_HOST and MAIL_SECONDARY_USERNAME are the same as the main sender: both budgets would draw on one account. Use a second sending service.',
    'second_unsupported_prefix' => 'FAIL  MAIL_SECONDARY_MAILER is "',
    'second_unsupported_suffix' => '", which this check does not support: use secondary with the MAIL_SECONDARY_ settings, or an API mailer (resend, postmark, ses).',
    'second_daily_prefix' => 'FAIL  MAIL_SECONDARY_DAILY_BUDGET is "',
    'second_daily_suffix' => '", not a positive whole number: quote emails and emails to contacts could pass the second sending service\'s quota and be lost. Set it below that service\'s daily quota, e.g. MAIL_SECONDARY_DAILY_BUDGET=90 for 100 mails a day.',
];

function envCheckSecondLine(string $kind, string $value, ?string $key = null): string
{
    return match ($kind) {
        'same' => ENV_CHECK_LINES['second_same_prefix'].$value.ENV_CHECK_LINES['second_same_suffix'],
        'unsupported' => ENV_CHECK_LINES['second_unsupported_prefix'].$value.ENV_CHECK_LINES['second_unsupported_suffix'],
        'daily' => ENV_CHECK_LINES['second_daily_prefix'].$value.ENV_CHECK_LINES['second_daily_suffix'],
        'host' => 'FAIL  MAIL_SECONDARY_HOST is "'.$value.'", a local address: mail would go to a local catcher such as Mailpit, not to your sending service. Set the SMTP host of your sending service.',
        'credentials' => 'FAIL  MAIL_SECONDARY_USERNAME or MAIL_SECONDARY_PASSWORD is empty: the sending service refuses unauthenticated mail. Set both from your sending service.',
        'tls' => 'FAIL  MAIL_SECONDARY_PORT is "'.$value.'" without TLS: mail and the SMTP password would cross the network unencrypted. Use port 465, or port 587 with MAIL_SECONDARY_REQUIRE_TLS=true.',
        'key' => 'FAIL  MAIL_SECONDARY_MAILER is '.$value.' but '.$key.' is empty: no mail can be sent. Set it from your sending service.',
        'budget' => 'FAIL  '.$key.' is "'.$value.'", not a whole number: the app reads it as no '.strtolower(explode('_', $key)[count(explode('_', $key)) - 2]).' budget. Set a whole number below the sending service\'s '.strtolower(explode('_', $key)[count(explode('_', $key)) - 2]).' quota, or 0 when it has none.',
    };
}

function envCheckAntivirusOffLine(string $shown): string
{
    return 'FAIL  ANTIVIRUS_ENABLED is "'.$shown.'"'.ENV_CHECK_LINES['antivirus_off_suffix'];
}

function envCheckBudgetLine(string $window, string $value): string
{
    return ENV_CHECK_LINES["mail_{$window}_prefix"].$value.ENV_CHECK_LINES["mail_{$window}_suffix"];
}

function envCheckMailLine(string $kind, string $value, ?string $key = null): string
{
    return match ($kind) {
        'none' => ENV_CHECK_LINES['mail_none_prefix'].$value.ENV_CHECK_LINES['mail_none_suffix'],
        'host' => ENV_CHECK_LINES['mail_host_prefix'].$value.ENV_CHECK_LINES['mail_host_suffix'],
        'tls' => ENV_CHECK_LINES['mail_tls_prefix'].$value.ENV_CHECK_LINES['mail_tls_suffix'],
        'key' => ENV_CHECK_LINES['mail_key_prefix'].$value.ENV_CHECK_LINES['mail_key_middle'].$key.ENV_CHECK_LINES['mail_key_suffix'],
        'unsupported' => ENV_CHECK_LINES['mail_unsupported_prefix'].$value.ENV_CHECK_LINES['mail_unsupported_suffix'],
    };
}

test('a safe production env passes with exactly two lines', function () {
    $dir = envCheckDirectory();

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toBe(["Checking {$dir}/.env", 'Production env check: no problems found.']);
});

test('a missing env file exits with 2', function () {
    $dir = sys_get_temp_dir().'/env-check-'.Str::random(8);
    File::ensureDirectoryExists($dir);
    envCheckCreatedDirs($dir);

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(2)
        ->and($result['output'])->toContain("FAIL  No .env file in {$dir}.");
});

test('the directory defaults to the current directory', function () {
    $dir = envCheckDirectory(['APP_DEBUG' => 'true']);

    $result = Process::path($dir)->run(['bash', base_path('check-production-env.sh')]);

    expect($result->exitCode())->toBe(1)
        ->and($result->output())->toContain('Checking ./.env')
        ->and($result->output())->toContain(ENV_CHECK_LINES['debug']);
});

dataset('env check single failures', [
    'APP_ENV=local' => [['APP_ENV' => 'local'], 'FAIL  APP_ENV is "local", not "production": local mode opens the Horizon dashboard to everyone and relaxes the password rules.'],
    'APP_DEBUG=true' => [['APP_DEBUG' => 'true'], ENV_CHECK_LINES['debug']],
    'APP_DEBUG=on' => [['APP_DEBUG' => 'on'], ENV_CHECK_LINES['debug']],
    'APP_DEBUG=(true)' => [['APP_DEBUG' => '(true)'], ENV_CHECK_LINES['debug']],
    'APP_DEBUG quoted with comment' => [['APP_DEBUG' => '"1" # quoted'], ENV_CHECK_LINES['debug']],
    'APP_KEY empty' => [['APP_KEY' => ''], ENV_CHECK_LINES['key_empty']],
    'APP_KEY removed' => [['APP_KEY' => null], ENV_CHECK_LINES['key_empty']],
    'APP_KEY committed' => [['APP_KEY' => ENV_CHECK_COMMITTED_KEY], ENV_CHECK_LINES['key_committed']],
    'APP_PREVIOUS_KEYS committed' => [['APP_PREVIOUS_KEYS' => 'base64:b3RoZXI=, '.ENV_CHECK_COMMITTED_KEY], ENV_CHECK_LINES['previous_committed']],
    'DB_PASSWORD committed' => [['DB_PASSWORD' => ENV_CHECK_COMMITTED_PASSWORD], ENV_CHECK_LINES['password_committed']],
    'APP_URL http' => [['APP_URL' => 'http://crm.example.com'], 'FAIL  APP_URL does not start with https:// ("http://crm.example.com"): cookies and signed download links need the public https address.'],
    'SESSION_SECURE_COOKIE removed' => [['SESSION_SECURE_COOKIE' => null], ENV_CHECK_LINES['secure_cookie']],
    'SESSION_SECURE_COOKIE=false' => [['SESSION_SECURE_COOKIE' => 'false'], ENV_CHECK_LINES['secure_cookie']],
    'RESEND_WEBHOOK_SECRET removed' => [['RESEND_WEBHOOK_SECRET' => null], ENV_CHECK_LINES['webhook']],
    'RESEND_WEBHOOK_SECRET empty' => [['RESEND_WEBHOOK_SECRET' => ''], ENV_CHECK_LINES['webhook']],
    'RESEND_ROUTES=true explicit' => [['RESEND_ROUTES' => 'true', 'RESEND_WEBHOOK_SECRET' => null], ENV_CHECK_LINES['webhook']],
    'QUEUE_CONNECTION=sync' => [['QUEUE_CONNECTION' => 'sync'], ENV_CHECK_LINES['queue_sync']],
    'QUEUE_CONNECTION=SYNC' => [['QUEUE_CONNECTION' => 'SYNC'], ENV_CHECK_LINES['queue_sync']],
    'QUEUE_LONG_RUNNING_CONNECTION=sync' => [['QUEUE_LONG_RUNNING_CONNECTION' => 'sync'], ENV_CHECK_LINES['long_queue_sync']],
    'TRUSTED_PROXIES=*' => [['TRUSTED_PROXIES' => '*'], ENV_CHECK_LINES['proxies_star']],
    'TRUSTED_PROXIES list with **' => [['TRUSTED_PROXIES' => '"10.0.0.5, **"'], ENV_CHECK_LINES['proxies_double_star']],
    'TRUSTED_PROXIES first bad item only' => [['TRUSTED_PROXIES' => '10.0.0.5,REMOTE_ADDR,*'], ENV_CHECK_LINES['proxies_remote_addr']],
    'MAIL_MAILER removed' => [['MAIL_MAILER' => null], envCheckMailLine('none', 'log')],
    'MAIL_MAILER=log' => [['MAIL_MAILER' => 'log'], envCheckMailLine('none', 'log')],
    'MAIL_MAILER=ARRAY' => [['MAIL_MAILER' => 'ARRAY'], envCheckMailLine('none', 'array')],
    'MAIL_MAILER empty' => [['MAIL_MAILER' => ''], envCheckMailLine('none', '')],
    'MAIL_URL set' => [['MAIL_URL' => 'smtp://u:p@smtp.relay.example.net:587'], ENV_CHECK_LINES['mail_url']],
    'MAIL_HOST=127.0.0.1' => [['MAIL_HOST' => '127.0.0.1'], envCheckMailLine('host', '127.0.0.1')],
    'MAIL_HOST removed' => [['MAIL_HOST' => null], envCheckMailLine('host', '127.0.0.1')],
    'MAIL_HOST=localhost' => [['MAIL_HOST' => 'localhost'], envCheckMailLine('host', 'localhost')],
    'MAIL_HOST=mailpit' => [['MAIL_HOST' => 'mailpit'], envCheckMailLine('host', 'mailpit')],
    'MAIL_PASSWORD=null' => [['MAIL_PASSWORD' => 'null'], ENV_CHECK_LINES['mail_credentials']],
    'MAIL_USERNAME removed' => [['MAIL_USERNAME' => null], ENV_CHECK_LINES['mail_credentials']],
    'MAIL_USERNAME and MAIL_PASSWORD empty' => [['MAIL_USERNAME' => '', 'MAIL_PASSWORD' => ''], ENV_CHECK_LINES['mail_credentials']],
    'MAIL_REQUIRE_TLS=false' => [['MAIL_REQUIRE_TLS' => 'false'], envCheckMailLine('tls', '587')],
    'MAIL_REQUIRE_TLS=enabled' => [['MAIL_REQUIRE_TLS' => 'enabled'], envCheckMailLine('tls', '587')],
    'MAIL_REQUIRE_TLS=2' => [['MAIL_REQUIRE_TLS' => '2'], envCheckMailLine('tls', '587')],
    'MAIL_REQUIRE_TLS empty' => [['MAIL_REQUIRE_TLS' => ''], envCheckMailLine('tls', '587')],
    'MAIL_REQUIRE_TLS removed on port 2525' => [['MAIL_REQUIRE_TLS' => null, 'MAIL_PORT' => '2525'], envCheckMailLine('tls', '2525')],
    'MAIL_MAILER=resend without key' => [['MAIL_MAILER' => 'resend', 'RESEND_API_KEY' => ''], envCheckMailLine('key', 'resend', 'RESEND_API_KEY')],
    'MAIL_MAILER=postmark without key' => [['MAIL_MAILER' => 'postmark'], envCheckMailLine('key', 'postmark', 'POSTMARK_API_KEY')],
    'MAIL_MAILER=ses without secret' => [['MAIL_MAILER' => 'ses', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE'], envCheckMailLine('key', 'ses', 'AWS_ACCESS_KEY_ID or AWS_SECRET_ACCESS_KEY')],
    'MAIL_MAILER=sendmail' => [['MAIL_MAILER' => 'sendmail'], envCheckMailLine('unsupported', 'sendmail')],
    'MAIL_MAILER=failover' => [['MAIL_MAILER' => 'failover'], envCheckMailLine('unsupported', 'failover')],
    'MAIL_FROM_ADDRESS removed' => [['MAIL_FROM_ADDRESS' => null], ENV_CHECK_LINES['mail_from']],
    'MAIL_FROM_ADDRESS example in other case' => [['MAIL_FROM_ADDRESS' => 'Hello@Example.com'], ENV_CHECK_LINES['mail_from']],
    'MAIL_FROM_ADDRESS empty' => [['MAIL_FROM_ADDRESS' => ''], ENV_CHECK_LINES['mail_from']],
    'MAIL_DAILY_BUDGET removed' => [['MAIL_DAILY_BUDGET' => null], envCheckBudgetLine('daily', '')],
    'MAIL_DAILY_BUDGET=0' => [['MAIL_DAILY_BUDGET' => '0'], envCheckBudgetLine('daily', '0')],
    'MAIL_DAILY_BUDGET=00' => [['MAIL_DAILY_BUDGET' => '00'], envCheckBudgetLine('daily', '00')],
    'MAIL_DAILY_BUDGET=null' => [['MAIL_DAILY_BUDGET' => 'null'], envCheckBudgetLine('daily', 'null')],
    'MAIL_DAILY_BUDGET=-5' => [['MAIL_DAILY_BUDGET' => '-5'], envCheckBudgetLine('daily', '-5')],
    'MAIL_DAILY_BUDGET=1.5' => [['MAIL_DAILY_BUDGET' => '1.5'], envCheckBudgetLine('daily', '1.5')],
    'MAIL_DAILY_BUDGET=abc' => [['MAIL_DAILY_BUDGET' => 'abc'], envCheckBudgetLine('daily', 'abc')],
    'MAIL_HOURLY_BUDGET=abc' => [['MAIL_HOURLY_BUDGET' => 'abc'], envCheckBudgetLine('hourly', 'abc')],
    'MAIL_HOURLY_BUDGET=-1' => [['MAIL_HOURLY_BUDGET' => '-1'], envCheckBudgetLine('hourly', '-1')],
    'MAIL_HOURLY_BUDGET=1.5' => [['MAIL_HOURLY_BUDGET' => '1.5'], envCheckBudgetLine('hourly', '1.5')],
    'MAIL_MONTHLY_BUDGET=abc' => [['MAIL_MONTHLY_BUDGET' => 'abc'], envCheckSecondLine('budget', 'abc', 'MAIL_MONTHLY_BUDGET')],
    'MAIL_MONTHLY_BUDGET=-1' => [['MAIL_MONTHLY_BUDGET' => '-1'], envCheckSecondLine('budget', '-1', 'MAIL_MONTHLY_BUDGET')],
    'MAIL_SECONDARY_MAILER same as MAIL_MAILER' => [['MAIL_SECONDARY_MAILER' => 'smtp'], envCheckSecondLine('same', 'smtp')],
    'MAIL_SECONDARY_MAILER same as an API MAIL_MAILER' => [['MAIL_MAILER' => 'resend', 'RESEND_API_KEY' => 're_live_relaykey_2026', 'MAIL_SECONDARY_MAILER' => 'resend'], envCheckSecondLine('same', 'resend')],
    'MAIL_SECONDARY_HOST=127.0.0.1' => [['MAIL_SECONDARY_HOST' => '127.0.0.1'], envCheckSecondLine('host', '127.0.0.1')],
    'MAIL_SECONDARY_HOST removed' => [['MAIL_SECONDARY_HOST' => null], envCheckSecondLine('host', '127.0.0.1')],
    'MAIL_SECONDARY_HOST=mailpit' => [['MAIL_SECONDARY_HOST' => 'mailpit'], envCheckSecondLine('host', 'mailpit')],
    'MAIL_SECONDARY_PASSWORD=null' => [['MAIL_SECONDARY_PASSWORD' => 'null'], envCheckSecondLine('credentials', '')],
    'MAIL_SECONDARY_USERNAME removed' => [['MAIL_SECONDARY_USERNAME' => null], envCheckSecondLine('credentials', '')],
    'MAIL_SECONDARY_REQUIRE_TLS=false' => [['MAIL_SECONDARY_REQUIRE_TLS' => 'false'], envCheckSecondLine('tls', '587')],
    'MAIL_SECONDARY_REQUIRE_TLS removed on port 2525' => [['MAIL_SECONDARY_REQUIRE_TLS' => null, 'MAIL_SECONDARY_PORT' => '2525'], envCheckSecondLine('tls', '2525')],
    'the main host and username used for the second sender' => [['MAIL_SECONDARY_HOST' => 'SMTP.Relay.Example.net', 'MAIL_SECONDARY_USERNAME' => 'relay-user'], ENV_CHECK_LINES['second_account']],
    'MAIL_SECONDARY_MAILER=resend without key' => [['MAIL_SECONDARY_MAILER' => 'resend'], envCheckSecondLine('key', 'resend', 'RESEND_API_KEY')],
    'MAIL_SECONDARY_MAILER=postmark without key' => [['MAIL_SECONDARY_MAILER' => 'postmark'], envCheckSecondLine('key', 'postmark', 'POSTMARK_API_KEY')],
    'MAIL_SECONDARY_MAILER=ses without secret' => [['MAIL_SECONDARY_MAILER' => 'ses', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE'], envCheckSecondLine('key', 'ses', 'AWS_ACCESS_KEY_ID or AWS_SECRET_ACCESS_KEY')],
    'MAIL_SECONDARY_MAILER=Resend (names are case-sensitive)' => [['MAIL_SECONDARY_MAILER' => 'Resend', 'RESEND_API_KEY' => 're_live_relaykey_2026'], envCheckSecondLine('unsupported', 'Resend')],
    'MAIL_SECONDARY_MAILER=failover' => [['MAIL_SECONDARY_MAILER' => 'failover'], envCheckSecondLine('unsupported', 'failover')],
    'MAIL_SECONDARY_MAILER=roundrobin' => [['MAIL_SECONDARY_MAILER' => 'roundrobin'], envCheckSecondLine('unsupported', 'roundrobin')],
    'MAIL_SECONDARY_MAILER=log' => [['MAIL_SECONDARY_MAILER' => 'log'], envCheckSecondLine('unsupported', 'log')],
    'MAIL_SECONDARY_DAILY_BUDGET removed' => [['MAIL_SECONDARY_DAILY_BUDGET' => null], envCheckSecondLine('daily', '')],
    'MAIL_SECONDARY_DAILY_BUDGET=0' => [['MAIL_SECONDARY_DAILY_BUDGET' => '0'], envCheckSecondLine('daily', '0')],
    'MAIL_SECONDARY_DAILY_BUDGET=abc' => [['MAIL_SECONDARY_DAILY_BUDGET' => 'abc'], envCheckSecondLine('daily', 'abc')],
    'MAIL_SECONDARY_DAILY_BUDGET=1.5' => [['MAIL_SECONDARY_DAILY_BUDGET' => '1.5'], envCheckSecondLine('daily', '1.5')],
    'MAIL_SECONDARY_HOURLY_BUDGET=abc' => [['MAIL_SECONDARY_HOURLY_BUDGET' => 'abc'], envCheckSecondLine('budget', 'abc', 'MAIL_SECONDARY_HOURLY_BUDGET')],
    'MAIL_SECONDARY_MONTHLY_BUDGET=2.5' => [['MAIL_SECONDARY_MONTHLY_BUDGET' => '2.5'], envCheckSecondLine('budget', '2.5', 'MAIL_SECONDARY_MONTHLY_BUDGET')],
    'ANTIVIRUS_ENABLED=false' => [['ANTIVIRUS_ENABLED' => 'false'], envCheckAntivirusOffLine('false')],
    'ANTIVIRUS_ENABLED=0' => [['ANTIVIRUS_ENABLED' => '0'], envCheckAntivirusOffLine('0')],
    'ANTIVIRUS_ENABLED=1' => [['ANTIVIRUS_ENABLED' => '1'], envCheckAntivirusOffLine('1')],
    'ANTIVIRUS_ENABLED=yes' => [['ANTIVIRUS_ENABLED' => 'yes'], envCheckAntivirusOffLine('yes')],
    'ANTIVIRUS_ENABLED=(false)' => [['ANTIVIRUS_ENABLED' => '(false)'], envCheckAntivirusOffLine('(false)')],
    'ANTIVIRUS_ENABLED=null' => [['ANTIVIRUS_ENABLED' => 'null'], envCheckAntivirusOffLine('null')],
    'ANTIVIRUS_ENABLED=(empty)' => [['ANTIVIRUS_ENABLED' => '(empty)'], envCheckAntivirusOffLine('(empty)')],
    'ANTIVIRUS_ENABLED empty' => [['ANTIVIRUS_ENABLED' => ''], envCheckAntivirusOffLine('')],
]);

it('reports exactly one failure', function (array $changes, string $line) {
    $result = envCheckRun(envCheckDirectory($changes));

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain($line)
        ->and(end($result['lines']))->toBe('Production env check: 1 failure(s), 0 warning(s).');
})->with('env check single failures');

test('queue, proxy, mail and antivirus settings that are fine give no line', function (array $changes) {
    $dir = envCheckDirectory($changes);

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toBe(["Checking {$dir}/.env", 'Production env check: no problems found.']);
})->with([
    'redis queue' => [['QUEUE_CONNECTION' => 'redis']],
    'MAIL_DAILY_BUDGET=080' => [['MAIL_DAILY_BUDGET' => '080']],
    'MAIL_HOURLY_BUDGET=0' => [['MAIL_HOURLY_BUDGET' => '0']],
    'MAIL_HOURLY_BUDGET=20' => [['MAIL_HOURLY_BUDGET' => '20']],
    'MAIL_HOURLY_BUDGET empty' => [['MAIL_HOURLY_BUDGET' => '']],
    'MAIL_HOURLY_BUDGET=null' => [['MAIL_HOURLY_BUDGET' => 'null']],
    'redis-long queue' => [['QUEUE_LONG_RUNNING_CONNECTION' => 'redis-long']],
    'empty proxy list' => [['TRUSTED_PROXIES' => '']],
    'address and range list' => [['TRUSTED_PROXIES' => '10.0.0.0/8,::1']],
    'MAIL_REQUIRE_TLS=1' => [['MAIL_REQUIRE_TLS' => '1']],
    'MAIL_REQUIRE_TLS=yes' => [['MAIL_REQUIRE_TLS' => 'yes']],
    'MAIL_REQUIRE_TLS=ON' => [['MAIL_REQUIRE_TLS' => 'ON']],
    'MAIL_REQUIRE_TLS=(true)' => [['MAIL_REQUIRE_TLS' => '(true)']],
    'MAIL_REQUIRE_TLS=TRUE' => [['MAIL_REQUIRE_TLS' => 'TRUE']],
    'smtp on port 465 without require tls' => [['MAIL_PORT' => '465', 'MAIL_REQUIRE_TLS' => null]],
    'smtps scheme' => [['MAIL_SCHEME' => 'smtps', 'MAIL_PORT' => '2465', 'MAIL_REQUIRE_TLS' => null]],
    'resend with a key' => [['MAIL_MAILER' => 'resend', 'RESEND_API_KEY' => 're_live_relaykey_2026']],
    'postmark with a key' => [['MAIL_MAILER' => 'postmark', 'POSTMARK_API_KEY' => 'pm-live-key-2026']],
    'ses with both keys' => [['MAIL_MAILER' => 'ses', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'aws-secret-2026']],
    'ses-v2 with both keys' => [['MAIL_MAILER' => 'ses-v2', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'aws-secret-2026']],
    'MAIL_MONTHLY_BUDGET=2800' => [['MAIL_MONTHLY_BUDGET' => '2800']],
    'MAIL_MONTHLY_BUDGET=0' => [['MAIL_MONTHLY_BUDGET' => '0']],
    'MAIL_SECONDARY_HOURLY_BUDGET=9' => [['MAIL_SECONDARY_HOURLY_BUDGET' => '9']],
    'MAIL_SECONDARY_HOURLY_BUDGET=null' => [['MAIL_SECONDARY_HOURLY_BUDGET' => 'null']],
    'MAIL_SECONDARY_MONTHLY_BUDGET=2800' => [['MAIL_SECONDARY_MONTHLY_BUDGET' => '2800']],
    'the second sender on port 465' => [['MAIL_SECONDARY_PORT' => '465', 'MAIL_SECONDARY_REQUIRE_TLS' => null]],
    'the second sender with the smtps scheme' => [['MAIL_SECONDARY_SCHEME' => 'smtps', 'MAIL_SECONDARY_PORT' => '2465', 'MAIL_SECONDARY_REQUIRE_TLS' => null]],
    'the second sender on the same host with another login' => [['MAIL_SECONDARY_HOST' => 'smtp.relay.example.net']],
    'the second sender with the main login on another host' => [['MAIL_SECONDARY_USERNAME' => 'relay-user']],
    'the second sender with the main host and login while the main one is an API' => [['MAIL_MAILER' => 'resend', 'RESEND_API_KEY' => 're_live_relaykey_2026', 'MAIL_SECONDARY_HOST' => 'smtp.relay.example.net', 'MAIL_SECONDARY_USERNAME' => 'relay-user']],
    'the second sender via resend with a key' => [['MAIL_SECONDARY_MAILER' => 'resend', 'RESEND_API_KEY' => 're_live_relaykey_2026']],
    'the second sender via postmark with a key' => [['MAIL_SECONDARY_MAILER' => 'postmark', 'POSTMARK_API_KEY' => 'pm-live-key-2026']],
    'the second sender via ses with both keys' => [['MAIL_SECONDARY_MAILER' => 'ses', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'aws-secret-2026']],
    'the second sender via ses-v2 with both keys' => [['MAIL_SECONDARY_MAILER' => 'ses-v2', 'AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'aws-secret-2026']],
    'ANTIVIRUS_ENABLED=true' => [['ANTIVIRUS_ENABLED' => 'true']],
    'ANTIVIRUS_ENABLED=TRUE' => [['ANTIVIRUS_ENABLED' => 'TRUE']],
    'ANTIVIRUS_ENABLED=(true)' => [['ANTIVIRUS_ENABLED' => '(true)']],
    'ANTIVIRUS_ENABLED quoted' => [['ANTIVIRUS_ENABLED' => '"true"']],
    'ANTIVIRUS_ENABLED with a comment' => [['ANTIVIRUS_ENABLED' => 'true # on in prod']],
    'ANTIVIRUS_WHEN_UNAVAILABLE=refuse' => [['ANTIVIRUS_WHEN_UNAVAILABLE' => 'refuse']],
    'ANTIVIRUS_WHEN_UNAVAILABLE=ALLOW' => [['ANTIVIRUS_WHEN_UNAVAILABLE' => 'ALLOW']],
    'ANTIVIRUS_WHEN_UNAVAILABLE=Allow' => [['ANTIVIRUS_WHEN_UNAVAILABLE' => 'Allow']],
]);

test('a Mailpit env copied to production fails three times', function () {
    $result = envCheckRun(envCheckDirectory([
        'MAIL_HOST' => '127.0.0.1',
        'MAIL_PORT' => '1025',
        'MAIL_USERNAME' => 'null',
        'MAIL_PASSWORD' => 'null',
        'MAIL_REQUIRE_TLS' => null,
    ]));

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain(envCheckMailLine('host', '127.0.0.1'))
        ->and($result['lines'])->toContain(ENV_CHECK_LINES['mail_credentials'])
        ->and($result['lines'])->toContain(envCheckMailLine('tls', '1025'))
        ->and(end($result['lines']))->toBe('Production env check: 3 failure(s), 0 warning(s).');
});

test('development packages are a failure', function () {
    $dir = envCheckDirectory();
    File::ensureDirectoryExists($dir.'/vendor/fruitcake/laravel-debugbar');

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain('FAIL  Development packages are installed (vendor/fruitcake/laravel-debugbar). Deploy with: composer install --no-dev --optimize-autoloader')
        ->and(end($result['lines']))->toBe('Production env check: 1 failure(s), 0 warning(s).');
});

test('both development packages are listed in order', function () {
    $dir = envCheckDirectory();
    File::ensureDirectoryExists($dir.'/vendor/laravel/boost');
    File::ensureDirectoryExists($dir.'/vendor/fruitcake/laravel-debugbar');

    expect(envCheckRun($dir)['lines'])->toContain('FAIL  Development packages are installed (vendor/fruitcake/laravel-debugbar, vendor/laravel/boost). Deploy with: composer install --no-dev --optimize-autoloader');
});

function envCheckFooterLine(string $names): string
{
    return 'WARN  These values of the mail footer are empty: '.$names.'. Mail leaves without them, and some sending services require all six (see .env.example).';
}

test('six footer values with quoted spaces give no footer line and the footer values are never printed', function () {
    $result = envCheckRun(envCheckDirectory());

    expect(implode("\n", $result['lines']))->not->toContain('mail footer')
        ->and(implode("\n", $result['lines']))->not->toContain('Example Studio');
});

dataset('env check single warnings', [
    'DB_PASSWORD removed' => [['DB_PASSWORD' => null], ENV_CHECK_LINES['password_empty']],
    'MAIL_SECONDARY_MAILER removed' => [['MAIL_SECONDARY_MAILER' => null], ENV_CHECK_LINES['second_empty']],
    'MAIL_SECONDARY_MAILER empty' => [['MAIL_SECONDARY_MAILER' => ''], ENV_CHECK_LINES['second_empty']],
    'MAIL_SECONDARY_MAILER=null' => [['MAIL_SECONDARY_MAILER' => 'null'], ENV_CHECK_LINES['second_empty']],
    'MAIL_SECONDARY_MAILER empty with other second settings gone' => [['MAIL_SECONDARY_MAILER' => '', 'MAIL_SECONDARY_HOST' => '127.0.0.1', 'MAIL_SECONDARY_DAILY_BUDGET' => 'abc', 'MAIL_SECONDARY_USERNAME' => null], ENV_CHECK_LINES['second_empty']],
    'SESSION_ENCRYPT=false' => [['SESSION_ENCRYPT' => 'false'], ENV_CHECK_LINES['encrypt']],
    'LOG_LEVEL removed' => [['LOG_LEVEL' => null], ENV_CHECK_LINES['log_level']],
    'LOG_STACK removed' => [['LOG_STACK' => null], ENV_CHECK_LINES['log_single']],
    'LOG_STACK=single,stderr' => [['LOG_STACK' => 'single,stderr'], ENV_CHECK_LINES['log_single']],
    'LOG_CHANNEL=single' => [['LOG_CHANNEL' => 'single'], ENV_CHECK_LINES['log_single']],
    'REDIS_PASSWORD=null' => [['REDIS_PASSWORD' => 'null'], ENV_CHECK_LINES['redis']],
    'ANTIVIRUS_WHEN_UNAVAILABLE=allow' => [['ANTIVIRUS_WHEN_UNAVAILABLE' => 'allow'], ENV_CHECK_LINES['antivirus_allow']],
    'ANTIVIRUS_WHEN_UNAVAILABLE quoted allow' => [['ANTIVIRUS_WHEN_UNAVAILABLE' => '"allow"'], ENV_CHECK_LINES['antivirus_allow']],
    'MAIL_FOOTER_PHONE removed' => [['MAIL_FOOTER_PHONE' => null], envCheckFooterLine('MAIL_FOOTER_PHONE')],
    'MAIL_FOOTER_NAME empty and MAIL_FOOTER_ABUSE_CONTACT=null' => [['MAIL_FOOTER_NAME' => '', 'MAIL_FOOTER_ABUSE_CONTACT' => 'null'], envCheckFooterLine('MAIL_FOOTER_NAME, MAIL_FOOTER_ABUSE_CONTACT')],
    'MAIL_FOOTER_EMAIL blank in quotes' => [['MAIL_FOOTER_EMAIL' => '"   "'], envCheckFooterLine('MAIL_FOOTER_EMAIL')],
    'all six footer values removed' => [['MAIL_FOOTER_NAME' => null, 'MAIL_FOOTER_ADDRESS' => null, 'MAIL_FOOTER_PHONE' => null, 'MAIL_FOOTER_EMAIL' => null, 'MAIL_FOOTER_ABUSE_NAME' => null, 'MAIL_FOOTER_ABUSE_CONTACT' => null], envCheckFooterLine('MAIL_FOOTER_NAME, MAIL_FOOTER_ADDRESS, MAIL_FOOTER_PHONE, MAIL_FOOTER_EMAIL, MAIL_FOOTER_ABUSE_NAME, MAIL_FOOTER_ABUSE_CONTACT')],
    'APP_URL local https' => [['APP_URL' => 'https://crm.test'], 'WARN  APP_URL points to a local address ("https://crm.test"): set the public address of the application.'],
]);

it('reports exactly one warning and exits 0', function (array $changes, string $line) {
    $result = envCheckRun(envCheckDirectory($changes));

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toContain($line)
        ->and(end($result['lines']))->toBe('Production env check: 0 failure(s), 1 warning(s).');
})->with('env check single warnings');

test('a disabled antivirus and allow mode together give one failure and one warning', function () {
    $result = envCheckRun(envCheckDirectory(['ANTIVIRUS_ENABLED' => 'false', 'ANTIVIRUS_WHEN_UNAVAILABLE' => 'allow']));

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain(envCheckAntivirusOffLine('false'))
        ->and($result['lines'])->toContain(ENV_CHECK_LINES['antivirus_allow'])
        ->and(end($result['lines']))->toBe('Production env check: 1 failure(s), 1 warning(s).');
});

test('an env file readable by others warns with its mode', function () {
    $result = envCheckRun(envCheckDirectory(mode: 0644));

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toContain('WARN  .env is readable by other users of the server (mode 644). Run: chmod 600 .env')
        ->and(end($result['lines']))->toBe('Production env check: 0 failure(s), 1 warning(s).');
});

test('a local http address both fails and warns', function () {
    $result = envCheckRun(envCheckDirectory(['APP_URL' => null]));

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain('FAIL  APP_URL does not start with https:// ("http://localhost"): cookies and signed download links need the public https address.')
        ->and($result['lines'])->toContain('WARN  APP_URL points to a local address ("http://localhost"): set the public address of the application.');
});

test('local hosts are recognised whatever the port, path or user info', function (string $url) {
    expect(envCheckRun(envCheckDirectory(['APP_URL' => $url]))['output'])->toContain('WARN  APP_URL points to a local address');
})->with([
    'https://localhost:8443/app',
    'https://127.0.0.1',
    'https://0.0.0.0:80',
    'https://[::1]:8000/x',
    'https://user:pw@crm.local/',
    'https://crm.localhost',
    'HTTPS://LOCALHOST',
]);

test('a public https address does not warn', function () {
    expect(envCheckRun(envCheckDirectory(['APP_URL' => 'https://crm.test.example.com:8443/path?x=1']))['output'])->not->toContain('APP_URL');
});

test('values that mean debug off pass', function (?string $value) {
    expect(envCheckRun(envCheckDirectory(['APP_DEBUG' => $value]))['output'])->not->toContain('FAIL  APP_DEBUG');
})->with(['false', 'FALSE', '0', '(false)', '"false"', "'false'", null, 'false # prod', 'null', '', ' false ']);

test('the last occurrence of a key wins', function () {
    $dir = envCheckDirectory(['APP_DEBUG' => null], ['APP_DEBUG=true', 'export APP_DEBUG = false']);

    expect(envCheckRun($dir)['output'])->not->toContain('FAIL  APP_DEBUG');

    $dir = envCheckDirectory(['APP_DEBUG' => 'false'], ['APP_DEBUG=true']);

    expect(envCheckRun($dir)['output'])->toContain(ENV_CHECK_LINES['debug']);
});

test('windows line endings do not turn an off value into an on value', function () {
    $dir = envCheckDirectory();
    file_put_contents($dir.'/.env', str_replace("\n", "\r\n", file_get_contents($dir.'/.env')));
    chmod($dir.'/.env', 0600);

    expect(envCheckRun($dir)['lines'])->toBe(["Checking {$dir}/.env", 'Production env check: no problems found.']);
});

test('the webhook check is off when the routes are off', function (string $value) {
    $result = envCheckRun(envCheckDirectory(['RESEND_WEBHOOK_SECRET' => null, 'RESEND_ROUTES' => $value]));

    expect($result['output'])->not->toContain('/resend/webhook')
        ->and($result['code'])->toBe(0);
})->with(['false', '0', '(false)']);

test('a key that only exists in the history of the example file is caught', function () {
    $dir = envCheckDirectory(['APP_KEY' => ENV_CHECK_COMMITTED_KEY, 'DB_PASSWORD' => ENV_CHECK_COMMITTED_PASSWORD], withExample: false);
    envCheckGit($dir, 'init', '-q');
    file_put_contents($dir.'/.env.example', 'APP_KEY='.ENV_CHECK_COMMITTED_KEY."\nDB_PASSWORD=".ENV_CHECK_COMMITTED_PASSWORD."\n");
    envCheckGit($dir, 'add', '.env.example');
    envCheckGit($dir, 'commit', '-q', '-m', 'first');
    file_put_contents($dir.'/.env.example', "APP_KEY=\nDB_PASSWORD=\n");
    envCheckGit($dir, 'commit', '-q', '-am', 'second');

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain(ENV_CHECK_LINES['key_committed'])
        ->and($result['lines'])->toContain(ENV_CHECK_LINES['password_committed'])
        ->and($result['output'])->not->toContain('Could not read the git history');
});

test('without a git directory the history is not consulted', function () {
    $dir = envCheckDirectory(['APP_KEY' => ENV_CHECK_COMMITTED_KEY, 'DB_PASSWORD' => ENV_CHECK_COMMITTED_PASSWORD], withExample: false);
    file_put_contents($dir.'/.env.example', "APP_KEY=\nDB_PASSWORD=\n");

    expect(envCheckRun($dir)['code'])->toBe(0);
});

test('secrets are never printed', function () {
    $dir = envCheckDirectory([
        'APP_KEY' => ENV_CHECK_COMMITTED_KEY,
        'APP_PREVIOUS_KEYS' => ENV_CHECK_COMMITTED_KEY,
        'DB_PASSWORD' => ENV_CHECK_COMMITTED_PASSWORD,
        'APP_DEBUG' => 'true',
        'REDIS_PASSWORD' => 'prod-redis-password',
        'RESEND_ROUTES' => 'true',
        'MAIL_URL' => 'smtp://relay-user:url-secret-2026@smtp.relay.example.net:587',
        'RESEND_API_KEY' => 're_live_relaykey_2026',
        'POSTMARK_API_KEY' => 'pm-live-key-2026',
        'AWS_SECRET_ACCESS_KEY' => 'aws-secret-2026',
        'MAIL_SECONDARY_HOST' => 'localhost',
    ]);
    File::ensureDirectoryExists($dir.'/vendor/laravel/boost');

    $output = envCheckRun($dir)['output'];

    expect($output)->toContain('FAIL')
        ->and($output)->not->toContain('Y29tbWl0dGVkLWtleS1jb21taXR0ZWQta2V5LTAwMDA')
        ->and($output)->not->toContain('committed-db-password')
        ->and($output)->not->toContain('whsec_prodsecret2026')
        ->and($output)->not->toContain('prod-redis-password')
        ->and($output)->not->toContain('prod-db-password-2026')
        ->and($output)->not->toContain('relay-smtp-secret-2026')
        ->and($output)->not->toContain('url-secret-2026')
        ->and($output)->not->toContain('re_live_relaykey_2026')
        ->and($output)->not->toContain('pm-live-key-2026')
        ->and($output)->not->toContain('aws-secret-2026')
        ->and($output)->not->toContain('second-smtp-secret-2026');
});

test('the mail secrets are not printed when their own check fails', function () {
    $output = envCheckRun(envCheckDirectory(['MAIL_REQUIRE_TLS' => 'false', 'MAIL_HOST' => 'localhost']))['output'];

    expect($output)->toContain('FAIL')
        ->and($output)->not->toContain('relay-smtp-secret-2026')
        ->and($output)->not->toContain('relay-user');
});

test('the second sender secrets are not printed when its own check fails', function () {
    $output = envCheckRun(envCheckDirectory(['MAIL_SECONDARY_REQUIRE_TLS' => 'false', 'MAIL_SECONDARY_HOST' => 'localhost']))['output'];

    expect($output)->toContain('FAIL')
        ->and($output)->not->toContain('second-smtp-secret-2026')
        ->and($output)->not->toContain('second-user');
});

test('a missing second sender is a warning that does not stop the deploy and skips every other second sender check', function () {
    $result = envCheckRun(envCheckDirectory(['MAIL_SECONDARY_MAILER' => null, 'MAIL_SECONDARY_DAILY_BUDGET' => null]));

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toContain(ENV_CHECK_LINES['second_empty'])
        ->and(end($result['lines']))->toBe('Production env check: 0 failure(s), 1 warning(s).');
});

test('a Mailpit env copied for the second sender fails three times', function () {
    $result = envCheckRun(envCheckDirectory([
        'MAIL_SECONDARY_HOST' => '127.0.0.1',
        'MAIL_SECONDARY_PORT' => '1025',
        'MAIL_SECONDARY_USERNAME' => 'null',
        'MAIL_SECONDARY_PASSWORD' => 'null',
        'MAIL_SECONDARY_REQUIRE_TLS' => null,
    ]));

    expect($result['code'])->toBe(1)
        ->and($result['lines'])->toContain(envCheckSecondLine('host', '127.0.0.1'))
        ->and($result['lines'])->toContain(envCheckSecondLine('credentials', ''))
        ->and($result['lines'])->toContain(envCheckSecondLine('tls', '1025'))
        ->and(end($result['lines']))->toBe('Production env check: 3 failure(s), 0 warning(s).');
});

test('the env file is read as text and never executed', function () {
    $marker = sys_get_temp_dir().'/env-check-marker-'.Str::random(8);
    $dir = envCheckDirectory(['APP_NAME' => '$(touch '.$marker.')'], ['`touch '.$marker.'`', 'touch '.$marker, 'APP_URL=https://crm.example.com/$(touch '.$marker.')']);

    $result = envCheckRun($dir);

    expect(file_exists($marker))->toBeFalse()
        ->and($result['code'])->toBe(0);
});

test('an unreadable env file stops the check with exit 2', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root can read a file with mode 000.');
    }
    $dir = envCheckDirectory(mode: 0000);

    $result = envCheckRun($dir);
    chmod($dir.'/.env', 0600);

    expect($result['code'])->toBe(2)
        ->and($result['lines'])->toBe(["Checking {$dir}/.env", "FAIL  Cannot read {$dir}/.env."])
        ->and($result['output'])->not->toContain('APP_KEY is empty');
});

test('an unreadable env example warns', function () {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root can read a file with mode 000.');
    }
    $dir = envCheckDirectory();
    chmod($dir.'/.env.example', 0000);

    $result = envCheckRun($dir);
    chmod($dir.'/.env.example', 0600);

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toContain("WARN  Cannot read {$dir}/.env.example: keys committed in it are not checked.")
        ->and(end($result['lines']))->toBe('Production env check: 0 failure(s), 1 warning(s).');
});

test('a git directory that is not a repository warns', function () {
    $dir = envCheckDirectory();
    File::ensureDirectoryExists($dir.'/.git');

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(0)
        ->and($result['lines'][1])->toStartWith(ENV_CHECK_LINES['git_history_prefix'])
        ->and($result['lines'][1])->toContain('not a git repository')
        ->and($result['lines'][1])->not->toContain('git: fatal:')
        ->and($result['lines'][1])->toEndWith(ENV_CHECK_LINES['git_history_suffix'])
        ->and(end($result['lines']))->toBe('Production env check: 0 failure(s), 1 warning(s).');
});

test('the git warning also shows when the directory is the current directory', function () {
    $dir = envCheckDirectory();
    File::ensureDirectoryExists($dir.'/.git');

    $result = Process::path($dir)->run(['bash', base_path('check-production-env.sh')]);

    expect($result->output())->toContain('Checking ./.env')
        ->and($result->output())->toContain(ENV_CHECK_LINES['git_history_prefix']);
});

test('an empty git directory inside another repository does not read the parent repository', function () {
    $parent = envCheckDirectory();
    envCheckGit($parent, 'init', '-q');
    envCheckGit($parent, 'add', '.env.example');
    envCheckGit($parent, 'commit', '-q', '-m', 'first');
    $sub = $parent.'/sub';
    File::ensureDirectoryExists($sub.'/.git');
    $lines = [];
    foreach (envCheckSafeValues() as $key => $value) {
        $lines[] = $key.'='.$value;
    }
    file_put_contents($sub.'/.env', implode("\n", $lines)."\n");
    chmod($sub.'/.env', 0600);

    $result = envCheckRun($sub);

    expect($result['lines'][1])->toStartWith(ENV_CHECK_LINES['git_history_prefix'])
        ->and(end($result['lines']))->toBe('Production env check: 0 failure(s), 1 warning(s).');
});

test('a readable repository whose history has no env example gives no warning', function () {
    $dir = envCheckDirectory(withExample: false);
    envCheckGit($dir, 'init', '-q');
    file_put_contents($dir.'/x', "x\n");
    envCheckGit($dir, 'add', 'x');
    envCheckGit($dir, 'commit', '-q', '-m', 'first');

    $result = envCheckRun($dir);

    expect($result['code'])->toBe(0)
        ->and($result['lines'])->toBe(["Checking {$dir}/.env", 'Production env check: no problems found.']);
});

test('the git warning never prints a secret', function () {
    $dir = envCheckDirectory(['APP_KEY' => ENV_CHECK_COMMITTED_KEY]);
    File::ensureDirectoryExists($dir.'/.git');

    $output = envCheckRun($dir)['output'];

    expect($output)->toContain('Could not read the git history')
        ->and($output)->not->toContain('Y29tbWl0dGVkLWtleS1jb21taXR0ZWQta2V5LTAwMDA')
        ->and($output)->not->toContain('prod-db-password-2026');
});

test('a git failure with no message gives its exit code', function () {
    $dir = envCheckDirectory();
    File::ensureDirectoryExists($dir.'/.git');
    $bin = $dir.'/fake-bin';
    File::ensureDirectoryExists($bin);
    file_put_contents($bin.'/git', "#!/bin/sh\nexit 3\n");
    chmod($bin.'/git', 0755);

    $result = Process::env(['PATH' => $bin.':'.getenv('PATH')])->run(['bash', base_path('check-production-env.sh'), $dir]);

    expect($result->exitCode())->toBe(0)
        ->and($result->output())->toContain(ENV_CHECK_LINES['git_history_prefix'].'exit code 3'.ENV_CHECK_LINES['git_history_suffix']);
});
