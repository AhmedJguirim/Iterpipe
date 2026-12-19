<?php

use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Pages\Tenancy\RegisterOrganization;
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
use App\Support\Security\UploadIsVirusFree;
use App\Support\Security\VirusScanner;
use App\Support\Security\VirusScanResult;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * FEAT-216: the organization logos and the contact/company import files are scanned by ClamAV when the form is
 * submitted, before Filament stores them. The scanner is an anonymous fake: no test opens a real socket.
 */
beforeEach(function () {
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    config(['security.antivirus.enabled' => true, 'security.antivirus.when_unavailable' => 'refuse']);
    $this->log = fakeSecurityLog();

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio']);
    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com']);
    $this->ada = User::factory()->onboardingCompleted()->create(['email' => 'ada@example.com']);
    $this->acme->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->ada, ['role' => OrganizationRole::Admin->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);
});

/**
 * Binds a scanner that records the scanned paths and answers with the given result, or throws when it is null.
 */
function uploadScanFake(?VirusScanResult $answer): object
{
    $fake = new class($answer) extends VirusScanner
    {
        /** @var list<string> */
        public array $scanned = [];

        public function __construct(private ?VirusScanResult $answer) {}

        public function scan(string $path): VirusScanResult
        {
            $this->scanned[] = $path;

            if ($this->answer === null) {
                throw new RuntimeException('The scanner must not be called.');
            }

            return $this->answer;
        }
    };
    app()->instance(VirusScanner::class, $fake);

    return $fake;
}

function uploadScanLogo(): UploadedFile
{
    return UploadedFile::fake()->image('logo.png', 40, 40);
}

function uploadScanCsv(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('people.csv', "name,email\nAna,ana@example.test\n");
}

/**
 * @return list<array{event: string, level: string, context: array<string, mixed>}>
 */
function uploadScanLines(mixed $log, string $event): array
{
    return array_values(collect(securityLogEntries($log))->where('event', $event)->all());
}

function uploadScanImport(string $page, string $action, User $user): Testable
{
    test()->actingAs($user);

    return Livewire::test($page)->callAction($action, ['file' => uploadScanCsv(), 'mode' => 'create']);
}

test('a clean logo is saved on Organization Settings', function () {
    $fake = uploadScanFake(VirusScanResult::clean());
    $this->actingAs($this->olga);

    Livewire::test(EditOrganization::class)
        ->set('data.logo_path', uploadScanLogo())
        ->call('save')
        ->assertHasNoFormErrors();

    $path = $this->acme->fresh()->logo_path;

    expect($fake->scanned)->toHaveCount(1)
        ->and($path)->toStartWith('organization-logos/');
    Storage::disk('local')->assertExists($path);
});

test('an owner replacing the logo with an infected image keeps the old logo', function () {
    Storage::disk('local')->put('organization-logos/old.png', 'old');
    $this->acme->update(['logo_path' => 'organization-logos/old.png']);
    uploadScanFake(VirusScanResult::infected('Win.Test.EICAR_HDB-1'));
    $this->actingAs($this->olga);

    Livewire::test(EditOrganization::class)
        ->set('data.logo_path', uploadScanLogo())
        ->call('save')
        ->assertHasFormErrors(['logo_path' => UploadIsVirusFree::INFECTED_MESSAGE]);

    expect($this->acme->fresh()->logo_path)->toBe('organization-logos/old.png')
        ->and(Storage::disk('local')->files('organization-logos'))->toBe(['organization-logos/old.png']);

    $lines = uploadScanLines($this->log, 'file_upload.refused');

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['upload' => 'organization_logo', 'reason' => 'virus', 'signature' => 'Win.Test.EICAR_HDB-1']);
});

test('the message under the field is the same text on every page and never shows the signature', function () {
    uploadScanFake(VirusScanResult::infected('Win.Test.EICAR_HDB-1'));
    $this->actingAs($this->olga);

    $page = Livewire::test(EditOrganization::class)
        ->set('data.logo_path', uploadScanLogo())
        ->call('save');

    expect($page->errors()->get('data.logo_path'))->toBe([UploadIsVirusFree::INFECTED_MESSAGE])
        ->and(UploadIsVirusFree::INFECTED_MESSAGE)->not->toContain('EICAR');
});

test('an unchanged stored logo is not scanned', function () {
    Storage::disk('local')->put('organization-logos/old.png', 'old');
    $this->acme->update(['logo_path' => 'organization-logos/old.png']);
    $fake = uploadScanFake(null);
    $this->actingAs($this->olga);

    Livewire::test(EditOrganization::class)
        ->fillForm(['description' => 'Design studio'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->acme->fresh()->description)->toBe('Design studio')
        ->and($fake->scanned)->toBe([]);
});

test('an infected logo blocks the creation of a new organization', function () {
    uploadScanFake(VirusScanResult::infected('Win.Test.EICAR_HDB-1'));
    $this->actingAs($this->olga);

    Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Beta Labs'])
        ->set('data.logo_path', uploadScanLogo())
        ->call('register')
        ->assertHasFormErrors(['logo_path' => UploadIsVirusFree::INFECTED_MESSAGE]);

    expect(Organization::query()->where('name', 'Beta Labs')->exists())->toBeFalse()
        ->and(Storage::disk('local')->files('organization-logos'))->toBe([]);
});

test('a clean logo is accepted when registering a new organization', function () {
    $fake = uploadScanFake(VirusScanResult::clean());
    $this->actingAs($this->olga);

    Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Beta Labs'])
        ->set('data.logo_path', uploadScanLogo())
        ->call('register')
        ->assertHasNoFormErrors();

    expect($fake->scanned)->toHaveCount(1)
        ->and(Organization::query()->where('name', 'Beta Labs')->value('logo_path'))->toStartWith('organization-logos/');
});

test('an admin importing an infected file gets the field error and nothing is queued', function (string $page, string $action, string $job, string $directory, string $label) {
    Queue::fake();
    uploadScanFake(VirusScanResult::infected('Win.Test.EICAR_HDB-1'));

    uploadScanImport($page, $action, $this->ada)
        ->assertHasActionErrors(['file' => UploadIsVirusFree::INFECTED_MESSAGE])
        ->assertNotNotified('Import queued');

    Queue::assertNothingPushed();
    expect(Storage::disk('local')->files($directory))->toBe([]);

    $lines = uploadScanLines($this->log, 'file_upload.refused');

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['upload' => $label, 'reason' => 'virus']);

    uploadScanFake(VirusScanResult::clean());
    uploadScanImport($page, $action, $this->ada)->assertNotified('Import queued');

    Queue::assertPushed($job, 1);
})->with([
    'contacts' => [ListContacts::class, 'importContacts', ProcessContactImportJob::class, 'contact-imports', 'contact_import'],
    'companies' => [ListCompanies::class, 'importCompanies', ProcessCompanyImportJob::class, 'company-imports', 'company_import'],
    'catalog items' => [ManageCatalogItems::class, 'importCatalogItems', ProcessCatalogItemImportJob::class, 'catalog-imports', 'catalog_import'],
    'deals' => [ListDeals::class, 'importDeals', ProcessDealImportJob::class, 'deal-imports', 'deal_import'],
]);

test('a member who may not import still cannot, and nothing is scanned', function () {
    Queue::fake();
    $fake = uploadScanFake(null);
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($viewer);

    Livewire::test(ListContacts::class)
        ->call('mountAction', 'importContacts')
        ->assertActionNotMounted();

    expect($fake->scanned)->toBe([]);
    Queue::assertNothingPushed();
});

test('scanner down: refuse and any other setting refuse, allow lets the files through', function (string $setting, bool $refused) {
    Queue::fake();
    config(['security.antivirus.when_unavailable' => $setting]);
    uploadScanFake(VirusScanResult::unavailable());

    $import = uploadScanImport(ListContacts::class, 'importContacts', $this->ada);

    if ($refused) {
        $import->assertHasActionErrors(['file' => UploadIsVirusFree::UNAVAILABLE_MESSAGE])->assertNotNotified('Import queued');
    } else {
        $import->assertHasNoActionErrors()->assertNotified('Import queued');
    }

    $this->actingAs($this->olga);
    $logo = Livewire::test(EditOrganization::class)
        ->set('data.logo_path', uploadScanLogo())
        ->call('save');

    if ($refused) {
        $logo->assertHasFormErrors(['logo_path' => UploadIsVirusFree::UNAVAILABLE_MESSAGE]);

        Queue::assertNothingPushed();
        expect($this->acme->fresh()->logo_path)->toBeNull()
            ->and(Storage::disk('local')->files('organization-logos'))->toBe([])
            ->and(uploadScanLines($this->log, 'file_upload.refused'))->toHaveCount(2)
            ->and(collect(uploadScanLines($this->log, 'file_upload.refused'))->pluck('context.reason')->unique()->all())->toBe(['scanner_unavailable'])
            ->and(uploadScanLines($this->log, 'file_upload.not_scanned'))->toBe([]);

        return;
    }

    $logo->assertHasNoFormErrors();

    Queue::assertPushed(ProcessContactImportJob::class, 1);
    $warnings = uploadScanLines($this->log, 'file_upload.not_scanned');

    expect($this->acme->fresh()->logo_path)->toStartWith('organization-logos/')
        ->and($warnings)->toHaveCount(2)
        ->and(collect($warnings)->pluck('context.upload')->all())->toBe(['contact_import', 'organization_logo'])
        ->and(collect($warnings)->pluck('level')->unique()->all())->toBe(['warning'])
        ->and(uploadScanLines($this->log, 'file_upload.refused'))->toBe([]);
})->with([
    'refuse' => ['refuse', true],
    'nonsense' => ['nonsense', true],
    'Allow in capitals' => ['Allow', true],
    'allow' => ['allow', false],
]);

test('with scanning off nothing is scanned and nothing is logged', function (mixed $enabled) {
    Queue::fake();
    config(['security.antivirus.enabled' => $enabled]);
    $fake = uploadScanFake(null);

    uploadScanImport(ListContacts::class, 'importContacts', $this->ada)->assertNotified('Import queued');
    $this->actingAs($this->olga);
    Livewire::test(EditOrganization::class)->set('data.logo_path', uploadScanLogo())->call('save')->assertHasNoFormErrors();

    Queue::assertPushed(ProcessContactImportJob::class, 1);
    expect($this->acme->fresh()->logo_path)->toStartWith('organization-logos/')
        ->and($fake->scanned)->toBe([])
        ->and(collect(securityLogEntries($this->log))->filter(fn (array $line): bool => str_starts_with($line['event'], 'file_upload.'))->all())->toBe([]);
})->with([
    'false' => [false],
    'string true is not exactly true' => ['true'],
]);

test('the rule ignores what is not an upload', function (mixed $value) {
    $fake = uploadScanFake(null);
    $failed = [];

    (new UploadIsVirusFree('organization_logo'))->validate('logo_path', $value, function (string $message) use (&$failed): void {
        $failed[] = $message;
    });

    expect($failed)->toBe([])
        ->and($fake->scanned)->toBe([]);
})->with([
    'stored path' => ['organization-logos/old.png'],
    'null' => [null],
    'array' => [['organization-logos/old.png']],
]);

test('the rule scans the server path of the upload, never the client name', function () {
    $fake = uploadScanFake(VirusScanResult::clean());
    $file = UploadedFile::fake()->createWithContent('../../etc/passwd.csv', "a\n");

    (new UploadIsVirusFree('contact_import'))->validate('file', $file, fn (string $message) => null);

    expect($fake->scanned)->toBe([(string) $file->getRealPath()]);
});
