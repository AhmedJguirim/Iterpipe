<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Jobs\ResyncContactSegments;
use App\Jobs\SyncSegmentMembership;
use App\Models\Company;
use App\Models\CompanyCustomField;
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

    $this->field = fn (string $name, string $type, array $options = [], array $attributes = []): CompanyCustomField => CompanyCustomField::factory()
        ->for($this->org)
        ->create([
            'name' => $name,
            'type' => $type,
            'options' => $options === [] ? null : collect($options)->map(fn (string $label, string|int $value): array => ['label' => $label, 'value' => (string) $value])->values()->all(),
            'unique' => false,
            'required' => false,
            ...$attributes,
        ]);

    $this->company = fn (string $name, array $values = []): Company => Company::factory()
        ->for($this->org)
        ->create(['name' => $name, 'custom_field_values' => $values]);

    $this->open = fn (array $companies, ?Testable $page = null): Testable => ($page ?? Livewire::test(ListCompanies::class))
        ->set('selectedTableRecords', array_map(fn (Company $company): string => (string) $company->id, $companies))
        ->call('mountAction', 'setCustomField', [], ['table' => true, 'bulk' => true]);

    $this->run = function (array $companies, CompanyCustomField $field, mixed $value, bool $replace = false, ?Testable $page = null): Testable {
        $page = ($this->open)($companies, $page)
            ->set('mountedActions.0.data.custom_field_id', $field->id)
            ->set("mountedActions.0.data.values.{$field->key}", $value);

        if ($replace) {
            $page->set('mountedActions.0.data.replace_existing', true);
        }

        return $page->call('callMountedAction');
    };
});

afterEach(function () {
    Filament::setTenant(null);
});

function setCompanyFieldStoredJson(Company $company, string $key): ?string
{
    return DB::table('companies')->where('id', $company->id)->selectRaw('(custom_field_values -> ?)::text as stored', [$key])->value('stored');
}

test('companies are filled, replaced and counted', function () {
    $services = ($this->field)('Services', 'multiselect', ['seo' => 'SEO', 'ads' => 'Ads'], ['required' => true]);
    $acme = ($this->company)('Acme', [$services->key => ['seo']]);
    $globex = ($this->company)('Globex');

    ($this->run)([$acme, $globex], $services, ['ads'])->assertHasNoFormErrors()->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect($acme->fresh()->customFieldValue($services->key))->toBe(['seo'])
        ->and($globex->fresh()->customFieldValue($services->key))->toBe(['ads'])
        ->and($notification->getTitle())->toBe('Set Services on 1 company')
        ->and($notification->getBody())->toBe('1 company kept another value.');

    ($this->run)([$acme, $globex], $services, ['ads'], replace: true);

    $notification = sentFilamentNotifications()->sole();

    expect($acme->fresh()->customFieldValue($services->key))->toBe(['ads'])
        ->and($notification->getTitle())->toBe('Set Services on 1 company')
        ->and($notification->getBody())->toBe('1 company had another value, which was replaced. 1 company already had this value.');

    ($this->run)([$acme, $globex], $services, ['ads'], replace: true);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No company was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('2 companies already had this value.');
});

test('several companies take the plural, and the other values stay', function () {
    $tier = ($this->field)('Tier', 'text');
    $others = [
        'cf_deletedfield' => 'old',
        'cf_false' => false,
        'cf_zero' => 0,
        'cf_emptylist' => [],
        'cf_money' => '1250.50',
        '7' => 'numeric key',
    ];
    $acme = ($this->company)('Acme', $others);
    $globex = ($this->company)('Globex', $others);
    $without = fn (Company $company): string => DB::table('companies')->where('id', $company->id)->selectRaw('(custom_field_values - ?)::text as stored', [$tier->key])->value('stored');
    $before = $without($acme);

    expect(DB::table('companies')->whereIn('id', [$acme->id, $globex->id])->whereRaw("jsonb_exists(custom_field_values, '7')")->count())->toBe(2);

    ($this->run)([$acme, $globex], $tier, 'gold');

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('Set Tier on 2 companies')
        ->and($without($acme))->toBe($before)
        ->and($without($globex))->toBe($before)
        ->and($acme->fresh()->customFieldValue($tier->key))->toBe('gold');
});

test('every type is stored as the edit form stores it', function (string $type, mixed $typed, string $stored) {
    $options = match ($type) {
        'select' => ['north' => 'North', '0' => 'Zero'],
        'multiselect' => ['seo' => 'SEO', 'ads' => 'Ads'],
        default => [],
    };
    $field = ($this->field)('F', $type, $options);
    $edited = ($this->company)('Edited');
    $bulk = ($this->company)('Bulk');

    Livewire::test(EditCompany::class, ['record' => $edited->getRouteKey()])
        ->set('data.custom_field_picker', $field->key)
        ->set("data.custom_field_values.{$field->key}", $typed)
        ->call('save')
        ->assertHasNoFormErrors();
    sentFilamentNotifications();

    ($this->run)([$bulk], $field, $typed)->assertHasNoFormErrors();

    expect(setCompanyFieldStoredJson($bulk, $field->key))->toBe(setCompanyFieldStoredJson($edited, $field->key))
        ->and(setCompanyFieldStoredJson($bulk, $field->key))->toBe($stored)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Set F on 1 company');
})->with('set company field types');

dataset('set company field types', [
    'text' => ['text', 'hi', '"hi"'],
    'email' => ['email', 'a@b.co', '"a@b.co"'],
    'url' => ['url', 'https://a.co', '"https://a.co"'],
    'phone' => ['phone', '+331', '"+331"'],
    'number with a decimal' => ['number', '12.50', '12.5'],
    'textarea' => ['textarea', "a\nb", '"a\nb"'],
    'date' => ['date', '2026-05-01', '"2026-05-01"'],
    'select' => ['select', 'north', '"north"'],
    'multiselect' => ['multiselect', ['ads', 'seo'], '["ads", "seo"]'],
    'no' => ['boolean', '0', 'false'],
    'money' => ['money', '1250.5', '"1250.50"'],
]);

test('the window lists company fields, not contact fields, and no unique one', function () {
    $tier = ($this->field)('Tier', 'text');
    ($this->field)('Vat', 'text', [], ['unique' => true]);
    CustomField::factory()->for($this->org)->create(['name' => 'Contact region', 'type' => 'text', 'unique' => false]);
    $page = ($this->open)([($this->company)('Acme')]);
    $schema = $page->instance()->getSchema($page->instance()->getMountedActionSchemaName());

    expect($schema->getFlatFields(withHidden: true)['custom_field_id']->getOptions())->toBe([$tier->id => 'Tier'])
        ->and($schema->toHtml())->toContain(e("Fields with a unique value are not listed: several companies can't share one value."))
        ->toContain('Off: only companies without a value are filled. On: companies with another value lose it.');
    expect($page->instance()->getMountedAction()->getModalHeading())->toBe('Set a custom field on companies')
        ->and($page->instance()->getMountedAction()->getModalDescription())->toBe('The value is written to the selected companies. Their other fields stay as they are. There is no undo.');
});

test('a company that must not change is left alone', function (string $state) {
    $tier = ($this->field)('Tier', 'text');
    $acme = ($this->company)('Acme');
    $zed = ($this->company)('Zed');

    match ($state) {
        'deleted' => $zed->delete(),
        'merged' => $zed->forceFill(['merged_into_id' => $acme->id])->save(),
    };

    ($this->run)([$acme, $zed], $tier, 'gold', replace: true, page: Livewire::test(ListCompanies::class)->set('tableFilters.trashed.value', true));

    $notification = sentFilamentNotifications()->sole();

    expect($acme->fresh()->customFieldValue($tier->key))->toBe('gold')
        ->and(Company::withTrashed()->findOrFail($zed->id)->custom_field_values)->toBe([])
        ->and($notification->getTitle())->toBe('Set Tier on 1 company')
        ->and($notification->getBody())->toBe('1 company was left unchanged: it is deleted or merged.');
})->with(['deleted', 'merged']);

test('companies gone from the list are said to be gone', function () {
    $tier = ($this->field)('Tier', 'text');
    $acme = ($this->company)('Acme');
    $page = ($this->open)([$acme])
        ->set('mountedActions.0.data.custom_field_id', $tier->id)
        ->set("mountedActions.0.data.values.{$tier->key}", 'gold');
    $acme->delete();

    $page->call('callMountedAction');

    expect(sentFilamentNotifications()->sole()->getBody())->toBe('The selected companies are no longer in this list.');
});

test('no segment job is queued for a company field', function () {
    $tier = ($this->field)('Tier', 'text');
    $acme = ($this->company)('Acme');
    Segment::factory()->for($this->org)->published()->create();
    Queue::fake();

    ($this->run)([$acme], $tier, 'gold');

    Queue::assertNotPushed(SyncSegmentMembership::class);
    Queue::assertNotPushed(ResyncContactSegments::class);
});

test('who sees the action', function (OrganizationRole $role, bool $visible) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);

    $page = Livewire::test(ListCompanies::class);

    $visible ? $page->assertTableBulkActionVisible('setCustomField') : $page->assertTableBulkActionHidden('setCustomField');
})->with([
    [OrganizationRole::Owner, true],
    [OrganizationRole::Admin, true],
    [OrganizationRole::Member, true],
    [OrganizationRole::Viewer, false],
]);
