<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Jobs\ResyncContactSegments;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
    $this->partner = Tag::factory()->for($this->org)->create(['name' => 'Partner']);

    $this->contact = fn (string $name, array $tags = [], array $attributes = []): Contact => Contact::factory()
        ->for($this->org)
        ->withTags(array_map(fn (Tag $tag): int => $tag->id, $tags))
        ->create(['name' => $name, ...$attributes]);

    $this->removeTags = fn (array $contacts, array $tags, ?Testable $page = null): Testable => ($page ?? Livewire::test(ListContacts::class))
        ->set('selectedTableRecords', array_map(fn (Contact $contact): string => (string) $contact->id, $contacts))
        ->call('mountAction', 'removeTags', [], ['table' => true, 'bulk' => true])
        ->fillForm(['tags' => array_map(fn (Tag $tag): int => $tag->id, $tags)])
        ->call('callMountedAction');
});

afterEach(function () {
    Filament::setTenant(null);
});

/**
 * @return array<int, string>
 */
function removeTagsNamesOf(Contact $contact): array
{
    return DB::table('contact_tag')
        ->join('tags', 'tags.id', '=', 'contact_tag.tag_id')
        ->where('contact_tag.contact_id', $contact->id)
        ->orderBy('tags.name')
        ->pluck('tags.name')
        ->all();
}

function removeTagsSegment(SegmentOperator $operator, Tag $tag): Segment
{
    return Segment::factory()->for(test()->org)->published()->withRules([
        new SegmentRuleData('rule-1', 'VIPs', [
            SegmentConditionData::make(SegmentConditionType::Tags, null, $operator, ['values' => [$tag->id]]),
        ]),
    ])->create(['name' => 'VIP contacts']);
}

/**
 * @return array<int, int>
 */
function removeTagsMemberIds(Segment $segment): array
{
    return DB::table('contact_segment')
        ->where('segment_id', $segment->id)
        ->orderBy('contact_id')
        ->pluck('contact_id')
        ->all();
}

test('one tag is removed and the other tags stay', function () {
    $ada = ($this->contact)('Ada', [$this->vip, $this->newsletter]);
    $ben = ($this->contact)('Ben', [$this->vip, $this->newsletter]);

    ($this->removeTags)([$ada, $ben], [$this->vip])->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect(removeTagsNamesOf($ada))->toBe(['Newsletter'])
        ->and(removeTagsNamesOf($ben))->toBe(['Newsletter'])
        ->and($notification->getTitle())->toBe('Removed tags from 2 contacts')
        ->and($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBeNull();
});

test('several tags are removed together', function () {
    $ada = ($this->contact)('Ada', [$this->vip, $this->newsletter, $this->partner]);
    $ben = ($this->contact)('Ben', [$this->newsletter]);

    ($this->removeTags)([$ada, $ben], [$this->vip, $this->newsletter]);

    expect(removeTagsNamesOf($ada))->toBe(['Partner'])
        ->and(removeTagsNamesOf($ben))->toBe([])
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Removed tags from 2 contacts');
});

test('contacts without the tag are counted apart', function () {
    $ada = ($this->contact)('Ada', [$this->vip]);
    $ben = ($this->contact)('Ben', [$this->partner]);
    $cleo = ($this->contact)('Cleo');

    ($this->removeTags)([$ada, $ben, $cleo], [$this->vip]);

    $notification = sentFilamentNotifications()->sole();

    expect(removeTagsNamesOf($ben))->toBe(['Partner'])
        ->and($notification->getTitle())->toBe('Removed tags from 1 contact')
        ->and($notification->getBody())->toBe("2 contacts were left unchanged: they didn't have these tags, or they are deleted, merged or erased.");
});

test('a contact that must not change keeps its tag', function (string $state) {
    $ada = ($this->contact)('Ada', [$this->vip]);
    $factory = Contact::factory()->for($this->org)->withTags([$this->vip->id]);
    $zed = match ($state) {
        'deleted' => $factory->create(['deleted_at' => now()]),
        'merged into Ada' => $factory->mergedInto($ada)->create(),
        'erased' => $factory->erased()->create(),
        'merged but not deleted' => $factory->mergedInto($ada)->create(['deleted_at' => null]),
        'erased but not deleted' => $factory->erased()->create(['deleted_at' => null]),
    };

    ($this->removeTags)([$ada, $zed], [$this->vip], Livewire::test(ListContacts::class)->filterTable('trashed', true));

    $notification = sentFilamentNotifications()->sole();

    expect(removeTagsNamesOf($ada))->toBe([])
        ->and($notification->getTitle())->toBe('Removed tags from 1 contact')
        ->and($notification->getBody())->toBe("1 contact was left unchanged: it didn't have these tags, or it is deleted, merged or erased.");
    $this->assertDatabaseHas('contact_tag', ['contact_id' => $zed->id, 'tag_id' => $this->vip->id]);
})->with(['deleted', 'merged into Ada', 'erased', 'merged but not deleted', 'erased but not deleted']);

test('nothing to remove is a warning', function () {
    $ada = ($this->contact)('Ada', [$this->partner]);

    ($this->removeTags)([$ada], [$this->vip]);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe("The selected contacts don't have these tags, or they are deleted, merged or erased.")
        ->and(removeTagsNamesOf($ada))->toBe(['Partner']);
});

test('a contact deleted after the page loaded is no longer in the list', function () {
    $ada = ($this->contact)('Ada', [$this->vip]);

    $page = Livewire::test(ListContacts::class)
        ->set('selectedTableRecords', [(string) $ada->id])
        ->call('mountAction', 'removeTags', [], ['table' => true, 'bulk' => true])
        ->fillForm(['tags' => [$this->vip->id]]);
    $ada->delete();
    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('The selected contacts are no longer in this list.')
        ->and(removeTagsNamesOf($ada))->toBe(['VIP']);
});

test('a tag segment drops the contact', function () {
    $segment = removeTagsSegment(SegmentOperator::HasAnyOf, $this->vip);
    $ada = ($this->contact)('Ada', [$this->vip]);
    $ben = ($this->contact)('Ben', [$this->vip]);
    $segment->contacts()->syncWithoutDetaching([$ada->id, $ben->id]);

    ($this->removeTags)([$ada], [$this->vip]);

    expect(removeTagsMemberIds($segment))->toBe([$ben->id]);
});

test('a has none of segment gains the contact', function () {
    $segment = removeTagsSegment(SegmentOperator::HasNoneOf, $this->vip);
    $ada = ($this->contact)('Ada', [$this->vip]);
    $segment->contacts()->detach();

    expect(removeTagsMemberIds($segment))->toBe([]);

    ($this->removeTags)([$ada], [$this->vip]);

    expect(removeTagsMemberIds($segment))->toBe([$ada->id]);
});

test('only the changed contacts are resynced', function () {
    removeTagsSegment(SegmentOperator::HasAnyOf, $this->vip);
    $ada = ($this->contact)('Ada', [$this->vip]);
    $ben = ($this->contact)('Ben');
    Queue::fake();

    ($this->removeTags)([$ada, $ben], [$this->vip]);

    Queue::assertPushed(ResyncContactSegments::class, 1);
    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $ada->id);
});

test('select all follows the filters', function () {
    $ada = ($this->contact)('Ada', [$this->vip], ['owner_id' => $this->bob->id]);
    $ben = ($this->contact)('Ben', [$this->vip], ['owner_id' => $this->bob->id]);
    $cleo = ($this->contact)('Cleo', [$this->vip], ['owner_id' => $this->alice->id]);

    Livewire::test(ListContacts::class)
        ->filterTable('owner_id', $this->bob->id)
        ->set('isTrackingDeselectedTableRecords', true)
        ->set('deselectedTableRecords', [(string) $ben->id])
        ->call('mountAction', 'removeTags', [], ['table' => true, 'bulk' => true])
        ->fillForm(['tags' => [$this->vip->id]])
        ->call('callMountedAction');

    expect(removeTagsNamesOf($ada))->toBe([])
        ->and(removeTagsNamesOf($ben))->toBe(['VIP'])
        ->and(removeTagsNamesOf($cleo))->toBe(['VIP'])
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Removed tags from 1 contact');
});

test('a failure leaves every contact as it was', function () {
    $ada = ($this->contact)('Ada', [$this->vip]);
    $ben = ($this->contact)('Ben', [$this->vip]);
    $deletes = 0;
    DB::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (str_starts_with($query->sql, 'delete from "contact_tag"') && ++$deletes === 2) {
            throw new RuntimeException('second detach failed');
        }
    });

    expect(fn () => ($this->removeTags)([$ada, $ben], [$this->vip]))->toThrow(RuntimeException::class, 'second detach failed');

    expect(removeTagsNamesOf($ada))->toBe(['VIP'])
        ->and(removeTagsNamesOf($ben))->toBe(['VIP']);
});

test('the window offers the live tags of the organization, by name', function () {
    $this->partner->delete();
    Tag::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy']);
    $ada = ($this->contact)('Ada');

    $page = Livewire::test(ListContacts::class)
        ->set('selectedTableRecords', [(string) $ada->id])
        ->call('mountAction', 'removeTags', [], ['table' => true, 'bulk' => true]);
    $options = (fn (): array => $this->getMountedActionSchema()->getFlatFields()['tags']->getOptions())->call($page->instance());

    expect($options)->toBe([$this->newsletter->id => 'Newsletter', $this->vip->id => 'VIP']);
});

test('who sees the action', function (OrganizationRole $role, bool $visible) {
    $user = $this->alice;

    if ($role !== OrganizationRole::Owner) {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
    }

    $this->actingAs($user);

    $page = Livewire::test(ListContacts::class);

    $visible ? $page->assertTableBulkActionVisible('removeTags') : $page->assertTableBulkActionHidden('removeTags');
})->with([
    'owner' => [OrganizationRole::Owner, true],
    'admin' => [OrganizationRole::Admin, true],
    'member' => [OrganizationRole::Member, true],
    'viewer' => [OrganizationRole::Viewer, false],
]);
