<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Jobs\ExportCatalogItemsJob;
use App\Jobs\Middleware\ReleasesImportExportSlot;
use App\Jobs\Middleware\WithTenantContext;
use App\Models\CatalogItem;
use App\Models\User;
use App\Services\CatalogItemExportWriter;
use App\Services\Exports\ExportCells;
use App\Support\TemporaryFile;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->org->update(['currency' => Currency::Eur, 'timezone' => 'Europe/Paris']);

    $this->item = fn (string $name, string $price = '650.00', ?string $tax = null, ?string $description = null): CatalogItem => CatalogItem::factory()->create([
        'organization_id' => $this->org->id,
        'name' => $name,
        'description' => $description,
        'unit_price' => $price,
        'tax_rate' => $tax,
    ]);

    $this->exportRows = function (array $ids, string $format = 'xlsx', ?int $organizationId = null): array {
        DatabaseNotification::query()->delete();
        ExportCatalogItemsJob::dispatchSync($ids, $organizationId ?? $this->org->id, $this->user->id, $format, "catalog-items-2026-12-15.{$format}");

        $files = Storage::disk('local')->files('exports');

        if ($files === []) {
            return [];
        }

        return SimpleExcelReader::create(Storage::disk('local')->path($files[0]), $format)->getRows()->all();
    };
});

it('writes the exact columns and cells in CSV and tells the user with a signed link', function () {
    $consulting = ($this->item)('Consulting day', '650.00', '20.00');
    $hosting = ($this->item)('Hosting month', '49.90', null, 'Managed hosting, one month');
    $workshop = ($this->item)('Workshop', '1200.00', '5.50');

    $rows = ($this->exportRows)([$consulting->id, $hosting->id, $workshop->id], 'csv');

    $notification = DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    $file = basename(Storage::disk('local')->files('exports')[0]);
    $url = $notification->data['actions'][0]['url'];

    expect(array_keys($rows[0]))->toBe(['id', 'name', 'description', 'unit price', 'currency', 'tax rate', 'archived', 'created at (Europe/Paris)', 'updated at (Europe/Paris)'])
        ->and(array_map(fn (array $row): array => array_slice($row, 1), $rows))->toBe([
            ['name' => 'Consulting day', 'description' => '', 'unit price' => '650.00', 'currency' => 'EUR', 'tax rate' => '20', 'archived' => 'No', 'created at (Europe/Paris)' => '15-12-2026 10:00', 'updated at (Europe/Paris)' => '15-12-2026 10:00'],
            ['name' => 'Hosting month', 'description' => 'Managed hosting, one month', 'unit price' => '49.90', 'currency' => 'EUR', 'tax rate' => '', 'archived' => 'No', 'created at (Europe/Paris)' => '15-12-2026 10:00', 'updated at (Europe/Paris)' => '15-12-2026 10:00'],
            ['name' => 'Workshop', 'description' => '', 'unit price' => '1200.00', 'currency' => 'EUR', 'tax rate' => '5.5', 'archived' => 'No', 'created at (Europe/Paris)' => '15-12-2026 10:00', 'updated at (Europe/Paris)' => '15-12-2026 10:00'],
        ])
        ->and($rows[0]['id'])->toBe((string) $consulting->id)
        ->and($notification->data['title'])->toBe('Export ready')
        ->and($notification->data['body'])->toBe('3 catalog items')
        ->and($file)->toMatch('/^catalog-o'.$this->org->id.'-u'.$this->user->id.'-[A-Za-z0-9]{40}\.csv$/');

    $this->actingAs($this->user)->get($url)->assertOk()->assertDownload('catalog-items-2026-12-15.csv');
});

it('says "1 catalog item" for a single item', function () {
    ($this->exportRows)([($this->item)('Workshop')->id], 'csv');

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toBe('1 catalog item');
});

it('writes an Excel file with numeric price and rate cells', function () {
    $consulting = ($this->item)('Consulting day', '650.00', '20.00');
    $hosting = ($this->item)('Hosting month', '49.90');

    $rows = ($this->exportRows)([$consulting->id, $hosting->id]);

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'name'))->toBe(['Consulting day', 'Hosting month'])
        ->and($rows[0]['unit price'])->toEqual(650)
        ->and($rows[0]['tax rate'])->toEqual(20)
        ->and($rows[1]['tax rate'])->toBe('');
});

it('keeps the order of the ids, skips missing ids and exports archived items marked as archived', function () {
    $first = ($this->item)('First');
    ($this->item)('Second');
    $archived = ($this->item)('Old audit', '300.00', '0.00');
    $archived->delete();

    $rows = ($this->exportRows)([$archived->id, 999999, $first->id], 'csv');

    expect(array_column($rows, 'name'))->toBe(['Old audit', 'First'])
        ->and(array_column($rows, 'archived'))->toBe(['Yes', 'No'])
        ->and($rows[0]['tax rate'])->toBe('0')
        ->and(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['body'])->toBe('2 catalog items');
});

it('exports only items of its organization, whatever ids it is given', function () {
    $mine = ($this->item)('Mine');
    $other = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $theirs = CatalogItem::factory()->create(['organization_id' => $other->id, 'name' => 'Globex secret']);

    $rows = ($this->exportRows)([$mine->id, $theirs->id], 'csv');

    expect(array_column($rows, 'name'))->toBe(['Mine'])
        ->and(json_encode($rows))->not->toContain('Globex secret');
});

it('filters by its own organization even when another tenant is the one in use', function () {
    $mine = ($this->item)('Mine');
    $other = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $theirs = CatalogItem::factory()->create(['organization_id' => $other->id, 'name' => 'Globex secret']);
    $other->members()->attach($this->user->id, ['role' => OrganizationRole::Admin->value]);
    $this->actingAs($this->user);
    Filament::setTenant($other);

    $rows = ($this->exportRows)([$mine->id, $theirs->id], 'csv');

    expect(array_column($rows, 'name'))->toBe(['Mine']);
});

it('writes the home currency of the organization on every row', function () {
    $this->org->update(['currency' => Currency::Usd]);

    $rows = ($this->exportRows)([($this->item)('A')->id, ($this->item)('B')->id], 'csv');

    expect(array_column($rows, 'currency'))->toBe(['USD', 'USD']);
});

it('falls back to UTC when the timezone of the organization is not valid', function () {
    $this->org->forceFill(['timezone' => 'Mars/Olympus'])->saveQuietly();

    $rows = ($this->exportRows)([($this->item)('A')->id]);

    expect(array_keys($rows[0]))->toContain('created at (UTC)', 'updated at (UTC)');
});

it('neutralises a formula in a name and a description in the file', function () {
    $item = ($this->item)('=HYPERLINK("http://x")', '10.00', null, '@SUM(A1)');

    $rows = ($this->exportRows)([$item->id], 'csv');

    expect($rows[0]['name'])->toBe(ExportCells::csvSafe('=HYPERLINK("http://x")'))
        ->and($rows[0]['name'])->not->toBe('=HYPERLINK("http://x")')
        ->and($rows[0]['description'])->toBe(ExportCells::csvSafe('@SUM(A1)'));
});

it('has the columns FEAT-236 will read', function () {
    expect(CatalogItemExportWriter::COLUMNS)->toBe(['id', 'name', 'description', 'unit price', 'currency', 'tax rate', 'archived', 'created at', 'updated at']);
});

it('gives no link and keeps no file when the user is no longer allowed to export', function () {
    $admin = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value]);
    $id = ($this->item)('A')->id;
    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value]);
    DatabaseNotification::query()->delete();

    ExportCatalogItemsJob::dispatchSync([$id], $this->org->id, $admin->id, 'csv', 'catalog-items.csv');

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(DatabaseNotification::where('notifiable_id', $admin->id)->count())->toBe(0);
});

it('leaves no temporary file behind', function () {
    $directory = sys_get_temp_dir().'/crm-export-tmp-'.uniqid();
    mkdir($directory);
    TemporaryFile::useDirectory($directory);

    ($this->exportRows)([($this->item)('A')->id], 'csv');

    $left = glob("{$directory}/*");
    TemporaryFile::useDirectory(null);
    rmdir($directory);

    expect($left)->toBe([]);
});

it('tells the user when the export fails', function () {
    (new ExportCatalogItemsJob([1], $this->org->id, $this->user->id, 'xlsx', 'catalog-items.xlsx'))->failed(new RuntimeException('boom'));

    expect(DatabaseNotification::where('notifiable_id', $this->user->id)->sole()->data['title'])->toBe('Export failed');
});

it('runs on a queue a Horizon supervisor listens to, inside the tenant context of its organization', function () {
    $job = new ExportCatalogItemsJob([1], $this->org->id, $this->user->id, 'xlsx', 'catalog-items.xlsx');
    $supervisor = collect(config('horizon.defaults'))->first(fn (array $supervisor): bool => in_array($job->queue, $supervisor['queue'], true));

    expect($job->queue)->toBe('exports')
        ->and($job->connection)->toBe(config('queue.long_running_connection'))
        ->and($supervisor['timeout'])->toBeGreaterThan($job->timeout)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->tries)->toBe(1)
        ->and($job->middleware())->toHaveCount(2)
        ->and($job->middleware()[0])->toBeInstanceOf(ReleasesImportExportSlot::class)
        ->and($job->middleware()[1])->toBeInstanceOf(WithTenantContext::class);
});
