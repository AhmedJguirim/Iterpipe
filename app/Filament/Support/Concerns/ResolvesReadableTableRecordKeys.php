<?php

namespace App\Filament\Support\Concerns;

use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Support\Livewire\ForgedPayload;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

/**
 * Refuses a forged table record key (BUG-89) with a logged 419 before it reaches the database: on a table with a
 * query, a key that is not a readable id (`abc`, `1.5`, a 20-digit number) would make PostgreSQL refuse the bigint
 * lookup and the request would answer 500. A non-scalar key is refused on every table.
 *
 * A direct browser call to `getTableRecord()` is refused earlier, by `RefuseInternalMethodCalls` (BUG-90); this check
 * covers the record keys that reach it through actions and column calls. Filament 5.12 refuses a record key that is
 * neither a string nor an integer while resolving the action, before `getTableRecord()` runs and without a log line;
 * `resolveTableAction()` below refuses it first, logged (REF-60).
 */
trait ResolvesReadableTableRecordKeys
{
    /**
     * @return Model|array<string, mixed>|null
     */
    public function getTableRecord(mixed $key): Model|array|null
    {
        return parent::getTableRecord($this->readableTableRecordKey($key));
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<Action>  $parentActions
     */
    protected function resolveTableAction(array $action, array $parentActions): Action
    {
        $this->refuseUnreadableActionRecordKey($action);

        return parent::resolveTableAction($action, $parentActions);
    }

    /**
     * @param  array<string, mixed>  $action
     */
    protected function refuseUnreadableActionRecordKey(array $action): void
    {
        $key = $action['context']['recordKey'] ?? null;

        if (filled($key) && ! is_string($key) && ! is_int($key)) {
            ForgedPayload::refuse('table_record_key', $this);
        }
    }

    protected function readableTableRecordKey(mixed $key): ?string
    {
        if ($key === null) {
            return null;
        }

        if (! is_string($key) && ! is_int($key)) {
            ForgedPayload::refuse('table_record_key', $this);
        }

        if ($this->getTable()->hasQuery() && RecordKeyStateCast::toKey($key) === null) {
            ForgedPayload::refuse('table_record_key', $this);
        }

        return (string) $key;
    }
}
