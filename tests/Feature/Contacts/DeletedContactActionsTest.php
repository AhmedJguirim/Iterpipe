<?php

use App\Enums\TaskStatus;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-127: a deleted contact offers no new activity or task.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);
    $this->tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash']);
});

it('hides Add Task and Log on the row of a deleted contact', function () {
    $this->tom->delete();

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->assertTableActionHidden('addTask', $this->tom)
        ->assertTableActionHidden('logActivity', $this->tom)
        ->assertTableActionVisible('addTask', $this->ada)
        ->assertTableActionVisible('logActivity', $this->ada);
});

it('hides Quick Task and Log Activity on the page of a deleted contact until it is restored', function () {
    $this->tom->delete();

    Livewire::test(ViewContact::class, ['record' => $this->tom->id])
        ->assertOk()
        ->assertActionHidden('quickTask')
        ->assertActionHidden('logActivity');

    $this->tom->restore();

    Livewire::test(ViewContact::class, ['record' => $this->tom->id])
        ->assertActionVisible('quickTask')
        ->assertActionVisible('logActivity');
});

it('still marks done a task made before the contact was deleted', function () {
    $task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'owner_id' => $this->owner->id,
        'created_by' => $this->owner->id,
        'status' => TaskStatus::Pending,
    ]);
    $this->ada->delete();

    Livewire::test(EditTask::class, ['record' => $task->id])
        ->callAction('markDone')
        ->assertHasNoActionErrors();

    expect($task->fresh()->status)->toBe(TaskStatus::Done)
        ->and($task->fresh()->contact_id)->toBe($this->ada->id);
});
