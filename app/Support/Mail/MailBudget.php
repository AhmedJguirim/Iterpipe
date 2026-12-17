<?php

namespace App\Support\Mail;

use App\Enums\MailPriority;
use App\Enums\MailSender;
use App\Mail\ContactMail;
use App\Mail\InvoiceMail;
use App\Mail\OrganizationInvitationMail;
use App\Mail\QuoteMail;
use App\Notifications\AccountSecurityNotification;
use App\Notifications\ConfirmNewEmailAddress;
use App\Notifications\DiskSpaceAlertNotification;
use App\Notifications\MailBudgetAlertNotification;
use App\Notifications\QueuedResetPassword;
use App\Notifications\QueuedVerifyEmail;
use App\Notifications\QueueWaitAlertNotification;
use App\Notifications\SecurityOwnerAlertNotification;
use App\Notifications\TaskDailyDigestNotification;
use App\Notifications\TaskDueSoonNotification;
use App\Notifications\TaskOverdueNotification;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The send budgets (FEAT-184, FEAT-243): how many mails each sender sends per UTC month, day and hour. The main sender
 * is set with `MAIL_MONTHLY_BUDGET` / `MAIL_DAILY_BUDGET` / `MAIL_HOURLY_BUDGET`, the optional second sender (quote
 * emails and emails to contacts) with `MAIL_SECONDARY_*_BUDGET`, each below its service's quota (0 = no budget for that
 * window, which is then neither counted nor checked). While the second sender is off, every call uses the main one, so
 * its keys and counters are never touched. The two senders never share a counter: a spent budget of one cannot refuse
 * a mail of the other. Every mail class has a priority: Critical (security and sign-in mail) is counted but never
 * refused, Standard (invitations and any unclassified mail) is refused once a budget is spent, Low (task mail) is
 * refused from 80 % of a budget. The windows are fixed UTC calendar windows, checked month first, then day, then hour,
 * so a spent month never answers "try again after midnight". Counters live in the cache through the RateLimiter and
 * are incremented first, then compared with the limit, so parallel workers cannot pass the same count; a refused claim
 * gives back what it counted, on the exact keys it incremented (every key holds its date, so no later window is
 * touched). A mail that fails at the transport after being counted is not given back. `readings()` exposes the
 * counters read-only (this month, today, this hour and the previous ones) so `mail:check-budget` can mail the owner
 * when a window reaches the 80 % alert level (FEAT-185).
 */
final class MailBudget
{
    public const int LOW_PRIORITY_PERCENT = 80;

    private const int DAILY_TTL_SECONDS = 172800;

    private const int HOURLY_TTL_SECONDS = 7200;

    private const int MONTHLY_TTL_SECONDS = 5356800;

    private const array WINDOWS = ['monthly', 'daily', 'hourly'];

    /**
     * Every mail class the app sends and its priority; a class missing here is Standard, and a test fails when a new
     * class in `app/Notifications` or `app/Mail` is not listed.
     *
     * @var array<class-string, MailPriority>
     */
    public const array PRIORITIES = [
        QueuedVerifyEmail::class => MailPriority::Critical,
        ConfirmNewEmailAddress::class => MailPriority::Critical,
        QueuedResetPassword::class => MailPriority::Critical,
        AccountSecurityNotification::class => MailPriority::Critical,
        SecurityOwnerAlertNotification::class => MailPriority::Critical,
        DiskSpaceAlertNotification::class => MailPriority::Critical,
        QueueWaitAlertNotification::class => MailPriority::Critical,
        MailBudgetAlertNotification::class => MailPriority::Critical,
        OrganizationInvitationMail::class => MailPriority::Standard,
        InvoiceMail::class => MailPriority::Standard,
        QuoteMail::class => MailPriority::Standard,
        ContactMail::class => MailPriority::Standard,
        TaskDueSoonNotification::class => MailPriority::Low,
        TaskOverdueNotification::class => MailPriority::Low,
        TaskDailyDigestNotification::class => MailPriority::Low,
    ];

    public static function priorityOf(string $mailClass): MailPriority
    {
        return self::PRIORITIES[$mailClass] ?? MailPriority::Standard;
    }

    /**
     * Counts one mail of this priority in every window of the sender that has a budget, unless one is over its limit.
     * Each counter is incremented first and the returned count compared, so a refused call gives back what it counted
     * on the same keys. A mail to several people (To, Cc and Bcc) counts once per recipient (`$amount`, FEAT-195).
     *
     * @return string|null the refused window (`monthly`, then `daily`, then `hourly`), null when the mail was counted and may go
     */
    public static function claim(MailPriority $priority, int $amount = 1, MailSender $sender = MailSender::Main): ?string
    {
        $sender = MailSenders::effective($sender);
        $incremented = [];

        foreach (self::windows($sender) as $window => $budget) {
            $key = self::key($window, $sender);
            $ttl = self::ttl($window);
            $count = RateLimiter::increment($key, $ttl, $amount);
            $incremented[] = [$key, $ttl];
            $limit = self::limit($priority, $budget);

            if ($limit !== null && $count > $limit) {
                foreach ($incremented as [$incrementedKey, $incrementedTtl]) {
                    RateLimiter::decrement($incrementedKey, $incrementedTtl, $amount);
                }

                return $window;
            }
        }

        return null;
    }

    /**
     * Reads the counters without writing: the window in which the next mail of this priority (to `$amount` people) would be refused.
     *
     * @return string|null `monthly`, `daily`, `hourly`, or null when there is room for `$amount` more mails
     */
    public static function roomFor(MailPriority $priority, int $amount = 1, MailSender $sender = MailSender::Main): ?string
    {
        $sender = MailSenders::effective($sender);

        foreach (self::windows($sender) as $window => $budget) {
            $limit = self::limit($priority, $budget);

            if ($limit !== null && RateLimiter::attempts(self::key($window, $sender)) + $amount > $limit) {
                return $window;
            }
        }

        return null;
    }

    /**
     * Reads the counters without writing, for every window that has a positive budget. Per sender: daily today, hourly
     * this hour, hourly the previous hour, daily yesterday, then this month and the previous month (the previous
     * windows let a crossing in the last minutes of a window still be seen by the next run). The main sender comes
     * first; the second sender follows only while it is on.
     *
     * @return list<array{sender: MailSender, window: 'daily'|'hourly'|'monthly', start: CarbonImmutable, current: bool, count: int, budget: int}>
     */
    public static function readings(): array
    {
        $now = CarbonImmutable::now()->utc();
        $starts = [
            ['daily', $now->startOfDay(), true],
            ['hourly', $now->startOfHour(), true],
            ['hourly', $now->startOfHour()->subHour(), false],
            ['daily', $now->startOfDay()->subDay(), false],
            ['monthly', $now->startOfMonth(), true],
            ['monthly', $now->startOfMonth()->subMonth(), false],
        ];
        $readings = [];

        foreach ([MailSender::Main, MailSender::Secondary] as $sender) {
            if (MailSenders::effective($sender) !== $sender) {
                continue;
            }

            $windows = self::windows($sender);

            foreach ($starts as [$window, $start, $current]) {
                if (! isset($windows[$window])) {
                    continue;
                }

                $readings[] = [
                    'sender' => $sender,
                    'window' => $window,
                    'start' => $start,
                    'current' => $current,
                    'count' => (int) RateLimiter::attempts(self::key($window, $sender, $start)),
                    'budget' => $windows[$window],
                ];
            }
        }

        return $readings;
    }

    /**
     * Whether a window's count has reached the point where task mail starts being skipped (80 % of its budget).
     */
    public static function isAtAlertLevel(int $count, int $budget): bool
    {
        return $count > 0 && $count * 100 >= $budget * self::LOW_PRIORITY_PERCENT;
    }

    public static function refusalMessage(string $window): string
    {
        return match ($window) {
            'monthly' => 'The app has reached its email limit for this month. Try again after midnight UTC on the 1st.',
            'daily' => 'The app has reached its email limit for today. Try again after midnight UTC.',
            default => 'The app has reached its email limit for this hour. Try again in an hour.',
        };
    }

    /**
     * @return array<string, int> the windows of this sender that have a positive budget, `monthly` first, then `daily`, then `hourly`
     */
    private static function windows(MailSender $sender): array
    {
        $windows = [];

        foreach (self::WINDOWS as $window) {
            $budget = (int) config($sender === MailSender::Secondary ? "mail.secondary.budget.{$window}" : "mail.budget.{$window}");

            if ($budget > 0) {
                $windows[$window] = $budget;
            }
        }

        return $windows;
    }

    private static function limit(MailPriority $priority, int $budget): ?int
    {
        return match ($priority) {
            MailPriority::Critical => null,
            MailPriority::Standard => $budget,
            MailPriority::Low => intdiv($budget * self::LOW_PRIORITY_PERCENT, 100),
        };
    }

    private static function key(string $window, MailSender $sender, ?CarbonInterface $at = null): string
    {
        $now = ($at ?? now())->copy()->utc();
        $prefix = $sender === MailSender::Secondary ? 'mail-budget:secondary:' : 'mail-budget:';

        return $prefix.match ($window) {
            'monthly' => 'monthly:'.$now->format('Y-m'),
            'daily' => 'daily:'.$now->format('Y-m-d'),
            default => 'hourly:'.$now->format('Y-m-d\TH'),
        };
    }

    private static function ttl(string $window): int
    {
        return match ($window) {
            'monthly' => self::MONTHLY_TTL_SECONDS,
            'daily' => self::DAILY_TTL_SECONDS,
            default => self::HOURLY_TTL_SECONDS,
        };
    }
}
