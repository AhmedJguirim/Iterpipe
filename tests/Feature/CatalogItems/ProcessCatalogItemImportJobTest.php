<?php

use App\Enums\Currency;
use App\Enums\ImportMode;
use App\Exceptions\UnreadableImportFileException;
use App\Jobs\Middleware\ReleasesImportExportSlot;
use App\Jobs\Middleware\WithTenantContext;
use App\Jobs\ProcessCatalogItemImportJob;
use App\Models\CatalogItem;
use App\Models\Organization;
use App\Models\User;
use App\Services\ContactImportFileReader;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->org->update(['currency' => Currency::Eur, 'timezone' => 'Europe/Paris']);

    $this->consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting day', 'unit_price' => '650.00', 'tax_rate' => '20.00', 'description' => 'Senior consultant, on site']);
    $this->hosting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Hosting month', 'unit_price' => '49.90', 'tax_rate' => null, 'description' => null]);
    $this->oldAudit = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Old audit', 'unit_price' => '1200.00', 'tax_rate' => null]);
    $this->oldAudit->delete();

    $this->importCatalog = function (string $content, ImportMode $mode = ImportMode::CreateOnly, bool $windows1252 = false, string $extension = 'csv'): DatabaseNotification {
        $path = 'catalog-imports/test-'.uniqid().'.'.$extension;
        Storage::disk('local')->put($path, $windows1252 ? mb_convert_encoding($content, 'Windows-1252', 'UTF-8') : $content);

        DatabaseNotification::query()->delete();
        ProcessCatalogItemImportJob::dispatchSync($path, $this->org->id, $this->user->id, $mode);

        return DatabaseNotification::where('notifiable_id', $this->user->id)->sole();
    };

    $this->itemNamed = fn (string $name): ?CatalogItem => CatalogItem::forOrganization($this->org->id)->withTrashed()->where('name', $name)->first();

    $this->snapshot = fn (): array => CatalogItem::forOrganization($this->org->id)->withTrashed()->orderBy('id')->get()
        ->map(fn (CatalogItem $item): array => [$item->id, $item->name, $item->description, $item->unit_price, $item->tax_rate, $item->deleted_at?->toIso8601String(), $item->updated_at->toIso8601String()])
        ->all();
});

it('adds the new items in create only and reports the existing ones', function () {
    $notification = ($this->importCatalog)("name,description,unit price,tax rate\nTraining day,On-site training,800,5.5\nconsulting day ,,700,\n");

    $training = ($this->itemNamed)('Training day');

    expect($training->description)->toBe('On-site training')
        ->and($training->unit_price)->toBe('800.00')
        ->and($training->tax_rate)->toBe('5.50')
        ->and($training->organization_id)->toBe($this->org->id)
        ->and($this->consulting->fresh()->unit_price)->toBe('650.00')
        ->and($this->consulting->fresh()->description)->toBe('Senior consultant, on site')
        ->and(CatalogItem::forOrganization($this->org->id)->withTrashed()->count())->toBe(4)
        ->and($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toContain('Imported: 1 | Failed: 1')
        ->and($notification->data['body'])->toContain('Row 2: A catalog item named Consulting day already exists.')
        ->and(Storage::disk('local')->files('catalog-imports'))->toBe([]);
});

it('stores a blank description and tax rate as null on create', function () {
    $notification = ($this->importCatalog)("name,unit price\nSupport hour,95\n");

    $item = ($this->itemNamed)('Support hour');

    expect($item->description)->toBeNull()
        ->and($item->tax_rate)->toBeNull()
        ->and($item->unit_price)->toBe('95.00')
        ->and($notification->data['title'])->toBe('Import complete')
        ->and($notification->data['body'])->toBe('Imported: 1 | Failed: 0');
});

it('clears the description and the tax rate on create with a dash, and trims the name', function () {
    ($this->importCatalog)("name,description,unit price,tax rate\n  Spaced out  ,-,10,-\n");

    $item = ($this->itemNamed)('Spaced out');

    expect($item)->not->toBeNull()
        ->and($item->description)->toBeNull()
        ->and($item->tax_rate)->toBeNull();
});

it('fails a row with a message the user can act on and changes nothing', function (ImportMode $mode, string $row, string $error) {
    $before = ($this->snapshot)();

    $notification = ($this->importCatalog)("id,name,description,unit price,tax rate,currency,archived\n{$row}\n", $mode);

    expect($notification->data['title'])->toBe('Import complete with errors')
        ->and($notification->data['body'])->toContain('Row 1: '.str_replace('&', '&amp;', $error))
        ->and(($this->snapshot)())->toBe($before);
})->with([
    'no name' => [ImportMode::CreateOnly, ',,,10,,,', 'Name is required.'],
    'no price' => [ImportMode::CreateOnly, ',Audit,,,,,', 'Unit price is required.'],
    'negative price' => [ImportMode::CreateOnly, ',Audit,,-5,,,', "Invalid value for field 'unit price': -5"],
    'three decimals' => [ImportMode::CreateOnly, ',Audit,,10.555,,,', "Invalid value for field 'unit price': 10.555"],
    'price above the limit' => [ImportMode::CreateOnly, ',Audit,,100000000,,,', "Invalid value for field 'unit price': 100000000"],
    'tax above 100' => [ImportMode::CreateOnly, ',Audit,,10,100.01,,', "Invalid value for field 'tax rate': 100.01"],
    'tax not a number' => [ImportMode::CreateOnly, ',Audit,,10,abc,,', "Invalid value for field 'tax rate': abc"],
    'another currency' => [ImportMode::CreateOnly, ',Audit,,10,,usd,', 'This price is in USD, but the catalog is in EUR. Convert the price, then write EUR or leave the currency blank.'],
    'not a currency code' => [ImportMode::CreateOnly, ',Audit,,10,,euro,', "Invalid value for field 'currency': euro"],
    'archived yes' => [ImportMode::CreateOnly, ',Audit,,10,,,Yes', 'Archived items are not imported. To use this item again, restore it on the Products & services page.'],
    'archived maybe' => [ImportMode::CreateOnly, ',Audit,,10,,,maybe', "Invalid value for field 'archived': maybe"],
    'name cleared' => [ImportMode::UpdateOnly, ',-,,10,,,', "The 'name' column can't be cleared."],
    'name cleared in create only' => [ImportMode::CreateOnly, ',-,,10,,,', "The 'name' column can't be cleared."],
    'price cleared' => [ImportMode::UpdateOnly, ',Consulting day,,-,,,', "The 'unit price' column can't be cleared."],
    'price cleared in create only' => [ImportMode::CreateOnly, ',Audit,,-,,,', "The 'unit price' column can't be cleared."],
    'id not a number' => [ImportMode::UpdateOnly, 'abc,Consulting day,,,,,', "Invalid value for field 'id': abc"],
    'id with a sign' => [ImportMode::UpdateOnly, '-1,Consulting day,,,,,', "Invalid value for field 'id': -1"],
    'id too big for the database' => [ImportMode::UpdateOnly, '9999999999999999999,Consulting day,,,,,', "Invalid value for field 'id': 9999999999999999999"],
    'id of nothing' => [ImportMode::UpdateOnly, '999999,Consulting day,,,,,', 'No catalog item with id 999999.'],
    'name of nothing' => [ImportMode::UpdateOnly, ',Nothing like it,,10,,,', 'No catalog item named Nothing like it.'],
    'no id and no name' => [ImportMode::CreateAndUpdate, ',,,10,,,', 'Name is required.'],
    'archived check comes before currency' => [ImportMode::CreateOnly, ',Audit,,10,,usd,yes', 'Archived items are not imported. To use this item again, restore it on the Products & services page.'],
    'currency check comes before name' => [ImportMode::CreateOnly, ',-,,10,,usd,', 'This price is in USD, but the catalog is in EUR. Convert the price, then write EUR or leave the currency blank.'],
    'name check comes before price' => [ImportMode::CreateOnly, ',-,,-,,,', "The 'name' column can't be cleared."],
]);

it('accepts the home currency and a "no" archived cell, ignoring case and spaces', function () {
    $notification = ($this->importCatalog)("name,unit price,currency,archived\nWorkshop,1500, eur ,No\nMasterclass,900,EUR,0\nCoaching,100,,false\n");

    expect($notification->data['title'])->toBe('Import complete')
        ->and(($this->itemNamed)('Workshop')->deleted_at)->toBeNull()
        ->and(($this->itemNamed)('Masterclass')->deleted_at)->toBeNull()
        ->and(($this->itemNamed)('Coaching')->unit_price)->toBe('100.00');
});

it('refuses a name of 101 characters and a description of 256, and accepts the limits', function () {
    $notification = ($this->importCatalog)("name,description,unit price\n".str_repeat('n', 101).",,10\nLong text,".str_repeat('d', 256).",10\n".str_repeat('m', 100).','.str_repeat('é', 255).",10\n");

    expect($notification->data['body'])->toContain('Imported: 1 | Failed: 2')
        ->and($notification->data['body'])->toContain("Row 1: The name can't be longer than 100 characters.")
        ->and($notification->data['body'])->toContain("Row 2: The description can't be longer than 255 characters.")
        ->and(($this->itemNamed)(str_repeat('m', 100))->description)->toBe(str_repeat('é', 255))
        ->and(($this->itemNamed)('Long text'))->toBeNull();
});

it('refuses a rename to a name of 101 characters', function () {
    $notification = ($this->importCatalog)("id,name\n{$this->hosting->id},".str_repeat('n', 101)."\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toContain("Row 1: The name can't be longer than 100 characters.")
        ->and($this->hosting->fresh()->name)->toBe('Hosting month');
});

it('fails the id of an archived item and leaves it archived', function () {
    $notification = ($this->importCatalog)("id,unit price\n{$this->oldAudit->id},1300\n", ImportMode::UpdateOnly);
    $audit = CatalogItem::forOrganization($this->org->id)->withTrashed()->findOrFail($this->oldAudit->id);

    expect($notification->data['body'])->toContain("Row 1: The catalog item with id {$this->oldAudit->id} is archived. Restore it on the Products &amp; services page first.")
        ->and($audit->trashed())->toBeTrue()
        ->and($audit->unit_price)->toBe('1200.00');
});

it('does not match an archived item by name: create and update adds a new live item with that name', function () {
    $notification = ($this->importCatalog)("name,unit price\nOld audit,1300\n", ImportMode::CreateAndUpdate);

    $live = CatalogItem::forOrganization($this->org->id)->where('name', 'Old audit')->sole();

    expect($notification->data['body'])->toBe('Created: 1 | Updated: 0 | Failed: 0')
        ->and($live->id)->not->toBe($this->oldAudit->id)
        ->and($live->unit_price)->toBe('1300.00')
        ->and(CatalogItem::forOrganization($this->org->id)->withTrashed()->findOrFail($this->oldAudit->id)->unit_price)->toBe('1200.00');
});

it('updates by id: renames, keeps blank cells, and clears with a dash', function () {
    $notification = ($this->importCatalog)("id,name,description,unit price,tax rate\n{$this->consulting->id},Consulting day (senior),-,700,\n", ImportMode::UpdateOnly);

    $item = $this->consulting->fresh();

    expect($item->name)->toBe('Consulting day (senior)')
        ->and($item->description)->toBeNull()
        ->and($item->unit_price)->toBe('700.00')
        ->and($item->tax_rate)->toBe('20.00')
        ->and($notification->data['title'])->toBe('Import complete')
        ->and($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and(($this->itemNamed)('Consulting day'))->toBeNull()
        ->and(CatalogItem::forOrganization($this->org->id)->withTrashed()->count())->toBe(3);
});

it('clears the tax rate of an item with a dash and sets one with a value', function () {
    ($this->importCatalog)("id,tax rate\n{$this->consulting->id},-\n{$this->hosting->id},5.5\n", ImportMode::UpdateOnly);

    expect($this->consulting->fresh()->tax_rate)->toBeNull()
        ->and($this->consulting->fresh()->description)->toBe('Senior consultant, on site')
        ->and($this->hosting->fresh()->tax_rate)->toBe('5.50');
});

it('takes the id before the name when both are given, and a rename keeps the name lookup current', function () {
    ($this->importCatalog)("id,name,unit price\n{$this->hosting->id},Consulting day (junior),55\n", ImportMode::UpdateOnly);

    expect($this->hosting->fresh()->name)->toBe('Consulting day (junior)')
        ->and($this->hosting->fresh()->unit_price)->toBe('55.00')
        ->and($this->consulting->fresh()->unit_price)->toBe('650.00');

    $notification = ($this->importCatalog)("id,name\n{$this->hosting->id},Hosting renamed\n{$this->consulting->id},hosting renamed\n{$this->consulting->id},Consulting day (junior)\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toContain('Row 2: A catalog item named Hosting renamed already exists.')
        ->and($notification->data['body'])->toContain('Created: 0 | Updated: 2 | Failed: 1')
        ->and($this->hosting->fresh()->name)->toBe('Hosting renamed')
        ->and($this->consulting->fresh()->name)->toBe('Consulting day (junior)');
});

it('refuses a rename onto the name of another live item, in any case', function () {
    $notification = ($this->importCatalog)("id,name,unit price\n{$this->hosting->id},consulting DAY,1\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toContain('Row 1: A catalog item named Consulting day already exists.')
        ->and($this->hosting->fresh()->name)->toBe('Hosting month')
        ->and($this->hosting->fresh()->unit_price)->toBe('49.90');
});

it('lets an item be renamed to the same name in another case', function () {
    $notification = ($this->importCatalog)("id,name\n{$this->hosting->id},HOSTING MONTH\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and($this->hosting->fresh()->name)->toBe('HOSTING MONTH');
});

it('lets a rename take the name an archived item has', function () {
    $notification = ($this->importCatalog)("id,name\n{$this->hosting->id},Old audit\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0')
        ->and($this->hosting->fresh()->name)->toBe('Old audit');
});

it('finds an item by its name without changing the name', function () {
    $notification = ($this->importCatalog)("name,unit price\n  CONSULTING DAY ,720\n", ImportMode::UpdateOnly);

    expect($this->consulting->fresh()->name)->toBe('Consulting day')
        ->and($this->consulting->fresh()->unit_price)->toBe('720.00')
        ->and($notification->data['body'])->toBe('Created: 0 | Updated: 1 | Failed: 0');
});

it('adds what is new and updates what exists in create and update', function () {
    $notification = ($this->importCatalog)("name,unit price,tax rate\nConsulting day,680,-\nWorkshop,1500,10\n", ImportMode::CreateAndUpdate);

    $workshop = ($this->itemNamed)('Workshop');

    expect($this->consulting->fresh()->unit_price)->toBe('680.00')
        ->and($this->consulting->fresh()->tax_rate)->toBeNull()
        ->and($workshop->unit_price)->toBe('1500.00')
        ->and($workshop->tax_rate)->toBe('10.00')
        ->and($notification->data['body'])->toBe('Created: 1 | Updated: 1 | Failed: 0');
});

it('reports a name used twice in one file as already existing on the second row', function () {
    $notification = ($this->importCatalog)("name,unit price\nWorkshop,1500\nworkshop,1600\n");

    expect(CatalogItem::forOrganization($this->org->id)->whereRaw('lower(name) = ?', ['workshop'])->sole()->unit_price)->toBe('1500.00')
        ->and($notification->data['body'])->toContain('Imported: 1 | Failed: 1')
        ->and($notification->data['body'])->toContain('Row 2: A catalog item named Workshop already exists.');
});

it('updates the item a create and update file created earlier in the same file', function () {
    $notification = ($this->importCatalog)("name,unit price\nWorkshop,1500\nworkshop,1600\n", ImportMode::CreateAndUpdate);

    expect(CatalogItem::forOrganization($this->org->id)->where('name', 'Workshop')->sole()->unit_price)->toBe('1600.00')
        ->and($notification->data['body'])->toBe('Created: 1 | Updated: 1 | Failed: 0');
});

it('reads a european csv: semicolons, Windows-1252 and decimal commas', function () {
    ($this->importCatalog)("name;description;unit price;tax rate\nFormation;Café crème offert;650,50;5,5\n", ImportMode::CreateOnly, windows1252: true);

    $item = ($this->itemNamed)('Formation');

    expect($item->description)->toBe('Café crème offert')
        ->and($item->unit_price)->toBe('650.50')
        ->and($item->tax_rate)->toBe('5.50');
});

it('refuses a decimal comma in a comma separated file', function () {
    $notification = ($this->importCatalog)("name,unit price,tax rate\nFormation,650,\"5,5\"\n");

    expect($notification->data['body'])->toContain("Row 1: Invalid value for field 'tax rate': 5,5")
        ->and(($this->itemNamed)('Formation'))->toBeNull();
});

it('imports an xlsx file whose last cells are empty', function () {
    $path = makeXlsx([['name', 'unit price', 'tax rate'], ['Workshop', 1500.5], ['Coaching', 99, 5.5]]);
    DatabaseNotification::query()->delete();

    ProcessCatalogItemImportJob::dispatchSync($path, $this->org->id, $this->user->id, ImportMode::CreateOnly);

    expect(($this->itemNamed)('Workshop')->unit_price)->toBe('1500.50')
        ->and(($this->itemNamed)('Workshop')->tax_rate)->toBeNull()
        ->and(($this->itemNamed)('Coaching')->tax_rate)->toBe('5.50');
});

it('knows the export-only columns and lists the others as ignored', function () {
    $notification = ($this->importCatalog)("name,unit price,created at (Europe/Paris),updated at (Europe/Paris),colour\nWorkshop,1500,01-12-2026 10:00,01-12-2026 10:00,red\n");

    expect($notification->data['title'])->toBe('Import complete, some columns were ignored')
        ->and($notification->data['body'])->toContain('Ignored columns (no matching field): "colour"')
        ->and($notification->data['body'])->not->toContain('created at')
        ->and($notification->data['body'])->not->toContain('updated at');

    $notification = ($this->importCatalog)("name,unit price,Created At,UPDATED AT (UTC),created at (x),updated\nCoaching,100,x,x,x,x\n");

    expect($notification->data['body'])->toContain('Ignored columns (no matching field): "updated"')
        ->and($notification->data['body'])->not->toContain('"Created At"')
        ->and($notification->data['body'])->not->toContain('"UPDATED AT (UTC)"');
});

it('matches loose headers ignoring case and surrounding spaces', function () {
    $notification = ($this->importCatalog)(" NAME , Unit Price ,Tax Rate\nWorkshop,1500,10\n");

    expect($notification->data['title'])->toBe('Import complete')
        ->and(($this->itemNamed)('Workshop')->tax_rate)->toBe('10.00');
});

it('refuses a file where two headers are the same column', function () {
    $notification = ($this->importCatalog)("name,Name,unit price\nWorkshop,Other,10\n");

    expect($notification->data['title'])->toBe('Import failed')
        ->and(($this->itemNamed)('Workshop'))->toBeNull();
});

it('fails a row whose cell count does not match the header, and goes on', function () {
    $notification = ($this->importCatalog)("name,unit price\nWorkshop\nCoaching,100\n");

    expect($notification->data['body'])->toContain('Row 1: Column count mismatch.')
        ->and(($this->itemNamed)('Workshop'))->toBeNull()
        ->and(($this->itemNamed)('Coaching')->unit_price)->toBe('100.00');
});

it('refuses a file with too many rows before importing any', function () {
    $rows = collect(range(1, ContactImportFileReader::MAX_DATA_ROWS + 1))->map(fn (int $n): string => "Item {$n},1")->implode("\n");

    $notification = ($this->importCatalog)("name,unit price\n{$rows}\n");

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe(UnreadableImportFileException::tooManyRows(ContactImportFileReader::MAX_DATA_ROWS)->userMessage)
        ->and(CatalogItem::forOrganization($this->org->id)->withTrashed()->count())->toBe(3);
});

it('writes one security line for the import, counted as a catalog import', function () {
    $log = fakeSecurityLog();

    ($this->importCatalog)("name,unit price\nWorkshop,1500\nConsulting day,680\nBroken,abc\n", ImportMode::CreateAndUpdate);

    $lines = collect(securityLogEntries($log))->where('event', 'data.import_finished')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['list' => 'catalog', 'mode' => 'create_and_update', 'outcome' => 'completed', 'created' => 1, 'updated' => 1, 'failed' => 1, 'import_organization_id' => $this->org->id])
        ->and(json_encode($lines[0]['context']))->not->toContain('Workshop');
});

it('keeps another organization untouched: its id fails as unknown and its names are not taken', function () {
    $other = Organization::factory()->create(['currency' => Currency::Eur]);
    $secret = CatalogItem::factory()->create(['organization_id' => $other->id, 'name' => 'Globex secret', 'unit_price' => '10.00']);
    $sameName = CatalogItem::factory()->create(['organization_id' => $other->id, 'name' => 'Workshop', 'unit_price' => '77.00']);

    $notification = ($this->importCatalog)("id,name,unit price\n{$secret->id},Hacked,0\n,Workshop,1500\n", ImportMode::CreateAndUpdate);

    expect($notification->data['body'])->toContain("Row 1: No catalog item with id {$secret->id}.")
        ->and($secret->fresh()->name)->toBe('Globex secret')
        ->and($secret->fresh()->unit_price)->toBe('10.00')
        ->and($sameName->fresh()->unit_price)->toBe('77.00')
        ->and(CatalogItem::forOrganization($this->org->id)->where('name', 'Workshop')->sole()->unit_price)->toBe('1500.00');
});

it('imports into the organization of the job, in the home currency of that organization', function () {
    $this->org->update(['currency' => Currency::Usd]);

    $notification = ($this->importCatalog)("name,unit price,currency\nWorkshop,1500,USD\nCoaching,100,EUR\n");

    expect($notification->data['body'])->toContain('Row 2: This price is in EUR, but the catalog is in USD.')
        ->and(($this->itemNamed)('Workshop'))->not->toBeNull()
        ->and(($this->itemNamed)('Coaching'))->toBeNull();
});

it('does not move the updated_at of an item an update did not change', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:00:00', 'UTC'));

    $notification = ($this->importCatalog)("id,unit price\n{$this->hosting->id},49.90\n{$this->consulting->id},651\n", ImportMode::UpdateOnly);

    expect($notification->data['body'])->toBe('Created: 0 | Updated: 2 | Failed: 0')
        ->and($this->hosting->fresh()->updated_at->toDateString())->toBe('2026-12-15')
        ->and($this->consulting->fresh()->updated_at->toDateString())->toBe('2026-12-16');
});

it('is wired like the company import: queue, overlap lock, slot and tenant middleware', function () {
    $job = new ProcessCatalogItemImportJob('catalog-imports/a.csv', $this->org->id, $this->user->id);
    $lock = collect($job->middleware())->first(fn (object $middleware): bool => $middleware instanceof WithoutOverlapping);

    expect($job->queue)->toBe('imports')
        ->and($job->connection)->toBe(config('queue.long_running_connection'))
        ->and($job->timeout)->toBe(1740)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->maxExceptions)->toBe(1)
        ->and($lock->key)->toBe("organization-{$this->org->id}")
        ->and(collect($job->middleware())->map(fn (object $middleware): string => $middleware::class)->all())->toContain(ReleasesImportExportSlot::class, WithTenantContext::class);
});

it('tells the user, and keeps the file out of the disk, when the job fails', function (ImportMode $mode, string $message) {
    Storage::disk('local')->put('catalog-imports/crash.csv', 'name,unit price');
    DatabaseNotification::query()->delete();

    (new ProcessCatalogItemImportJob('catalog-imports/crash.csv', $this->org->id, $this->user->id, $mode))->failed(new RuntimeException('boom'));

    $notification = DatabaseNotification::where('notifiable_id', $this->user->id)->sole();

    expect($notification->data['title'])->toBe('Import failed')
        ->and($notification->data['body'])->toBe($message)
        ->and(Storage::disk('local')->exists('catalog-imports/crash.csv'))->toBeFalse();
})->with([
    'create only' => [ImportMode::CreateOnly, 'Something went wrong while importing your file. Catalog items already imported were kept; you can upload the file again, existing items will be reported as already existing.'],
    'update only' => [ImportMode::UpdateOnly, 'Something went wrong while importing your file. Rows already imported or updated were kept; you can upload the file again.'],
]);

it('does not notify a user who lost the right to import meanwhile', function () {
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => 'member']);

    Storage::disk('local')->put('catalog-imports/a.csv', "name,unit price\nWorkshop,1500\nBroken,abc\n");
    DatabaseNotification::query()->delete();

    ProcessCatalogItemImportJob::dispatchSync('catalog-imports/a.csv', $this->org->id, $member->id, ImportMode::CreateOnly);

    expect(DatabaseNotification::count())->toBe(0)
        ->and(Storage::disk('local')->files('contact-imports'))->toBe([])
        ->and(Storage::disk('local')->files('catalog-imports'))->toBe([]);
});

it('keeps the failed rows in a file the user can fix and import again', function () {
    $notification = ($this->importCatalog)("name,unit price\nWorkshop,abc\n=cmd|' /c calc'!A0,10\nCoaching,100\n");

    $failed = collect(Storage::disk('local')->files('contact-imports'))->first(fn (string $file): bool => str_starts_with(basename($file), 'failed-'));
    $contents = Storage::disk('local')->get($failed);

    expect($notification->data['body'])->toContain('Imported: 2 | Failed: 1')
        ->and($contents)->toContain("Invalid value for field 'unit price': abc")
        ->and($contents)->toContain('Workshop');
});

it('sends no notification for a clean import to a user who lost the right to import', function () {
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => 'member']);

    Storage::disk('local')->put('catalog-imports/clean.csv', "name,unit price\nWorkshop,1500\n");
    DatabaseNotification::query()->delete();

    ProcessCatalogItemImportJob::dispatchSync('catalog-imports/clean.csv', $this->org->id, $member->id, ImportMode::CreateOnly);

    expect(DatabaseNotification::count())->toBe(0)
        ->and(($this->itemNamed)('Workshop'))->not->toBeNull()
        ->and(Storage::disk('local')->files('catalog-imports'))->toBe([]);
});

it('sends no "Import failed" for an unreadable file to a user who lost the right to import', function () {
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => 'member']);

    Storage::disk('local')->put('catalog-imports/bad.xlsx', 'this is not a spreadsheet');
    DatabaseNotification::query()->delete();

    ProcessCatalogItemImportJob::dispatchSync('catalog-imports/bad.xlsx', $this->org->id, $member->id, ImportMode::CreateOnly);

    expect(DatabaseNotification::count())->toBe(0)
        ->and(Storage::disk('local')->files('catalog-imports'))->toBe([]);
});
