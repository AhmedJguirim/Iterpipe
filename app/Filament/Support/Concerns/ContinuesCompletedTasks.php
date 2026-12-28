<?php

namespace App\Filament\Support\Concerns;

use App\Filament\Actions\LogActivityAction;
use App\Filament\Actions\QuickTaskAction;
use App\Filament\Support\CompletedTask;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Livewire\Attributes\On;

/**
 * Opens the windows offered by the "Task marked as done" notification, on every component that has a Mark Done button.
 */
trait ContinuesCompletedTasks
{
    public function logTaskActivityAction(): Action
    {
        return LogActivityAction::forCompletedTask();
    }

    public function scheduleNextTaskAction(): Action
    {
        return QuickTaskAction::makeAfterCompletedTask();
    }

    #[On('logTaskActivity')]
    public function openLogTaskActivity(int $task): void
    {
        $this->openTaskContinuation('logTaskActivity', $task, CompletedTask::canLogActivity(CompletedTask::find($task)));
    }

    #[On('scheduleNextTask')]
    public function openScheduleNextTask(int $task): void
    {
        $this->openTaskContinuation('scheduleNextTask', $task, CompletedTask::canScheduleNext(CompletedTask::find($task)));
    }

    private function openTaskContinuation(string $action, int $task, bool $isAvailable): void
    {
        if (! $isAvailable) {
            Notification::make()
                ->title('This is no longer possible for this task')
                ->body('The task was reopened or deleted, its contact was deleted, or your access changed.')
                ->warning()
                ->send();

            return;
        }

        $this->mountAction($action, ['task' => $task]);
    }
}
