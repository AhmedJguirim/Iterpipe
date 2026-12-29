<?php

namespace App\Models\Concerns;

use App\Services\Owners\OwnerChangeRecorder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stores a row of the owner history when a save of an existing record changes its owner.
 *
 * It overrides `performUpdate()` and is not a model event on purpose: imports write with `withoutEvents()`, which would
 * skip an event. It also lets the update and its row share one transaction, as the panel runs without one. A save that
 * leaves the owner alone runs unchanged, with no transaction and no query. Query-builder writes are not seen.
 */
trait RecordsOwnerChanges
{
    /**
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): bool
    {
        if (! $this->isDirty('owner_id')) {
            return parent::performUpdate($query);
        }

        return $this->getConnection()->transaction(function () use ($query): bool {
            $from = $this->getRawOriginal('owner_id');

            if (! parent::performUpdate($query)) {
                return false;
            }

            app(OwnerChangeRecorder::class)->record($this, $from === null ? null : (int) $from);

            return true;
        });
    }
}
