<?php

/**
 * @return array<string, array{0: string, 1: string}>
 */
function filamentLayoutViews(): array
{
    return [
        'layout base' => ['filament-panels::components.layout.base', 'vendor/filament/filament/resources/views/components/layout/base.blade.php'],
        'sidebar' => ['filament-panels::livewire.sidebar', 'vendor/filament/filament/resources/views/livewire/sidebar.blade.php'],
    ];
}

it('renders the Filament layout views from vendor, with no override left', function (string $view, string $vendorPath) {
    expect(view()->getFinder()->find($view))->toBe(base_path($vendorPath))
        ->and(is_dir(resource_path('views/vendor/filament-panels')))->toBeFalse();
})->with(filamentLayoutViews());

it('has no other inline script in Filament without a nonce', function () {
    $root = base_path('vendor/filament');
    $hits = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());

        if (! str_ends_with($path, '.blade.php') || ! str_contains($path, '/resources/views/')) {
            continue;
        }

        $contents = preg_replace('/@script\b.*?@endscript/s', '', file_get_contents($path));
        preg_match_all('/<script\b[^>]*>/i', $contents, $matches);

        $count = count(array_filter(
            $matches[0],
            fn (string $tag): bool => ! str_contains($tag, 'nonce') && ! str_contains($tag, 'type="application/'),
        ));

        if ($count > 0) {
            $hits[substr($path, strlen($root) + 1)] = $count;
        }
    }

    ksort($hits);

    expect($hits)->toBe(
        [],
        'Filament has an inline <script> without a CSP nonce in '.implode(', ', array_keys($hits)).'. Override that view with the nonce (SEC-70).',
    );
});
