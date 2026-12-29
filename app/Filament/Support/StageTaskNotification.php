<?php

namespace App\Filament\Support;

use App\Models\Task;
use App\Support\LocalTime;
use App\Support\NotificationText;
use Filament\Notifications\Notification;
use Livewire\Component;
use Livewire\Livewire;

/**
 * The message of a task a stage just created. Sent only from a Livewire component: jobs, commands, seeders and
 * controllers have nobody to tell.
 */
final class StageTaskNotification
{
    public static function send(Task $task): void
    {
        if (! Livewire::current() instanceof Component) {
            return;
        }

        $dueAt = LocalTime::format($task->due_at, 'M j, Y g:i A');

        Notification::make()
            ->title('Task created automatically')
            ->body(NotificationText::plain("\"{$task->title}\" is due {$dueAt} and ".self::assignment($task).'.'))
            ->success()
            ->send();
    }

    private static function assignment(Task $task): string
    {
        if ($task->owner_id === null) {
            return 'is not assigned to anyone';
        }

        if ($task->owner_id === auth()->id()) {
            return 'is assigned to you';
        }

        return "is assigned to {$task->owner?->name}";
    }
}
