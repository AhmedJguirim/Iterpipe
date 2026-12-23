<?php

use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-128: a task whose contact was deleted can still be edited, and keeps the contact.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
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
        'owner_id' => $this->owner->id,
        'created_by' => $this->owner->id,
        'title' => 'Send the contract',
    ]);

    $this->deleteAda = fn () => Contact::findOrFail($this->ada->id)->delete();
    $this->editPage = fn () => Livewire::test(EditTask::class, ['record' => $this->task->id]);
    $this->contactField = fn ($page) => $page->instance()->form->getFlatFields()['contact_id'];
});

it('saves the title and keeps the deleted contact and its deal', function () {
    ($this->deleteAda)();

    ($this->editPage)()
        ->fillForm(['title' => 'Send the signed contract'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->title->toBe('Send the signed contract')
        ->contact_id->toBe($this->ada->id)
        ->deal_id->toBe($this->deal->id);
});

it('shows the contact as deleted, then normally after a restore', function () {
    ($this->deleteAda)();

    $page = ($this->editPage)();
    $options = ($this->contactField)($page)->getOptions();

    expect(($this->contactField)($page)->getOptionLabel())->toBe('Ada Lovelace (deleted)')
        ->and($options)->toBe([$this->ada->id => 'Ada Lovelace (deleted)']);

    $page->call('save')->assertHasNoFormErrors();
    Contact::withTrashed()->findOrFail($this->ada->id)->restore();

    $restored = ($this->editPage)()->assertSchemaStateSet(['contact_id' => $this->ada->id]);

    expect(($this->contactField)($restored)->getOptionLabel())->toBe('Ada Lovelace')
        ->and($this->task->fresh()->contact_id)->toBe($this->ada->id);
});

it('finds the deleted contact of the task in a search, and no other deleted contact', function () {
    ($this->deleteAda)();

    $field = ($this->contactField)(($this->editPage)());

    expect($field->getSearchResults('Ada'))->toBe([$this->ada->id => 'Ada Lovelace (deleted)'])
        ->and($field->getSearchResults('Tom'))->toBe([]);
});

it('lets the deleted contact be cleared', function () {
    ($this->deleteAda)();

    ($this->editPage)()
        ->fillForm(['contact_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh()->contact_id)->toBeNull();
});

it('lets the deleted contact be replaced by a live one, which drops the deal', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    ($this->deleteAda)();

    ($this->editPage)()
        ->fillForm(['contact_id' => $grace->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBe($grace->id)
        ->deal_id->toBeNull();
});

it('saves a task whose contact was erased, without showing the old name', function () {
    expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->ada->id), $this->owner))->toBeTrue();

    $page = ($this->editPage)();

    expect(($this->contactField)($page)->getOptionLabel())->toBe("Erased contact #{$this->ada->id} (deleted)")
        ->and(($this->contactField)($page)->getOptions())->toBe([$this->ada->id => "Erased contact #{$this->ada->id} (deleted)"]);

    $page->fillForm(['notes' => 'Closed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->notes->toBe('Closed')
        ->contact_id->toBe($this->ada->id);
});

it('shows and saves the survivor of a merged contact', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    app(ContactMerger::class)->merge($grace, Contact::findOrFail($this->ada->id), [], $this->owner);

    $page = ($this->editPage)();

    expect(($this->contactField)($page)->getOptionLabel())->toBe('Grace Hopper');

    $page->fillForm(['title' => 'After the merge'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->title->toBe('After the merge')
        ->contact_id->toBe($grace->id);
});

it('hides the create deal button once the contact is deleted', function () {
    $createDeal = TestAction::make('createOption')->schemaComponent('deal_id');

    ($this->editPage)()->assertActionVisible($createDeal);

    ($this->deleteAda)();

    ($this->editPage)()->assertActionHidden($createDeal);
});

it('still creates a deal from the + button while the contact is live', function () {
    ($this->editPage)()
        ->callAction(TestAction::make('createOption')->schemaComponent('deal_id'), data: ['title' => 'Inline deal'])
        ->assertHasNoActionErrors();

    expect(Deal::query()->where('title', 'Inline deal')->value('contact_id'))->toBe($this->ada->id);
});
