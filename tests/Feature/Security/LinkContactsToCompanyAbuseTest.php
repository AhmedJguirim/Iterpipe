<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Alice Martin']);
    $this->org = $this->alice->personalOrganization();
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Stone']);
    $this->vera = User::factory()->onboardingCompleted()->create(['name' => 'Vera Viewer']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->org->members()->attach($this->vera, ['role' => OrganizationRole::Viewer->value]);
    $this->eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Eve Other']);

    $this->actingAs($this->bob);
    Filament::setTenant($this->org->fresh());

    $this->acme = Company::factory()->for($this->org)->create(['name' => 'Acme', 'website' => 'https://acme.com']);
    $this->spyCorp = Company::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy Corp']);

    $this->ada = Contact::factory()->for($this->org)->create(['name' => 'Ada']);

    $this->mount = fn (Testable $page): Testable => $page->call('mountAction', 'linkToCompany', [], ['table' => true, 'bulk' => true]);

    $this->adaPage = fn (): Testable => Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id]);

    $this->links = fn (): int => DB::table('company_contact')->count();

    $this->competingChange = function (Closure $change): void {
        $done = false;
        Event::listen('eloquent.retrieved: '.Contact::class, function () use (&$done, $change): void {
            if (! $done) {
                $done = true;
                $change();
            }
        });
    };
});

afterEach(function () {
    Filament::setTenant(null);
});

test('a viewer forging the bulk action links nothing', function () {
    $this->actingAs($this->vera);

    ($this->mount)(($this->adaPage)())
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect(($this->links)())->toBe(0)
        ->and(sentFilamentNotificationData())->toBe([]);
});

test('a member demoted to viewer while the window is open links nothing', function () {
    $page = ($this->mount)(($this->adaPage)())
        ->assertTableBulkActionMounted('linkToCompany')
        ->fillForm(['company_id' => $this->acme->id]);

    $this->org->members()->updateExistingPivot($this->bob->id, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($this->bob->fresh());

    $page->call('callMountedAction');

    expect(($this->links)())->toBe(0)
        ->and(sentFilamentNotifications()->filter(fn ($notification): bool => $notification->getStatus() === 'success'))->toBeEmpty();
});

test('forged contact ids of another organization are ignored', function () {
    $spy = Contact::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy']);

    $page = Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id, (string) $spy->id]);
    ($this->mount)($page)
        ->fillForm(['company_id' => $this->acme->id])
        ->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Linked 1 contact to Acme')
        ->and($notification->getBody())->toBeNull()
        ->and(($this->links)())->toBe(1);
    $this->assertDatabaseMissing('company_contact', ['contact_id' => $spy->id]);
});

test('junk record keys in the selection are ignored, never a 500', function () {
    $page = Livewire::test(ListContacts::class)
        ->set('selectedTableRecords', ['abc', '99999999999999999999', '-1', "{$this->ada->id} OR 1=1", (string) $this->ada->id]);
    ($this->mount)($page)
        ->fillForm(['company_id' => $this->acme->id])
        ->call('callMountedAction');

    expect(($this->links)())->toBe(1)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Linked 1 contact to Acme');
});

test('a missing or unavailable company is a field error and links nothing', function (string $case, string $message) {
    $page = ($this->mount)(($this->adaPage)());

    $value = match ($case) {
        'null' => null,
        'another organization' => $this->spyCorp->id,
        'unknown id' => 999999999,
        'deleted while the window was open', 'merged while the window was open' => $this->acme->id,
    };

    if ($case === 'deleted while the window was open') {
        $this->acme->delete();
    }

    if ($case === 'merged while the window was open') {
        $survivor = Company::factory()->for($this->org)->create(['name' => 'Acme Group']);
        DB::table('companies')->where('id', $this->acme->id)->update(['merged_into_id' => $survivor->id]);
    }

    $page->set('mountedActions.0.data.company_id', $value)->call('callMountedAction');

    expect($page->errors()->get('mountedActions.0.data.company_id'))->toContain($message)
        ->and(($this->links)())->toBe(0)
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    ['null', 'Choose a company.'],
    ['another organization', 'This company is no longer available. Choose again.'],
    ['unknown id', 'This company is no longer available. Choose again.'],
    ['deleted while the window was open', 'This company is no longer available. Choose again.'],
    ['merged while the window was open', 'This company is no longer available. Choose again.'],
]);

test('a malformed company is a field error, never a 500, and links nothing', function (mixed $value) {
    config(['app.debug' => true]);
    $page = ($this->mount)(($this->adaPage)());

    $page->set('mountedActions.0.data.company_id', $value)->call('callMountedAction')->assertOk();

    expect($page->errors()->get('mountedActions.0.data.company_id'))->not->toBeEmpty()
        ->and(($this->links)())->toBe(0)
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'a word' => ['abc'],
    'a negative number' => ['-1'],
    'a huge number' => ['99999999999999999999'],
    'a list' => [['x']],
]);

test('a forged company value is written to the security log', function () {
    $log = fakeSecurityLog();

    ($this->mount)(($this->adaPage)())
        ->set('mountedActions.0.data.company_id', 'abc')
        ->call('callMountedAction');

    $lines = array_values(array_filter(securityLogEntries($log), fn (array $entry): bool => $entry['event'] === 'request.forged_value'));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('record_key')
        ->and(($this->links)())->toBe(0);
});

test('a selection above the cap is refused as a whole, without loading the contacts', function () {
    Contact::factory()->for($this->org)->count(200)->create();

    $page = Livewire::test(ListContacts::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->mount)($page)->fillForm(['company_id' => $this->acme->id]);

    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.Contact::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    $page->call('callMountedAction')->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Too many contacts selected')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('Select at most 200 contacts at a time. You selected 201. Nothing was changed.')
        ->and($retrieved)->toBeLessThan(201)
        ->and(($this->links)())->toBe(0);
});

test('exactly 200 contacts are linked', function () {
    Contact::factory()->for($this->org)->count(199)->create();

    $page = Livewire::test(ListContacts::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->mount)($page)
        ->fillForm(['company_id' => $this->acme->id])
        ->call('callMountedAction');

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('Linked 200 contacts to Acme')
        ->and(($this->links)())->toBe(200);
});

test('a contact that changes between the load and the write is not linked', function (string $column) {
    $ben = Contact::factory()->for($this->org)->create(['name' => 'Ben']);
    $page = Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id, (string) $ben->id]);
    ($this->mount)($page)->fillForm(['company_id' => $this->acme->id]);
    ($this->competingChange)(fn () => DB::table('contacts')->where('id', $this->ada->id)->update([
        $column => $column === 'merged_into_id' ? $ben->id : now(),
    ]));

    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Linked 1 contact to Acme')
        ->and($notification->getBody())->toBe('1 contact was left unchanged: it is deleted, merged or erased.')
        ->and(DB::table('company_contact')->pluck('contact_id')->all())->toBe([$ben->id]);
})->with([
    'erased' => ['erased_at'],
    'merged' => ['merged_into_id'],
    'deleted' => ['deleted_at'],
]);

test('a company that changes between the validation and the write receives nothing', function (string $column) {
    $survivor = Company::factory()->for($this->org)->create(['name' => 'Acme Group']);
    $page = ($this->mount)(($this->adaPage)())->fillForm(['company_id' => $this->acme->id]);
    ($this->competingChange)(fn () => DB::table('companies')->where('id', $this->acme->id)->update([
        $column => $column === 'merged_into_id' ? $survivor->id : now(),
    ]));

    $page->call('callMountedAction')->assertHasNoFormErrors();

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was linked')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('This company was deleted or merged in the meantime. Nothing was changed.')
        ->and(($this->links)())->toBe(0);
})->with([
    'deleted' => ['deleted_at'],
    'merged' => ['merged_into_id'],
]);

test('a link created by another tab between the load and the write is not an error', function () {
    $page = ($this->mount)(($this->adaPage)())->fillForm(['company_id' => $this->acme->id]);
    ($this->competingChange)(fn () => DB::table('company_contact')->insert(['company_id' => $this->acme->id, 'contact_id' => $this->ada->id]));

    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was linked')
        ->and($notification->getBody())->toBe('1 contact was already linked.')
        ->and(($this->links)())->toBe(1);
});

test('a company name with markup shows as typed in the notification', function () {
    $this->acme->update(['name' => '<a href=https://evil.test>Acme</a>']);

    ($this->mount)(($this->adaPage)())
        ->fillForm(['company_id' => $this->acme->id])
        ->call('callMountedAction');

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('Linked 1 contact to &lt;a href=https://evil.test&gt;Acme&lt;/a&gt;');
});
