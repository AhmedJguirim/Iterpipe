<?php

namespace App\Models\Concerns;

use App\Services\Owners\OwnerChangeRecorder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stores a row of the owner history when a save of an existing record changes its owner.
 *
 * It overrides `performUpdate()` and is not a model event on purpose: imports write with `withoutEvents()`, which would
 * skip an event. It also lets the update and its history rows share one transaction, as the panel runs without one. A
 * save that leaves the attributes with a history alone runs unchanged, with no transaction and no query. Query-builder
 * writes are not seen.
 *
 * A model with more history than its owner (a deal and its stage) names the attributes in `attributesWithHistory()` and
 * can lock its row in `lockForHistory()`, which runs inside the transaction before the update.
 */
trait RecordsOwnerChanges
{
    /**
     * @return array<int, string>
     */
    protected function attributesWithHistory(): array
    {
        return ['owner_id'];
    }

    protected function lockForHistory(): void {}

    /**
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): bool
    {
        if (! $this->isDirty($this->attributesWithHistory())) {
            return parent::performUpdate($query);
        }

        return $this->getConnection()->transaction(function () use ($query): bool {
            $this->lockForHistory();

            $ownerChanged = $this->isDirty('owner_id');
            $from = $this->getRawOriginal('owner_id');

            if (! parent::performUpdate($query)) {
                return false;
            }

            if ($ownerChanged) {
                app(OwnerChangeRecorder::class)->record($this, $from === null ? null : (int) $from);
            }

            return true;
        });
    }
}
