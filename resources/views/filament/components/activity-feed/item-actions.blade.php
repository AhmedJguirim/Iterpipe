@can('update', $activity)
    <div class="mt-2 flex justify-end gap-4">
        <button
            type="button"
            wire:click="mountAction('editActivity', @js(['activity' => $activity->getKey()]))"
            wire:loading.attr="disabled"
            class="text-xs font-medium text-gray-600 hover:underline dark:text-gray-300 max-sm:min-h-11 max-sm:px-3 max-sm:text-sm"
        >Edit</button>

        @can('delete', $activity)
            <button
                type="button"
                wire:click="mountAction('deleteActivity', @js(['activity' => $activity->getKey()]))"
                wire:loading.attr="disabled"
                class="text-xs font-medium text-danger-600 hover:underline dark:text-danger-400 max-sm:min-h-11 max-sm:px-3 max-sm:text-sm"
            >Delete</button>
        @endcan
    </div>
@endcan
