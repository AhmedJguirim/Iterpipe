<?php

use App\Enums\Currency;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Jobs\ProcessDealImportJob;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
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

    $this->helperText = fn ($field): string => collect($field->getChildComponents($field::BELOW_CONTENT_SCHEMA_KEY))->map(fn ($component): string => (string) $component->getContent())->implode(' ');
});

it('queues the import with the chosen mode, the organization and the user, and logs it', function (?string $mode, ImportMode $expected, OrganizationRole $role) {
    $log = fakeSecurityLog();
    $user = ($this->actAs)($role);

    Livewire::test(ListDeals::class)
        ->assertActionVisible('importDeals')
        ->callAction('importDeals', ['file' => UploadedFile::fake()->create('d.csv', 10, 'text/csv'), ...($mode === null ? [] : ['mode' => $mode])])
        ->assertNotified('Import queued');

    Queue::assertPushed(ProcessDealImportJob::class, 1);
    Queue::assertPushed(ProcessDealImportJob::class, function (ProcessDealImportJob $job) use ($user, $expected): bool {
        $properties = (fn (): array => [$this->filePath, $this->organizationId, $this->userId, $this->mode])->call($job);

        return str_starts_with($properties[0], 'deal-imports/')
            && $properties[1] === $this->org->id
            && $properties[2] === $user->id
            && $properties[3] === $expected;
    });

    $lines = collect(securityLogEntries($log))->where('event', 'data.import_queued')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['list' => 'deals', 'mode' => $expected->value]);
})->with([
    'admin, no mode' => [null, ImportMode::CreateOnly, OrganizationRole::Admin],
    'admin update only' => ['update', ImportMode::UpdateOnly, OrganizationRole::Admin],
    'admin create and update' => ['create_and_update', ImportMode::CreateAndUpdate, OrganizationRole::Admin],
    'owner, no mode' => [null, ImportMode::CreateOnly, OrganizationRole::Owner],
    'owner update only' => ['update', ImportMode::UpdateOnly, OrganizationRole::Owner],
    'owner create and update' => ['create_and_update', ImportMode::CreateAndUpdate, OrganizationRole::Owner],
]);

it('hides the import from a member and a viewer, who can still download the template', function (OrganizationRole $role) {
    ($this->actAs)($role);

    Livewire::test(ListDeals::class)
        ->assertActionHidden('importDeals')
        ->assertActionVisible('downloadTemplate');
})->with([OrganizationRole::Member, OrganizationRole::Viewer]);

it('queues and stores nothing for a member or a viewer who forges the import', function (OrganizationRole $role) {
    ($this->actAs)($role);

    Livewire::test(ListDeals::class)
        ->call('mountAction', 'importDeals', [], [])
        ->assertActionNotMounted()
        ->set('mountedActions.0.data.file', UploadedFile::fake()->create('d.csv', 10, 'text/csv'))
        ->call('callMountedAction');

    Queue::assertNotPushed(ProcessDealImportJob::class);
    expect(Storage::disk('local')->files('deal-imports'))->toBe([]);
})->with([OrganizationRole::Member, OrganizationRole::Viewer]);

it('puts the import and the template between the board view and the export', function () {
    ($this->actAs)(OrganizationRole::Admin);

    $page = Livewire::test(ListDeals::class)->instance();
    $names = collect($page->getCachedHeaderActions())->map(fn ($action): string => $action->getName())->all();

    expect($names)->toBe(['create', 'boardView', 'downloadTemplate', 'importDeals', 'exportDeals']);
});

it('explains the modes and the file in the words of deals', function () {
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ListDeals::class)
        ->mountAction('importDeals')
        ->assertSchemaComponentExists('mode', 'mountedActionSchema0', function (Radio $field): bool {
            return $field->getLabel() === 'What should the import do?'
                && array_keys($field->getOptions()) === ['create', 'update', 'create_and_update']
                && $field->isRequired()
                && $field->getDefaultState() === ImportMode::CreateOnly
                && $field->getDescription('create') === 'Adds the deals that are new. A deal that already exists is reported as failed.'
                && $field->getDescription('update') === 'Updates the deals that already exist. A deal that is not found is reported as failed.'
                && $field->getDescription('create_and_update') === 'Updates the deals that exist and adds the new ones.'
                && ($this->helperText)($field) === 'Update modes match each row by its "id" column, from an exported deals file. Deals are never matched by title: in "Create only" and "Create and update", a row without an id always adds a new deal. A blank cell keeps the current value and "-" clears it.';
        })
        ->assertSchemaComponentExists('file', 'mountedActionSchema0', function (FileUpload $field): bool {
            return ($this->helperText)($field) === 'CSV or Excel (.xlsx). Comma- or semicolon-separated CSV files are accepted. The first row must contain the column headers — use the Excel template, or an exported deals file for the update modes. Stages, owners and lost reasons must already exist: they are found, never created. A contact or company that isn\'t found is left out: the deal is imported without it, and the notification lists the row. Values are in EUR. Write dates as dd-mm-yyyy (or yyyy-mm-dd). A new won or lost deal takes its date from the "won at" or "lost at" column (dd-mm-yyyy hh:mm, in the organization\'s timezone unless the header names one), or today when the cell is blank. An updated deal keeps its won or lost date, or gets today when it becomes won or lost. A new deal takes its creation date from the "created at" column, in the same format, or today when the cell is blank. An updated deal keeps its creation date. Up to 10 MB and 20,000 rows.';
        });
});

it('refuses a file that is too large, with the size tip', function () {
    ($this->actAs)(OrganizationRole::Admin);

    $page = Livewire::test(ListDeals::class)
        ->mountAction('importDeals')
        ->set('mountedActions.0.data.file', UploadedFile::fake()->create('big.csv', 11 * 1024, 'text/csv'))
        ->callMountedAction();

    expect(implode(' ', $page->errors()->get('mountedActions.0.data.file')))->toContain('This file is too large: the maximum is 10 MB. Tip: save it as .xlsx, which is much smaller than CSV.');
    Queue::assertNotPushed(ProcessDealImportJob::class);
    expect(Storage::disk('local')->files('deal-imports'))->toBe([]);
});

it('refuses a pdf with the import sentence and accepts a csv and an xlsx', function () {
    ($this->actAs)(OrganizationRole::Admin);

    $page = Livewire::test(ListDeals::class)
        ->mountAction('importDeals')
        ->set('mountedActions.0.data.file', UploadedFile::fake()->create('d.pdf', 10, 'application/pdf'))
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.file'))->toBe(['Upload a CSV or an Excel (.xlsx) file.']);
    Queue::assertNotPushed(ProcessDealImportJob::class);

    Livewire::test(ListDeals::class)
        ->callAction('importDeals', ['file' => UploadedFile::fake()->create('d.csv', 10, 'text/csv')])
        ->assertHasNoActionErrors();
    Livewire::test(ListDeals::class)
        ->callAction('importDeals', ['file' => UploadedFile::fake()->create('d.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')])
        ->assertHasNoActionErrors();

    Queue::assertPushed(ProcessDealImportJob::class, 2);
});

it('refuses a csv with binary data at upload, before the import sees it', function () {
    ($this->actAs)(OrganizationRole::Admin);

    $page = Livewire::test(ListDeals::class)
        ->mountAction('importDeals')
        ->set('mountedActions.0.data.file', UploadedFile::fake()->createWithContent('nul.csv', "title,value\nAcme,1\0\n")->mimeType('application/octet-stream'));

    expect($page->errors()->get('mountedActions.0.data.file'))->toBe(['This file type is not accepted. Check the accepted types under the field.']);
    Queue::assertNotPushed(ProcessDealImportJob::class);
});

it('answers "Import not queued" over the cap, queues nothing and deletes the file', function () {
    $admin = ($this->actAs)(OrganizationRole::Admin);
    ImportExportLimits::claim(ImportExportLimits::IMPORTS, $this->org->id, $admin->id, 'slot-a');
    ImportExportLimits::claim(ImportExportLimits::IMPORTS, $this->org->id, $admin->id, 'slot-b');

    Livewire::test(ListDeals::class)
        ->callAction('importDeals', ['file' => UploadedFile::fake()->create('d.csv', 10, 'text/csv')])
        ->assertNotified('Import not queued');

    Queue::assertNotPushed(ProcessDealImportJob::class);
    expect(Storage::disk('local')->files('deal-imports'))->toBe([]);
});

it('refuses a forged mode without queuing anything', function () {
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ListDeals::class)
        ->callAction('importDeals', ['file' => UploadedFile::fake()->create('d.csv', 10, 'text/csv'), 'mode' => 'delete_everything'])
        ->assertHasActionErrors(['mode']);

    Queue::assertNotPushed(ProcessDealImportJob::class);
});

it('refuses an .xls file by its extension, queues nothing, deletes the file and logs no queued import', function () {
    $log = fakeSecurityLog();
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ListDeals::class)
        ->callAction('importDeals', ['file' => UploadedFile::fake()->create('deals.xls', 10, 'application/vnd.ms-excel')])
        ->assertNotified('Unsupported file type');

    Queue::assertNotPushed(ProcessDealImportJob::class);
    expect(Storage::disk('local')->files('deal-imports'))->toBe([])
        ->and(collect(securityLogEntries($log))->where('event', 'data.import_queued'))->toBeEmpty();
});
