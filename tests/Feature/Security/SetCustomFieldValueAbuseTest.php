<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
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

    $this->region = CustomField::factory()->for($this->org)->create([
        'name' => 'Region', 'type' => 'select', 'unique' => false, 'required' => false, 'order' => 1,
        'options' => [['label' => 'North', 'value' => 'north'], ['label' => 'South', 'value' => 'south']],
    ]);
    $this->code = CustomField::factory()->for($this->org)->create(['name' => 'Code', 'type' => 'text', 'unique' => true, 'required' => false, 'order' => 2]);
    $this->spyField = CustomField::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy field', 'type' => 'text', 'unique' => false, 'required' => false]);

    $this->ada = Contact::factory()->for($this->org)->create(['name' => 'Ada', 'custom_field_values' => []]);

    $this->mount = fn (Testable $page): Testable => $page->call('mountAction', 'setCustomField', [], ['table' => true, 'bulk' => true]);

    $this->adaPage = fn (): Testable => Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id]);

    $this->choose = fn (Testable $page, CustomField $field, mixed $value): Testable => $page
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->set("mountedActions.0.data.values.{$field->key}", $value);

    $this->ready = fn (): Testable => ($this->choose)(($this->mount)(($this->adaPage)()), $this->region, 'north');

    $this->stored = fn (): array => Contact::withTrashed()->findOrFail($this->ada->id)->custom_field_values;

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

test('a viewer forging the bulk action changes nothing, on contacts and on companies', function (string $page, string $model) {
    $record = $model::factory()->for($this->org)->create(['custom_field_values' => []]);
    $field = $model === Contact::class
        ? $this->region
        : CompanyCustomField::factory()->for($this->org)->create(['type' => 'text', 'unique' => false, 'required' => false]);
    $this->actingAs($this->vera);

    ($this->mount)(Livewire::test($page)->set('selectedTableRecords', [(string) $record->id]))
        ->assertActionNotMounted()
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->call('callMountedAction');

    expect($record->fresh()->custom_field_values)->toBe([])
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'contacts' => [ListContacts::class, Contact::class],
    'companies' => [ListCompanies::class, Company::class],
]);

test('a member demoted to viewer while the window is open changes nothing', function () {
    $page = ($this->ready)()->assertTableBulkActionMounted('setCustomField');

    $this->org->members()->updateExistingPivot($this->bob->id, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($this->bob->fresh());

    $page->call('callMountedAction');

    expect(($this->stored)())->toBe([])
        ->and(sentFilamentNotifications()->filter(fn ($notification): bool => $notification->getStatus() === 'success'))->toBeEmpty();
});

test('forged contact ids of another organization are ignored', function () {
    $spy = Contact::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy', 'custom_field_values' => []]);

    $page = Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id, (string) $spy->id]);
    ($this->choose)(($this->mount)($page), $this->region, 'north')->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Set Region on 1 contact')
        ->and($notification->getBody())->toBeNull()
        ->and(DB::table('contacts')->where('id', $spy->id)->value('custom_field_values'))->toBeIn(['[]', '{}'])
        ->and(($this->stored)())->toBe([$this->region->key => 'north']);
});

test('forged company ids of another organization are ignored', function () {
    $field = CompanyCustomField::factory()->for($this->org)->create(['name' => 'Tier', 'type' => 'text', 'unique' => false, 'required' => false]);
    $acme = Company::factory()->for($this->org)->create(['name' => 'Acme', 'custom_field_values' => []]);
    $spy = Company::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy Corp', 'custom_field_values' => []]);

    $page = Livewire::test(ListCompanies::class)->set('selectedTableRecords', [(string) $acme->id, (string) $spy->id]);
    ($this->mount)($page)
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->set("mountedActions.0.data.values.{$field->key}", 'gold')
        ->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Set Tier on 1 company')
        ->and($notification->getBody())->toBeNull()
        ->and(Company::withoutGlobalScopes()->findOrFail($spy->id)->custom_field_values)->toBe([])
        ->and($acme->fresh()->custom_field_values)->toBe([$field->key => 'gold']);
});

test('junk record keys in the selection are ignored, never a 500', function () {
    config(['app.debug' => true]);
    $page = Livewire::test(ListContacts::class)
        ->set('selectedTableRecords', ['abc', '99999999999999999999', '-1', "{$this->ada->id} OR 1=1", (string) $this->ada->id]);

    ($this->choose)(($this->mount)($page), $this->region, 'north')->call('callMountedAction')->assertOk();

    expect(($this->stored)())->toBe([$this->region->key => 'north'])
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Set Region on 1 contact');
});

test('a field that can\'t be set is refused', function (string $case, string $message) {
    $page = ($this->ready)()->set('mountedActions.0.data.replace_existing', true);

    $fieldId = match ($case) {
        'null' => null,
        'unique' => $this->code->id,
        'another organization' => $this->spyField->id,
        'unknown id' => 999999999,
        'deleted while the window was open' => $this->region->id,
    };

    if ($case === 'deleted while the window was open') {
        $this->region->delete();
    } else {
        $page->set('mountedActions.0.data.custom_field_id', $fieldId);
    }

    $forged = match ($case) {
        'unique' => $this->code->key,
        'another organization' => $this->spyField->key,
        default => null,
    };

    if ($forged !== null) {
        $page->set('mountedActions.0.data.values', [$forged => 'HACK']);
    }

    $page->call('callMountedAction');

    expect($page->errors()->get('mountedActions.0.data.custom_field_id'))->toContain($message)
        ->and(($this->stored)())->toBe([])
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    ['null', 'Choose a field.'],
    ['unique', 'This field is no longer available. Choose again.'],
    ['another organization', 'This field is no longer available. Choose again.'],
    ['unknown id', 'This field is no longer available. Choose again.'],
    ['deleted while the window was open', 'This field is no longer available. Choose again.'],
]);

test('a malformed field id is a field error, never a 500', function (mixed $value) {
    config(['app.debug' => true]);
    $page = ($this->ready)();

    $page->set('mountedActions.0.data.custom_field_id', $value)->call('callMountedAction')->assertOk();

    expect($page->errors()->get('mountedActions.0.data.custom_field_id'))->not->toBeEmpty()
        ->and(($this->stored)())->toBe([])
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'a word' => ['abc'],
    'a negative number' => ['-1'],
    'a huge number' => ['99999999999999999999'],
    'an injection' => ['1 OR 1=1'],
    'a list' => [['x']],
]);

test('a forged field id is written to the security log', function () {
    $log = fakeSecurityLog();

    ($this->ready)()->set('mountedActions.0.data.custom_field_id', 'abc')->call('callMountedAction');

    $lines = array_values(array_filter(securityLogEntries($log), fn (array $entry): bool => $entry['event'] === 'request.forged_value'));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('record_key')
        ->and(($this->stored)())->toBe([]);
});

test('a wrong value is refused like on the form and the stored value stays', function (string $type, mixed $sent, string $error, string $suffix = '') {
    config(['app.debug' => true]);
    $stored = match ($type) {
        'multiselect' => ['seo'],
        'boolean' => true,
        'number' => 7,
        'select' => 'seo',
        default => 'keep',
    };
    $field = CustomField::factory()->for($this->org)->create([
        'name' => 'F', 'type' => $type, 'unique' => false, 'required' => false,
        'options' => in_array($type, ['select', 'multiselect'], true) ? [['label' => 'SEO', 'value' => 'seo'], ['label' => 'Ads', 'value' => 'ads']] : null,
    ]);
    $this->ada->update(['custom_field_values' => [$field->key => $stored]]);
    $page = ($this->mount)(($this->adaPage)())
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->set('mountedActions.0.data.replace_existing', true)
        ->set("mountedActions.0.data.values.{$field->key}", $sent);

    $page->call('callMountedAction')->assertOk();

    expect($page->errors()->get("mountedActions.0.data.values.{$field->key}{$suffix}"))->toContain($error)
        ->and(($this->stored)())->toBe([$field->key => $stored])
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'too long a text' => ['text', str_repeat('a', 256), 'The F field must not be greater than 255 characters.'],
    'a list for a text' => ['text', ['x'], 'The F field must be a single value.'],
    'only spaces' => ['text', '   ', 'The F field is required.'],
    'an empty text' => ['text', '', 'The F field is required.'],
    'null' => ['text', null, 'The F field is required.'],
    'a bad email' => ['email', 'zz', 'The F field must be a valid email address.'],
    'a bad url' => ['url', 'zz', 'The F field must be a valid URL.'],
    'not a number' => ['number', 'abc', 'The F field must be a number.'],
    'an empty number' => ['number', '', 'The F field is required.'],
    'the year zero' => ['date', '0000-01-01', 'The F field must be a valid date.'],
    'an empty date' => ['date', '', 'The F field is required.'],
    'no such option' => ['select', 'nope', 'The selected F is invalid.'],
    'an empty option' => ['select', '', 'The F field is required.'],
    'an empty list' => ['multiselect', [], 'The F field is required.'],
    'no such choice' => ['multiselect', ['nope'], 'The selected F is invalid.', '.0'],
    'neither yes nor no' => ['boolean', 'x', 'The selected F is invalid.'],
    'no answer' => ['boolean', null, 'The F field is required.'],
    'a negative amount' => ['money', '-1', 'Enter an amount of 0 or more with at most 2 decimals.'],
    'too many decimals' => ['money', '1.234', 'Enter an amount of 0 or more with at most 2 decimals.'],
    'an empty amount' => ['money', '', 'The F field is required.'],
]);

/*
 * Values the window's own rules let through or can't read: whatever answers them, nothing may be stored and nothing may
 * crash.
 */
test('a value of a forged shape writes nothing and is never a 500', function (string $type, mixed $sent) {
    config(['app.debug' => true]);
    $field = CustomField::factory()->for($this->org)->create([
        'name' => 'F', 'type' => $type, 'unique' => false, 'required' => false,
        'options' => in_array($type, ['select', 'multiselect'], true) ? [['label' => 'SEO', 'value' => 'seo']] : null,
    ]);
    $page = ($this->mount)(($this->adaPage)())->set('mountedActions.0.data.custom_field_id', $field->id);

    $page->set("mountedActions.0.data.values.{$field->key}", $sent)->call('callMountedAction')->assertOk();

    expect(($this->stored)())->toBe([])
        ->and(sentFilamentNotifications()->filter(fn ($notification): bool => $notification->getStatus() === 'success'))->toBeEmpty();
})->with([
    'a list holding an empty text' => ['multiselect', ['']],
    'a list holding null' => ['multiselect', [null]],
    'a list in a list' => ['multiselect', [['seo']]],
    'a text for a list' => ['multiselect', 'seo'],
    'a list for an option' => ['select', ['seo']],
    'a list for a number' => ['number', ['1']],
    'a number too large to hold' => ['number', '1e999'],
    'a list for a date' => ['date', ['2026-05-01']],
    'a list for an amount' => ['money', ['1']],
    'an amount too large to hold' => ['money', '1e999'],
    'a list for yes or no' => ['boolean', ['1']],
    'a map for a text' => ['textarea', ['a' => 'b']],
]);

test('a forged parent state is a validation error, never a 500, and stores nothing', function (mixed $values) {
    config(['app.debug' => true]);
    $page = ($this->ready)();

    $page->set('mountedActions.0.data.values', $values)->call('callMountedAction')->assertOk();

    expect($page->errors()->get("mountedActions.0.data.values.{$this->region->key}"))->toContain('The Region field is required.')
        ->and(($this->stored)())->toBe([])
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'a text' => ['abc'],
    'null' => [null],
    'another key' => [['cf_other' => 'z']],
]);

test('forged paths above and below the window fields write nothing and are never a 500', function (string $path, mixed $value) {
    config(['app.debug' => true]);
    $this->ada->update(['custom_field_values' => [$this->region->key => 'south']]);
    $page = ($this->ready)()->set('mountedActions.0.data.replace_existing', true);

    $page->set(str_replace('{key}', $this->region->key, $path), $value);
    $status = fn (): int => Closure::bind(fn (): int => $this->lastState->getResponse()->getStatusCode(), $page, Testable::class)();

    if ($status() === 200) {
        $page->call('callMountedAction');
    }

    expect($status())->toBeIn([200, 419])
        ->and(($this->stored)())->toBe([$this->region->key => 'south'])
        ->and(sentFilamentNotifications()->filter(fn ($notification): bool => $notification->getStatus() === 'success'))->toBeEmpty();
})->with([
    'the whole data as a text' => ['mountedActions.0.data', 'abc'],
    'the whole data as null' => ['mountedActions.0.data', null],
    'below the value' => ['mountedActions.0.data.values.{key}.x', 'north'],
    'below the field id' => ['mountedActions.0.data.custom_field_id.x', '1'],
    'below the toggle' => ['mountedActions.0.data.replace_existing.x', '1'],
]);

test('a forged toggle is a field error and nothing is replaced', function (mixed $toggle) {
    config(['app.debug' => true]);
    $this->ada->update(['custom_field_values' => [$this->region->key => 'south']]);
    $page = ($this->ready)();

    $page->set('mountedActions.0.data.replace_existing', $toggle)->call('callMountedAction')->assertOk();

    expect(($this->stored)())->toBe([$this->region->key => 'south'])
        ->and($page->errors()->get('mountedActions.0.data.replace_existing'))->not->toBeEmpty()
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'a list' => [['x']],
    'a word' => ['abc'],
]);

test('a toggle that was not switched on replaces nothing', function (Closure $forge) {
    config(['app.debug' => true]);
    $this->ada->update(['custom_field_values' => [$this->region->key => 'south']]);
    $page = ($this->ready)()->set('mountedActions.0.data.replace_existing', true);

    $forge($page, $this->region);

    expect($page->get('mountedActions.0.data.replace_existing'))->not->toBeTrue();

    $page->call('callMountedAction')->assertOk()->assertHasNoFormErrors();

    $notification = sentFilamentNotifications()->sole();

    expect(($this->stored)())->toBe([$this->region->key => 'south'])
        ->and($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getBody())->toBe('1 contact kept another value.');
})->with([
    'missing from the whole data' => [fn (Testable $page, CustomField $region): Testable => $page
        ->set('mountedActions.0.data', ['custom_field_id' => $region->id, 'values' => [$region->key => 'north']])],
    'null' => [fn (Testable $page): Testable => $page->set('mountedActions.0.data.replace_existing', null)],
    'an empty text' => [fn (Testable $page): Testable => $page->set('mountedActions.0.data.replace_existing', '')],
    'the text zero' => [fn (Testable $page): Testable => $page->set('mountedActions.0.data.replace_existing', '0')],
]);

test('a value forged under another key is ignored', function () {
    ($this->ready)()
        ->set("mountedActions.0.data.values.{$this->code->key}", 'HACK')
        ->set("mountedActions.0.data.values.{$this->spyField->key}", 'HACK')
        ->call('callMountedAction');

    expect(($this->stored)())->toBe([$this->region->key => 'north']);
});

test('a second submit of the same window writes nothing more', function () {
    $page = ($this->ready)()->call('callMountedAction');
    sentFilamentNotifications();
    $updatedAt = $this->ada->fresh()->updated_at->toDateTimeString();
    $this->travel(1)->hours();

    $page->call('callMountedAction');

    expect($this->ada->fresh()->updated_at->toDateTimeString())->toBe($updatedAt)
        ->and(sentFilamentNotificationData())->toBe([]);
});

test('a selection above the cap is refused as a whole, without loading the records', function (string $pageClass, string $model, string $nouns) {
    $field = $model === Contact::class
        ? $this->region
        : CompanyCustomField::factory()->for($this->org)->create(['type' => 'text', 'unique' => false, 'required' => false]);
    $model::factory()->for($this->org)->count($model === Contact::class ? 200 : 201)->create(['custom_field_values' => []]);

    $page = Livewire::test($pageClass)->set('isTrackingDeselectedTableRecords', true);
    ($this->mount)($page)
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->set("mountedActions.0.data.values.{$field->key}", 'north');

    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.$model, function () use (&$retrieved): void {
        $retrieved++;
    });

    $page->call('callMountedAction')->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe("Too many {$nouns} selected")
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe("Select at most 200 {$nouns} at a time. You selected 201. Nothing was changed.")
        ->and($retrieved)->toBeLessThan(201)
        ->and($model::query()->whereRaw('jsonb_exists(custom_field_values, ?)', [$field->key])->count())->toBe(0);
})->with([
    'contacts' => [ListContacts::class, Contact::class, 'contacts'],
    'companies' => [ListCompanies::class, Company::class, 'companies'],
]);

test('exactly 200 contacts are written', function () {
    Contact::factory()->for($this->org)->count(199)->create(['custom_field_values' => []]);

    $page = Livewire::test(ListContacts::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->choose)(($this->mount)($page), $this->region, 'north')->call('callMountedAction');

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('Set Region on 200 contacts')
        ->and(Contact::query()->whereCustomFieldValue($this->region->key, 'north')->count())->toBe(200);
});

test('a value a colleague saved in another field just before stays', function () {
    $page = ($this->ready)();
    ($this->competingChange)(fn () => DB::table('contacts')->where('id', $this->ada->id)->update([
        'custom_field_values' => json_encode([$this->code->key => 'B-2']),
    ]));

    $page->call('callMountedAction');

    expect(($this->stored)())->toEqual([$this->code->key => 'B-2', $this->region->key => 'north']);
});

test('a value a colleague gave the field just before is kept', function () {
    $page = ($this->ready)();
    ($this->competingChange)(fn () => DB::table('contacts')->where('id', $this->ada->id)->update([
        'custom_field_values' => json_encode([$this->region->key => 'south']),
    ]));

    $page->call('callMountedAction');

    expect(($this->stored)())->toBe([$this->region->key => 'south'])
        ->and(sentFilamentNotifications()->sole()->getBody())->toBe('1 contact kept another value.');
});

test('a contact that changes between the load and the write is not written', function (string $column) {
    $ben = Contact::factory()->for($this->org)->create(['name' => 'Ben', 'custom_field_values' => []]);
    $page = Livewire::test(ListContacts::class)->set('selectedTableRecords', [(string) $this->ada->id, (string) $ben->id]);
    ($this->choose)(($this->mount)($page), $this->region, 'north');
    ($this->competingChange)(fn () => DB::table('contacts')->where('id', $this->ada->id)->update([
        $column => $column === 'merged_into_id' ? $ben->id : now(),
    ]));

    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Set Region on 1 contact')
        ->and($notification->getBody())->toBe('1 contact was left unchanged: it is deleted, merged or erased.')
        ->and(($this->stored)())->toBe([])
        ->and($ben->fresh()->custom_field_values)->toBe([$this->region->key => 'north']);
})->with([
    'erased' => ['erased_at'],
    'merged' => ['merged_into_id'],
    'deleted' => ['deleted_at'],
]);

test('a field that changes between the validation and the write writes nothing', function (array $change) {
    $page = ($this->ready)();
    ($this->competingChange)(fn () => DB::table('custom_fields')->where('id', $this->region->id)->update($change));

    $page->call('callMountedAction')->assertHasNoFormErrors();

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('This field was changed or deleted in the meantime. Nothing was changed.')
        ->and(($this->stored)())->toBe([]);
})->with([
    'deleted' => [['deleted_at' => '2026-01-01 00:00:00']],
    'made unique' => [['unique' => true]],
    'the chosen option removed' => [['options' => '[{"label":"South","value":"south"}]']],
]);

test('the locks are taken, the field definition first', function () {
    $page = ($this->ready)();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $page->call('callMountedAction');

    $definition = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "custom_fields"') && str_ends_with($sql, 'for share'));
    $records = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "contacts"') && str_ends_with($sql, 'order by "id" asc for no key update'));

    expect($definition)->toBeInt()
        ->and($records)->toBeInt()
        ->and($definition)->toBeLessThan($records);
});

test('a field name with markup shows as typed in the notification', function () {
    $this->region->update(['name' => '<a href=https://evil.test>Region</a>']);

    ($this->ready)()->call('callMountedAction');

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('Set &lt;a href=https://evil.test&gt;Region&lt;/a&gt; on 1 contact');
});

test('a member can\'t copy a too long text to the selected records', function (string $pageClass, string $model, string $fieldModel) {
    config(['app.debug' => true]);
    $field = $fieldModel::factory()->for($this->org)->create(['name' => 'Background', 'type' => 'textarea', 'unique' => false, 'required' => false]);
    $stored = str_repeat('a', 12000);
    $empty = $model::factory()->for($this->org)->create(['custom_field_values' => []]);
    $filled = $model::factory()->for($this->org)->create(['custom_field_values' => [$field->key => $stored]]);
    $page = ($this->mount)(Livewire::test($pageClass)->set('selectedTableRecords', [(string) $filled->id, (string) $empty->id]))
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->set('mountedActions.0.data.replace_existing', true);

    foreach ([str_repeat('é', 10001), $stored] as $sent) {
        $page->set("mountedActions.0.data.values.{$field->key}", $sent)->call('callMountedAction')->assertOk();

        expect($page->errors()->get("mountedActions.0.data.values.{$field->key}"))->toBe(['The Background field must not be greater than 10,000 characters.'])
            ->and($empty->fresh()->custom_field_values)->toBe([])
            ->and($filled->fresh()->custom_field_values)->toBe([$field->key => $stored])
            ->and(sentFilamentNotificationData())->toBe([]);
    }

    $page->set("mountedActions.0.data.values.{$field->key}", str_repeat('é', 10000))->call('callMountedAction')->assertHasNoErrors();

    expect($empty->fresh()->custom_field_values)->toBe([$field->key => str_repeat('é', 10000)])
        ->and($filled->fresh()->custom_field_values)->toBe([$field->key => str_repeat('é', 10000)]);
})->with([
    'contacts' => [ListContacts::class, Contact::class, CustomField::class],
    'companies' => [ListCompanies::class, Company::class, CompanyCustomField::class],
]);

test('a member can\'t copy a value in a refused format to the selected records', function (string $pageClass, string $model, string $fieldModel, string $type, string $stored, string $message) {
    config(['app.debug' => true]);
    $field = $fieldModel::factory()->for($this->org)->create(['name' => 'Thing', 'type' => $type, 'unique' => false, 'required' => false]);
    $filled = $model::factory()->for($this->org)->create(['custom_field_values' => [$field->key => $stored]]);
    $empty = $model::factory()->for($this->org)->create(['custom_field_values' => []]);

    $page = ($this->mount)(Livewire::test($pageClass)->set('selectedTableRecords', [(string) $filled->id, (string) $empty->id]))
        ->set('mountedActions.0.data.custom_field_id', $field->id)
        ->set('mountedActions.0.data.replace_existing', true)
        ->set("mountedActions.0.data.values.{$field->key}", $stored)
        ->call('callMountedAction')
        ->assertOk();

    expect($page->errors()->getMessages())->toBe(["mountedActions.0.data.values.{$field->key}" => [$message]])
        ->and($empty->fresh()->custom_field_values)->toBe([])
        ->and($filled->fresh()->custom_field_values)->toBe([$field->key => $stored])
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'contacts' => [ListContacts::class, Contact::class, CustomField::class],
    'companies' => [ListCompanies::class, Company::class, CompanyCustomField::class],
])->with([
    'phone' => ['phone', '+33612+44', 'The Thing field format is invalid.'],
    'URL' => ['url', 'foo://bar', 'The Thing field must be a valid URL.'],
]);
