<?php

use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Jobs\ProcessCatalogItemImportJob;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\ProcessContactImportJob;
use App\Jobs\ProcessDealImportJob;
use App\Models\Organization;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * SEC-76: a string in a file upload's state is a path already on the disk; every upload refuses one that is not the
 * record's saved value and logs the refusal.
 */

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->ada = User::factory()->onboardingCompleted()->create(['email' => 'ada@acme.test']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme']);
    $this->acme->members()->attach($this->ada, ['role' => OrganizationRole::Admin->value]);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);

    $this->exportPath = "exports/contacts-o{$this->globex->id}-u5-".str_repeat('a', 40).'.csv';
    $this->failedPath = "contact-imports/failed-o{$this->globex->id}-u5-".str_repeat('b', 40).'.csv';
    Storage::disk('local')->put($this->exportPath, "name,email\nGina Globex,gina@globex.test\n");
    Storage::disk('local')->put($this->failedPath, "row,error,name\n2,Bad,Gus\n");

    $this->log = fakeSecurityLog();

    $this->actingAs($this->ada);
    Filament::setTenant($this->acme);
});

/**
 * @return list<array{event: string, level: string, context: array<string, mixed>}>
 */
function forgedUploadLines(mixed $log): array
{
    return array_values(collect(securityLogEntries($log))->where('event', 'request.forged_value')->all());
}

test('an admin forging another organization\'s file path into an import is refused, logged and nothing is queued or deleted', function (string $page, string $action, string $job, string $pathProperty) {
    $path = $this->{$pathProperty};
    $component = Livewire::test($page)->instance()->getName();

    $test = Livewire::test($page)
        ->mountAction($action)
        ->set('mountedActions.0.data.file', ['forged' => $path])
        ->callMountedAction();

    expect($test->errors()->get('mountedActions.0.data.file'))->toContain('The file field contains a file path that is not permitted.');
    Queue::assertNotPushed($job);
    $test->assertNotNotified('Import queued');
    Storage::disk('local')->assertExists($path);

    $lines = forgedUploadLines($this->log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['guard' => 'file_upload_path', 'component' => $component, 'user_id' => $this->ada->id, 'organization_id' => $this->acme->id]);
})->with([
    'contacts' => [ListContacts::class, 'importContacts', ProcessContactImportJob::class, 'exportPath'],
    'companies' => [ListCompanies::class, 'importCompanies', ProcessCompanyImportJob::class, 'failedPath'],
    'catalog items' => [ManageCatalogItems::class, 'importCatalogItems', ProcessCatalogItemImportJob::class, 'exportPath'],
    'deals' => [ListDeals::class, 'importDeals', ProcessDealImportJob::class, 'exportPath'],
]);

test('a real upload is still queued and logs nothing', function () {
    Livewire::test(ListContacts::class)
        ->callAction('importContacts', ['file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')])
        ->assertNotified('Import queued');

    Queue::assertPushed(ProcessContactImportJob::class, function (ProcessContactImportJob $job): bool {
        return str_starts_with((fn (): string => $this->filePath)->call($job), 'contact-imports/');
    });
    expect(forgedUploadLines($this->log))->toBe([]);
});

test('a forged logo path is refused and logged, and the organization keeps no logo', function () {
    $owner = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($owner, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($owner);
    Filament::setTenant($this->acme);
    Storage::disk('local')->put('organization-logos/globex.png', 'png');

    $page = Livewire::test(EditOrganization::class)
        ->set('data.logo_path', ['forged' => 'organization-logos/globex.png'])
        ->call('save');

    expect($page->errors()->get('data.logo_path'))->toContain('The logo field contains a file path that is not permitted.')
        ->and($this->acme->fresh()->logo_path)->toBeNull();
    Storage::disk('local')->assertExists('organization-logos/globex.png');

    $lines = forgedUploadLines($this->log);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('file_upload_path');
});

test('the saved logo is kept without a log line', function () {
    $owner = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($owner, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($owner);
    Filament::setTenant($this->acme);
    Storage::disk('local')->put('organization-logos/acme.png', 'png');
    $this->acme->forceFill(['logo_path' => 'organization-logos/acme.png'])->save();

    Livewire::test(EditOrganization::class)
        ->fillForm(['city' => 'Paris'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->acme->fresh()->logo_path)->toBe('organization-logos/acme.png')
        ->and($this->acme->fresh()->city)->toBe('Paris')
        ->and(forgedUploadLines($this->log))->toBe([]);
});

test('no file upload drops the logging hook', function () {
    $callers = collect(File::allFiles(app_path()))
        ->filter(fn ($file): bool => $file->getExtension() === 'php' && str_contains($file->getContents(), 'preventFilePathTampering('))
        ->map(fn ($file): string => $file->getPathname())
        ->values()
        ->all();

    expect($callers)->toBe([app_path('Filament/Support/FileUploadState.php')]);
});
