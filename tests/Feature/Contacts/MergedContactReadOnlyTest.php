<?php

use App\Enums\ActivityType;
use App\Enums\ContactStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;

const MERGED_CONTACT_SUBHEADING = 'Merged into Ada Lovelace. This record is read-only.';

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

    $this->ada = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'status' => ContactStatus::Lead,
    ]);
    $this->merged = Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada L.', 'status' => ContactStatus::Lead]);
    $this->trashed = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash', 'deleted_at' => now()]);
});

it('opens the merged contact read-only on its view and edit pages for every role', function (string $who) {
    $this->actingAs($this->{$who});

    Livewire::test(ViewContact::class, ['record' => $this->merged->id])
        ->assertOk()
        ->assertSee(MERGED_CONTACT_SUBHEADING)
        ->assertActionVisible('mergedInto')
        ->assertActionHidden(EditAction::class)
        ->assertActionHidden('quickTask')
        ->assertActionHidden('logActivity')
        ->assertActionHidden('sendEmail');

    Livewire::test(EditContact::class, ['record' => $this->merged->id])
        ->assertOk()
        ->assertSee(MERGED_CONTACT_SUBHEADING)
        ->assertActionVisible('mergedInto')
        ->assertActionHasUrl('mergedInto', ContactResource::getUrl('view', ['record' => $this->ada]))
        ->assertFormFieldIsDisabled('name')
        ->assertDontSee('Save changes');
})->with(['viewer', 'member', 'admin', 'owner']);

it('serves the merged contact pages over HTTP to a viewer', function () {
    $this->actingAs($this->viewer);

    $this->get(ContactResource::getUrl('view', ['record' => $this->merged]))->assertOk();
    $this->get(ContactResource::getUrl('edit', ['record' => $this->merged]))->assertOk();
});

it('keeps the edit page of a live contact', function () {
    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->assertActionVisible(EditAction::class)
        ->assertActionVisible('quickTask')
        ->assertActionVisible('logActivity')
        ->assertActionVisible('sendEmail')
        ->assertDontSee('This record is read-only');

    Livewire::test(EditContact::class, ['record' => $this->ada->id])
        ->assertDontSee('This record is read-only')
        ->assertFormFieldIsEnabled('name')
        ->assertSee('Save changes')
        ->fillForm(['name' => 'Ada King'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->ada->fresh()->name)->toBe('Ada King');
});

it('keeps the edit page of a plain trashed contact editable', function () {
    $this->actingAs($this->member);

    Livewire::test(EditContact::class, ['record' => $this->trashed->id])
        ->assertOk()
        ->assertFormFieldIsEnabled('name')
        ->assertSee('Save changes')
        ->assertDontSee('This record is read-only')
        ->assertDontSee('was merged')
        ->fillForm(['name' => 'Tom Fixed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Contact::withTrashed()->find($this->trashed->id)->name)->toBe('Tom Fixed');
});

it('refuses a save forged on the merged contact page and writes nothing', function () {
    $this->actingAs($this->member);
    $updatedAt = $this->merged->fresh()->updated_at;
    $this->travelTo('2026-11-27 11:00:00');

    Livewire::test(EditContact::class, ['record' => $this->merged->id])
        ->fillForm(['name' => 'Hacked'])
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Ada L. was merged into Ada Lovelace and can't be edited."));

    $merged = Contact::withTrashed()->find($this->merged->id);

    expect($merged->name)->toBe('Ada L.')
        ->and($merged->trashed())->toBeTrue()
        ->and($merged->merged_into_id)->toBe($this->ada->id)
        ->and($merged->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('refuses a forged component save (Filament 5.12 marks it unexposed: a logged 419) on the merged contact page', function () {
    $log = fakeSecurityLog();

    Livewire::test(EditContact::class, ['record' => $this->merged->id])
        ->call('saveFormComponentOnly', 'name', 'Hacked')
        ->assertStatus(419);

    $lines = collect(securityLogEntries($log))->where('event', 'request.forged_payload')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['guard' => 'internal_method', 'member' => 'saveFormComponentOnly']);

    expect(Contact::withTrashed()->find($this->merged->id)->name)->toBe('Ada L.');
});

it('escapes markup in the refusal message', function () {
    $this->ada->update(['name' => '<b>Boss</b>']);

    Livewire::test(EditContact::class, ['record' => $this->merged->id])
        ->call('save');

    $notifications = sentFilamentNotifications();
    $body = $notifications->last()->getBody();

    expect($body)->toContain('&lt;b&gt;Boss&lt;/b&gt;')->not->toContain('<b>');
});

it('refuses a save on a tab opened before the contact was merged', function () {
    $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Builder', 'email' => 'bob@example.test']);

    $page = Livewire::test(EditContact::class, ['record' => $bob->id]);

    app(ContactMerger::class)->merge($this->ada, $bob, [], $this->owner);

    $page->fillForm(['name' => 'Bobby'])
        ->call('save')
        ->assertNotified(Notification::make()
            ->danger()
            ->title('Not saved')
            ->body("Bob Builder was merged into Ada Lovelace and can't be edited."));

    expect(Contact::withTrashed()->find($bob->id)->name)->toBe('Bob Builder');
});

it('does not log an activity or create a task from a forged call on a merged contact', function () {
    $this->actingAs($this->member);

    Livewire::test(ViewContact::class, ['record' => $this->merged->id])
        ->call('mountAction', 'logActivity')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['type' => ActivityType::Call->value, 'occurred_at' => now()->toDateTimeString(), 'notes' => 'x'])
        ->call('mountAction', 'quickTask')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['title' => 'Call back']);

    expect(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(Task::withoutGlobalScopes()->count())->toBe(0);
});

it('hides row Add Task and Log on a merged or deleted contact', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->assertTableActionHidden('addTask', $this->merged)
        ->assertTableActionHidden('logActivity', $this->merged)
        ->assertTableActionHidden('addTask', $this->trashed)
        ->assertTableActionHidden('logActivity', $this->trashed)
        ->assertTableActionVisible('addTask', $this->ada)
        ->assertTableActionVisible('logActivity', $this->ada);
});

it('does not create a task or activity from a forged row action on a merged contact', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->call('mountTableAction', 'addTask', $this->merged->id)
        ->assertActionNotMounted()
        ->call('mountTableAction', 'logActivity', $this->merged->id)
        ->assertActionNotMounted();

    expect(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(Task::withoutGlobalScopes()->count())->toBe(0);
});

it('skips the merged contact in the bulk change status and add tags actions', function () {
    $tag = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'VIP']);

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->callTableBulkAction('changeStatus', [$this->merged, $this->ada], ['status' => ContactStatus::Partner->value])
        ->callTableBulkAction('addTags', [$this->merged, $this->ada], ['tags' => [$tag->id]]);

    expect($this->ada->fresh()->status)->toBe(ContactStatus::Partner)
        ->and(Contact::withTrashed()->find($this->merged->id)->status)->toBe(ContactStatus::Lead)
        ->and($this->ada->fresh()->tags->pluck('name')->all())->toBe(['VIP'])
        ->and(Contact::withTrashed()->find($this->merged->id)->tags)->toHaveCount(0);
});

it('answers 404 for another organization\'s merged contact', function () {
    $other = Organization::factory()->create();
    $zara = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Zara']);
    $zed = Contact::factory()->mergedInto($zara)->create(['name' => 'Zed']);

    $this->get(ContactResource::getUrl('edit', ['record' => $zed->id]))->assertNotFound();
    $this->get(ContactResource::getUrl('view', ['record' => $zed->id]))->assertNotFound();
});
