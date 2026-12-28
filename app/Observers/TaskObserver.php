<?php

namespace App\Observers;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;

class TaskObserver
{
    /**
     * Keeps the completion date consistent with the status on every save: a task that becomes Done gets the date given in the same save, or now; a task that is not Done has none; a task that was already Done keeps its date as it is.
     */
    public function saving(Task $task): void
    {
        if ($task->status !== TaskStatus::Done) {
            $task->completed_at = null;

            return;
        }

        if ($task->isDirty('status') && ($task->completed_at === null || ! $task->isDirty('completed_at'))) {
            $task->completed_at = now();
        }
    }

    public function creating(Task $task): void
    {
        if (! $task->organization_id && $organizationId = app(TenantContext::class)->id()) {
            $task->organization_id = $organizationId;
        }

        $authUserId = Auth::id();

        if (! $task->created_by && $authUserId) {
            $task->created_by = $authUserId;
        }

        if (! $task->status) {
            $task->status = TaskStatus::Pending;
        }
    }
}
