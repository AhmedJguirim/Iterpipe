<?php

namespace App\Support\Livewire;

use Illuminate\Support\Arr;
use Livewire\Component;

/**
 * Filament keeps the state of the column manager in `public array $tableColumns`, a list of items with a `type`, a `name`
 * and an `isToggled` (and, for a group, child items under `columns`), and reads it back on every render without a check
 * (`findMatchingTableColumnStateItem()`, `getTableColumnsToggleStateByName()`, `syncStaticColumnsFromTableColumnState()`).
 * A scalar item, or an item missing one of those keys, is a `TypeError` or an "Undefined array key": a 500 in both debug
 * modes (BUG-122). It gets there two ways: an update of the property (`tableColumns.0`, `tableColumns.0.type`,
 * `tableColumns.99.isToggled`, the whole `tableColumns`) and the `applyTableColumnManager` call, whose `?array` argument
 * replaces the property. Both are refused before Filament sees them, with a logged 419.
 * One rule decides: a state is valid when it is an array whose every item is an array with a string `type`, a string
 * `name` and a boolean `isToggled`, and whose `columns` (top-level items only), when not null, is such a list too. Other keys
 * are not checked (Filament overwrites or reads them with `??`), and the column name is not checked against the table.
 * An update is simulated on a copy of the property (including Livewire's `__rm__` removal) and the result is validated, so
 * every path is covered by the same rule. A whole non-array value is left to `RefuseMistypedPropertyUpdates` (BUG-121), a
 * path below a scalar to `RefuseSubKeyUpdatesOfScalars`, a non-array call argument to `RefuseMistypedCallArguments`.
 * Each refusal is written to the security log (SEC-21); nothing the browser sent reaches it.
 */
final class RefuseMalformedTableColumnStates
{
    private const PROPERTY = 'tableColumns';

    private const APPLY_METHOD = 'applyTableColumnManager';

    public function __invoke(Component $component, string $path, mixed $value): void
    {
        $segments = explode('.', $path, 2);

        if ($segments[0] !== self::PROPERTY || ! property_exists($component, self::PROPERTY)) {
            return;
        }

        if (! isset($segments[1])) {
            if (! is_array($value)) {
                return;
            }

            $state = $value;
        } else {
            $state = $component->{self::PROPERTY};

            if (! is_array($state)) {
                return;
            }

            if ($value === '__rm__') {
                Arr::forget($state, $segments[1]);
            } else {
                Arr::set($state, $segments[1], $value);
            }
        }

        if (! $this->isValidState($state)) {
            ForgedPayload::refuse('table_column_state', $component, self::PROPERTY);
        }
    }

    /**
     * Refuses an `applyTableColumnManager` call whose state is an array that is not a valid column state, with a 419.
     *
     * @param  array<int|string, mixed>  $params
     */
    public function refuseMalformedApplyState(Component $component, string $method, array $params): void
    {
        if ($method !== self::APPLY_METHOD || ! property_exists($component, self::PROPERTY)) {
            return;
        }

        $state = $params[0] ?? $params['state'] ?? null;

        if (! is_array($state) || $state === []) {
            return;
        }

        if (! $this->isValidState($state)) {
            ForgedPayload::refuse('table_column_state', $component, self::APPLY_METHOD);
        }
    }

    private function isValidState(mixed $state): bool
    {
        return is_array($state) && array_all($state, fn (mixed $item): bool => $this->isValidItem($item, true));
    }

    private function isValidItem(mixed $item, bool $mayHaveColumns): bool
    {
        if (! is_array($item) || ! is_string($item['type'] ?? null) || ! is_string($item['name'] ?? null) || ! is_bool($item['isToggled'] ?? null)) {
            return false;
        }

        if (! $mayHaveColumns || ($item['columns'] ?? null) === null) {
            return true;
        }

        return is_array($item['columns']) && array_all($item['columns'], fn (mixed $column): bool => $this->isValidItem($column, false));
    }
}
