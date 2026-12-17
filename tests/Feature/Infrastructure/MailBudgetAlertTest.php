<?php

use App\Enums\MailSender;
use App\Notifications\MailBudgetAlertNotification;
use App\Support\Mail\MailBudget;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

class MbaBrokenCacheStore extends ArrayStore
{
    public function add($key, $value, $seconds)
    {
        if (str_starts_with($key, 'mail-budget-alert:')) {
            throw new RuntimeException('cache down');
        }

        return parent::add($key, $value, $seconds);
    }
}

function mbaBudget(int $daily, int $hourly = 0): void
{
    config(['mail.budget.daily' => $daily, 'mail.budget.hourly' => $hourly]);
}

function mbaCount(string $key, int $count): void
{
    RateLimiter::increment($key, 172800, $count);
}

/**
 * @return list<MailBudgetAlertNotification>
 */
function mbaSent(): array
{
    return collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])
        ->flatten(2)
        ->pluck('notification')
        ->filter(fn ($notification): bool => $notification instanceof MailBudgetAlertNotification)
        ->values()
        ->all();
}

/**
 * @return list<string>
 */
function mbaLines(MailBudgetAlertNotification $notification): array
{
    return $notification->toMail(new AnonymousNotifiable)->introLines;
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:30:00', 'UTC'));
    config(['app.name' => 'Iterpipe', 'security.owner_alerts.email' => 'ops@example.com']);
    Notification::fake();
});

test('no budget set sends nothing and takes no slot', function () {
    mbaBudget(0, 0);

    $this->artisan('mail:check-budget')
        ->expectsOutput('No mail budget is set (MAIL_DAILY_BUDGET and MAIL_HOURLY_BUDGET are 0); no check done.')
        ->assertSuccessful();

    expect(mbaSent())->toBe([])
        ->and(Cache::has('mail-budget-alert:2026-12-02'))->toBeFalse();
});

test('under the alert level it only reports', function () {
    mbaBudget(100, 10);
    mbaCount('mail-budget:daily:2026-12-02', 79);
    mbaCount('mail-budget:hourly:2026-12-02T10', 7);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget OK: 79 of 100 mails today, 7 of 10 mails this hour.')
        ->assertSuccessful();

    expect(mbaSent())->toBe([]);
});

test('with only a daily budget the OK line has only the daily part', function () {
    mbaBudget(100);
    mbaCount('mail-budget:daily:2026-12-02', 12);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget OK: 12 of 100 mails today.')
        ->assertSuccessful();
});

test('the alert level', function (int $budget, int $count, bool $sent) {
    mbaBudget($budget);
    mbaCount('mail-budget:daily:2026-12-02', $count);

    $this->artisan('mail:check-budget')->assertSuccessful();

    if (! $sent) {
        Notification::assertNothingSent();

        return;
    }

    Notification::assertSentOnDemandTimes(MailBudgetAlertNotification::class, 1);
    Notification::assertSentOnDemand(MailBudgetAlertNotification::class, fn ($notification, $channels, $notifiable): bool => $notifiable->routes['mail'] === 'ops@example.com');
})->with([
    'budget 1, 1 mail' => [1, 1, true],
    'budget 7, 5 mails' => [7, 5, false],
    'budget 7, 6 mails' => [7, 6, true],
    'budget 10, 7 mails' => [10, 7, false],
    'budget 10, 8 mails' => [10, 8, true],
    'budget 100, 79 mails' => [100, 79, false],
    'budget 100, 80 mails' => [100, 80, true],
]);

test('a budget with nothing counted is never an alert', function () {
    mbaBudget(1);

    $this->artisan('mail:check-budget')->assertSuccessful();

    expect(mbaSent())->toBe([])
        ->and(MailBudget::isAtAlertLevel(0, 1))->toBeFalse()
        ->and(MailBudget::isAtAlertLevel(1, 1))->toBeTrue();
});

test('the daily alert text', function () {
    mbaBudget(100);
    mbaCount('mail-budget:daily:2026-12-02', 85);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 85 of 100 mails for 2026-12-02 (85%).')
        ->assertSuccessful();

    $notification = mbaSent()[0];
    expect($notification->toMail(new AnonymousNotifiable)->subject)->toBe('Mail budget 85% used on Iterpipe')
        ->and(mbaLines($notification))->toBe([
            'Iterpipe has sent 85 of its 100 mails for 2026-12-02 (UTC), 85% of the daily budget.',
            'From 80% of a budget, task reminders, overdue mails and daily digests are skipped. At 100%, invitations are skipped too and admins who invite someone see a refusal. Sign-in and security mail is always sent.',
            "Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise MAIL_DAILY_BUDGET or MAIL_HOURLY_BUDGET within your sending service's quota, or move to a larger plan.",
            'You get at most one mail budget alert a day.',
        ]);
});

test('the hourly alert text, over 100 percent', function () {
    mbaBudget(0, 10);
    mbaCount('mail-budget:hourly:2026-12-02T10', 12);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 12 of 10 mails for 2026-12-02 10:00 UTC (120%).')
        ->assertSuccessful();

    expect(mbaLines(mbaSent()[0])[0])->toBe('Iterpipe has sent 12 of its 10 mails for the hour from 10:00 to 11:00 UTC on 2026-12-02, 120% of the hourly budget.')
        ->and(mbaSent()[0]->toMail(new AnonymousNotifiable)->subject)->toBe('Mail budget 120% used on Iterpipe');
});

test('a crossing in the last minutes of the hour is seen by the next run', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 11:02:00', 'UTC'));
    mbaBudget(0, 10);
    mbaCount('mail-budget:hourly:2026-12-02T10', 9);

    $this->artisan('mail:check-budget')->assertSuccessful();

    expect(mbaSent())->toHaveCount(1)
        ->and(mbaLines(mbaSent()[0])[0])->toBe('Iterpipe has sent 9 of its 10 mails for the hour from 10:00 to 11:00 UTC on 2026-12-02, 90% of the hourly budget.');
});

test('a crossing before UTC midnight is seen after it, under yesterdays slot', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 00:02:00', 'UTC'));
    mbaBudget(100);
    mbaCount('mail-budget:daily:2026-12-02', 85);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 85 of 100 mails for 2026-12-02 (85%).')
        ->assertSuccessful();

    expect(mbaSent())->toHaveCount(1)
        ->and(Cache::has('mail-budget-alert:2026-12-02'))->toBeTrue()
        ->and(Cache::has('mail-budget-alert:2026-12-03'))->toBeFalse();
});

test('the hour text across the day boundary', function (string $now, string $key, string $line) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    mbaBudget(0, 10);
    mbaCount($key, 9);

    $this->artisan('mail:check-budget')->assertSuccessful();

    expect(mbaLines(mbaSent()[0])[0])->toBe($line);
})->with([
    'same day' => ['2026-12-02 23:00:00', 'mail-budget:hourly:2026-12-02T22', 'Iterpipe has sent 9 of its 10 mails for the hour from 22:00 to 23:00 UTC on 2026-12-02, 90% of the hourly budget.'],
    'last hour of the day, next day' => ['2026-12-03 00:02:00', 'mail-budget:hourly:2026-12-02T23', 'Iterpipe has sent 9 of its 10 mails for the hour from 23:00 to 00:00 UTC on 2026-12-02, 90% of the hourly budget.'],
]);

test('a flood of task mail gives one alert a day', function () {
    mbaBudget(100, 10);
    mbaCount('mail-budget:daily:2026-12-02', 85);
    mbaCount('mail-budget:hourly:2026-12-02T10', 9);

    $this->artisan('mail:check-budget')->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:35:00', 'UTC'));
    $this->artisan('mail:check-budget')
        ->expectsOutput('The mail budget alert for 2026-12-02 was already sent.')
        ->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    $this->artisan('mail:check-budget')
        ->expectsOutput('The mail budget alert for 2026-12-02 was already sent.')
        ->assertSuccessful();

    Notification::assertSentOnDemandTimes(MailBudgetAlertNotification::class, 1);

    $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00:00', 'UTC'));
    mbaCount('mail-budget:daily:2026-12-03', 90);
    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 90 of 100 mails for 2026-12-03 (90%).')
        ->assertSuccessful();

    Notification::assertSentOnDemandTimes(MailBudgetAlertNotification::class, 2);
});

test('the alert still goes when the budget is spent and is counted, never skipped', function () {
    Notification::swap(new ChannelManager(app()));
    mbaBudget(10);
    mbaCount('mail-budget:daily:2026-12-02', 10);
    $transport = Mail::mailer()->getSymfonyTransport();
    $before = $transport->messages()->count();

    $this->artisan('mail:check-budget')->assertSuccessful();

    $messages = $transport->messages();
    $skipped = array_filter(Log::channel('mail')->getLogger()->getHandlers()[0]->getRecords(), fn ($record): bool => $record->message === 'mail.skipped');
    expect($messages->count() - $before)->toBe(1)
        ->and($messages->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe('ops@example.com')
        ->and($skipped)->toBe([])
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-02'))->toBe(11);
});

test('a bad owner address fails and takes no slot', function (mixed $address) {
    config(['security.owner_alerts.email' => $address]);
    mbaBudget(10);
    mbaCount('mail-budget:daily:2026-12-02', 9);

    $this->artisan('mail:check-budget')
        ->expectsOutput('SECURITY_OWNER_ALERTS_EMAIL is not a valid email address; no mail budget alert sent.')
        ->assertFailed();

    expect(mbaSent())->toBe([])
        ->and(Cache::has('mail-budget-alert:2026-12-02'))->toBeFalse();
})->with(['not-an-address', '', null, 'a@b.test,c@d.test']);

test('a bad owner address is not checked while under the alert level', function () {
    config(['security.owner_alerts.email' => 'nope']);
    mbaBudget(10);
    mbaCount('mail-budget:daily:2026-12-02', 2);

    $this->artisan('mail:check-budget')->assertSuccessful();
});

test('a mail that cannot be sent gives the day back, is reported and fails', function () {
    Exceptions::fake();
    mbaBudget(10);
    mbaCount('mail-budget:daily:2026-12-02', 9);
    Notification::swap(Mockery::mock(ChannelManager::class, fn ($mock) => $mock
        ->shouldReceive('send')->once()->andThrow(new RuntimeException('smtp down'))
        ->getMock()));

    $this->artisan('mail:check-budget')
        ->expectsOutput('The mail budget alert could not be sent.')
        ->assertFailed();

    Exceptions::assertReported(RuntimeException::class);
    expect(Cache::has('mail-budget-alert:2026-12-02'))->toBeFalse();
});

test('a broken cache still sends the alert and reports the cache', function () {
    Exceptions::fake();
    mbaBudget(10);
    Cache::extend('mba-broken', fn () => Cache::repository(new MbaBrokenCacheStore));
    config(['cache.stores.mba-broken' => ['driver' => 'mba-broken'], 'cache.default' => 'mba-broken']);
    Cache::purge();
    mbaCount('mail-budget:daily:2026-12-02', 9);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 9 of 10 mails for 2026-12-02 (90%).')
        ->assertSuccessful();

    Exceptions::assertReported(RuntimeException::class);
    expect(mbaSent())->toHaveCount(1);

    Cache::purge();
});

test('unreadable counters never crash the scheduler', function () {
    Exceptions::fake();
    mbaBudget(10);
    RateLimiter::shouldReceive('attempts')->andThrow(new RuntimeException('redis down'));

    $this->artisan('mail:check-budget')
        ->expectsOutput('Could not read the mail budget counters; no mail budget check done.')
        ->assertFailed();

    Exceptions::assertReported(RuntimeException::class);
    expect(mbaSent())->toBe([]);
});

test('readings lists only windows with a budget in a fixed order', function () {
    mbaBudget(100, 10);
    mbaCount('mail-budget:daily:2026-12-02', 5);
    mbaCount('mail-budget:hourly:2026-12-02T10', 4);
    mbaCount('mail-budget:hourly:2026-12-02T09', 3);
    mbaCount('mail-budget:daily:2026-12-01', 2);

    $readings = array_map(fn (array $reading): array => [$reading['window'], $reading['start']->format('Y-m-d H:i'), $reading['current'], $reading['count'], $reading['budget']], MailBudget::readings());

    expect($readings)->toBe([
        ['daily', '2026-12-02 00:00', true, 5, 100],
        ['hourly', '2026-12-02 10:00', true, 4, 10],
        ['hourly', '2026-12-02 09:00', false, 3, 10],
        ['daily', '2026-12-01 00:00', false, 2, 100],
    ]);

    mbaBudget(0, 10);
    expect(array_column(MailBudget::readings(), 'window'))->toBe(['hourly', 'hourly']);

    mbaBudget(0, 0);
    expect(MailBudget::readings())->toBe([]);
});

test('reading the counters writes nothing', function () {
    mbaBudget(100, 10);

    MailBudget::readings();

    expect(RateLimiter::attempts('mail-budget:daily:2026-12-02'))->toBe(0)
        ->and(Cache::has('mail-budget:daily:2026-12-02'))->toBeFalse();
});

test('the schedule runs it every five minutes without overlapping lock', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains($event->command, 'mail:check-budget'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->withoutOverlapping)->toBeFalse();
});

function mbaSecondSender(int $daily = 0, int $hourly = 0, int $monthly = 0): void
{
    config([
        'mail.mailers.second' => ['transport' => 'array'],
        'mail.secondary.mailer' => 'second',
        'mail.secondary.budget' => ['daily' => $daily, 'hourly' => $hourly, 'monthly' => $monthly],
    ]);
    Mail::purge('second');
}

test('the secondary sender at 72 of 90 today sends one alert with the secondary texts and its own slot', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    mbaBudget(100);
    mbaSecondSender(daily: 90);
    mbaCount('mail-budget:daily:2026-12-18', 10);
    mbaCount('mail-budget:secondary:daily:2026-12-18', 72);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Secondary mail budget alert sent to the owner address: 72 of 90 mails for 2026-12-18 (80%).')
        ->assertSuccessful();

    $notification = mbaSent()[0];
    $mail = $notification->toMail(new AnonymousNotifiable);

    expect(mbaSent())->toHaveCount(1)
        ->and($mail->subject)->toBe('Secondary mail budget 80% used on Iterpipe')
        ->and($mail->introLines)->toBe([
            'Iterpipe has sent 72 of its 90 secondary sender mails for 2026-12-18 (UTC), 80% of the daily budget.',
            'The secondary sender carries quote emails and emails to contacts. At 100% they are refused until the budget starts again, and the person sending sees why. Sign-in and security mail, invitations, invoices and task mail use the main sender and are not affected.',
            "Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise MAIL_SECONDARY_DAILY_BUDGET, MAIL_SECONDARY_HOURLY_BUDGET or MAIL_SECONDARY_MONTHLY_BUDGET within your sending service's quota, or move to a larger plan.",
            "You get at most one alert a day for the secondary sender's daily and hourly budgets.",
        ])
        ->and(Cache::has('mail-budget-alert:secondary:2026-12-18'))->toBeTrue()
        ->and(Cache::has('mail-budget-alert:2026-12-18'))->toBeFalse();
});

test('both senders at 80 percent send one alert per run, main first, then none', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    mbaBudget(100);
    mbaSecondSender(daily: 90);
    mbaCount('mail-budget:daily:2026-12-18', 80);
    mbaCount('mail-budget:secondary:daily:2026-12-18', 72);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 80 of 100 mails for 2026-12-18 (80%).')
        ->assertSuccessful();
    $this->artisan('mail:check-budget')
        ->expectsOutput('Secondary mail budget alert sent to the owner address: 72 of 90 mails for 2026-12-18 (80%).')
        ->assertSuccessful();
    $this->artisan('mail:check-budget')
        ->expectsOutput('The mail budget alert for 2026-12-18 was already sent.')
        ->assertSuccessful();

    expect(array_map(fn (MailBudgetAlertNotification $notification): string => $notification->sender->value, mbaSent()))->toBe(['main', 'secondary']);
});

test('the secondary month at 2240 of 2800 sends one alert for the month and none later on', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    mbaSecondSender(monthly: 2800);
    mbaCount('mail-budget:secondary:monthly:2026-12', 2240);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Secondary mail budget alert sent to the owner address: 2240 of 2800 mails for 2026-12 (80%).')
        ->assertSuccessful();

    expect(mbaLines(mbaSent()[0]))->toBe([
        'Iterpipe has sent 2240 of its 2800 secondary sender mails for 2026-12 (UTC), 80% of the monthly budget.',
        'The secondary sender carries quote emails and emails to contacts. At 100% they are refused until the budget starts again, and the person sending sees why. Sign-in and security mail, invitations, invoices and task mail use the main sender and are not affected.',
        "Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise MAIL_SECONDARY_DAILY_BUDGET, MAIL_SECONDARY_HOURLY_BUDGET or MAIL_SECONDARY_MONTHLY_BUDGET within your sending service's quota, or move to a larger plan.",
        "You get one alert for each month's budget.",
    ]);

    foreach (['2026-12-19 08:00:00', '2026-12-25 08:00:00', '2027-01-02 08:00:00'] as $later) {
        $this->travelTo(CarbonImmutable::parse($later, 'UTC'));
        $this->artisan('mail:check-budget')->assertSuccessful();
    }

    expect(mbaSent())->toHaveCount(1)
        ->and(Cache::has('mail-budget-alert:secondary:monthly:2026-12'))->toBeTrue();
});

test('the main month sends its own alert with the monthly texts', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    config(['mail.budget.monthly' => 100]);
    mbaCount('mail-budget:monthly:2026-12', 85);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 85 of 100 mails for 2026-12 (85%).')
        ->assertSuccessful();

    $mail = mbaSent()[0]->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe('Mail budget 85% used on Iterpipe')
        ->and($mail->introLines)->toBe([
            'Iterpipe has sent 85 of its 100 mails for 2026-12 (UTC), 85% of the monthly budget.',
            'From 80% of a budget, task reminders, overdue mails and daily digests are skipped. At 100%, invitations are skipped too and admins who invite someone see a refusal. Sign-in and security mail is always sent.',
            "Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise MAIL_MONTHLY_BUDGET within your sending service's quota, or move to a larger plan.",
            "You get one alert for each month's budget.",
        ])
        ->and(Cache::has('mail-budget-alert:monthly:2026-12'))->toBeTrue();
});

test('the hourly secondary text and the main texts that did not change', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    $start = CarbonImmutable::parse('2026-12-18 10:00:00', 'UTC');

    $secondary = (new MailBudgetAlertNotification('hourly', $start, 9, 10, MailSender::Secondary))->toMail(new AnonymousNotifiable);
    $main = (new MailBudgetAlertNotification('hourly', $start, 9, 10))->toMail(new AnonymousNotifiable);

    expect($secondary->introLines[0])->toBe('Iterpipe has sent 9 of its 10 secondary sender mails for the hour from 10:00 to 11:00 UTC on 2026-12-18, 90% of the hourly budget.')
        ->and($secondary->introLines[3])->toBe("You get at most one alert a day for the secondary sender's daily and hourly budgets.")
        ->and($main->subject)->toBe('Mail budget 90% used on Iterpipe')
        ->and($main->introLines[2])->toBe("Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise MAIL_DAILY_BUDGET or MAIL_HOURLY_BUDGET within your sending service's quota, or move to a larger plan.")
        ->and($main->introLines[3])->toBe('You get at most one mail budget alert a day.');
});

test('on the first of the month a daily and a monthly alert have different slots and both are sent', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:30:00', 'UTC'));
    config(['mail.budget.daily' => 100, 'mail.budget.monthly' => 100]);
    mbaCount('mail-budget:daily:2026-12-01', 85);
    mbaCount('mail-budget:monthly:2026-12', 85);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 85 of 100 mails for 2026-12-01 (85%).')
        ->assertSuccessful();
    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget alert sent to the owner address: 85 of 100 mails for 2026-12 (85%).')
        ->assertSuccessful();
    $this->artisan('mail:check-budget')->assertSuccessful();

    expect(mbaSent())->toHaveCount(2)
        ->and(Cache::has('mail-budget-alert:2026-12-01'))->toBeTrue()
        ->and(Cache::has('mail-budget-alert:monthly:2026-12'))->toBeTrue();
});

test('the OK line has a monthly part and a secondary part for every window of the second sender', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    mbaBudget(100);
    mbaSecondSender(daily: 90, monthly: 2800);
    mbaCount('mail-budget:daily:2026-12-18', 10);
    mbaCount('mail-budget:secondary:daily:2026-12-18', 5);
    mbaCount('mail-budget:secondary:monthly:2026-12', 40);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget OK: 10 of 100 mails today, secondary sender: 5 of 90 mails today, secondary sender: 40 of 2800 mails this month.')
        ->assertSuccessful();

    config(['mail.budget.monthly' => 500]);
    mbaCount('mail-budget:monthly:2026-12', 12);

    $this->artisan('mail:check-budget')
        ->expectsOutput('Mail budget OK: 10 of 100 mails today, 12 of 500 mails this month, secondary sender: 5 of 90 mails today, secondary sender: 40 of 2800 mails this month.')
        ->assertSuccessful();

    expect(mbaSent())->toBe([]);
});

test('the secondary budgets are ignored and never read while the second sender is off', function (?string $mailer) {
    mbaBudget(100);
    config(['mail.secondary.mailer' => $mailer, 'mail.secondary.budget' => ['daily' => 90, 'hourly' => 10, 'monthly' => 2800]]);
    mbaCount('mail-budget:secondary:daily:2026-12-02', 90);

    $this->artisan('mail:check-budget')->assertSuccessful();

    expect(array_column(MailBudget::readings(), 'sender'))->each->toBe(MailSender::Main)
        ->and(mbaSent())->toBe([]);
})->with([null, '', 'array']);

test('readings list the main windows then the secondary ones, month last, with their sender', function () {
    mbaBudget(100, 10);
    config(['mail.budget.monthly' => 1000]);
    mbaSecondSender(90, 9, 2800);
    mbaCount('mail-budget:monthly:2026-12', 7);
    mbaCount('mail-budget:monthly:2026-11', 6);
    mbaCount('mail-budget:secondary:monthly:2026-12', 5);
    mbaCount('mail-budget:secondary:daily:2026-12-01', 4);

    $readings = array_map(
        fn (array $reading): string => implode('|', [$reading['sender']->value, $reading['window'], $reading['start']->format('Y-m-d H:i'), $reading['current'] ? 'now' : 'past', $reading['count'], $reading['budget']]),
        MailBudget::readings(),
    );

    expect($readings)->toBe([
        'main|daily|2026-12-02 00:00|now|0|100',
        'main|hourly|2026-12-02 10:00|now|0|10',
        'main|hourly|2026-12-02 09:00|past|0|10',
        'main|daily|2026-12-01 00:00|past|0|100',
        'main|monthly|2026-12-01 00:00|now|7|1000',
        'main|monthly|2026-11-01 00:00|past|6|1000',
        'secondary|daily|2026-12-02 00:00|now|0|90',
        'secondary|hourly|2026-12-02 10:00|now|0|9',
        'secondary|hourly|2026-12-02 09:00|past|0|9',
        'secondary|daily|2026-12-01 00:00|past|4|90',
        'secondary|monthly|2026-12-01 00:00|now|5|2800',
        'secondary|monthly|2026-11-01 00:00|past|0|2800',
    ]);
});

test('the alert leaves through the main sender even when the second one is on and spent', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    Notification::swap(new ChannelManager(app()));
    mbaSecondSender(daily: 10);
    mbaCount('mail-budget:secondary:daily:2026-12-18', 10);

    $this->artisan('mail:check-budget')->assertSuccessful();

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(1)
        ->and(Mail::mailer('second')->getSymfonyTransport()->messages())->toHaveCount(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(10);
});
