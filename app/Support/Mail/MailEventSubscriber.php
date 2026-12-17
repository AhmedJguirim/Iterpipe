<?php

namespace App\Support\Mail;

use App\Enums\MailSender;
use Illuminate\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one line to the daily `mail` log per sent mail (`mail.sent`), per failed attempt (`mail.failed`) and per mail
 * the send budget refused (`mail.skipped`, FEAT-184): the mailable or notification class, the mailer that carried the
 * mail (for a failure, the mailer its class goes through, FEAT-243), the Message-ID (sent), the exception class (failed) or the priority and budget window (skipped). It never
 * holds an address, a subject, a body, a token or the exception message (SMTP errors quote the address), and a logging
 * failure is reported but never thrown, so a mail that left the server is never retried because of its log line. It
 * also adds the "About us" footer (`MailFooter`) to the mails the main sender carries, just before they go.
 */
class MailEventSubscriber
{
    public const string CHANNEL = 'mail';

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            MessageSending::class => 'handleMessageSending',
            MessageSent::class => 'handleMessageSent',
            NotificationFailed::class => 'handleNotificationFailed',
            JobExceptionOccurred::class => 'handleJobExceptionOccurred',
        ];
    }

    /**
     * Counts the mail (once per person in To, Cc and Bcc) against the send budget of the sender whose mailer carries it
     * (FEAT-243) and cancels the send (returning false) when its priority is over
     * budget; the mail is skipped, never retried, and leaves one `mail.skipped` line without address. It must return
     * null, never true, when the mail may go: the dispatcher stops at the first non-null answer. A cache failure lets
     * the mail go. Whenever the mail may go (both `null` answers) a mail carried by the main sender also gets the
     * "About us" footer (FEAT-244); a refused mail is left alone.
     */
    public function handleMessageSending(MessageSending $event): ?bool
    {
        try {
            $class = $event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? 'unknown';
            $class = is_string($class) ? $class : 'unknown';
            $mailer = $this->carryingMailer($event->data);
            $priority = MailBudget::priorityOf($class);
            $recipients = max(1, count($event->message->getTo()) + count($event->message->getCc()) + count($event->message->getBcc()));
            $window = MailBudget::claim($priority, $recipients, MailSenders::senderOfMailer($mailer));
        } catch (Throwable $exception) {
            report($exception);
            $this->addFooter($event);

            return null;
        }

        if ($window === null) {
            $this->addFooter($event);

            return null;
        }

        try {
            Log::channel(self::CHANNEL)->notice('mail.skipped', [
                'mail' => $class,
                'mailer' => $mailer,
                'priority' => $priority->value,
                'window' => $window,
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }

        return false;
    }

    /**
     * Adds the footer when the mailer that really carries the message belongs to the main sender (the second sender's
     * mail never has it). Any failure is reported and the mail leaves without the footer: it must never block a mail.
     */
    private function addFooter(MessageSending $event): void
    {
        try {
            if (MailSenders::senderOfMailer($this->carryingMailer($event->data)) === MailSender::Main) {
                MailFooter::addTo($event->message);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function handleMessageSent(MessageSent $event): void
    {
        try {
            $class = $event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? 'unknown';

            Log::channel(self::CHANNEL)->info('mail.sent', [
                'mail' => is_string($class) ? $class : 'unknown',
                'mailer' => $this->carryingMailer($event->data),
                'message_id' => $event->sent->getMessageId(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function handleNotificationFailed(NotificationFailed $event): void
    {
        try {
            if ($event->channel !== 'mail') {
                return;
            }

            $this->logFailure($event->notification::class, $event->data['exception'] ?? null);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function handleJobExceptionOccurred(JobExceptionOccurred $event): void
    {
        try {
            $payload = $event->job->payload();

            if (($payload['data']['commandName'] ?? null) !== SendQueuedMailable::class) {
                return;
            }

            $displayName = $payload['displayName'] ?? null;

            $this->logFailure(is_string($displayName) ? $displayName : 'unknown', $event->exception);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The mailer that really carries the mail: the framework sets it in the event data after the mailable's own data;
     * a missing or non-string value means the default mailer.
     *
     * @param  array<string, mixed>  $data
     */
    private function carryingMailer(array $data): string
    {
        $mailer = $data['mailer'] ?? null;

        return is_string($mailer) && $mailer !== '' ? $mailer : (string) config('mail.default');
    }

    protected function logFailure(string $class, mixed $exception): void
    {
        Log::channel(self::CHANNEL)->warning('mail.failed', [
            'mail' => $class,
            'mailer' => MailSenders::mailerFor($class),
            'error' => $exception instanceof Throwable ? $exception::class : 'unknown',
        ]);
    }
}
