<?php

namespace App\Support\Livewire;

use Filament\Tables\Contracts\HasTable;
use Livewire\Component;

/**
 * Filament keeps the rows-per-page choice of a table in the untyped public property `tableRecordsPerPage`, so the
 * typed-property guard skips it and whatever the browser sends is stored. An array makes `getTableRecordsPerPage()` throw a
 * `TypeError` on its return type, and a non-numeric string makes `forPage()` throw a `TypeError` when it multiplies the page
 * by it: a 500 in both debug modes. A negative or huge number is worse in a quieter way: `limit()` ignores it and the whole
 * table is rendered in one request (BUG-123). The real client only ever sends one of the table's page options, so this guard
 * runs before the assignment and refuses anything else with a logged 419. The value is valid when it is null or when its
 * string form is one of `getPaginationPageOptions()` of the table that owns the property.
 * A path below the property (`tableRecordsPerPage.0`) is left to the sub-key guards, which already refuse it.
 * Nothing the browser sent reaches the log. Each refusal is written to the security log (SEC-21).
 */
final class RefuseInvalidTableRecordsPerPage
{
    public function __invoke(Component $component, string $path, mixed $value): void
    {
        if ($path !== 'tableRecordsPerPage' || ! $component instanceof HasTable) {
            return;
        }

        if (! $this->isValidRecordsPerPage($component, $value)) {
            ForgedPayload::refuse('table_records_per_page', $component, 'tableRecordsPerPage');
        }
    }

    private function isValidRecordsPerPage(HasTable $component, mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (! is_int($value) && ! is_string($value)) {
            return false;
        }

        return in_array((string) $value, array_map(strval(...), $component->getTable()->getPaginationPageOptions()), true);
    }
}
