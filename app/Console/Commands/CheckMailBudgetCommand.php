<?php

namespace App\Console\Commands;

use App\Enums\MailSender;
use App\Notifications\MailBudgetAlertNotification;
use App\Support\Mail\MailBudget;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Mails the person running the app when the mails counted in a UTC month, day or hour reach 80 % of the budget of the
 * main sender or of the second sender (FEAT-185, FEAT-243). One alert per slot: a day for the day and hour windows of a
 * sender, a month for its monthly window; at most one mail per run, so the next run (five minutes later) sends the
 * next one. Run every five minutes by the scheduler; a slot is an atomic Cache::add.
 */
class CheckMailBudgetCommand extends Command
{
    protected $signature = 'mail:check-budget';

    protected $description = 'Mail the app owner when the mails sent in a UTC month, day or hour reach 80% of a mail budget';

    public function handle(): int
    {
        try {
            $readings = MailBudget::readings();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Could not read the mail budget counters; no mail budget check done.');

            return self::FAILURE;
        }

        if ($readings === []) {
            $this->info('No mail budget is set (MAIL_DAILY_BUDGET and MAIL_HOURLY_BUDGET are 0); no check done.');

            return self::SUCCESS;
        }

        $alerting = array_values(array_filter(
            $readings,
            fn (array $reading): bool => MailBudget::isAtAlertLevel($reading['count'], $reading['budget']),
        ));

        if ($alerting === []) {
            $this->info('Mail budget OK: '.$this->summary($readings).'.');

            return self::SUCCESS;
        }

        $email = config('security.owner_alerts.email');

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('SECURITY_OWNER_ALERTS_EMAIL is not a valid email address; no mail budget alert sent.');

            return self::FAILURE;
        }

        foreach ($alerting as $reading) {
            $key = $this->slotKey($reading);
            $claim = $this->claim($key, $reading['window'] === 'monthly' ? 62 : 2);

            if ($claim === 'alreadySent') {
                continue;
            }

            return $this->send($email, $reading, $key, $claim);
        }

        $first = $alerting[0];
        $prefix = $first['sender'] === MailSender::Secondary ? 'The secondary mail budget alert' : 'The mail budget alert';
        $this->info("{$prefix} for ".$first['start']->format($first['window'] === 'monthly' ? 'Y-m' : 'Y-m-d').' was already sent.');

        return self::SUCCESS;
    }

    /**
     * @param  array{sender: MailSender, window: 'daily'|'hourly'|'monthly', start: CarbonImmutable, current: bool, count: int, budget: int}  $reading
     */
    private function send(string $email, array $reading, string $key, string $claim): int
    {
        try {
            Notification::route('mail', $email)->notify(new MailBudgetAlertNotification(
                $reading['window'],
                $reading['start'],
                $reading['count'],
                $reading['budget'],
                $reading['sender'],
            ));
        } catch (Throwable $exception) {
            if ($claim === 'claimed') {
                $this->giveBack($key);
            }

            report($exception);
            $this->error('The mail budget alert could not be sent.');

            return self::FAILURE;
        }

        $percent = intdiv($reading['count'] * 100, $reading['budget']);
        $day = $reading['start']->format('Y-m-d');
        $when = match ($reading['window']) {
            'monthly' => $reading['start']->format('Y-m'),
            'daily' => $day,
            default => $day.' '.$reading['start']->format('H:i').' UTC',
        };
        $label = $reading['sender'] === MailSender::Secondary ? 'Secondary mail budget alert' : 'Mail budget alert';
        $this->info("{$label} sent to the owner address: {$reading['count']} of {$reading['budget']} mails for {$when} ({$percent}%).");

        return self::SUCCESS;
    }

    /**
     * @param  list<array{sender: MailSender, window: 'daily'|'hourly'|'monthly', start: CarbonImmutable, current: bool, count: int, budget: int}>  $readings
     */
    private function summary(array $readings): string
    {
        return collect($readings)
            ->filter(fn (array $reading): bool => $reading['current'])
            ->map(fn (array $reading): string => ($reading['sender'] === MailSender::Secondary ? 'secondary sender: ' : '').match ($reading['window']) {
                'monthly' => "{$reading['count']} of {$reading['budget']} mails this month",
                'daily' => "{$reading['count']} of {$reading['budget']} mails today",
                default => "{$reading['count']} of {$reading['budget']} mails this hour",
            })
            ->implode(', ');
    }

    /**
     * The slot of one alert: the day for a sender's daily and hourly windows, the month for its monthly window.
     *
     * @param  array{sender: MailSender, window: 'daily'|'hourly'|'monthly', start: CarbonImmutable, current: bool, count: int, budget: int}  $reading
     */
    private function slotKey(array $reading): string
    {
        $prefix = $reading['sender'] === MailSender::Secondary ? 'mail-budget-alert:secondary:' : 'mail-budget-alert:';

        return $reading['window'] === 'monthly'
            ? $prefix.'monthly:'.$reading['start']->format('Y-m')
            : $prefix.$reading['start']->format('Y-m-d');
    }

    /**
     * Takes the slot for `$days` days. A cache that fails never blocks the alert: the mail goes out and the failure is reported.
     *
     * @return 'claimed'|'alreadySent'|'unguarded'
     */
    private function claim(string $key, int $days): string
    {
        try {
            return Cache::add($key, true, now()->addDays($days)) ? 'claimed' : 'alreadySent';
        } catch (Throwable $exception) {
            report($exception);

            return 'unguarded';
        }
    }

    private function giveBack(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
