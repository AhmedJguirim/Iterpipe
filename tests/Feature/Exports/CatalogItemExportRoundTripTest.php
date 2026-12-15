<?php

use App\Enums\Currency;
use App\Enums\ImportMode;
use App\Jobs\ExportCatalogItemsJob;
use App\Jobs\ProcessCatalogItemImportJob;
use App\Models\CatalogItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * @return list<array<string, mixed>>
 */
function catalogRoundTripSnapshot(int $organizationId): array
{
    return CatalogItem::forOrganization($organizationId)->withTrashed()->orderBy('id')->get()
        ->map(fn (CatalogItem $item): array => [
            'id' => $item->id,
            'name' => $item->name,
            'description' => $item->description,
            'unit_price' => $item->unit_price,
            'tax_rate' => $item->tax_rate,
            'deleted_at' => $item->deleted_at?->toIso8601String(),
            'updated_at' => $item->updated_at->toIso8601String(),
        ])
        ->all();
}

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->org->update(['currency' => Currency::Eur, 'timezone' => 'Europe/Paris']);

    $make = fn (array $attributes): CatalogItem => CatalogItem::factory()->create(['organization_id' => $this->org->id, ...$attributes]);

    $this->consulting = $make(['name' => 'Consulting day', 'unit_price' => '650.00', 'tax_rate' => '20.00', 'description' => 'Senior consultant, on site']);
    $this->oldAudit = $make(['name' => 'Old audit', 'unit_price' => '1200.00', 'tax_rate' => null, 'description' => null]);
    $this->oldAudit->delete();
    $this->hosting = $make(['name' => 'Hosting month', 'unit_price' => '49.90', 'tax_rate' => '5.50', 'description' => null]);

    $this->exportAll = function (string $format): string {
        Storage::disk('local')->deleteDirectory('exports');
        $ids = CatalogItem::forOrganization($this->org->id)->withTrashed()->orderBy('id')->pluck('id')->all();

        ExportCatalogItemsJob::dispatchSync($ids, $this->org->id, $this->user->id, $format, "catalog-items-2026-12-15.{$format}");

        return Storage::disk('local')->get(Storage::disk('local')->files('exports')[0]);
    };

    $this->importFile = function (string $contents, string $extension, ImportMode $mode): DatabaseNotification {
        Storage::disk('local')->put("catalog-imports/round-trip.{$extension}", $contents);
        DatabaseNotification::query()->delete();

        ProcessCatalogItemImportJob::dispatchSync("catalog-imports/round-trip.{$extension}", $this->org->id, $this->user->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    };
});

it('imports the exported file back in update only and changes nothing', function (string $format) {
    $before = catalogRoundTripSnapshot($this->org->id);
    $file = ($this->exportAll)($format);

    $this->travelTo(CarbonImmutable::parse('2026-12-20 09:00:00', 'UTC'));

    $notification = ($this->importFile)($file, $format, ImportMode::UpdateOnly);

    expect($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toStartWith('Created: 0 | Updated: 2 | Failed: 1')
        ->and($notification->data['body'])->toContain('Row 2: Archived items are not imported.')
        ->and($notification->data['body'])->not->toContain('Ignored columns')
        ->and(catalogRoundTripSnapshot($this->org->id))->toBe($before);
})->with(['xlsx', 'csv']);

it('brings back a deleted live item from the exported file in create only, and refuses the others as existing', function (string $format) {
    $file = ($this->exportAll)($format);

    DB::table('catalog_items')->where('id', $this->hosting->id)->delete();

    $notification = ($this->importFile)($file, $format, ImportMode::CreateOnly);
    $back = CatalogItem::forOrganization($this->org->id)->where('name', 'Hosting month')->sole();

    expect($notification->data['body'])->toContain('Imported: 1 | Failed: 2')
        ->and($notification->data['body'])->toContain('Row 1: A catalog item named Consulting day already exists.')
        ->and($notification->data['body'])->toContain('Archived items are not imported.')
        ->and($back->id)->not->toBe($this->hosting->id)
        ->and($back->unit_price)->toBe('49.90')
        ->and($back->tax_rate)->toBe('5.50')
        ->and($back->description)->toBeNull()
        ->and(CatalogItem::forOrganization($this->org->id)->withTrashed()->count())->toBe(3);
})->with(['xlsx', 'csv']);

it('updates an item from an exported file the user edited, matching by id even after a rename', function (string $format) {
    $file = ($this->exportAll)($format);
    $edited = $format === 'csv'
        ? str_replace(['650.00', 'Consulting day'], ['700.00', 'Consulting day v2'], $file)
        : null;

    if ($format === 'xlsx') {
        $rows = SimpleExcelReader::create(Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]), 'xlsx')->getRows()->all();
        $rows = array_map(fn (array $row): array => $row['id'] === $this->consulting->id ? [...$row, 'name' => 'Consulting day v2', 'unit price' => 700] : $row, $rows);
        $edited = makeXlsx([array_keys($rows[0]), ...array_map('array_values', $rows)]);
        $edited = Storage::disk('local')->get($edited);
    }

    $notification = ($this->importFile)($edited, $format, ImportMode::UpdateOnly);

    expect($notification->data['body'])->toStartWith('Created: 0 | Updated: 2 | Failed: 1')
        ->and($this->consulting->fresh()->name)->toBe('Consulting day v2')
        ->and($this->consulting->fresh()->unit_price)->toBe('700.00')
        ->and($this->hosting->fresh()->unit_price)->toBe('49.90');
})->with(['xlsx', 'csv']);

it('gives back a description that starts with a formula sign as the file holds it, and fails the same rows from the failed rows file', function () {
    $this->hosting->update(['description' => '=SUM(A1)']);
    $this->consulting->update(['description' => '@home']);
    $file = ($this->exportAll)('csv');

    DB::table('catalog_items')->whereIn('id', [$this->hosting->id, $this->consulting->id])->delete();

    $notification = ($this->importFile)($file, 'csv', ImportMode::CreateOnly);

    expect($notification->data['body'])->toContain('Imported: 2 | Failed: 1')
        ->and(CatalogItem::forOrganization($this->org->id)->where('name', 'Hosting month')->sole()->description)->toBe("'=SUM(A1)")
        ->and(CatalogItem::forOrganization($this->org->id)->where('name', 'Consulting day')->sole()->description)->toBe("'@home");

    $failed = collect(Storage::disk('local')->files('contact-imports'))->first(fn (string $path): bool => str_starts_with(basename($path), 'failed-'));
    $failedContents = Storage::disk('local')->get($failed);
    Storage::disk('local')->delete($failed);

    $second = ($this->importFile)($failedContents, 'csv', ImportMode::CreateOnly);

    expect($second->data['body'])->toContain('Imported: 0 | Failed: 1')
        ->and($second->data['body'])->toContain('Archived items are not imported.')
        ->and($second->data['body'])->not->toContain('Ignored columns')
        ->and(CatalogItem::forOrganization($this->org->id)->withTrashed()->count())->toBe(3);
});
