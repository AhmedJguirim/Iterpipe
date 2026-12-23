<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\TaskType;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Livewire\Filament\QuickTaskFloatingButton;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-127: a stale window or a forged contact id writes nothing on a deleted contact.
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

    $this->nothingWritten = function (): void {
        expect(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(Task::withoutGlobalScopes()->count())->toBe(0);
    };
});

it('writes nothing when a window left open is submitted after the contact was deleted', function (string $action, string $place) {
    $data = $action === 'logActivity'
        ? ['type' => ActivityType::Call->value, 'occurred_at' => now()->toDateTimeString(), 'notes' => 'x']
        : ['title' => 'Call back', 'type' => TaskType::FollowUp->value];

    $page = $place === 'page'
        ? Livewire::test(ViewContact::class, ['record' => $this->ada->id])->mountAction($action)
        : Livewire::test(ListContacts::class)->mountAction(TestAction::make($action)->table($this->ada));

    $page->assertActionMounted($place === 'page' ? $action : TestAction::make($action)->table($this->ada))
        ->fillForm($data);
    sentFilamentNotifications();

    Contact::find($this->ada->id)->delete();

    $page->call('callMountedAction')->assertActionNotMounted();

    ($this->nothingWritten)();
    expect(sentFilamentNotifications())->toBeEmpty();
})->with([
    'log activity on the contact page' => ['logActivity', 'page'],
    'log on the contacts list' => ['logActivity', 'list'],
    'quick task on the contact page' => ['quickTask', 'page'],
    'add task on the contacts list' => ['addTask', 'list'],
]);

it('refuses a deleted contact id forged in the Quick Task window of a live contact', function () {
    $page = Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('quickTask')
        ->set('mountedActions.0.data.title', 'Call back')
        ->set('mountedActions.0.data.contact_id', $this->tom->id)
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->toBe(['The selected contact id is invalid.']);
    ($this->nothingWritten)();
});

it('refuses a deleted contact id forged in the global Quick Task window', function () {
    $page = Livewire::test(QuickTaskFloatingButton::class)
        ->mountAction('quickTask')
        ->set('mountedActions.0.data.title', 'Call back')
        ->set('mountedActions.0.data.contact_id', $this->tom->id)
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->toBe(['The selected contact is invalid.']);
    ($this->nothingWritten)();
});

it('refuses a forged call on the page of a deleted contact', function () {
    Livewire::test(ViewContact::class, ['record' => $this->tom->id])
        ->call('mountAction', 'logActivity')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['type' => ActivityType::Call->value, 'occurred_at' => now()->toDateTimeString(), 'notes' => 'x'])
        ->call('mountAction', 'quickTask')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['title' => 'Call back']);

    ($this->nothingWritten)();
});

it('refuses a forged row action on a deleted contact', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->call('mountTableAction', 'addTask', $this->tom->id)
        ->assertActionNotMounted()
        ->call('mountTableAction', 'logActivity', $this->tom->id)
        ->assertActionNotMounted();

    ($this->nothingWritten)();
});
