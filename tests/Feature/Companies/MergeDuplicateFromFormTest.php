<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Models\Activity;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\User;
use App\Services\Companies\CompanyMerger;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

beforeEach(function () {
    $this->travelTo('2026-11-27 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olive Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->userWith = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->admin = ($this->userWith)(OrganizationRole::Admin, 'Adam Admin');
    $this->member = ($this->userWith)(OrganizationRole::Member, 'Mia Member');
    $this->viewer = ($this->userWith)(OrganizationRole::Viewer, 'Vic Viewer');

    $this->acme = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Acme',
        'website' => 'https://acme.com',
        'notes' => null,
        'created_at' => '2026-11-01 09:00:00',
    ]);
    $this->bigAcme = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'ACME',
        'website' => 'http://www.acme.com/contact',
        'notes' => null,
        'created_at' => '2026-11-02 09:00:00',
    ]);

    $this->edit = fn (Company $company) => Livewire::test(EditCompany::class, ['record' => $company->getRouteKey()]);
    $this->link = fn (string $field = 'name'): TestAction => TestAction::make('mergeDuplicate')->schemaComponent($field, 'form');
    $this->resolved = fn ($page, string $field = 'name') => $page->instance()->getSchema('form')->getAction('mergeDuplicate', $field);
    $this->notMerged = fn (string $body): Notification => Notification::make()->title('Not merged')->body($body)->danger();
    $this->modalHtml = fn ($page): string => (fn () => $this->getMountedActionSchema()->toHtml())->call($page->instance());
    $this->state = fn (): array => Company::withTrashed()->withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
    $this->withOptions = fn ($page): array => (fn () => $this->getMountedActionSchema()->getFlatFields()['with']->getOptions())->call($page->instance());
    $this->duplicate = fn (string $name, string $website = 'acme.com', array $extra = []): Company => Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => $name,
        'website' => $website,
        'notes' => null,
        'created_at' => '2026-11-10 09:00:00',
        ...$extra,
    ]);
});

it('shows the link with the name hint and merges', function () {
    $page = ($this->edit)($this->acme)
        ->assertActionVisible(($this->link)())
        ->mountAction(($this->link)())
        ->assertActionDataSet(['with' => $this->bigAcme->id, 'survivor' => (string) $this->acme->id]);

    expect(($this->withOptions)($page))->toBe([$this->bigAcme->id => 'ACME (acme.com)']);

    $page->callMountedAction()
        ->assertNotified(Notification::make()->title('Companies merged')->body('ACME was merged into Acme.')->success())
        ->assertRedirect(CompanyResource::getUrl('edit', ['record' => $this->acme]));

    $bigAcme = Company::withTrashed()->find($this->bigAcme->id);

    expect($bigAcme->trashed())->toBeTrue()
        ->and($bigAcme->merged_into_id)->toBe($this->acme->id)
        ->and($bigAcme->merged_by_id)->toBe($this->owner->id)
        ->and($this->acme->fresh()->merged_into_id)->toBeNull();
});

it('merges from the website hint too and redirects to the company that was kept', function () {
    $this->actingAs($this->admin);
    Filament::setTenant($this->org);
    $globex = ($this->duplicate)('Globex', 'acme.com');

    $page = ($this->edit)($this->acme)->assertActionVisible(($this->link)('website'));

    expect($page->instance()->getSchema('form')->getFlatFields()['website']->getHint())->toStartWith('Also used by:');

    $page->mountAction(($this->link)('website'))
        ->assertActionDataSet(['with' => $this->bigAcme->id])
        ->setActionData(['with' => $globex->id, 'survivor' => (string) $globex->id, 'values' => ['name' => (string) $globex->id, 'website' => (string) $globex->id]])
        ->callMountedAction()
        ->assertNotified(Notification::make()->title('Companies merged')->body('Acme was merged into Globex.')->success())
        ->assertRedirect(CompanyResource::getUrl('edit', ['record' => $globex]));

    $acme = Company::withTrashed()->find($this->acme->id);

    expect($acme->trashed())->toBeTrue()
        ->and($acme->merged_into_id)->toBe($globex->id)
        ->and($acme->merged_by_id)->toBe($this->admin->id)
        ->and($globex->fresh()->merged_into_id)->toBeNull()
        ->and($this->bigAcme->fresh()->merged_into_id)->toBeNull();
});

it('offers ten candidates at most and resets the values when the pick changes', function () {
    $this->bigAcme->delete();

    foreach (range(1, 12) as $number) {
        ($this->duplicate)(sprintf('Dup %02d', $number), 'acme.com', ['phone' => null]);
    }

    $page = ($this->edit)($this->acme)->mountAction(($this->link)('website'));
    $first = Company::query()->where('name', 'Dup 01')->first();
    $second = Company::query()->where('name', 'Dup 02')->first();

    expect(array_values(($this->withOptions)($page)))->toBe(collect(range(1, 10))->map(fn (int $n): string => sprintf('Dup %02d (acme.com)', $n))->all());

    $page->assertActionDataSet(['with' => $first->id])
        ->set('mountedActions.0.data.values.name', (string) $first->id)
        ->set('mountedActions.0.data.survivor', (string) $first->id)
        ->set('mountedActions.0.data.with', $second->id)
        ->assertActionDataSet([
            'with' => $second->id,
            'survivor' => (string) $this->acme->id,
            'values' => ['name' => (string) $this->acme->id, 'website' => (string) $this->acme->id],
        ]);
});

it('lists the candidates by name, not by creation', function () {
    $this->bigAcme->delete();
    ($this->duplicate)('Zeta', 'acme.com');
    ($this->duplicate)('Alpha', 'acme.com');
    ($this->duplicate)('Mid', 'acme.com');

    $page = ($this->edit)($this->acme)->mountAction(($this->link)('website'));

    expect(array_values(($this->withOptions)($page)))->toBe(['Alpha (acme.com)', 'Mid (acme.com)', 'Zeta (acme.com)']);
    $page->assertActionDataSet(['with' => Company::query()->where('name', 'Alpha')->value('id')]);
});

it('shows the type, address and owner of several candidates without loading them one by one', function () {
    $agency = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Agency']);
    $paris = Address::factory()->create(['organization_id' => $this->org->id, 'street' => '1 Main St', 'city' => 'Paris', 'zip' => '75001', 'country' => 'France']);
    $this->bigAcme->forceFill(['company_type_id' => $agency->id, 'address_id' => $paris->id, 'owner_id' => $this->member->id])->save();
    ($this->duplicate)('Acme', 'acme.com', ['owner_id' => $this->admin->id]);

    $page = ($this->edit)($this->acme)->mountAction(($this->link)())->setActionData(['with' => $this->bigAcme->id]);

    expect(($this->modalHtml)($page))->toContain('Agency')->toContain('1 Main St, 75001 Paris, France')->toContain('Mia Member');
});

it('shows the link to admins and the owner only', function (string $user, bool $visible) {
    $this->actingAs($this->{$user});
    Filament::setTenant($this->org);

    $page = ($this->edit)($this->acme);

    $visible ? $page->assertActionVisible(($this->link)()) : expect(($this->resolved)($page))->toBeNull();
})->with([
    'owner' => ['owner', true],
    'admin' => ['admin', true],
    'member' => ['member', false],
]);

it('never reaches the edit page as a viewer', function () {
    $this->actingAs($this->viewer);
    Filament::setTenant($this->org);

    ($this->edit)($this->acme)->assertForbidden();
});

it('refuses a member who forges the call', function () {
    $this->actingAs($this->member);
    Filament::setTenant($this->org);
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->call('mountAction', 'mergeDuplicate', [], ['schemaComponent' => 'form.name'])
        ->assertActionNotMounted();

    expect(($this->state)())->toBe($before);
});

it('shows no link without a hint', function () {
    $this->bigAcme->forceFill(['name' => 'Initech', 'website' => 'initech.com'])->save();

    $page = ($this->edit)($this->acme);

    expect(($this->resolved)($page, 'name'))->toBeNull()
        ->and(($this->resolved)($page, 'website'))->toBeNull();
});

it('shows no link on the create page even with the hint', function () {
    $page = Livewire::test(CreateCompany::class)->fillForm(['name' => 'acme', 'website' => 'acme.com']);

    expect($page->instance()->getSchema('form')->getFlatFields()['name']->getHint())->toStartWith('Same name as:')
        ->and(($this->resolved)($page, 'name'))->toBeNull()
        ->and(($this->resolved)($page, 'website'))->toBeNull();
});

it('shows no link on a deleted company', function () {
    $this->bigAcme->delete();
    $this->acme->delete();
    $this->bigAcme->restore();

    expect(($this->resolved)(($this->edit)($this->acme)))->toBeNull();
});

it('shows no link on a company marked as merged', function () {
    $this->acme->forceFill(['merged_into_id' => $this->bigAcme->id])->save();

    expect(($this->resolved)(($this->edit)($this->acme)))->toBeNull();
});

it('keeps the modal open when the other company is used in a segment', function () {
    $rules = [new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::Company, null, SegmentOperator::BelongsToAnyOf, ['values' => [$this->bigAcme->id]])])];
    Segment::factory()->for($this->org)->state(['name' => 'Acme accounts'])->published()->withRules($rules)->create();
    $before = ($this->state)();

    $page = ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->callMountedAction()
        ->assertActionMounted(($this->link)())
        ->assertNoRedirect();

    $component = sentFilamentNotifications();
    $notification = $component->first(fn (Notification $notification): bool => $notification->getTitle() === 'Not merged')->toArray();

    expect($notification['body'])->toContain('Acme accounts')
        ->and($notification['duration'])->toBe('persistent')
        ->and($notification['actions'])->toHaveCount(1)
        ->and(($this->state)())->toBe($before);
});

it('keeps the modal open when the other company is too large to move', function () {
    config(['companies.merge_max_moved_rows' => 3]);
    Activity::factory()->count(4)->onlyOnCompany($this->bigAcme)->create(['user_id' => $this->admin->id]);
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->callMountedAction()
        ->assertNotified(($this->notMerged)('"ACME" has 4 activities and deals, more than the 3 a merge can move at once. Keep "ACME" instead: the other company\'s records then move to it.'))
        ->assertActionMounted(($this->link)())
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
});

it('refuses a candidate of another organization', function () {
    $other = Organization::factory()->create();
    $foreign = Company::factory()->create(['organization_id' => $other->id, 'name' => 'Acme', 'website' => 'acme.com']);
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $foreign->id, 'survivor' => (string) $this->acme->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['with'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before)
        ->and(Company::withoutGlobalScopes()->find($foreign->id)->merged_into_id)->toBeNull()
        ->and(Company::withoutGlobalScopes()->find($foreign->id)->trashed())->toBeFalse();
});

it('refuses a company of the organization that is not a duplicate', function () {
    $zed = ($this->duplicate)('Zed Corp', 'zed.test');
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $zed->id, 'survivor' => (string) $zed->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['with'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
});

it('refuses junk sent as the other company', function (mixed $junk) {
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $junk, 'survivor' => (string) $this->acme->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['with'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
})->with([
    'padded id' => [' 5'],
    'text' => ['abc'],
    'negative' => ['-1'],
    'huge' => ['99999999999999999999'],
    'array' => [['1']],
    'null' => [null],
]);

it('refuses a survivor that is neither of the two companies', function () {
    $zed = ($this->duplicate)('Zed Corp', 'zed.test');
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->setActionData(['with' => $this->bigAcme->id, 'survivor' => (string) $zed->id, 'values' => []])
        ->callMountedAction()
        ->assertHasActionErrors(['survivor'])
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before);
});

it('refuses the second tab after the first one merged', function () {
    $one = ($this->edit)($this->acme)->mountAction(($this->link)());
    $two = ($this->edit)($this->acme)->mountAction(($this->link)());

    $one->callMountedAction()->assertRedirect(CompanyResource::getUrl('edit', ['record' => $this->acme]));

    $after = ($this->state)();

    $two->callMountedAction()->assertNoRedirect();

    expect(($this->state)())->toBe($after)
        ->and(Company::withTrashed()->where('merged_into_id', $this->acme->id)->count())->toBe(1);
});

it('refuses when the company of the form was merged away meanwhile', function () {
    $page = ($this->edit)($this->acme)->mountAction(($this->link)());

    app(CompanyMerger::class)->merge($this->bigAcme, $this->acme, [], $this->owner);
    $after = ($this->state)();

    $page->callMountedAction()->assertNoRedirect();

    expect(($this->state)())->toBe($after);
});

it('shows a company name with HTML as text', function (string $payload) {
    $this->bigAcme->forceFill(['name' => $payload])->save();

    $page = ($this->edit)($this->acme)->mountAction(($this->link)('website'));

    SecurityPayloads::assertHtmlIsInert(($this->modalHtml)($page), $payload);
})->with(SecurityPayloads::xss());

it('keeps the modal open when a third company holds the unique value', function () {
    $vat = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'VAT number', 'type' => 'text', 'unique' => false]);
    $this->bigAcme->forceFill(['custom_field_values' => [$vat->key => 'FR123']])->save();
    $third = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Third Corp', 'notes' => null, 'custom_field_values' => [$vat->key => 'FR123']]);
    $vat->update(['unique' => true]);
    $before = ($this->state)();

    ($this->edit)($this->acme)
        ->mountAction(($this->link)())
        ->setActionData([
            'with' => $this->bigAcme->id,
            'survivor' => (string) $this->acme->id,
            'values' => [
                'name' => (string) $this->acme->id,
                'website' => (string) $this->acme->id,
                'custom' => [$vat->key => (string) $this->bigAcme->id],
            ],
        ])
        ->callMountedAction()
        ->assertNotified(($this->notMerged)('Another company already has this VAT number. Keep the other value for VAT number, or change that company first.'))
        ->assertActionMounted(($this->link)())
        ->assertNoRedirect();

    expect(($this->state)())->toBe($before)
        ->and($third->fresh()->merged_into_id)->toBeNull();
});
