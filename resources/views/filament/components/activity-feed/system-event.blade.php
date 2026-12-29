@php
    $linkedDeal = $showDeal ? $event->deal : null;
@endphp

<div class="relative flex gap-4 pb-5 last:pb-0" data-timeline-event="{{ $event->key }}" wire:key="{{ $event->key }}">
    <div class="relative z-10 flex h-9 w-9 shrink-0 items-center justify-center rounded-full border-2 border-white bg-white dark:border-gray-800 dark:bg-gray-800">
        <div class="flex h-7 w-7 items-center justify-center rounded-full border border-gray-300 bg-gray-100 dark:border-gray-600 dark:bg-gray-700">
            <x-filament::icon :icon="$event->icon" class="h-3.5 w-3.5 text-gray-500 dark:text-gray-400" />
        </div>
    </div>

    <div class="min-w-0 flex-1 break-words py-2">
        <div class="flex flex-wrap items-center gap-2">
            <p class="min-w-0 text-xs text-gray-500 dark:text-gray-400">{{ $event->text }}</p>
            <span class="ml-auto text-xs text-gray-400 dark:text-gray-500">{{ \App\Support\LocalTime::format($event->occurredAt, 'M j, Y \a\t g:i A') }}</span>
        </div>

        @if ($linkedDeal || $event->actor)
            <p class="mt-0.5 text-xs text-gray-400 dark:text-gray-500">
                @if ($linkedDeal)
                    Deal: <a href="{{ \App\Filament\Resources\Deals\DealResource::getUrl('view', ['record' => $linkedDeal]) }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ $linkedDeal->title }}</a>
                @endif
                @if ($linkedDeal && $event->actor)
                    &middot;
                @endif
                @if ($event->actor)
                    By {{ $event->actor }}
                @endif
            </p>
        @endif
    </div>
</div>
