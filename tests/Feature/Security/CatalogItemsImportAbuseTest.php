<?php

use App\Enums\Currency;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Jobs\ProcessCatalogItemImportJob;
use App\Models\CatalogItem;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * FEAT-236: forged, repeated and stale catalog imports queue and write nothing.
 */
beforeEach(function () {
    Storage::fake('local');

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

it('hides the import from a member or a viewer and refuses calling it', function (OrganizationRole $role) {
    Queue::fake();
    ($this->actAs)($role);
    $log = fakeSecurityLog();

    Livewire::test(ManageCatalogItems::class)->assertActionHidden('importCatalogItems');

    Livewire::test(ManageCatalogItems::class)
        ->call('mountAction', 'importCatalogItems', [], [])
        ->assertActionNotMounted()
        ->set('mountedActions.0.data.file', UploadedFile::fake()->create('c.csv', 10, 'text/csv'))
        ->call('callMountedAction');

    Queue::assertNothingPushed();
    expect(collect(securityLogEntries($log))->where('event', 'data.import_queued')->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([OrganizationRole::Member, OrganizationRole::Viewer]);

it('queues nothing for an admin demoted to member with the page open', function () {
    Queue::fake();
    $admin = ($this->actAs)(OrganizationRole::Admin);

    $page = Livewire::test(ManageCatalogItems::class);

    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value]);
    $admin->forgetRoles();

    $page->call('mountAction', 'importCatalogItems', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    Queue::assertNothingPushed();
});

it('refuses a forged mode with an error on the mode and queues nothing', function () {
    Queue::fake();
    ($this->actAs)(OrganizationRole::Admin);

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['mode' => 'delete', 'file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')])
        ->assertHasActionErrors(['mode']);

    Queue::assertNothingPushed();
});

it('refuses the id of another organization\'s item and leaves that item untouched', function () {
    $admin = ($this->actAs)(OrganizationRole::Admin);
    $globex = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $globex->update(['currency' => Currency::Eur]);
    $secret = CatalogItem::factory()->create(['organization_id' => $globex->id, 'name' => 'Globex secret', 'unit_price' => '10.00']);

    Storage::disk('local')->put('catalog-imports/forged.csv', "id,unit price\n{$secret->id},0\n");
    DatabaseNotification::query()->delete();

    ProcessCatalogItemImportJob::dispatchSync('catalog-imports/forged.csv', $this->org->id, $admin->id, ImportMode::UpdateOnly);

    $body = DatabaseNotification::where('notifiable_id', $admin->id)->sole()->data['body'];

    expect($body)->toContain("Row 1: No catalog item with id {$secret->id}.")
        ->and($secret->fresh()->unit_price)->toBe('10.00')
        ->and($secret->fresh()->name)->toBe('Globex secret');
});

it('refuses a queued import over the caps and deletes the uploaded file', function () {
    Queue::fake();
    $admin = ($this->actAs)(OrganizationRole::Admin);
    ImportExportLimits::claim(ImportExportLimits::IMPORTS, $this->org->id, $admin->id, 'slot-a');
    ImportExportLimits::claim(ImportExportLimits::IMPORTS, $this->org->id, $admin->id, 'slot-b');

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c.csv', 10, 'text/csv')])
        ->assertNotified('Import not queued');

    Queue::assertNotPushed(ProcessCatalogItemImportJob::class);
    expect(Storage::disk('local')->files('catalog-imports'))->toBe([]);
});

it('does not hand a slot back to an import that was refused: the third is refused, the first two stay claimed', function () {
    Queue::fake();
    ($this->actAs)(OrganizationRole::Admin);

    foreach (range(1, 2) as $n) {
        Livewire::test(ManageCatalogItems::class)
            ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create("c{$n}.csv", 10, 'text/csv')])
            ->assertNotified('Import queued');
    }

    Livewire::test(ManageCatalogItems::class)
        ->callAction('importCatalogItems', ['file' => UploadedFile::fake()->create('c3.csv', 10, 'text/csv')])
        ->assertNotified('Import not queued');

    Queue::assertPushed(ProcessCatalogItemImportJob::class, 2);
});

it('stores a spreadsheet formula as plain text and never evaluates it', function () {
    $admin = ($this->actAs)(OrganizationRole::Admin);

    Storage::disk('local')->put('catalog-imports/formula.csv', "name,description,unit price\n\"=HYPERLINK(\"\"http://x\"\",\"\"y\"\")\",+cmd|' /c calc'!A0,10\n");

    ProcessCatalogItemImportJob::dispatchSync('catalog-imports/formula.csv', $this->org->id, $admin->id, ImportMode::CreateOnly);

    $item = CatalogItem::forOrganization($this->org->id)->sole();

    expect($item->name)->toBe('=HYPERLINK("http://x","y")')
        ->and($item->description)->toBe("+cmd|' /c calc'!A0");
});

it('strips nothing and stores a script tag as text, which the page escapes', function () {
    $admin = ($this->actAs)(OrganizationRole::Admin);

    Storage::disk('local')->put('catalog-imports/xss.csv', "name,unit price\n<script>alert(1)</script>,10\n");

    ProcessCatalogItemImportJob::dispatchSync('catalog-imports/xss.csv', $this->org->id, $admin->id, ImportMode::CreateOnly);

    Livewire::test(ManageCatalogItems::class)
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertSee('<script>alert(1)</script>');
});
