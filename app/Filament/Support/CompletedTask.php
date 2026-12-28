<?php

namespace App\Filament\Support;

use App\Enums\TaskStatus;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Activity;
use App\Models\Task;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Marks a task done in one click and offers what usually comes next: logging what happened and scheduling the next task.
 */
final class CompletedTask
{
    public static function complete(Task $task): void
    {
        $task->update([
            'status' => TaskStatus::Done,
            'completed_at' => now(),
        ]);

        $offers = array_values(array_filter([
            self::canLogActivity($task) ? self::logActivityOffer($task) : null,
            self::canScheduleNext($task) ? self::scheduleNextOffer($task) : null,
        ]));

        Notification::make()
            ->title('Task marked as done')
            ->body(NotificationText::plain(Str::limit($task->title, 60)))
            ->success()
            ->seconds($offers === [] ? 6 : 10)
            ->actions($offers)
            ->send();
    }

    /**
     * The task a browser-sent id points to: done, in the current organization, and editable by the user. Null otherwise.
     */
    public static function find(mixed $key): ?Task
    {
        $key = RecordKeyStateCast::toKey($key);
        $task = $key === null ? null : Task::query()->where('status', TaskStatus::Done)->find($key);

        return $task !== null && Auth::user()?->can('update', $task) ? $task : null;
    }

    /**
     * An activity needs a live contact or a deal (a deleted, merged or erased contact is not loaded by the relation).
     */
    public static function canLogActivity(?Task $task): bool
    {
        return $task !== null
            && ($task->contact !== null || $task->deal !== null)
            && (Auth::user()?->can('create', Activity::class) ?? false);
    }

    /**
     * A task that never had a contact can be continued; one whose contact was deleted, merged or erased cannot.
     */
    public static function canScheduleNext(?Task $task): bool
    {
        return $task !== null
            && ($task->contact_id === null || $task->contact !== null)
            && (Auth::user()?->can('create', Task::class) ?? false);
    }

    public static function scheduleNextOffer(Task $task): Action
    {
        return Action::make('scheduleNextTask')
            ->label('Schedule next task')
            ->icon(Heroicon::OutlinedPlus)
            ->button()
            ->color('gray')
            ->dispatch('scheduleNextTask', ['task' => $task->getKey()])
            ->close();
    }

    private static function logActivityOffer(Task $task): Action
    {
        return Action::make('logTaskActivity')
            ->label('Log what happened')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->button()
            ->dispatch('logTaskActivity', ['task' => $task->getKey()])
            ->close();
    }
}
