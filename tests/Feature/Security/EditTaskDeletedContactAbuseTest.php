<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-128: only the contact already stored on the task is accepted once it is deleted.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->member);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);
    $this->tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash', 'deleted_at' => now()]);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'created_by' => $this->owner->id,
        'title' => 'Website redesign',
    ]);
    $this->task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'deal_id' => $this->deal->id,
        'owner_id' => $this->member->id,
        'created_by' => $this->owner->id,
        'title' => 'Send the contract',
    ]);

    $this->deleteAda = fn () => Contact::findOrFail($this->ada->id)->delete();
    $this->editPage = fn () => Livewire::test(EditTask::class, ['record' => $this->task->id]);
    $this->contactField = fn ($page) => $page->instance()->form->getFlatFields()['contact_id'];
    $this->dealCount = fn (): int => Deal::withoutGlobalScopes()->count();
});

it('refuses a contact that is not the one stored on the task', function (bool $adaIsDeleted, string $forged) {
    $globex = Organization::factory()->create();
    $contactId = match ($forged) {
        'tom' => $this->tom->id,
        'foreign live' => Contact::factory()->create(['organization_id' => $globex->id])->id,
        'foreign deleted' => Contact::factory()->create(['organization_id' => $globex->id, 'deleted_at' => now()])->id,
    };
    Filament::setTenant($this->org);

    if ($adaIsDeleted) {
        ($this->deleteAda)();
    }

    $page = ($this->editPage)()
        ->set('data.contact_id', $contactId)
        ->set('data.title', 'Forged')
        ->call('save');

    expect($page->errors()->get('data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and(($this->contactField)($page)->getOptionLabel(withDefault: false))->toBeNull()
        ->and($this->task->fresh())
        ->title->toBe('Send the contract')
        ->contact_id->toBe($this->ada->id);
})->with([
    'another deleted contact while the own one is live' => [false, 'tom'],
    'another deleted contact' => [true, 'tom'],
    'a live contact of another organization' => [true, 'foreign live'],
    'a deleted contact of another organization' => [true, 'foreign deleted'],
]);

it('refuses a deleted contact on a new task', function () {
    $page = Livewire::test(CreateTask::class)
        ->fillForm(['title' => 'Call back'])
        ->set('data.contact_id', $this->tom->id)
        ->call('create');

    expect($page->errors()->get('data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and(Task::withoutGlobalScopes()->where('title', 'Call back')->exists())->toBeFalse();
});

it('refuses the save of a page left open while the contact was merged', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    $page = ($this->editPage)();

    app(ContactMerger::class)->merge($grace, Contact::findOrFail($this->ada->id), [], $this->owner);

    $page->set('data.title', 'Late')->call('save');

    expect($page->errors()->get('data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and($this->task->fresh())
        ->title->toBe('Send the contract')
        ->contact_id->toBe($grace->id);
});

it('does not open the create deal window for a deleted contact', function () {
    ($this->deleteAda)();
    $before = ($this->dealCount)();

    ($this->editPage)()
        ->call('mountAction', 'createOption', [], ['schemaComponent' => 'form.deal_id'])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect(($this->dealCount)())->toBe($before);
});

it('creates no deal from a window left open while the contact was deleted', function () {
    $page = ($this->editPage)()
        ->call('mountAction', 'createOption', [], ['schemaComponent' => 'form.deal_id'])
        ->set('mountedActions.0.data.title', 'Late deal');

    expect($page->instance()->mountedActions)->toHaveCount(1);

    $before = ($this->dealCount)();
    ($this->deleteAda)();

    $page->call('callMountedAction')->assertActionNotMounted();

    expect(($this->dealCount)())->toBe($before);
});

it('does not open the create deal window for a forged contact id', function (string $forged) {
    $globex = Organization::factory()->create();
    $contactId = $forged === 'tom' ? $this->tom->id : Contact::factory()->create(['organization_id' => $globex->id])->id;
    Filament::setTenant($this->org);
    $before = ($this->dealCount)();

    ($this->editPage)()
        ->set('data.contact_id', $contactId)
        ->call('mountAction', 'createOption', [], ['schemaComponent' => 'form.deal_id'])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect(($this->dealCount)())->toBe($before);
})->with([
    'a deleted contact' => ['tom'],
    'a contact of another organization' => ['foreign'],
]);

it('never lists a contact of another organization in the contact select', function () {
    $ginaLocal = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gina Local']);
    $globex = Organization::factory()->create();
    Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gina Globex']);
    Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gina Gone', 'deleted_at' => now()]);
    Filament::setTenant($this->org);

    $field = ($this->contactField)(($this->editPage)());

    expect($field->getOptions())->toEqual([$this->ada->id => 'Ada Lovelace', $ginaLocal->id => 'Gina Local'])
        ->and($field->getSearchResults('Gina'))->toBe([$ginaLocal->id => 'Gina Local']);
});
