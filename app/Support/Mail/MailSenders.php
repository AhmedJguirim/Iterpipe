<?php

namespace App\Support\Mail;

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

/**
 * The one place that says which sending service carries which mail class (FEAT-243). The second sender is on only
 * while `MAIL_SECONDARY_MAILER` names a mailer other than the default one; while it is off every class uses the default
 * mailer, the main From address and the main budget, so an install without a second sender behaves as before. The
 * mailer is chosen when the mail is delivered, never when it is queued, and nothing ever moves to the other sender:
 * a failed send is retried on the same one. The browser never chooses a sender, only the mail class does.
 */
final class MailSenders
{
    /**
     * Every mail class the app sends and its sender; a class missing here counts as Main, and a test fails when a new
     * class in `app/Notifications` or `app/Mail` is not listed.
     *
     * @var array<class-string, MailSender>
     */
    public const array SENDERS = [
        QueuedVerifyEmail::class => MailSender::Main,
        ConfirmNewEmailAddress::class => MailSender::Main,
        QueuedResetPassword::class => MailSender::Main,
        AccountSecurityNotification::class => MailSender::Main,
        SecurityOwnerAlertNotification::class => MailSender::Main,
        DiskSpaceAlertNotification::class => MailSender::Main,
        QueueWaitAlertNotification::class => MailSender::Main,
        MailBudgetAlertNotification::class => MailSender::Main,
        OrganizationInvitationMail::class => MailSender::Main,
        InvoiceMail::class => MailSender::Main,
        QuoteMail::class => MailSender::Secondary,
        ContactMail::class => MailSender::Secondary,
        TaskDueSoonNotification::class => MailSender::Main,
        TaskOverdueNotification::class => MailSender::Main,
        TaskDailyDigestNotification::class => MailSender::Main,
    ];

    public static function senderOf(string $mailClass): MailSender
    {
        return self::SENDERS[$mailClass] ?? MailSender::Main;
    }

    /**
     * Main while the second sender is off, so its budgets and counters are never touched.
     */
    public static function effective(MailSender $sender): MailSender
    {
        return self::secondaryMailer() === null ? MailSender::Main : $sender;
    }

    /**
     * Which sender a mailer belongs to: Secondary only for the configured second mailer.
     */
    public static function senderOfMailer(string $mailer): MailSender
    {
        $secondary = self::secondaryMailer();

        return $secondary !== null && $mailer === $secondary ? MailSender::Secondary : MailSender::Main;
    }

    /**
     * The mailer that must carry this class: the second mailer for a Secondary class while it is on, else the default.
     */
    public static function mailerFor(string $mailClass): string
    {
        $secondary = self::secondaryMailer();

        if ($secondary !== null && self::senderOf($mailClass) === MailSender::Secondary) {
            return $secondary;
        }

        return (string) config('mail.default');
    }

    /**
     * The From address of this class: the second sender's own address when it carries the class and has one, else the main one.
     */
    public static function fromAddress(string $mailClass): string
    {
        $secondaryAddress = config('mail.secondary.from_address');

        if (
            self::effective(self::senderOf($mailClass)) === MailSender::Secondary
            && is_string($secondaryAddress)
            && $secondaryAddress !== ''
        ) {
            return $secondaryAddress;
        }

        return (string) config('mail.from.address');
    }

    private static function secondaryMailer(): ?string
    {
        $mailer = config('mail.secondary.mailer');

        if (! is_string($mailer) || $mailer === '' || $mailer === (string) config('mail.default')) {
            return null;
        }

        return $mailer;
    }
}
