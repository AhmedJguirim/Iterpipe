<?php

use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;

test('the test configuration is the array mailer and sync queues', function () {
    expect(config('mail.default'))->toBe('array')
        ->and(Mail::mailer()->getSymfonyTransport())->toBeInstanceOf(ArrayTransport::class)
        ->and(config('services.resend.key'))->toBeNull()
        ->and(config('resend.api_key'))->toBeNull()
        ->and(config('queue.default'))->toBe('sync')
        ->and(config('queue.long_running_connection'))->toBe('sync');
});

test('no second sender is configured in a test', function () {
    expect(config('mail.secondary.mailer'))->toBeNull()
        ->and(config('mail.mailers.secondary.password'))->toBeNull();
});

test('the SMTP mailer has a 15 second timeout and opportunistic TLS by default', function () {
    $transport = Mail::mailer('smtp')->getSymfonyTransport();

    expect(config('mail.mailers.smtp.timeout'))->toBe(15)
        ->and(config('mail.mailers.smtp.require_tls'))->toBeFalse()
        ->and($transport->getStream()->getTimeout())->toBe(15.0)
        ->and($transport->isTlsRequired())->toBeFalse();
});

test('an empty MAIL_TIMEOUT falls back to 15 seconds, not 0', function (string $value, int $expected) {
    putenv('MAIL_TIMEOUT='.$value);

    try {
        expect((require config_path('mail.php'))['mailers']['smtp']['timeout'])->toBe($expected);
    } finally {
        putenv('MAIL_TIMEOUT');
    }
})->with([['', 15], ['30', 30]]);

test('MAIL_REQUIRE_TLS turns required TLS on', function () {
    config(['mail.mailers.smtp.require_tls' => true]);
    Mail::purge('smtp');

    expect(Mail::mailer('smtp')->getSymfonyTransport()->isTlsRequired())->toBeTrue();
});

test('the mail log channel is in memory during a test', function () {
    expect(Log::channel('mail')->getLogger()->getHandlers()[0])->toBeInstanceOf(TestHandler::class);
});

test('a mail sent in a test lands in the array transport', function () {
    Mail::raw('ping', fn ($message) => $message->to('probe@example.com'));

    $messages = Mail::mailer()->getSymfonyTransport()->messages();

    expect($messages)->toHaveCount(1)
        ->and($messages->first()->getEnvelope()->getRecipients()[0]->getAddress())->toBe('probe@example.com');
});

test('phpunit.xml forces the safe values', function () {
    $xml = simplexml_load_file(base_path('phpunit.xml'));
    $forced = [];

    foreach ($xml->php->env as $env) {
        $forced[(string) $env['name']] = [(string) $env['value'], (string) $env['force']];
    }

    expect($forced['MAIL_MAILER'])->toBe(['array', 'true'])
        ->and($forced['RESEND_API_KEY'])->toBe(['(null)', 'true'])
        ->and($forced['MAIL_PASSWORD'])->toBe(['(null)', 'true'])
        ->and($forced['MAIL_SECONDARY_MAILER'])->toBe(['(null)', 'true'])
        ->and($forced['MAIL_SECONDARY_PASSWORD'])->toBe(['(null)', 'true'])
        ->and($forced['QUEUE_CONNECTION'])->toBe(['sync', 'true'])
        ->and($forced['QUEUE_LONG_RUNNING_CONNECTION'])->toBe(['sync', 'true']);
});

test('the base test case refuses to run with a real mailer, a Resend key or a real queue', function (callable $unsafe) {
    $unsafe();

    $refuse = new ReflectionMethod($this, 'refuseRealMailOrQueue');

    expect(fn () => $refuse->invoke($this))->toThrow(RuntimeException::class, 'Refusing to run the tests');
})->with([
    'a real mailer' => [fn () => config(['mail.default' => 'resend'])],
    'a services Resend key' => [fn () => config(['services.resend.key' => 're_live_key'])],
    'a Resend package key' => [fn () => config(['resend.api_key' => 're_live_key'])],
    'an SMTP password' => [fn () => config(['mail.mailers.smtp.password' => 'relay-smtp-secret'])],
    'a second sender' => [fn () => config(['mail.secondary.mailer' => 'resend'])],
    'a second sender SMTP password' => [fn () => config(['mail.mailers.secondary.password' => 'second-smtp-secret'])],
    'a redis queue' => [fn () => config(['queue.default' => 'redis'])],
    'a redis long running queue' => [fn () => config(['queue.long_running_connection' => 'redis-long'])],
]);

test('the base test case refuses a cached config', function () {
    app()->instance('config_loaded_from_cache', true);

    $refuse = new ReflectionMethod($this, 'refuseRealMailOrQueue');

    expect(fn () => $refuse->invoke($this))->toThrow(RuntimeException::class, 'Refusing to run the tests');
});

test('the base test case accepts the safe configuration', function () {
    $refuse = new ReflectionMethod($this, 'refuseRealMailOrQueue');

    expect($refuse->invoke($this))->toBeNull();
});
