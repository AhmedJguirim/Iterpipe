<?php

namespace App\Services\Owners;

use App\Enums\OwnerChangeType;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\OwnerChange;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * The only writer of the owner history. Bound as scoped, so no queue worker keeps an importer from one job to the next.
 *
 * The author is the signed-in user. A job has none, so an import names the user who queued it with `actingAs()`.
 */
class OwnerChangeRecorder
{
    private ?int $importerId = null;

    /**
     * Runs the callback with the changes it saves attributed to the importer, then restores the previous author.
     */
    public function actingAs(?int $importerId, callable $callback): mixed
    {
        $previous = $this->importerId;
        $this->importerId = $importerId;

        try {
            return $callback();
        } finally {
            $this->importerId = $previous;
        }
    }

    /**
     * Records the change from the given owner to the record's current one. Called by `RecordsOwnerChanges`, inside the
     * transaction of the update.
     */
    public function record(Contact|Company|Deal $record, ?int $fromUserId): OwnerChange
    {
        $toUserId = $record->owner_id === null ? null : (int) $record->owner_id;

        return OwnerChange::query()->create([
            'organization_id' => $record->organization_id,
            $record->getForeignKey() => $record->getKey(),
            'type' => OwnerChangeType::between($fromUserId, $toUserId),
            'from_user_id' => $fromUserId,
            'to_user_id' => $toUserId,
            'changed_by' => $this->authorId(),
            'changed_at' => now(),
        ]);
    }

    /**
     * Null without a user, and for an importer whose account was deleted while the import was queued.
     */
    private function authorId(): ?int
    {
        return $this->importerId === null
            ? Auth::id()
            : User::query()->whereKey($this->importerId)->value('id');
    }
}
