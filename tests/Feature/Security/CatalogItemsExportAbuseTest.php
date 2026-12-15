<?php

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\OrganizationRole;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Jobs\ExportCatalogItemsJob;
use App\Models\CatalogItem;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-235: forged, repeated and stale catalog exports queue and write nothing.
 */
beforeEach(function () {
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

    $this->consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting day']);
    $this->globexOrg = User::factory()->withPersonalOrganization()->create()->personalOrganization();
    $this->globexItem = CatalogItem::factory()->create(['organization_id' => $this->globexOrg->id, 'name' => 'Globex secret']);

    $this->queuedLines = fn (mixed $log): int => collect(securityLogEntries($log))->where('event', 'data.export_queued')->count();
});

it('hides the export actions from a member or a viewer and refuses calling them', function (OrganizationRole $role) {
    Queue::fake();
    ($this->actAs)($role);
    $log = fakeSecurityLog();

    Livewire::test(ManageCatalogItems::class)
        ->assertActionHidden('exportCatalogItems')
        ->assertTableBulkActionHidden('exportSelected');

    Livewire::test(ManageCatalogItems::class)
        ->call('mountAction', 'exportCatalogItems', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    Livewire::test(ManageCatalogItems::class)
        ->set('selectedTableRecords', [$this->consulting->getKey()])
        ->call('mountAction', 'exportSelected', [], ['table' => true, 'bulk' => true])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    Queue::assertNothingPushed();
    expect(($this->queuedLines)($log))->toBe(0);
})->with([OrganizationRole::Member, OrganizationRole::Viewer]);

it('queues nothing for an admin demoted to member with the page open', function () {
    Queue::fake();
    $admin = ($this->actAs)(OrganizationRole::Admin);
    $log = fakeSecurityLog();

    $page = Livewire::test(ManageCatalogItems::class);

    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value]);
    $admin->forgetRoles();

    $page->call('mountAction', 'exportCatalogItems', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    Queue::assertNothingPushed();
    expect(($this->queuedLines)($log))->toBe(0);
});

it('never writes another organization\'s item', function () {
    Storage::fake('local');

    ExportCatalogItemsJob::dispatchSync([$this->consulting->id, $this->globexItem->id], $this->org->id, $this->owner->id, 'csv', 'catalog-items.csv');

    $file = Storage::disk('local')->files('exports')[0];
    $rows = SimpleExcelReader::create(Storage::disk('local')->path($file), 'csv')->getRows()->all();

    expect(array_column($rows, 'name'))->toBe(['Consulting day'])
        ->and(json_encode($rows))->not->toContain('Globex secret');
});

it('keeps no file and sends no notification when the admin is made a viewer before the job ends', function () {
    Storage::fake('local');
    $admin = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value]);
    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Viewer->value]);
    DatabaseNotification::query()->delete();

    ExportCatalogItemsJob::dispatchSync([$this->consulting->id], $this->org->id, $admin->id, 'csv', 'catalog-items.csv');

    expect(Storage::disk('local')->files('exports'))->toBe([])
        ->and(DatabaseNotification::where('notifiable_id', $admin->id)->count())->toBe(0);
});

it('answers 403 to an existing catalog link once the admin is a member', function () {
    Storage::fake('local');
    $admin = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value]);
    $file = 'catalog-o'.$this->org->id.'-u'.$admin->id.'-'.Str::random(40).'.csv';
    Storage::disk('local')->put("exports/{$file}", 'id');
    $link = fn (): string => URL::temporarySignedRoute('exports.download', now()->addHour(), [
        'file' => $file, 'user' => $admin->id, 'organization' => $this->org->id, 'name' => 'catalog-items-2026-12-15.csv',
    ]);

    $this->actingAs($admin)->get($link())->assertOk();

    $this->org->members()->updateExistingPivot($admin->id, ['role' => OrganizationRole::Member->value]);
    $admin->forgetRoles();

    $this->actingAs($admin)->get($link())->assertForbidden();
});

it('refuses a forged format and queues nothing', function (mixed $format) {
    Queue::fake();
    ($this->actAs)(OrganizationRole::Admin);
    $log = fakeSecurityLog();

    Livewire::test(ManageCatalogItems::class)
        ->mountAction('exportCatalogItems')
        ->setActionData(['format' => $format])
        ->callMountedAction()
        ->assertHasActionErrors(['format']);

    Queue::assertNothingPushed();
    expect(($this->queuedLines)($log))->toBe(0);
})->with(['pdf', [['csv']], '', 'CSV ']);

it('refuses a third export while two are held', function () {
    Queue::fake();
    $admin = ($this->actAs)(OrganizationRole::Admin);
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $admin->id, 'slot-a');
    ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $admin->id, 'slot-b');

    Livewire::test(ManageCatalogItems::class)
        ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value]);

    $notification = sentFilamentNotificationData()[0] ?? [];

    expect($notification['title'] ?? null)->toBe('Export not queued')
        ->and($notification['body'] ?? null)->toBe('You already have 2 exports waiting or being built. Try again when one of them is ready.');
    Queue::assertNothingPushed();
});
