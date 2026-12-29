<?php

namespace App\Services\Tasks;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Filament\Support\StageTaskNotification;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Creates the task a stage defines when a deal enters it. Called by DealObserver only. Bound as scoped, so no queue
 * worker keeps a skip from one job to the next.
 */
class StageTasks
{
    private bool $isSkipping = false;

    /**
     * Runs the callback without creating the task of any stage its deals enter, then restores the previous state.
     */
    public function withoutCreating(callable $callback): mixed
    {
        $previous = $this->isSkipping;
        $this->isSkipping = true;

        try {
            return $callback();
        } finally {
            $this->isSkipping = $previous;
        }
    }

    /**
     * The task of the stage the deal just entered; null when the stage has none, when the one it created on this deal is
     * still open, or inside `withoutCreating()`. The person is told after the commit, in the panel only, so a move
     * that is rolled back says nothing.
     */
    public function createFor(Deal $deal): ?Task
    {
        if ($this->isSkipping) {
            return null;
        }

        $stage = PipelineStage::forOrganization($deal->organization_id)
            ->whereKey($deal->pipeline_stage_id)
            ->whereNotNull('task_title')
            ->first();

        if ($stage === null || $this->hasOpenTask($deal, $stage)) {
            return null;
        }

        $task = DB::transaction(function () use ($deal, $stage): Task {
            // The page may hold an old copy: the contact and the owner are read from the stored row.
            $stored = Deal::forOrganization($deal->organization_id)->findOrFail($deal->getKey());

            $task = new Task([
                'organization_id' => $stored->organization_id,
                'deal_id' => $stored->getKey(),
                'contact_id' => $this->liveContactId($stored),
                'owner_id' => $this->memberOwnerId($stored),
                'title' => $stage->task_title,
                'type' => $stage->task_type,
                'priority' => TaskPriority::Medium,
                'status' => TaskStatus::Pending,
                'due_at' => now()->addDays($stage->task_due_in_days),
                'notes' => "Created automatically when the deal \"{$stored->title}\" entered the stage \"{$stage->name}\".",
            ]);
            $task->created_by_stage_id = $stage->getKey();
            $task->save();

            return $task;
        });

        DB::afterCommit(fn () => StageTaskNotification::send($task));

        return $task;
    }

    private function hasOpenTask(Deal $deal, PipelineStage $stage): bool
    {
        return Task::forOrganization($deal->organization_id)
            ->where('deal_id', $deal->getKey())
            ->where('created_by_stage_id', $stage->getKey())
            ->where('status', TaskStatus::Pending)
            ->exists();
    }

    /**
     * The id of the deal's contact while it is live, otherwise null. A contact another transaction holds for update
     * counts as not live: waiting for it here, with the deal locked, would deadlock with a contact merge, which locks
     * contacts before deals. The lock only protects the task inside a transaction, which `createFor()` opens: a deal is
     * created outside one, and the lock would end with this query.
     */
    private function liveContactId(Deal $deal): ?int
    {
        return Contact::forOrganization($deal->organization_id)
            ->whereKey($deal->contact_id)
            ->lock('for key share skip locked')
            ->value('id');
    }

    private function memberOwnerId(Deal $deal): ?int
    {
        return $deal->owner?->isMemberOf($deal->organization_id) ? $deal->owner_id : null;
    }
}
