<?php

namespace App\Filament\Support;

use App\Enums\TaskStatus;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Activity;
use App\Models\Contact;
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
        $task->update(['status' => TaskStatus::Done]);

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
     * Identifies what the "Log what happened" window copies from a task (its title and its live contact), to detect a change made after the window was opened.
     */
    public static function version(Task $task): string
    {
        return hash('sha256', json_encode([
            $task->getKey(),
            $task->getRawOriginal('title'),
            $task->getRawOriginal('contact_id'),
            $task->contact?->getKey(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The done task read again under a lock, or null when it changed since the window was opened. Call it inside a transaction.
     * The contact row is locked before the task (same order as ContactEraser), so an erasure cannot run between the check and the insert.
     */
    public static function lockUnchanged(Task $task, string $openedVersion): ?Task
    {
        if ($task->contact_id !== null) {
            Contact::withTrashed()->forOrganization($task->organization_id)->whereKey($task->contact_id)->lockForUpdate()->first();
        }

        $locked = Task::query()->where('status', TaskStatus::Done)->whereKey($task->getKey())->lockForUpdate()->first();

        return $locked !== null
            && $locked->contact_id === $task->contact_id
            && hash_equals(self::version($locked), $openedVersion) ? $locked : null;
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
