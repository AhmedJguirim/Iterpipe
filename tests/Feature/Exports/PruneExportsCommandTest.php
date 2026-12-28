<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->freezeSecond();

    Storage::fake('local');

    $this->exportModifiedHoursAgo = function (string $name, int $hours, int $seconds = 0): void {
        Storage::disk('local')->put("exports/{$name}", 'x');
        touch(Storage::disk('local')->path("exports/{$name}"), now()->subHours($hours)->subSeconds($seconds)->getTimestamp());
    };
});

it('keeps an export file as long as its link and deletes it after', function (int $hours, int $seconds, bool $kept) {
    ($this->exportModifiedHoursAgo)('edge.xlsx', $hours, $seconds);

    $this->artisan('exports:prune')
        ->expectsOutputToContain($kept ? 'Deleted 0 export files.' : 'Deleted 1 export file.')
        ->assertSuccessful();

    expect(Storage::disk('local')->exists('exports/edge.xlsx'))->toBe($kept);
})->with([
    '1 hour' => [1, 0, true],
    'exactly 24 hours' => [24, 0, true],
    '24 hours and 1 second' => [24, 1, false],
    '8 days' => [192, 0, false],
]);

it('pluralizes and leaves other folders alone', function () {
    ($this->exportModifiedHoursAgo)('a.xlsx', 216);
    ($this->exportModifiedHoursAgo)('b.csv', 720);
    Storage::disk('local')->put('contact-imports/failed-old.csv', 'x');
    touch(Storage::disk('local')->path('contact-imports/failed-old.csv'), now()->subDays(30)->getTimestamp());

    $this->artisan('exports:prune')->expectsOutputToContain('Deleted 2 export files.');

    expect(Storage::disk('local')->exists('contact-imports/failed-old.csv'))->toBeTrue();
});

it('works when there is no exports folder yet', function () {
    $this->artisan('exports:prune')->expectsOutputToContain('Deleted 0 export files.')->assertSuccessful();
});

it('is scheduled daily at 03:00 without overlapping', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains($event->command, 'exports:prune'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
