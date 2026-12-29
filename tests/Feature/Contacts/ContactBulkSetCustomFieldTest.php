<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Jobs\ResyncContactSegments;
use App\Jobs\SyncSegmentMembership;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Segment;
use App\Models\User;
use Filament\Facades\Filament;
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

    $this->actingAs($this->bob);
    Filament::setTenant($this->org->fresh());

    $this->field = fn (string $name, string $type, array $options = [], array $attributes = []): CustomField => CustomField::factory()
        ->for($this->org)
        ->create([
            'name' => $name,
            'type' => $type,
            'options' => $options === [] ? null : collect($options)->map(fn (string $label, string|int $value): array => ['label' => $label, 'value' => (string) $value])->values()->all(),
            'unique' => false,
            'required' => false,
            ...$attributes,
        ]);

    $this->region = ($this->field)('Region', 'select', ['north' => 'North', 'south' => 'South']);
    $this->topics = ($this->field)('Topics', 'multiselect', ['seo' => 'SEO', 'ads' => 'Ads']);
    $this->code = ($this->field)('Code', 'text', [], ['unique' => true]);

    $this->contact = fn (string $name, array $values = []): Contact => Contact::factory()
        ->for($this->org)
        ->create(['name' => $name, 'custom_field_values' => $values]);

    $this->open = fn (array $contacts, ?Testable $page = null): Testable => ($page ?? Livewire::test(ListContacts::class))
        ->set('selectedTableRecords', array_map(fn (Contact $contact): string => (string) $contact->id, $contacts))
        ->call('mountAction', 'setCustomField', [], ['table' => true, 'bulk' => true]);

    $this->fill = function (Testable $page, CustomField $field, mixed $value, bool $replace = false): Testable {
        $page->set('mountedActions.0.data.custom_field_id', $field->id)
            ->set("mountedActions.0.data.values.{$field->key}", $value);

        if ($replace) {
            $page->set('mountedActions.0.data.replace_existing', true);
        }

        return $page;
    };

    $this->run = fn (array $contacts, CustomField $field, mixed $value, bool $replace = false): Testable => ($this->fill)(($this->open)($contacts), $field, $value, $replace)
        ->call('callMountedAction');
});

afterEach(function () {
    Filament::setTenant(null);
});

/** The HTML of the mounted window's fields, which the page's own markup does not hold in a test. */
function setFieldWindowHtml(Testable $page): string
{
    return $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->toHtml();
}

/** The stored JSON text of one custom field value, or of all the others, exactly as PostgreSQL holds it. */
function setFieldStoredJson(Contact $contact, string $key): ?string
{
    return DB::table('contacts')->where('id', $contact->id)->selectRaw('(custom_field_values -> ?)::text as stored', [$key])->value('stored');
}

test('by default only the contacts without a value are filled', function () {
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben', [$this->region->key => 'south']);
    $cid = ($this->contact)('Cid', [$this->region->key => 'north']);
    $updatedAt = [$ben->updated_at->toDateTimeString(), $cid->updated_at->toDateTimeString()];
    $this->travel(1)->hours();

    ($this->run)([$ada, $ben, $cid], $this->region, 'north')
        ->assertHasNoFormErrors()
        ->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect($ada->fresh()->customFieldValue($this->region->key))->toBe('north')
        ->and($ben->fresh()->customFieldValue($this->region->key))->toBe('south')
        ->and($cid->fresh()->customFieldValue($this->region->key))->toBe('north')
        ->and([$ben->fresh()->updated_at->toDateTimeString(), $cid->fresh()->updated_at->toDateTimeString()])->toBe($updatedAt)
        ->and($ada->fresh()->updated_at->gt($ada->updated_at))->toBeTrue()
        ->and($notification->getTitle())->toBe('Set Region on 1 contact')
        ->and($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBe('1 contact already had this value. 1 contact kept another value.');
});

test('with the toggle on, other values are replaced', function () {
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben', [$this->region->key => 'south']);
    $cid = ($this->contact)('Cid', [$this->region->key => 'north']);
    $updatedAt = $cid->updated_at->toDateTimeString();
    $this->travel(1)->hours();

    ($this->run)([$ada, $ben, $cid], $this->region, 'north', replace: true);

    $notification = sentFilamentNotifications()->sole();

    expect([$ada, $ben, $cid])->each(fn ($contact) => $contact->fresh()->customFieldValue($this->region->key)->toBe('north'))
        ->and($cid->fresh()->updated_at->toDateTimeString())->toBe($updatedAt)
        ->and($notification->getTitle())->toBe('Set Region on 2 contacts')
        ->and($notification->getBody())->toBe('1 contact had another value, which was replaced. 1 contact already had this value.');
});

test('the counts are written in the plural for several contacts', function () {
    $contacts = [
        ($this->contact)('A'),
        ($this->contact)('B'),
        ($this->contact)('C', [$this->region->key => 'south']),
        ($this->contact)('D', [$this->region->key => 'south']),
        ($this->contact)('E', [$this->region->key => 'north']),
        ($this->contact)('F', [$this->region->key => 'north']),
    ];

    ($this->run)($contacts, $this->region, 'north');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Set Region on 2 contacts')
        ->and($notification->getBody())->toBe('2 contacts already had this value. 2 contacts kept another value.');

    ($this->run)($contacts, $this->region, 'south', replace: true);

    expect(sentFilamentNotifications()->sole()->getBody())->toBe('4 contacts had another value, which was replaced. 2 contacts already had this value.');
});

test('every other value of the contact stays byte for byte', function (bool $replace) {
    $others = [
        $this->code->key => 'A-1',
        'cf_deletedfield' => 'old',
        'cf_false' => false,
        'cf_zero' => 0,
        'cf_zerotext' => '0',
        'cf_emptylist' => [],
        'cf_emptytext' => '',
        'cf_null' => null,
        'cf_float' => 0.1,
        'cf_big' => 12345678901234567890.0,
        'cf_money' => '1250.50',
        'cf_list' => ['b', 'a'],
        'cf_unicode' => 'é "quoted" </script> \\ 😀',
        '7' => 'numeric key',
    ];
    $region = $replace ? [$this->region->key => 'south'] : [];
    $ada = ($this->contact)('Ada', array_replace($others, $region));
    $without = fn (): string => DB::table('contacts')->where('id', $ada->id)->selectRaw('(custom_field_values - ?)::text as stored', [$this->region->key])->value('stored');
    $before = $without();

    expect(DB::table('contacts')->where('id', $ada->id)->selectRaw("jsonb_exists(custom_field_values, '7') as found")->value('found'))->toBeTrue();

    ($this->run)([$ada], $this->region, 'north', replace: $replace);

    expect($ada->fresh()->customFieldValue($this->region->key))->toBe('north')
        ->and($without())->toBe($before);
})->with(['toggle on' => [true], 'toggle off' => [false]]);

/*
 * type, what the window receives, the stored JSON text.
 */
dataset('set field types', [
    'text' => ['text', 'hi', '"hi"'],
    'text with spaces around' => ['text', '  hi  ', '"  hi  "'],
    'email' => ['email', 'a@b.co', '"a@b.co"'],
    'url' => ['url', 'https://a.co', '"https://a.co"'],
    'phone' => ['phone', '+331', '"+331"'],
    'number with a decimal' => ['number', '12.50', '12.5'],
    'the number zero' => ['number', '0', '0'],
    'textarea' => ['textarea', "a\nb", '"a\nb"'],
    'date' => ['date', '2026-05-01', '"2026-05-01"'],
    'select' => ['select', 'north', '"north"'],
    'select with the option zero, which the form stores as a number' => ['select', '0', '0'],
    'multiselect' => ['multiselect', ['ads', 'seo'], '["ads", "seo"]'],
    'yes' => ['boolean', '1', 'true'],
    'no' => ['boolean', '0', 'false'],
    'money' => ['money', '1250.5', '"1250.50"'],
    'the amount zero' => ['money', '0', '"0.00"'],
]);

test('every type is stored as the edit form stores it', function (string $type, mixed $typed, string $stored) {
    $options = match ($type) {
        'select' => ['north' => 'North', '0' => 'Zero'],
        'multiselect' => ['seo' => 'SEO', 'ads' => 'Ads'],
        default => [],
    };
    $field = ($this->field)('F', $type, $options);
    $edited = ($this->contact)('Edited');
    $bulk = ($this->contact)('Bulk');

    Livewire::test(EditContact::class, ['record' => $edited->getRouteKey()])
        ->set('data.custom_field_picker', $field->key)
        ->set("data.custom_field_values.{$field->key}", $typed)
        ->call('save')
        ->assertHasNoFormErrors();
    sentFilamentNotifications();

    ($this->run)([$bulk], $field, $typed)->assertHasNoFormErrors();

    expect(setFieldStoredJson($bulk, $field->key))->toBe(setFieldStoredJson($edited, $field->key))
        ->and(setFieldStoredJson($bulk, $field->key))->toBe($stored)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Set F on 1 contact');

    ($this->run)([$bulk], $field, $typed, replace: true);

    expect(sentFilamentNotifications()->sole()->getBody())->toBe('1 contact already had this value.');
})->with('set field types');

test('a stored value, however empty it looks, is left alone with the toggle off', function (string $type, mixed $stored, mixed $typed, string $body) {
    $options = match ($type) {
        'select' => ['north' => 'North', '0' => 'Zero'],
        'multiselect' => ['seo' => 'SEO', 'ads' => 'Ads'],
        default => [],
    };
    $field = ($this->field)('F', $type, $options);
    $ada = ($this->contact)('Ada', [$field->key => $stored]);
    $before = setFieldStoredJson($ada, $field->key);

    expect($ada->fresh()->custom_field_values)->toBe([$field->key => $stored]);
    $updatedAt = $ada->updated_at->toDateTimeString();
    $this->travel(1)->hours();

    ($this->run)([$ada], $field, $typed)->assertHasNoFormErrors();

    $notification = sentFilamentNotifications()->sole();

    expect(setFieldStoredJson($ada, $field->key))->toBe($before)
        ->and($ada->fresh()->updated_at->toDateTimeString())->toBe($updatedAt)
        ->and($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe($body);
})->with([
    'No against Yes' => ['boolean', false, '1', '1 contact kept another value.'],
    'zero against five' => ['number', 0, '5', '1 contact kept another value.'],
    'zero as text against five' => ['number', '0', '5', '1 contact kept another value.'],
    'the text zero' => ['text', '0', 'x', '1 contact kept another value.'],
    'the text false' => ['text', 'false', 'x', '1 contact kept another value.'],
    'the option zero' => ['select', '0', 'north', '1 contact kept another value.'],
    'a removed option' => ['select', 'west', 'north', '1 contact kept another value.'],
    'another list' => ['multiselect', ['seo'], ['ads'], '1 contact kept another value.'],
    'a longer list' => ['multiselect', ['seo', 'ads'], ['ads'], '1 contact kept another value.'],
    'a shorter list' => ['multiselect', ['ads'], ['ads', 'seo'], '1 contact kept another value.'],
    'a list holding an empty text' => ['multiselect', [''], ['ads'], '1 contact kept another value.'],
    'a list holding null' => ['multiselect', [null], ['ads'], '1 contact kept another value.'],
    'a list holding zero' => ['multiselect', [0], ['ads'], '1 contact kept another value.'],
    'a text where a list is expected' => ['multiselect', 'seo', ['seo'], '1 contact kept another value.'],
    'a list where a text is expected' => ['text', ['x'], 'x', '1 contact kept another value.'],
    'true where a text is expected' => ['text', true, '1', '1 contact kept another value.'],
    'text that only looks like the number' => ['text', '1.0', '1', '1 contact kept another value.'],
    'the same list in another order' => ['multiselect', ['seo', 'ads'], ['ads', 'seo'], '1 contact already had this value.'],
    'the same amount written longer' => ['money', '1250.50', '1250.5', '1 contact already had this value.'],
    'an amount stored as a number' => ['money', 1250.5, '1250.5', '1 contact already had this value.'],
    'the same number stored as text' => ['number', '12.50', '12.5', '1 contact already had this value.'],
    'the same No' => ['boolean', false, '0', '1 contact already had this value.'],
]);

test('a contact with a blank value is filled', function (string $case, string $type) {
    $options = $type === 'multiselect' ? ['seo' => 'SEO'] : [];
    $field = ($this->field)('F', $type, $options);
    $values = match ($case) {
        'absent' => [],
        'null' => [$field->key => null],
        'empty text' => [$field->key => ''],
        'empty list' => [$field->key => []],
    };
    $ada = ($this->contact)('Ada', $values);

    expect($ada->fresh()->custom_field_values)->toBe($values);

    ($this->run)([$ada], $field, $type === 'multiselect' ? ['seo'] : 'x');

    expect($ada->fresh()->customFieldValue($field->key))->toBe($type === 'multiselect' ? ['seo'] : 'x')
        ->and(sentFilamentNotifications()->sole()->getBody())->toBeNull();
})->with(['absent', 'null', 'empty text', 'empty list'])->with(['text', 'multiselect']);

test('a required field is filled like any other', function () {
    $field = ($this->field)('Segment', 'text', [], ['required' => true]);
    $ada = ($this->contact)('Ada');

    ($this->run)([$ada], $field, 'x');

    expect($ada->fresh()->customFieldValue($field->key))->toBe('x');
});

test('a multi-choice value replaces the whole list and the window says so', function () {
    $ada = ($this->contact)('Ada', [$this->topics->key => ['seo']]);
    $warning = 'Your choices replace the whole list, they are not added to it.';
    $page = ($this->open)([$ada]);

    $page->set('mountedActions.0.data.custom_field_id', $this->region->id);

    expect(setFieldWindowHtml($page))->toContain('Off: only contacts without a value are filled. On: contacts with another value lose it.')
        ->not->toContain($warning);

    $page->set('mountedActions.0.data.custom_field_id', $this->topics->id);

    expect(setFieldWindowHtml($page))->toContain("On: contacts with another value lose it. {$warning}");

    $page->set("mountedActions.0.data.values.{$this->topics->key}", ['ads'])
        ->set('mountedActions.0.data.replace_existing', true)
        ->call('callMountedAction');

    expect($ada->fresh()->customFieldValue($this->topics->key))->toBe(['ads']);
});

test('the window offers the live fields that are not unique, in their order', function () {
    $this->region->update(['order' => 3]);
    $this->topics->update(['order' => 2]);
    $first = ($this->field)('Budget', 'money', [], ['order' => 1]);
    ($this->field)('Gone', 'text')->delete();
    $page = ($this->open)([($this->contact)('Ada')]);

    $select = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields(withHidden: true)['custom_field_id'];

    expect($select->getOptions())->toBe([$first->id => 'Budget', $this->topics->id => 'Topics', $this->region->id => 'Region']);
    expect(setFieldWindowHtml($page))->toContain(e("Fields with a unique value are not listed: several contacts can't share one value."));
});

test('the value can only be removed from nothing: there is no Remove link', function () {
    $page = ($this->open)([($this->contact)('Ada')])->set('mountedActions.0.data.custom_field_id', $this->region->id);

    $field = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields(withHidden: true)["values.{$this->region->key}"];

    expect($field->getHintActions())->toBe([])
        ->and($field->isRequired())->toBeTrue();
});

test('choosing another field resets the value and the toggle', function () {
    $page = ($this->fill)(($this->open)([($this->contact)('Ada')]), $this->region, 'north', replace: true);

    $page->set('mountedActions.0.data.custom_field_id', $this->topics->id);

    expect($page->get('mountedActions.0.data.values'))->toBe([$this->topics->key => []])
        ->and($page->get('mountedActions.0.data.replace_existing'))->toBeFalse();
});

test('a contact that must not change is left alone', function (string $state) {
    $ada = ($this->contact)('Ada');
    $zed = ($this->contact)('Zed');

    match ($state) {
        'deleted' => $zed->delete(),
        'merged' => $zed->forceFill(['merged_into_id' => $ada->id])->save(),
        'erased' => $zed->forceFill(['erased_at' => now()])->save(),
    };

    $page = Livewire::test(ListContacts::class)->set('tableFilters.trashed.value', true);
    ($this->fill)(($this->open)([$ada, $zed], $page), $this->region, 'north', replace: true)->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($ada->fresh()->customFieldValue($this->region->key))->toBe('north')
        ->and(Contact::withTrashed()->findOrFail($zed->id)->custom_field_values)->toBe([])
        ->and($notification->getTitle())->toBe('Set Region on 1 contact')
        ->and($notification->getBody())->toBe('1 contact was left unchanged: it is deleted, merged or erased.');
})->with(['deleted', 'merged', 'erased']);

test('several contacts left unchanged are reported together, and nothing changed is a warning', function () {
    $zed = ($this->contact)('Zed');
    $yan = ($this->contact)('Yan');
    $zed->delete();
    $yan->forceFill(['erased_at' => now()])->save();

    $page = Livewire::test(ListContacts::class)->set('tableFilters.trashed.value', true);
    ($this->fill)(($this->open)([$zed, $yan], $page), $this->region, 'north')->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('2 contacts were left unchanged: they are deleted, merged or erased.');
});

test('a contact deleted after the window opened is no longer in the list', function () {
    $ada = ($this->contact)('Ada');
    $page = ($this->fill)(($this->open)([$ada]), $this->region, 'north');
    $ada->delete();

    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getBody())->toBe('The selected contacts are no longer in this list.')
        ->and(Contact::withTrashed()->findOrFail($ada->id)->custom_field_values)->toBe([]);
});

test('segments on the field follow the written values', function () {
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben', [$this->region->key => 'south']);
    $segment = Segment::factory()->for($this->org)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::CustomField, $this->region->key, SegmentOperator::IsBlank)]),
    ])->create(['name' => 'No region']);
    SyncSegmentMembership::dispatchSync($segment->id);

    expect($segment->contacts()->pluck('contacts.id')->all())->toBe([$ada->id]);

    ($this->run)([$ada, $ben], $this->region, 'north');

    expect($segment->contacts()->pluck('contacts.id')->all())->toBe([]);
});

test('only the changed contacts are resynced', function () {
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben', [$this->region->key => 'south']);
    $cid = ($this->contact)('Cid', [$this->region->key => 'north']);
    Segment::factory()->for($this->org)->published()->create();
    $page = ($this->fill)(($this->open)([$ada, $ben, $cid]), $this->region, 'north');
    Queue::fake();

    $page->call('callMountedAction');

    Queue::assertPushed(ResyncContactSegments::class, 1);
    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $ada->id);
    Queue::assertNotPushed(SyncSegmentMembership::class);
});

test('who sees the action', function (OrganizationRole $role, bool $visible) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);

    $page = Livewire::test(ListContacts::class);

    $visible ? $page->assertTableBulkActionVisible('setCustomField') : $page->assertTableBulkActionHidden('setCustomField');
})->with([
    [OrganizationRole::Owner, true],
    [OrganizationRole::Admin, true],
    [OrganizationRole::Member, true],
    [OrganizationRole::Viewer, false],
]);
