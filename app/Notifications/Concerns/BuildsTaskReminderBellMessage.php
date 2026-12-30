<?php

namespace App\Notifications\Concerns;

use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Organization;
use App\Models\User;
use App\Support\LocalTime;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Shared by the task reminder notifications: the message they leave in the Filament bell, and the link to the task.
 */
trait BuildsTaskReminderBellMessage
{
    /**
     * The stored row of a reminder, in the format the bell lists. One bell shows the messages of every organization of
     * the user, so the body names the task's organization.
     *
     * @return array<string, mixed>
     */
    protected function bellMessage(object $notifiable, string $title, string $status, Heroicon $icon, string $when): array
    {
        $dueAt = LocalTime::format($this->task->due_at, 'M j, Y g:i A', Organization::validTimezoneOrUtc($this->organization->timezone));

        $notification = Notification::make()
            ->title(NotificationText::plain($title))
            ->body(NotificationText::plain('The task "'.$this->task->title.'" in '.$this->organization->name.' '.$when.' '.$dueAt.'.'))
            ->status($status)
            ->icon($icon)
            ->actions([$this->bellButton($notifiable)]);

        return [
            ...$notification->getDatabaseMessage(),
            'task_id' => $this->task->getKey(),
            'organization_id' => $this->organization->getKey(),
            'notification_key' => $this->notificationKey,
        ];
    }

    protected function getTaskEditUrl(): string
    {
        return TaskResource::getUrl('edit', ['record' => $this->task], panel: 'admin', tenant: $this->organization);
    }

    /**
     * "Open task" for who may edit the task. A viewer may not open the edit page, so they get the task list: "My tasks"
     * when the task is assigned to them, else all the tasks.
     */
    private function bellButton(object $notifiable): Action
    {
        if ($notifiable instanceof User && Gate::forUser($notifiable)->allows('update', $this->task)) {
            return Action::make('open')->label('Open task')->url($this->getTaskEditUrl());
        }

        $isAssignee = $notifiable instanceof User && (int) $this->task->owner_id === (int) $notifiable->getKey();

        return Action::make($isAssignee ? 'seeMine' : 'seeAll')
            ->label($isAssignee ? 'See my tasks' : 'See all tasks')
            ->url(TaskResource::getUrl('index', ['tab' => $isAssignee ? 'mine' : 'all'], panel: 'admin', tenant: $this->organization));
    }
}
