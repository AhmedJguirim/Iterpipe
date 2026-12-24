<?php

use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-131: clearing the contact of a task also clears its deal, whose field is then hidden.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);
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

    $this->editPage = fn () => Livewire::test(EditTask::class, ['record' => $this->task->id]);
});

it('clears the deal with the contact', function (string $case) {
    match ($case) {
        'live' => null,
        'deleted contact' => Contact::findOrFail($this->ada->id)->delete(),
        'deleted deal' => Deal::findOrFail($this->deal->id)->delete(),
    };

    expect($this->task->fresh()->deal_id)->toBe($case === 'deleted deal' ? null : $this->deal->id);

    ($this->editPage)()
        ->fillForm(['contact_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBeNull()
        ->deal_id->toBeNull();
})->with([
    'Ada and the deal are live' => 'live',
    'Ada is deleted' => 'deleted contact',
    'the deal is deleted' => 'deleted deal',
]);

it('keeps the deal of a task without contact when the title changes', function () {
    $this->task->update(['contact_id' => null]);

    ($this->editPage)()
        ->fillForm(['title' => 'Send the signed contract'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->title->toBe('Send the signed contract')
        ->contact_id->toBeNull()
        ->deal_id->toBe($this->deal->id);
});

it('keeps the deal when a contact is picked and cleared again before saving', function () {
    $this->task->update(['contact_id' => null]);

    ($this->editPage)()
        ->fillForm(['contact_id' => $this->ada->id])
        ->fillForm(['contact_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBeNull()
        ->deal_id->toBe($this->deal->id);
});

it('keeps the contact and the deal when the contact is not touched', function () {
    ($this->editPage)()
        ->fillForm(['title' => 'Send the signed contract'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->title->toBe('Send the signed contract')
        ->contact_id->toBe($this->ada->id)
        ->deal_id->toBe($this->deal->id);
});

it('does not bring the deal back when the contact is put back on the same page', function () {
    ($this->editPage)()
        ->fillForm(['contact_id' => null])
        ->call('save')
        ->assertHasNoFormErrors()
        ->fillForm(['contact_id' => $this->ada->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBe($this->ada->id)
        ->deal_id->toBeNull();
});

it('saves the deal picked for a replacement contact', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    $migration = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $grace->id,
        'created_by' => $this->owner->id,
        'title' => 'Data migration',
    ]);

    ($this->editPage)()
        ->fillForm(['contact_id' => $grace->id])
        ->fillForm(['deal_id' => $migration->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBe($grace->id)
        ->deal_id->toBe($migration->id);
});
