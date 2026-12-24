<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-131: the deal id sent for the hidden Deal field is never trusted.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->member);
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
        'owner_id' => $this->member->id,
        'created_by' => $this->owner->id,
        'title' => 'Send the contract',
    ]);

    $this->editPage = fn () => Livewire::test(EditTask::class, ['record' => $this->task->id]);
    $this->globexDeal = function (): Deal {
        $globex = Organization::factory()->create(['name' => 'Globex']);
        $deal = Deal::factory()->create([
            'organization_id' => $globex->id,
            'contact_id' => Contact::factory()->create(['organization_id' => $globex->id])->id,
        ]);
        Filament::setTenant($this->org);

        return $deal;
    };
});

it('ignores the deal forged on the hidden field when the contact is cleared', function (string $forged) {
    $dealId = match ($forged) {
        'own' => $this->deal->id,
        'foreign' => ($this->globexDeal)()->id,
    };

    ($this->editPage)()
        ->fillForm(['contact_id' => null])
        ->set('data.deal_id', $dealId)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBeNull()
        ->deal_id->toBeNull();
})->with([
    'the deal of the task' => 'own',
    'a deal of another organization' => 'foreign',
]);

it('ignores junk forged on the hidden deal field when the contact is cleared', function (mixed $forged) {
    config(['app.debug' => true]);

    ($this->editPage)()
        ->fillForm(['contact_id' => null])
        ->set('data.deal_id', $forged)
        ->call('save')
        ->assertOk()
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBeNull()
        ->deal_id->toBeNull();
})->with([
    'text' => ['abc'],
    'a padded id' => [' 5 '],
    'an array' => [['1']],
    'an id past bigint' => ['99999999999999999999'],
]);

it('ignores the deal forged on a task without contact', function () {
    $this->task->update(['contact_id' => null]);
    $foreign = ($this->globexDeal)();

    ($this->editPage)()
        ->set('data.deal_id', $foreign->id)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh())
        ->contact_id->toBeNull()
        ->deal_id->toBe($this->deal->id);
});
