<?php

use App\Enums\Currency;
use App\Enums\ImportMode;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Filament\Resources\CatalogItems\Schemas\CatalogItemForm;
use App\Models\CatalogItem;
use App\Models\Organization;
use App\Models\User;
use App\Services\CatalogItemImportService;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur]);
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->istanbul = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'istanbul tour', 'unit_price' => '100.00']);

    $this->rawItem = fn (int $organizationId, string $name, ?string $deletedAt = null): array => [
        'organization_id' => $organizationId,
        'name' => $name,
        'unit_price' => '10.00',
        'deleted_at' => $deletedAt,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    $this->archivedItem = function (string $name): CatalogItem {
        $id = DB::table('catalog_items')->insertGetId(($this->rawItem)($this->org->id, $name, '2026-12-01 10:00:00'));

        return CatalogItem::withTrashed()->findOrFail($id);
    };

    $this->liveNames = fn (): array => CatalogItem::query()->orderBy('name')->pluck('name')->all();

    $this->insertAfterNameCheck = function (string $name): void {
        $inserted = false;

        DB::listen(function (QueryExecuted $query) use (&$inserted, $name): void {
            if ($inserted || ! str_starts_with($query->sql, 'select "name" from "catalog_items"')) {
                return;
            }

            $inserted = true;
            DB::table('catalog_items')->insert(($this->rawItem)($this->org->id, $name));
        });
    };
});

describe('the index', function () {
    it('refuses a live duplicate of the same organization, ignoring case', function () {
        expect(fn () => DB::transaction(fn () => DB::table('catalog_items')->insert(($this->rawItem)($this->org->id, 'ISTANBUL TOUR'))))
            ->toThrow(UniqueConstraintViolationException::class);

        expect(CatalogItem::query()->count())->toBe(1);
    });

    it('accepts an archived duplicate', function () {
        DB::table('catalog_items')->insert(($this->rawItem)($this->org->id, 'Istanbul Tour', '2026-12-01 10:00:00'));

        expect(CatalogItem::onlyTrashed()->count())->toBe(1)
            ->and(CatalogItem::query()->count())->toBe(1);
    });

    it('accepts the same name in another organization', function () {
        $globex = Organization::factory()->create();

        DB::table('catalog_items')->insert(($this->rawItem)($globex->id, 'istanbul tour'));

        expect(CatalogItem::query()->forOrganization($globex->id)->count())->toBe(1);
    });
});

describe('the pages and actions', function () {
    it('refuses a create the PHP rule lets through, with the field message', function () {
        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => 'İSTANBUL TOUR', 'description' => '', 'unit_price' => '120', 'tax_rate' => ''])
            ->assertNotified(CatalogItemForm::NAME_TAKEN_MESSAGE)
            ->assertActionHalted(CreateAction::class);

        expect(CatalogItem::query()->count())->toBe(1);
    });

    it('refuses a create racing another create', function () {
        ($this->insertAfterNameCheck)('Hosting');

        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => 'hosting', 'description' => '', 'unit_price' => '20', 'tax_rate' => ''])
            ->assertNotified(CatalogItemForm::NAME_TAKEN_MESSAGE);

        expect(CatalogItem::query()->whereRaw('lower(name) = ?', ['hosting'])->count())->toBe(1)
            ->and(CatalogItem::query()->where('name', 'Hosting')->count())->toBe(1);
    });

    it('still creates in the organization of the page when the name is free', function () {
        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => 'Backup', 'description' => '', 'unit_price' => '5', 'tax_rate' => ''])
            ->assertHasNoActionErrors();

        expect(CatalogItem::query()->where('name', 'Backup')->sole()->organization_id)->toBe($this->org->id);
    });

    it('refuses an edit renaming onto a name the database refuses', function () {
        $consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting day']);

        Livewire::test(ManageCatalogItems::class)
            ->callAction(TestAction::make(EditAction::class)->table($consulting), ['name' => 'İSTANBUL TOUR', 'description' => '', 'unit_price' => '10', 'tax_rate' => ''])
            ->assertNotified(CatalogItemForm::NAME_TAKEN_MESSAGE)
            ->assertActionHalted(TestAction::make(EditAction::class)->table($consulting));

        expect($consulting->fresh()->name)->toBe('Consulting day');
    });

    it('refuses an edit racing a create of the same name', function () {
        $consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting day']);
        ($this->insertAfterNameCheck)('Workshop');

        Livewire::test(ManageCatalogItems::class)
            ->callAction(TestAction::make(EditAction::class)->table($consulting), ['name' => 'workshop', 'description' => '', 'unit_price' => '10', 'tax_rate' => ''])
            ->assertNotified(CatalogItemForm::NAME_TAKEN_MESSAGE);

        expect($consulting->fresh()->name)->toBe('Consulting day');
    });

    it('refuses to restore an item whose name the database refuses', function () {
        $archived = ($this->archivedItem)('İstanbul tour');

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make(RestoreAction::class)->table($archived))
            ->assertNotified('An item named "İstanbul tour" already exists. Rename one of them first.');

        expect($archived->fresh()->trashed())->toBeTrue();
    });

    it('keeps only the refused item archived in a bulk restore', function () {
        $archived = ($this->archivedItem)('İstanbul tour');
        $retainer = ($this->archivedItem)('Retainer');

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->selectTableRecords([$archived, $retainer])
            ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

        $notifications = sentFilamentNotifications();

        expect($retainer->fresh()->trashed())->toBeFalse()
            ->and($archived->fresh()->trashed())->toBeTrue()
            ->and($notifications->last()->getBody())->toContain('An item named "İstanbul tour" already exists. Rename one of them first.');
    });
});

describe('the import', function () {
    it('fails a created row the database refuses and goes on with the next rows', function () {
        $results = app(TenantContext::class)->run($this->org->id, function (): array {
            $service = new CatalogItemImportService($this->org->id);

            $results = [$service->processRow(['name' => 'Consulting', 'unit price' => '100'])];
            DB::table('catalog_items')->insert(($this->rawItem)($this->org->id, 'Hosting'));
            $results[] = $service->processRow(['name' => 'hosting', 'unit price' => '20']);
            $results[] = $service->processRow(['name' => 'Backup', 'unit price' => '5']);

            return $results;
        });

        expect($results)->toBe([
            ['success' => true, 'error' => null],
            ['success' => false, 'error' => 'A catalog item named hosting already exists.'],
            ['success' => true, 'error' => null],
        ])->and(($this->liveNames)())->toBe(['Backup', 'Consulting', 'Hosting', 'istanbul tour']);
    });

    it('fails a created row the database refuses and goes on, for a name the PHP check lets through', function () {
        $results = app(TenantContext::class)->run($this->org->id, function (): array {
            $service = new CatalogItemImportService($this->org->id);

            return [
                $service->processRow(['name' => 'İSTANBUL TOUR', 'unit price' => '20']),
                $service->processRow(['name' => 'Backup', 'unit price' => '5']),
            ];
        });

        expect($results)->toBe([
            ['success' => false, 'error' => 'A catalog item named İSTANBUL TOUR already exists.'],
            ['success' => true, 'error' => null],
        ])->and(($this->liveNames)())->toBe(['Backup', 'istanbul tour']);
    });

    it('fails a rename by id the database refuses and changes nothing', function () {
        $consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting', 'unit_price' => '100.00']);

        [$result, $updated, $next] = app(TenantContext::class)->run($this->org->id, function () use ($consulting): array {
            $service = new CatalogItemImportService($this->org->id, mode: ImportMode::CreateAndUpdate);

            return [
                $service->processRow(['id' => (string) $consulting->id, 'name' => 'İSTANBUL TOUR', 'unit price' => '150']),
                $service->updatedItemsCount(),
                $service->processRow(['id' => (string) $consulting->id, 'name' => 'Consulting plus', 'unit price' => '160']),
            ];
        });

        expect($result)->toBe(['success' => false, 'error' => 'A catalog item named İSTANBUL TOUR already exists.'])
            ->and($updated)->toBe(0)
            ->and($next)->toBe(['success' => true, 'error' => null])
            ->and($consulting->fresh()->name)->toBe('Consulting plus')
            ->and($consulting->fresh()->unit_price)->toBe('160.00');
    });
});
