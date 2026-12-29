<?php

use App\Models\Company;
use App\Models\Concerns\RecordsOwnerChanges;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use Symfony\Component\Finder\Finder;

/**
 * The owner history has one writer, `OwnerChangeRecorder::record()`, with one caller, `RecordsOwnerChanges`, so every
 * row matches a real change of owner. This test scans the application source for other writes and calls.
 *
 * @return array<string, string> source by path relative to app/
 */
function ownerChangeSources(): array
{
    $sources = [];

    foreach ((new Finder)->files()->in(dirname(__DIR__, 2).'/app')->name('*.php') as $file) {
        $sources[str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
    }

    ksort($sources);

    return $sources;
}

test('only OwnerChangeRecorder writes the owner history', function () {
    $pattern = '/(OwnerChange::(query\(\)\s*->\s*)?|ownerChanges\(\)\s*->\s*)(create|forceCreate|insert|insertGetId|insertOrIgnore|firstOrCreate|updateOrCreate|make|save|upsert|update|delete)\w*\s*\(|new OwnerChange\b|DB::table\(\s*[\'"]owner_changes/';

    $writers = array_keys(array_filter(ownerChangeSources(), fn (string $source): bool => preg_match($pattern, $source) === 1));

    expect($writers)->toBe(['Services/Owners/OwnerChangeRecorder.php']);
});

test('only RecordsOwnerChanges calls the recorder', function () {
    $callers = array_keys(array_filter(
        ownerChangeSources(),
        fn (string $source): bool => str_contains($source, 'OwnerChangeRecorder') && preg_match('/->\s*record\s*\(/', $source) === 1,
    ));

    expect($callers)->toBe(['Models/Concerns/RecordsOwnerChanges.php']);
});

test('the records with an owner history use the trait, and tasks do not', function (string $model, bool $uses) {
    expect(in_array(RecordsOwnerChanges::class, class_uses_recursive($model), true))->toBe($uses);
})->with([
    'contact' => [Contact::class, true],
    'company' => [Company::class, true],
    'deal' => [Deal::class, true],
    'task' => [Task::class, false],
]);
