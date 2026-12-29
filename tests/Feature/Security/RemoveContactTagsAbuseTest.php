<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Contact;
use App\Models\Tag;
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

    $this->vip = Tag::factory()->for($this->org)->create(['name' => 'VIP']);
    $this->newsletter = Tag::factory()->for($this->org)->create(['name' => 'Newsletter']);
    $this->spyTag = Tag::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy tag']);

    $this->ada = Contact::factory()->for($this->org)->withTags([$this->vip->id, $this->newsletter->id])->create(['name' => 'Ada']);

    $this->mount = fn (Testable $page): Testable => $page->call('mountAction', 'removeTags', [], ['table' => true, 'bulk' => true]);

    $this->adaPage = fn (): Testable => Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id]);

    $this->adaLinks = fn (): int => DB::table('contact_tag')->where('contact_id', $this->ada->id)->count();
});

afterEach(function () {
    Filament::setTenant(null);
});

test('a viewer forging the bulk action changes nothing', function () {
    $this->actingAs($this->vera);

    ($this->mount)(($this->adaPage)())
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect(($this->adaLinks)())->toBe(2)
        ->and(sentFilamentNotificationData())->toBe([]);
});

test('a member demoted to viewer while the window is open changes nothing', function () {
    $page = ($this->mount)(($this->adaPage)())
        ->assertTableBulkActionMounted('removeTags')
        ->fillForm(['tags' => [$this->vip->id]]);

    $this->org->members()->updateExistingPivot($this->bob->id, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($this->bob->fresh());

    $page->call('callMountedAction');

    expect(($this->adaLinks)())->toBe(2)
        ->and(sentFilamentNotifications()->filter(fn ($notification): bool => $notification->getStatus() === 'success'))->toBeEmpty();
});

test('forged contact ids of another organization are ignored', function () {
    $spy = Contact::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy']);
    $spy->tags()->attach($this->vip->id);

    $page = Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id, (string) $spy->id]);
    ($this->mount)($page)
        ->fillForm(['tags' => [$this->vip->id]])
        ->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Removed tags from 1 contact')
        ->and($notification->getBody())->toBeNull()
        ->and(($this->adaLinks)())->toBe(1);
    $this->assertDatabaseHas('contact_tag', ['contact_id' => $spy->id, 'tag_id' => $this->vip->id]);
});

test('junk record keys in the selection are ignored, never a 500', function () {
    $page = Livewire::test(ListContacts::class)
        ->set('selectedTableRecords', ['abc', '99999999999999999999', '-1', "{$this->ada->id} OR 1=1", (string) $this->ada->id]);
    ($this->mount)($page)
        ->fillForm(['tags' => [$this->vip->id]])
        ->call('callMountedAction');

    expect(($this->adaLinks)())->toBe(1)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Removed tags from 1 contact');
});

test('a missing or unavailable tag choice is a field error and removes nothing', function (string $case, string $key, string $message) {
    $page = ($this->mount)(($this->adaPage)());

    $value = match ($case) {
        'empty list' => [],
        'null' => null,
        'another organization' => [$this->spyTag->id],
        'mixed with another organization' => [$this->vip->id, $this->spyTag->id],
        'deleted while the window was open' => [$this->vip->id],
    };

    if ($case === 'deleted while the window was open') {
        $this->vip->delete();
    }

    $page->set('mountedActions.0.data.tags', $value)->call('callMountedAction');

    $messages = $page->errors()->get("mountedActions.0.data.{$key}");

    expect($messages)->toContain($message)
        ->and(($this->adaLinks)())->toBe(2)
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    ['empty list', 'tags', 'Choose at least one tag.'],
    ['null', 'tags', 'Choose at least one tag.'],
    ['another organization', 'tags.0', 'One of the chosen tags is no longer available. Choose again.'],
    ['mixed with another organization', 'tags.1', 'One of the chosen tags is no longer available. Choose again.'],
    ['deleted while the window was open', 'tags.0', 'One of the chosen tags is no longer available. Choose again.'],
]);

test('a malformed tag choice is a field error, never a 500, and removes nothing', function (mixed $value) {
    $page = ($this->mount)(($this->adaPage)());

    $page->set('mountedActions.0.data.tags', $value)->call('callMountedAction');

    $tagErrors = array_filter(
        $page->errors()->keys(),
        fn (string $key): bool => str_starts_with($key, 'mountedActions.0.data.tags'),
    );

    expect($tagErrors)->not->toBeEmpty()
        ->and(($this->adaLinks)())->toBe(2)
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'words' => [['abc']],
    'a string' => ['abc'],
    'a nested list' => [[['x']]],
    'a huge number' => [[99999999999999999999]],
    'a negative number' => [[-1]],
]);

test('a forged tag value is written to the security log', function (mixed $value, string $guard) {
    $log = fakeSecurityLog();

    ($this->mount)(($this->adaPage)())
        ->set('mountedActions.0.data.tags', $value)
        ->call('callMountedAction');

    $lines = array_values(array_filter(securityLogEntries($log), fn (array $entry): bool => $entry['event'] === 'request.forged_value'));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe($guard)
        ->and(($this->adaLinks)())->toBe(2);
})->with([
    'a string instead of a list' => ['abc', 'record_key_list'],
    'a word in the list' => [['abc'], 'record_key'],
]);

test('a selection above the cap is refused as a whole, without loading the contacts', function () {
    Contact::factory()->for($this->org)->withTags([$this->vip->id])->count(200)->create();

    $page = Livewire::test(ListContacts::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->mount)($page)->fillForm(['tags' => [$this->vip->id]]);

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
        ->and(DB::table('contact_tag')->where('tag_id', $this->vip->id)->count())->toBe(201);
});

test('exactly 200 contacts are accepted', function () {
    Contact::factory()->for($this->org)->withTags([$this->vip->id])->count(199)->create();

    $page = Livewire::test(ListContacts::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->mount)($page)
        ->fillForm(['tags' => [$this->vip->id]])
        ->call('callMountedAction');

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('Removed tags from 200 contacts')
        ->and(DB::table('contact_tag')->where('tag_id', $this->vip->id)->count())->toBe(0);
});
