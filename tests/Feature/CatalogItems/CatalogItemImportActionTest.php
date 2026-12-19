<?php

use App\Enums\Currency;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Jobs\ProcessCatalogItemImportJob;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur]);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };
});

it('queues the import of the file for an admin and the owner', function (OrganizationRole $role) {
    $user = ($this->actAs)($role);
    $log = fakeSecurityLog();

    Livewire::test(ManageCatalogItems::class)
        ->assertActionVisible('importCatalogItems')
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')])
        ->assertNotified('Import queued');

    Queue::assertPushed(ProcessCatalogItemImportJob::class, function (ProcessCatalogItemImportJob $job) use ($user): bool {
        $properties = (fn (): array => [$this->filePath, $this->organizationId, $this->userId])->call($job);

        return str_starts_with($properties[0], 'catalog-imports/') && $properties[1] === $this->org->id && $properties[2] === $user->id;
    });

    $line = collect(securityLogEntries($log))->firstWhere('event', 'data.import_queued');

    expect($line['context'])->toMatchArray(['list' => 'catalog', 'mode' => 'create']);
})->with([OrganizationRole::Admin, OrganizationRole::Owner]);

it('puts the import between the export and the new item buttons', function () {
    ($this->actAs)(OrganizationRole::Admin);

    $page = Livewire::test(ManageCatalogItems::class)->instance();
    $names = collect($page->getCachedHeaderActions())->map(fn ($action): string => $action->getName())->values()->all();

    expect($names)->toBe(['exportCatalogItems', 'importCatalogItems', 'create']);
});

it('explains the columns, the currency and the modes', function () {
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ManageCatalogItems::class)
        ->mountAction('importCatalogItems')
        ->assertSchemaComponentExists('mode', 'mountedActionSchema0', function (Radio $field): bool {
            return $field->getLabel() === 'What should the import do?'
                && array_keys($field->getOptions()) === ['create', 'update', 'create_and_update']
                && $field->isRequired()
                && $field->getDefaultState() === ImportMode::CreateOnly
                && $field->getDescription('update') === 'Updates the catalog items that already exist. A catalog item that is not found is reported as failed.'
                && $field->getDescription('create') === 'Adds the catalog items that are new. A catalog item that already exists is reported as failed.';
        })
        ->assertSchemaComponentExists('file', 'mountedActionSchema0', function (FileUpload $field): bool {
            $helperText = collect($field->getChildComponents($field::BELOW_CONTENT_SCHEMA_KEY))->map(fn ($component): string => (string) $component->getContent())->implode(' ');

            return str_contains($helperText, 'name, description, unit price, tax rate')
                && str_contains($helperText, 'Prices are in EUR.')
                && str_contains($helperText, 'already exists is not updated in "Create only" mode')
                && str_contains($helperText, '10 MB')
                && str_contains($helperText, '20,000 rows');
        });
});

it('names the currency of the organization in the file help', function () {
    $this->org->update(['currency' => Currency::Usd]);
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ManageCatalogItems::class)
        ->mountAction('importCatalogItems')
        ->assertSchemaComponentExists('file', 'mountedActionSchema0', function (FileUpload $field): bool {
            $helperText = collect($field->getChildComponents($field::BELOW_CONTENT_SCHEMA_KEY))->map(fn ($component): string => (string) $component->getContent())->implode(' ');

            return str_contains($helperText, 'Prices are in USD.') && ! str_contains($helperText, 'EUR');
        });
});

it('passes the chosen mode to the job', function (?string $mode, ImportMode $expected, OrganizationRole $role) {
    ($this->actAs)($role);

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv'), ...($mode === null ? [] : ['mode' => $mode])])
        ->assertNotified('Import queued');

    Queue::assertPushed(ProcessCatalogItemImportJob::class, fn (ProcessCatalogItemImportJob $job): bool => (fn (): ImportMode => $this->mode)->call($job) === $expected);
})->with([
    'admin update' => ['update', ImportMode::UpdateOnly, OrganizationRole::Admin],
    'owner create and update' => ['create_and_update', ImportMode::CreateAndUpdate, OrganizationRole::Owner],
    'admin create' => ['create', ImportMode::CreateOnly, OrganizationRole::Admin],
    'admin none given' => [null, ImportMode::CreateOnly, OrganizationRole::Admin],
]);

it('refuses a file that is too large and one of an unsupported type, and queues nothing', function () {
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('big.csv', 11 * 1024, 'text/csv')])
        ->assertHasActionErrors(['file']);

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')])
        ->assertHasActionErrors(['file']);

    Queue::assertNotPushed(ProcessCatalogItemImportJob::class);
});

it('refuses an .xls file by its extension, queues nothing, deletes the file and logs no queued import', function () {
    $log = fakeSecurityLog();
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('catalog.xls', 10, 'application/vnd.ms-excel')])
        ->assertNotified('Unsupported file type');

    Queue::assertNotPushed(ProcessCatalogItemImportJob::class);
    expect(Storage::disk('local')->files('catalog-imports'))->toBe([])
        ->and(collect(securityLogEntries($log))->where('event', 'data.import_queued'))->toBeEmpty();
});

it('accepts a csv and an xlsx and refuses a csv with binary data at upload', function () {
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')])
        ->assertHasNoActionErrors();
    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')])
        ->assertHasNoActionErrors();
    Queue::assertPushed(ProcessCatalogItemImportJob::class, 2);

    $page = Livewire::test(ManageCatalogItems::class)
        ->mountAction('importCatalogItems')
        ->set('mountedActions.0.data.file', UploadedFile::fake()->createWithContent('nul.csv', "name,unit price\nAcme,1\0\n")->mimeType('application/octet-stream'));

    expect($page->errors()->get('mountedActions.0.data.file'))->toBe(['This file type is not accepted. Check the accepted types under the field.']);
    Queue::assertPushed(ProcessCatalogItemImportJob::class, 2);
});
