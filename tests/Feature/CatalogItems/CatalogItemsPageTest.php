<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Filament\Resources\CatalogItems\CatalogItemResource;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Filament\Resources\CatalogItems\Schemas\CatalogItemForm;
use App\Filament\Resources\EmailTemplates\EmailTemplateResource;
use App\Models\CatalogItem;
use App\Models\Organization;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Eur]);
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting day', 'unit_price' => '650.00', 'tax_rate' => null]);
    $this->audit = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Audit', 'unit_price' => '1200.00', 'tax_rate' => '20.00']);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return $user;
    };

    $this->fieldError = fn ($page, string $field): array => $page->errors()->get("mountedActions.0.data.{$field}");
    $this->validData = fn (array $override = []): array => array_merge(['name' => 'Training', 'description' => '', 'unit_price' => '100', 'tax_rate' => ''], $override);
});

it('lists the items of the organization by name with price and tax rate', function () {
    $this->get(CatalogItemResource::getUrl('index'))->assertOk();

    Livewire::test(ManageCatalogItems::class)
        ->assertCanSeeTableRecords([$this->audit, $this->consulting], inOrder: true)
        ->assertTableColumnFormattedStateSet('unit_price', '€1,200.00', $this->audit)
        ->assertTableColumnStateSet('tax_rate', '20%', $this->audit)
        ->assertTableColumnStateSet('tax_rate', null, $this->consulting)
        ->assertSee('Document default')
        ->assertSee('Same as the name');
});

it('is in the Configuration group after the email templates and is not globally searchable', function () {
    expect(CatalogItemResource::getNavigationLabel())->toBe('Products & services')
        ->and(CatalogItemResource::getNavigationGroup())->toBe('Configuration')
        ->and(CatalogItemResource::getNavigationSort())->toBe(17)
        ->and(CatalogItemResource::getNavigationSort())->toBeGreaterThan(EmailTemplateResource::getNavigationSort())
        ->and(CatalogItemResource::canGloballySearch())->toBeFalse();
});

it('shows an empty state that explains the list', function () {
    CatalogItem::query()->delete();

    Livewire::test(ManageCatalogItems::class)
        ->assertSee('No products or services yet')
        ->assertSee('You will pick them when you add lines to an invoice or a quote.');
});

it('formats the tax rate of an item for people', function (?string $rate, ?string $expected) {
    $item = CatalogItem::factory()->make(['tax_rate' => $rate]);

    expect($item->displayTaxRate())->toBe($expected);
})->with([
    'none' => [null, null],
    '5.50' => ['5.50', '5.5%'],
    '20.00' => ['20.00', '20%'],
    '0.00' => ['0.00', '0%'],
    '100.00' => ['100.00', '100%'],
    '12.25' => ['12.25', '12.25%'],
]);

describe('creating and editing', function () {
    it('creates an item with trimmed text and a blank rate in the organization', function () {
        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => '  Workshop half day  ', 'description' => '  Half-day workshop, on site  ', 'unit_price' => '325.5', 'tax_rate' => ''])
            ->assertHasNoActionErrors();

        $item = CatalogItem::query()->where('name', 'Workshop half day')->sole();

        expect($item->organization_id)->toBe($this->org->id)
            ->and($item->description)->toBe('Half-day workshop, on site')
            ->and($item->unit_price)->toBe('325.50')
            ->and($item->tax_rate)->toBeNull()
            ->and($item->lineDescription())->toBe('Half-day workshop, on site');
    });

    it('falls back to the name for a blank description and keeps 0 as a real rate', function () {
        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => 'Hosting month', 'description' => '   ', 'unit_price' => '0', 'tax_rate' => '0'])
            ->assertHasNoActionErrors();

        $item = CatalogItem::query()->where('name', 'Hosting month')->sole();

        expect($item->description)->toBeNull()
            ->and($item->lineDescription())->toBe('Hosting month')
            ->and($item->unit_price)->toBe('0.00')
            ->and($item->tax_rate)->toBe('0.00')
            ->and($item->displayTaxRate())->toBe('0%');
    });

    it('refuses bad input with the field message and creates nothing', function (string $field, string $value, ?string $message) {
        $page = Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ($this->validData)([$field => $value]));

        if ($message === null) {
            $page->assertHasActionErrors([$field => ($field === 'name' && $value === str_repeat('a', 101)) ? 'max' : 'required']);
        } else {
            expect(($this->fieldError)($page, $field))->toContain($message);
        }

        expect(CatalogItem::query()->where('organization_id', $this->org->id)->count())->toBe(2);
    })->with([
        'name empty' => ['name', '', null],
        'name spaces' => ['name', '   ', null],
        'name 101' => ['name', str_repeat('a', 101), null],
        'name taken, other case' => ['name', 'consulting DAY', 'Another item already has this name.'],
        'name taken, padded' => ['name', ' AUDIT ', 'Another item already has this name.'],
        'description 256' => ['description', str_repeat('a', 256), "The description can't be longer than 255 characters."],
        'price empty' => ['unit_price', '', 'Enter a unit price of 0 or more with at most 2 decimals.'],
        'price text' => ['unit_price', 'abc', 'Enter a unit price of 0 or more with at most 2 decimals.'],
        'price negative' => ['unit_price', '-1', 'Enter a unit price of 0 or more with at most 2 decimals.'],
        'price 3 decimals' => ['unit_price', '1.234', 'Enter a unit price of 0 or more with at most 2 decimals.'],
        'price too big' => ['unit_price', '100000000', "The unit price can't be more than 99,999,999.99."],
        'rate negative' => ['tax_rate', '-0.01', 'Enter a tax rate from 0 to 100 with at most 2 decimals.'],
        'rate above 100' => ['tax_rate', '100.01', 'Enter a tax rate from 0 to 100 with at most 2 decimals.'],
        'rate 3 decimals' => ['tax_rate', '5.555', 'Enter a tax rate from 0 to 100 with at most 2 decimals.'],
        'rate text' => ['tax_rate', 'abc', 'Enter a tax rate from 0 to 100 with at most 2 decimals.'],
    ]);

    it('accepts the limits', function () {
        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => str_repeat('b', 100), 'description' => str_repeat('c', 255), 'unit_price' => '99999999.99', 'tax_rate' => '100'])
            ->assertHasNoActionErrors();

        $item = CatalogItem::query()->where('name', str_repeat('b', 100))->sole();

        expect($item->description)->toBe(str_repeat('c', 255))
            ->and($item->unit_price)->toBe('99999999.99')
            ->and($item->tax_rate)->toBe('100.00');
    });

    it('accepts the name of another organization and of a deleted item', function () {
        CatalogItem::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Training']);
        $retainer = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Retainer']);
        $retainer->delete();

        foreach (['Training', 'Retainer'] as $name) {
            Livewire::test(ManageCatalogItems::class)
                ->callAction(CreateAction::class, ($this->validData)(['name' => $name]))
                ->assertHasNoActionErrors();
        }

        expect(CatalogItem::query()->where('organization_id', $this->org->id)->whereIn('name', ['Training', 'Retainer'])->count())->toBe(2);
    });

    it('checks the name against the organization it is given, not the one on screen', function () {
        $globex = Organization::factory()->create();
        Filament::setTenant($globex);

        expect(CatalogItemForm::nameIsTaken($this->org->id, ' audit '))->toBeTrue()
            ->and(CatalogItemForm::nameIsTaken($globex->id, 'audit'))->toBeFalse();
    });

    it('edits an item, including to its own name in another case', function () {
        Livewire::test(ManageCatalogItems::class)
            ->callAction(TestAction::make(EditAction::class)->table($this->audit), ['name' => 'AUDIT', 'unit_price' => '1300', 'tax_rate' => ''])
            ->assertHasNoActionErrors();

        $audit = $this->audit->fresh();

        expect($audit->name)->toBe('AUDIT')
            ->and($audit->unit_price)->toBe('1300.00')
            ->and($audit->tax_rate)->toBeNull();

        $page = Livewire::test(ManageCatalogItems::class)
            ->callAction(TestAction::make(EditAction::class)->table($this->audit), ['name' => 'Consulting day']);

        expect(($this->fieldError)($page, 'name'))->toContain('Another item already has this name.')
            ->and($this->audit->fresh()->name)->toBe('AUDIT');
    });
});

describe('deleting and restoring', function () {
    it('asks first and soft deletes', function () {
        Livewire::test(ManageCatalogItems::class)
            ->assertTableActionExists('delete', fn (DeleteAction $action): bool => $action->getModalDescription() === 'The item is no longer offered on new invoice and quote lines. Lines that already use it keep their own copy of the description, price and tax rate.'
                && $action->isConfirmationRequired()
                && $action->getModalHeading() === 'Delete the "Audit" item?', $this->audit)
            ->callAction(TestAction::make(DeleteAction::class)->table($this->audit))
            ->assertHasNoActionErrors()
            ->assertCanNotSeeTableRecords([$this->audit]);

        expect($this->audit->fresh()->trashed())->toBeTrue();
    });

    it('deletes and restores several items at once', function () {
        Livewire::test(ManageCatalogItems::class)
            ->selectTableRecords([$this->audit, $this->consulting])
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
            ->assertHasNoActionErrors();

        expect(CatalogItem::query()->count())->toBe(0)
            ->and(CatalogItem::onlyTrashed()->count())->toBe(2);

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->selectTableRecords([$this->audit, $this->consulting])
            ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk())
            ->assertHasNoActionErrors();

        expect(CatalogItem::query()->count())->toBe(2);
    });

    it('restores an item', function () {
        $this->audit->delete();

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make(RestoreAction::class)->table($this->audit))
            ->assertHasNoActionErrors();

        expect($this->audit->fresh()->trashed())->toBeFalse();
    });

    it('refuses a restore when an active item has the same name', function () {
        $this->audit->delete();
        CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'audit']);

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make(RestoreAction::class)->table($this->audit))
            ->assertNotified('An item named "Audit" already exists. Rename one of them first.');

        expect($this->audit->fresh()->trashed())->toBeTrue();
    });

    it('keeps the items whose name is taken in a bulk restore', function () {
        $this->audit->delete();
        $this->consulting->delete();
        CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'audit']);

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->selectTableRecords([$this->audit, $this->consulting])
            ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

        $notifications = new Notifications;
        $notifications->mount();

        expect($this->consulting->fresh()->trashed())->toBeFalse()
            ->and($this->audit->fresh()->trashed())->toBeTrue()
            ->and($notifications->notifications->last()->getBody())->toContain('An item named "Audit" already exists. Rename one of them first.');
    });

    it('shows the count when several items are kept deleted', function () {
        $this->audit->delete();
        $this->consulting->delete();
        CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'audit']);
        CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'consulting day']);

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->selectTableRecords([$this->audit, $this->consulting])
            ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

        $notifications = new Notifications;
        $notifications->mount();

        expect(CatalogItem::onlyTrashed()->count())->toBe(2)
            ->and($notifications->notifications->last()->getBody())->toContain('2 items were kept deleted because an active item with the same name already exists. Rename one of them first.');
    });

    it('does not let the notification of a restore render markup', function () {
        $payload = '<a href="https://evil.test">x</a>';
        $item = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        $item->delete();
        CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);

        Livewire::test(ManageCatalogItems::class)
            ->filterTable('trashed', true)
            ->callAction(TestAction::make(RestoreAction::class)->table($item));

        $notifications = new Notifications;
        $notifications->mount();

        expect($notifications->notifications->last()->getTitle())->not->toContain('<a href');
    });
});

describe('who can manage the catalog', function () {
    it('lets admins and the owner manage the items', function (OrganizationRole $role) {
        ($this->actAs)($role);
        $this->consulting->delete();

        Livewire::test(ManageCatalogItems::class)
            ->assertSuccessful()
            ->assertActionVisible(CreateAction::class)
            ->assertTableActionVisible(EditAction::class, $this->audit)
            ->assertTableActionVisible('delete', $this->audit)
            ->filterTable('trashed', true)
            ->assertTableActionVisible('restore', $this->consulting);
    })->with([OrganizationRole::Admin, OrganizationRole::Owner]);

    it('shows members and viewers the list read-only', function (OrganizationRole $role) {
        ($this->actAs)($role);
        $this->consulting->delete();

        Livewire::test(ManageCatalogItems::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$this->audit])
            ->assertActionHidden(CreateAction::class)
            ->assertTableActionHidden(EditAction::class, $this->audit)
            ->assertTableActionHidden('delete', $this->audit)
            ->filterTable('trashed', true)
            ->assertTableActionHidden('restore', $this->consulting);

        $this->get(CatalogItemResource::getUrl('index'))->assertOk()->assertSee('Audit');
    })->with([OrganizationRole::Member, OrganizationRole::Viewer]);
});

describe('abuse', function () {
    it('writes nothing for a forged create, edit or bulk delete by a member', function () {
        ($this->actAs)(OrganizationRole::Member);

        Livewire::test(ManageCatalogItems::class)
            ->call('mountAction', 'create')
            ->assertActionNotMounted()
            ->call('callMountedAction');

        Livewire::test(ManageCatalogItems::class)
            ->call('mountAction', 'edit', ['name' => 'Forged'], ['table' => true, 'recordKey' => (string) $this->audit->getKey()])
            ->assertActionNotMounted()
            ->call('callMountedAction');

        Livewire::test(ManageCatalogItems::class)
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->assertActionNotMounted()
            ->call('callMountedAction');

        expect(CatalogItem::query()->where('name', 'Forged')->exists())->toBeFalse()
            ->and(CatalogItem::query()->where('organization_id', $this->org->id)->count())->toBe(2)
            ->and($this->audit->fresh()->name)->toBe('Audit');
    });

    it('does not list, edit or delete an item of another organization', function () {
        $globex = Organization::factory()->create();
        $foreign = CatalogItem::factory()->create(['organization_id' => $globex->id, 'name' => 'Globex secret', 'unit_price' => '10.00']);

        Livewire::test(ManageCatalogItems::class)
            ->assertCanNotSeeTableRecords([$foreign])
            ->assertDontSee('Globex secret')
            ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $foreign->getKey()])
            ->assertActionNotMounted()
            ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $foreign->getKey()])
            ->assertActionNotMounted()
            ->call('callMountedAction');

        $foreign->refresh();

        expect($foreign->trashed())->toBeFalse()
            ->and($foreign->name)->toBe('Globex secret')
            ->and($foreign->unit_price)->toBe('10.00');
    });

    it('ignores an organization_id sent with the create data', function () {
        $globex = Organization::factory()->create();

        Livewire::test(ManageCatalogItems::class)
            ->callAction(CreateAction::class, ['name' => 'Smuggled', 'unit_price' => '1', 'organization_id' => $globex->id]);

        expect(CatalogItem::query()->withoutGlobalScopes()->where('name', 'Smuggled')->sole()->organization_id)->toBe($this->org->id)
            ->and(CatalogItem::query()->forOrganization($globex->id)->where('name', 'Smuggled')->exists())->toBeFalse();
    });

    it('refuses to delete an item permanently', function () {
        expect(fn () => $this->audit->forceDelete())->toThrow(LogicException::class);
    });
});
