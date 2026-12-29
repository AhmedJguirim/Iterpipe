<?php

namespace App\Observers;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;

class TaskObserver
{
    /**
     * Keeps the completion date consistent with the status on every save: a task that becomes Done gets the date given in the same save, or now; a task that is not Done has none; a task that was already Done keeps its date as it is. Who completed it follows the same rule: a task that becomes Done gets the user given in the same save, or the signed-in one; a task that is not Done has none; a task that was already Done keeps the one it has.
     */
    public function saving(Task $task): void
    {
        if ($task->status !== TaskStatus::Done) {
            $task->completed_at = null;
            $task->completed_by = null;

            return;
        }

        if (! $task->isDirty('status')) {
            return;
        }

        if ($task->completed_at === null || ! $task->isDirty('completed_at')) {
            $task->completed_at = now();
        }

        if (! $task->isDirty('completed_by')) {
            $task->completed_by = Auth::id();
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
