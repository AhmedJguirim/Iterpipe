<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\RelationManagers\ContactsRelationManager;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Services\Companies\CompanyMerger;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;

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

    $this->globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex']);
    $this->old = Company::factory()->mergedInto($this->globex)->create(['name' => 'Globex Old']);
    $this->trash = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Trash Corp', 'deleted_at' => now()]);
});

it('opens the merged company read-only for every role', function (string $who) {
    $this->actingAs($this->{$who});

    Livewire::test(EditCompany::class, ['record' => $this->old->id])
        ->assertOk()
        ->assertSee('Merged into Globex. This record is read-only.')
        ->assertFormFieldIsDisabled('name')
        ->assertDontSee('Save changes')
        ->assertActionVisible('mergedInto')
        ->assertActionHasUrl('mergedInto', CompanyResource::getUrl('edit', ['record' => $this->globex]))
        ->assertActionHidden(RestoreAction::class)
        ->assertActionHidden('logActivity');

    $this->get(CompanyResource::getUrl('edit', ['record' => $this->old]))->assertOk();
})->with(['viewer', 'member', 'admin', 'owner']);

it('keeps the edit page of a live company', function () {
    Livewire::test(EditCompany::class, ['record' => $this->globex->id])
        ->assertDontSee('This record is read-only')
        ->assertFormFieldIsEnabled('name')
        ->assertSee('Save changes')
        ->fillForm(['name' => 'Globex International'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->globex->fresh()->name)->toBe('Globex International');
});

it('keeps the edit page of a plain trashed company editable for a member and closed to a viewer', function () {
    $this->actingAs($this->member);

    Livewire::test(EditCompany::class, ['record' => $this->trash->id])
        ->assertOk()
        ->assertFormFieldIsEnabled('name')
        ->assertSee('Save changes')
        ->assertDontSee('This record is read-only')
        ->assertDontSee('was merged')
        ->fillForm(['name' => 'Trash Corp 2'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Company::withTrashed()->find($this->trash->id)->name)->toBe('Trash Corp 2');

    $this->actingAs($this->viewer);

    $this->get(CompanyResource::getUrl('edit', ['record' => $this->trash]))->assertForbidden();
});

it('still refuses a viewer on the edit page of a live company', function () {
    $this->actingAs($this->viewer);

    $this->get(CompanyResource::getUrl('edit', ['record' => $this->globex]))->assertForbidden();
});

it('refuses a save forged on the merged company page and writes nothing', function () {
    $this->actingAs($this->member);
    $updatedAt = $this->old->fresh()->updated_at;
    $this->travelTo('2026-11-27 11:00:00');

    Livewire::test(EditCompany::class, ['record' => $this->old->id])
        ->fillForm(['name' => 'Hacked'])
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Globex Old was merged into Globex and can't be edited."));

    $old = Company::withTrashed()->find($this->old->id);

    expect($old->name)->toBe('Globex Old')
        ->and($old->trashed())->toBeTrue()
        ->and($old->merged_into_id)->toBe($this->globex->id)
        ->and($old->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('refuses a forged component save (Filament 5.12 marks it unexposed: a logged 419) on the merged company page', function () {
    $log = fakeSecurityLog();

    Livewire::test(EditCompany::class, ['record' => $this->old->id])
        ->call('saveFormComponentOnly', 'name', 'Hacked')
        ->assertStatus(419);

    $lines = collect(securityLogEntries($log))->where('event', 'request.forged_payload')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['guard' => 'internal_method', 'member' => 'saveFormComponentOnly']);

    expect(Company::withTrashed()->find($this->old->id)->name)->toBe('Globex Old');
});

it('refuses a save on a tab opened before the company was merged', function () {
    $initech = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);

    $page = Livewire::test(EditCompany::class, ['record' => $initech->id]);

    app(CompanyMerger::class)->merge($this->globex, $initech, [], $this->owner);

    $page->fillForm(['name' => 'Initrode'])
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Initech was merged into Globex and can't be edited."));

    expect(Company::withTrashed()->find($initech->id)->name)->toBe('Initech');
});

it('does not attach a contact to a merged company from a forged call', function () {
    $this->actingAs($this->member);
    $ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);

    $manager = Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $this->old, 'pageClass' => EditCompany::class])
        ->assertActionHidden(TestAction::make(AttachAction::class)->table())
        ->call('mountAction', 'attach', ['table' => true])
        ->assertActionNotMounted()
        ->call('callMountedAction', ['recordId' => [$ada->id]]);

    expect($this->old->contacts()->count())->toBe(0)
        ->and(Contact::find($ada->id)->companies()->count())->toBe(0);
});

it('does not detach a contact from a merged company from a forged call', function () {
    $this->actingAs($this->member);
    $ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);
    $this->old->contacts()->attach($ada);

    Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $this->old, 'pageClass' => EditCompany::class])
        ->assertActionHidden(TestAction::make(DetachAction::class)->table($ada))
        ->call('mountAction', 'detach', ['table' => true, 'recordKey' => (string) $ada->id])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect($this->old->contacts()->count())->toBe(1);
});

it('does not log an activity on a merged company from a forged call', function () {
    $this->actingAs($this->member);

    Livewire::test(EditCompany::class, ['record' => $this->old->id])
        ->call('mountAction', 'logActivity')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['occurred_at' => now()->toDateTimeString(), 'notes' => 'x']);

    expect(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('links the merged company from the companies list and hides its edit action', function () {
    $table = Livewire::test(ListCompanies::class)
        ->filterTable('trashed', true)
        ->assertTableActionHidden(EditAction::class, $this->old)
        ->assertTableActionVisible(EditAction::class, $this->globex)
        ->instance()->getTable();

    expect($table->getRecordUrl($this->old))->toBe(CompanyResource::getUrl('edit', ['record' => $this->old]))
        ->and($table->getRecordUrl($this->globex))->toBe(CompanyResource::getUrl('edit', ['record' => $this->globex]));
});

it('links the merged company but not a live one for a viewer', function () {
    $this->actingAs($this->viewer);

    $table = Livewire::test(ListCompanies::class)
        ->filterTable('trashed', true)
        ->instance()->getTable();

    expect($table->getRecordUrl($this->globex))->toBeNull()
        ->and($table->getRecordUrl($this->trash))->toBeNull()
        ->and($table->getRecordUrl($this->old))->toBe(CompanyResource::getUrl('edit', ['record' => $this->old]));
});

it('answers 404 for another organization\'s merged company', function () {
    $other = Organization::factory()->create();
    $survivor = Company::factory()->create(['organization_id' => $other->id]);
    $merged = Company::factory()->mergedInto($survivor)->create();

    $this->get(CompanyResource::getUrl('edit', ['record' => $merged->id]))->assertNotFound();
});
