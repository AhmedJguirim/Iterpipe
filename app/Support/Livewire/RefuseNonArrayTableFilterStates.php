<?php

namespace App\Support\Livewire;

use Livewire\Component;

/**
 * Filament keeps the state of each table filter as an array under `tableFilters.<name>` (and `tableDeferredFilters.<name>`),
 * and reads it back through `getTableFilterState()` / `getTableFilterFormState()`, which return `?array`. A forged update that
 * sets one filter, or the whole map, to a scalar or to a map holding a scalar is accepted by Livewire (the properties are
 * `?array`, so a path below them is not typed) and the next render throws a `TypeError`: a 500 in both debug modes (BUG-120).
 * This guard runs before the assignment and refuses it with a logged 419. Only a path of one segment (the whole map) or two
 * (one filter's state) is looked at; deeper paths are the fields of a filter, cleaned by the filters themselves (BUG-32).
 * The filter name is not checked against the table, and nothing the browser sent reaches the log.
 */
final class RefuseNonArrayTableFilterStates
{
    private const FILTER_STATE_PROPERTIES = ['tableFilters', 'tableDeferredFilters'];

    public function __invoke(Component $component, string $path, mixed $value): void
    {
        $segments = explode('.', $path);
        $property = $segments[0];

        if (! in_array($property, self::FILTER_STATE_PROPERTIES, true) || ! property_exists($component, $property)) {
            return;
        }

        $isForged = match (count($segments)) {
            1 => $value !== null && (! is_array($value) || array_any($value, fn (mixed $state): bool => $state !== null && ! is_array($state))),
            2 => $value !== null && ! is_array($value),
            default => false,
        };

        if ($isForged) {
            ForgedPayload::refuse('table_filter_state', $component, $property);
        }
    }
}
