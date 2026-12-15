<?php

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\OrganizationRole;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Jobs\ExportCatalogItemsJob;
use App\Models\CatalogItem;
use App\Models\User;
use App\Support\Tenancy\ImportExportLimits;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function () {
    Queue::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'Europe/Paris', 'currency' => Currency::Eur]);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };

    $this->item = fn (string $name, string $price = '650.00', ?string $tax = null): CatalogItem => CatalogItem::factory()->create([
        'organization_id' => $this->org->id,
        'name' => $name,
        'unit_price' => $price,
        'tax_rate' => $tax,
    ]);

    $this->hosting = ($this->item)('Hosting month', '49.90');
    $this->workshop = ($this->item)('Workshop', '1200.00', '5.50');
    $this->consulting = ($this->item)('Consulting day', '650.00', '20.00');
    $this->audit = ($this->item)('Old audit', '300.00', '0.00');
    $this->audit->delete();

    $this->pushedJob = function (): array {
        return Queue::pushed(ExportCatalogItemsJob::class)
            ->map(fn (ExportCatalogItemsJob $job): array => (fn (): array => [
                'ids' => $this->itemIds,
                'organization' => $this->organizationId,
                'user' => $this->userId,
                'format' => $this->format,
                'name' => $this->downloadName,
            ])->call($job))
            ->values()
            ->all();
    };
});

describe('an admin or the owner', function () {
    it('exports what the list shows, in its default order', function (OrganizationRole $role) {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));
        $user = $role === OrganizationRole::Owner ? $this->owner : ($this->actAs)($role);

        if ($role === OrganizationRole::Owner) {
            $this->actingAs($user);
            Filament::setTenant($this->org);
        }

        Livewire::test(ManageCatalogItems::class)
            ->assertActionVisible('exportCatalogItems')
            ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value])
            ->assertNotified('Export queued');

        $jobs = ($this->pushedJob)();

        expect($jobs)->toHaveCount(1)
            ->and($jobs[0]['ids'])->toBe([$this->consulting->id, $this->hosting->id, $this->workshop->id])
            ->and($jobs[0]['organization'])->toBe($this->org->id)
            ->and($jobs[0]['user'])->toBe($user->id)
            ->and($jobs[0]['format'])->toBe('csv')
            ->and($jobs[0]['name'])->toBe('catalog-items-2026-12-15.csv');
    })->with([OrganizationRole::Admin, OrganizationRole::Owner]);
});

describe('an admin', function () {
    beforeEach(function () {
        $this->admin = ($this->actAs)(OrganizationRole::Admin);
    });

    it('exports the archived items the Trashed filter shows, and marks them', function () {
        Storage::fake('local');

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', false)
            ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['ids'])->toBe([$this->audit->id]);

        Queue::pushed(ExportCatalogItemsJob::class)->sole()->handle();

        $file = Storage::disk('local')->files('exports')[0];
        $rows = SimpleExcelReader::create(Storage::disk('local')->path($file), 'csv')->getRows()->all();

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['name'])->toBe('Old audit')
            ->and($rows[0]['unit price'])->toBe('300.00')
            ->and($rows[0]['tax rate'])->toBe('0')
            ->and($rows[0]['archived'])->toBe('Yes');
    });

    it('follows a column sort the user picks', function () {
        Livewire::test(ManageCatalogItems::class)
            ->sortTable('unit_price', 'desc')
            ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['ids'])->toBe([$this->workshop->id, $this->consulting->id, $this->hosting->id]);
    });

    it('follows the search', function () {
        Livewire::test(ManageCatalogItems::class)
            ->searchTable('host')
            ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['ids'])->toBe([$this->hosting->id]);
    });

    it('exports only the items of the organization in use', function () {
        CatalogItem::factory()->create(['organization_id' => User::factory()->withPersonalOrganization()->create()->personalOrganization()->id, 'name' => 'Globex secret']);

        Livewire::test(ManageCatalogItems::class)->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value]);

        expect(($this->pushedJob)()[0]['ids'])->toBe([$this->consulting->id, $this->hosting->id, $this->workshop->id]);
    });

    it('defaults to Excel and refuses another format', function () {
        Livewire::test(ManageCatalogItems::class)
            ->mountAction('exportCatalogItems')
            ->assertSchemaStateSet(['format' => ExportFormat::Xlsx])
            ->setActionData(['format' => 'pdf'])
            ->callMountedAction()
            ->assertHasActionErrors(['format']);

        Queue::assertNotPushed(ExportCatalogItemsJob::class);
    });

    it('exports the selected items in Excel', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00', 'UTC'));

        Livewire::test(ManageCatalogItems::class)
            ->assertTableBulkActionVisible('exportSelected')
            ->callTableBulkAction('exportSelected', [$this->workshop], ['format' => ExportFormat::Xlsx->value])
            ->assertNotified('Export queued');

        $jobs = ($this->pushedJob)();

        expect($jobs)->toHaveCount(1)
            ->and($jobs[0]['ids'])->toBe([$this->workshop->id])
            ->and($jobs[0]['name'])->toBe('catalog-items-2026-12-15.xlsx');
    });

    it('exports nothing of another organization when the selection is forged', function () {
        $foreign = CatalogItem::factory()->create(['organization_id' => User::factory()->withPersonalOrganization()->create()->personalOrganization()->id, 'name' => 'Globex secret']);

        Livewire::test(ManageCatalogItems::class)
            ->set('isTrackingDeselectedTableRecords', false)
            ->set('selectedTableRecords', [(string) $this->workshop->id, (string) $foreign->id])
            ->set('deselectedTableRecords', [])
            ->call('mountAction', 'exportSelected', [], ['table' => true, 'bulk' => true])
            ->fillForm(['format' => ExportFormat::Csv->value])
            ->callMountedAction();

        $jobs = ($this->pushedJob)();

        expect($jobs)->toHaveCount(1)
            ->and($jobs[0]['ids'])->toBe([$this->workshop->id]);
    });

    it('warns when there is nothing to export', function () {
        CatalogItem::query()->forOrganization($this->org->id)->get()->each->delete();

        Livewire::test(ManageCatalogItems::class)
            ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value])
            ->assertNotified('Nothing to export.');

        Queue::assertNotPushed(ExportCatalogItemsJob::class);
    });

    it('refuses a third export while two are queued for the same user', function () {
        ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $this->admin->id, 'slot-a');
        ImportExportLimits::claim(ImportExportLimits::EXPORTS, $this->org->id, $this->admin->id, 'slot-b');

        Livewire::test(ManageCatalogItems::class)
            ->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value])
            ->assertNotified('Export not queued');

        Queue::assertNotPushed(ExportCatalogItemsJob::class);
    });

    it('logs the queued export without a name', function () {
        $log = fakeSecurityLog();

        Livewire::test(ManageCatalogItems::class)->callAction('exportCatalogItems', ['format' => ExportFormat::Csv->value]);

        $line = collect(securityLogEntries($log))->firstWhere('event', 'data.export_queued');

        expect($line['context']['list'])->toBe('catalog-items')
            ->and($line['context']['format'])->toBe('csv')
            ->and($line['context']['rows'])->toBe(3)
            ->and(json_encode($line['context']))->not->toContain('Consulting');
    });
});
