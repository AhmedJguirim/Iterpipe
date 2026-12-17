<?php

namespace App\Notifications;

use App\Enums\MailSender;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the person running the app that the mails sent in a UTC month, day or hour reached 80 % of the budget of the
 * main sender or of the second sender (FEAT-185, FEAT-243). It always leaves through the main sender. It is sent to an address, not to a user, and is deliberately not queued: it is the alert about mail
 * running out, so it must not wait behind the queue. It carries only config values and numbers.
 */
class MailBudgetAlertNotification extends Notification
{
    public function __construct(
        public string $window,
        public CarbonImmutable $start,
        public int $count,
        public int $budget,
        public MailSender $sender = MailSender::Main,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = config('app.name');
        $percent = intdiv($this->count * 100, $this->budget);
        $start = $this->start->utc();
        $secondary = $this->sender === MailSender::Secondary;
        $mails = $secondary ? 'secondary sender mails' : 'mails';

        $first = match ($this->window) {
            'monthly' => "{$name} has sent {$this->count} of its {$this->budget} {$mails} for {$start->format('Y-m')} (UTC), {$percent}% of the monthly budget.",
            'daily' => "{$name} has sent {$this->count} of its {$this->budget} {$mails} for {$start->format('Y-m-d')} (UTC), {$percent}% of the daily budget.",
            default => "{$name} has sent {$this->count} of its {$this->budget} {$mails} for the hour from {$start->format('H:i')} to {$start->addHour()->format('H:i')} UTC on {$start->format('Y-m-d')}, {$percent}% of the hourly budget.",
        };

        return (new MailMessage)
            ->subject(($secondary ? 'Secondary mail' : 'Mail')." budget {$percent}% used on {$name}")
            ->line($first)
            ->line($secondary
                ? 'The secondary sender carries quote emails and emails to contacts. At 100% they are refused until the budget starts again, and the person sending sees why. Sign-in and security mail, invitations, invoices and task mail use the main sender and are not affected.'
                : 'From 80% of a budget, task reminders, overdue mails and daily digests are skipped. At 100%, invitations are skipped too and admins who invite someone see a refusal. Sign-in and security mail is always sent.')
            ->line('Skipped mails are listed as mail.skipped in storage/logs/mail-YYYY-MM-DD.log. If this happens often, raise '.$this->budgetNames()." within your sending service's quota, or move to a larger plan.")
            ->line($this->slotText());
    }

    private function budgetNames(): string
    {
        if ($this->sender === MailSender::Secondary) {
            return 'MAIL_SECONDARY_DAILY_BUDGET, MAIL_SECONDARY_HOURLY_BUDGET or MAIL_SECONDARY_MONTHLY_BUDGET';
        }

        return $this->window === 'monthly' ? 'MAIL_MONTHLY_BUDGET' : 'MAIL_DAILY_BUDGET or MAIL_HOURLY_BUDGET';
    }

    private function slotText(): string
    {
        if ($this->window === 'monthly') {
            return "You get one alert for each month's budget.";
        }

        return $this->sender === MailSender::Secondary
            ? "You get at most one alert a day for the secondary sender's daily and hourly budgets."
            : 'You get at most one mail budget alert a day.';
    }
}
