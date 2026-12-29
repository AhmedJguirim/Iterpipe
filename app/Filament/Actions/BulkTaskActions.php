<?php

namespace App\Filament\Actions;

use App\Enums\TaskStatus;
use App\Filament\Resources\Tasks\Schemas\TaskForm;
use App\Models\Task;
use App\Support\LocalTime;
use App\Support\NotificationText;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The bulk "Mark done" and "Reschedule" of the tasks list. Both change only the selected tasks that are still pending,
 * one model update each (so model events fire) in one transaction, show one notification, and refuse the whole run
 * above `MAX_TASKS` selected tasks.
 */
final class BulkTaskActions
{
    public const int MAX_TASKS = 100;

    public static function markDone(): BulkAction
    {
        return self::bulkUpdateAction('markTasksDone')
            ->label('Mark done')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Mark tasks as done')
            ->modalDescription('Every selected task that is still pending will be marked as done. To undo this, you have to reopen each task.')
            ->modalSubmitActionLabel('Mark done')
            ->action(function (BulkAction $action): void {
                $selection = self::splitSelection($action);

                if ($selection === null) {
                    return;
                }

                self::updateEach($selection['pending'], ['status' => TaskStatus::Done]);

                $count = $selection['pending']->count();
                $skipped = $selection['doneCount'];

                self::succeed(
                    "Marked {$count} ".Str::plural('task', $count).' as done',
                    match ($skipped) {
                        0 => null,
                        1 => '1 task was already done.',
                        default => "{$skipped} tasks were already done.",
                    },
                );
            });
    }

    public static function reschedule(): BulkAction
    {
        return self::bulkUpdateAction('rescheduleTasks')
            ->label('Reschedule')
            ->icon(Heroicon::OutlinedClock)
            ->modalHeading('Reschedule tasks')
            ->modalDescription('Every selected task that is still pending gets this date and time.')
            ->modalSubmitActionLabel('Reschedule')
            ->schema([TaskForm::snoozeDueAtPicker()])
            ->extraModalWindowAttributes(['class' => 'snooze-window'])
            ->action(function (BulkAction $action, array $data): void {
                $selection = self::splitSelection($action);

                if ($selection === null) {
                    return;
                }

                self::updateEach($selection['pending'], ['due_at' => $data['due_at']]);

                $count = $selection['pending']->count();
                $skipped = $selection['doneCount'];
                $moment = LocalTime::format(Carbon::parse($data['due_at'], 'UTC'), 'M j, Y g:i A');

                self::succeed(
                    "Rescheduled {$count} ".Str::plural('task', $count)." to {$moment}",
                    match ($skipped) {
                        0 => null,
                        1 => '1 done task was left as it is.',
                        default => "{$skipped} done tasks were left as they are.",
                    },
                );
            });
    }

    /**
     * A bulk action for the users who can update tasks, on the selected tasks they can update.
     */
    private static function bulkUpdateAction(string $name): BulkAction
    {
        return BulkAction::make($name)
            ->authorize('updateAny')
            ->authorizeIndividualRecords('update')
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The pending tasks of the selection and the number of done ones left aside. Null when there is nothing to change,
     * after telling the user why. The cap is checked on a count, before any task is loaded.
     *
     * @return array{pending: Collection<int, Task>, doneCount: int}|null
     */
    private static function splitSelection(BulkAction $action): ?array
    {
        $selectedCount = $action->getSelectedRecordsQuery()->count();

        if ($selectedCount > self::MAX_TASKS) {
            self::warn('Too many tasks selected', 'Select at most '.self::MAX_TASKS." tasks at a time. You selected {$selectedCount}. Nothing was changed.");

            return null;
        }

        $tasks = $action->getIndividuallyAuthorizedSelectedRecords()->collect();
        $pending = $tasks->filter(fn (Task $task): bool => $task->status === TaskStatus::Pending);

        if ($pending->isEmpty()) {
            self::warn('No task was changed', $tasks->isEmpty()
                ? 'The selected tasks are no longer in this list.'
                : 'The selected tasks are already done.');

            return null;
        }

        return ['pending' => $pending, 'doneCount' => $tasks->count() - $pending->count()];
    }

    /**
     * @param  Collection<int, Task>  $tasks
     * @param  array<string, mixed>  $attributes
     */
    private static function updateEach(Collection $tasks, array $attributes): void
    {
        DB::transaction(function () use ($tasks, $attributes): void {
            foreach ($tasks as $task) {
                $task->update($attributes);
            }
        });
    }

    private static function succeed(string $title, ?string $body): void
    {
        $notification = Notification::make()
            ->title(NotificationText::plain($title))
            ->success();

        if ($body !== null) {
            $notification->body(NotificationText::plain($body));
        }

        $notification->send();
    }

    private static function warn(string $title, string $body): void
    {
        Notification::make()
            ->title(NotificationText::plain($title))
            ->body(NotificationText::plain($body))
            ->warning()
            ->send();
    }
}
