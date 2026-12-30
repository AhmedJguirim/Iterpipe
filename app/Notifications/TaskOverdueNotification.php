<?php

namespace App\Notifications;

use App\Jobs\Middleware\WithTenantContext;
use App\Models\Organization;
use App\Models\Task;
use App\Notifications\Concerns\BuildsTaskReminderBellMessage;
use App\Notifications\Concerns\RespectsTaskReminderMailSetting;
use App\Support\LocalTime;
use Filament\Support\Icons\Heroicon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TaskOverdueNotification extends Notification implements ShouldQueue
{
    use BuildsTaskReminderBellMessage, Queueable, RespectsTaskReminderMailSetting;

    public function __construct(
        public Task $task,
        public Organization $organization,
        public string $notificationKey,
    ) {}

    /**
     * Runs the delivery in the task's organization, so what the mail or the database payload loads is scoped to it.
     *
     * @return array<int, object>
     */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new WithTenantContext($this->task->organization_id)];
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (config('tasks.notifications.send_email') && $this->mailsTaskRemindersTo($notifiable)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Task overdue: '.$this->task->title)
            ->line('Your task "'.$this->task->title.'" is overdue.')
            ->line('Due date: '.LocalTime::format($this->task->due_at, 'M j, Y g:i A', Organization::validTimezoneOrUtc($this->organization->timezone)))
            ->action('Open Task', $this->getTaskEditUrl());

        return $this->withUnsubscribeLink($mail, $notifiable);
    }

    /**
     * Get the database representation of the notification, as shown in the panel's bell.
     *
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->bellMessage($notifiable, 'Task overdue', 'danger', Heroicon::OutlinedExclamationTriangle, 'is overdue since');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
