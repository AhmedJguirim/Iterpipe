<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\User;
use App\Support\TextLengthLimit;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The contact and company forms share the same custom field values handler,
 * so every behaviour below is asserted against both forms.
 */
function customFieldValuesOwner(string $owner, Organization $organization): object
{
    return match ($owner) {
        'contact' => new class($organization)
        {
            public string $createPage = CreateContact::class;

            public string $editPage = EditContact::class;

            public string $table = 'contacts';

            public function __construct(public Organization $organization) {}

            /** @param  array<string, mixed>  $values */
            public function storedRow(array $values): array
            {
                return storedRowOf(Contact::factory()->make(['organization_id' => $this->organization->id, 'custom_field_values' => $values]));
            }

            public function field(array $attributes = []): CustomField
            {
                return CustomField::factory()->create([
                    'organization_id' => $this->organization->id,
                    'type' => 'text',
                    'unique' => false,
                    ...$attributes,
                ]);
            }

            public function record(array $values = [], ?Organization $organization = null): Contact
            {
                return Contact::factory()->create([
                    'organization_id' => ($organization ?? $this->organization)->id,
                    'custom_field_values' => $values,
                ]);
            }

            public function formData(): array
            {
                return ['name' => 'Jane Doe', 'email' => fake()->unique()->safeEmail()];
            }

            public function latestRecord(): Contact
            {
                return Contact::query()->latest('id')->firstOrFail();
            }
        },
        'company' => new class($organization)
        {
            public string $createPage = CreateCompany::class;

            public string $editPage = EditCompany::class;

            public string $table = 'companies';

            public CompanyType $companyType;

            public function __construct(public Organization $organization)
            {
                $this->companyType = CompanyType::factory()->create(['organization_id' => $organization->id]);
            }

            public function field(array $attributes = []): CompanyCustomField
            {
                return CompanyCustomField::factory()->create([
                    'organization_id' => $this->organization->id,
                    'type' => 'text',
                    'unique' => false,
                    ...$attributes,
                ]);
            }

            public function record(array $values = [], ?Organization $organization = null): Company
            {
                $organization ??= $this->organization;

                return Company::factory()->create([
                    'organization_id' => $organization->id,
                    'company_type_id' => $organization->is($this->organization)
                        ? $this->companyType->id
                        : CompanyType::factory()->create(['organization_id' => $organization->id])->id,
                    'custom_field_values' => $values,
                ]);
            }

            public function formData(): array
            {
                return ['name' => 'Acme Corp', 'company_type_id' => $this->companyType->id];
            }

            /** @param  array<string, mixed>  $values */
            public function storedRow(array $values): array
            {
                return storedRowOf(Company::factory()->make([
                    'organization_id' => $this->organization->id,
                    'company_type_id' => $this->companyType->id,
                    'custom_field_values' => $values,
                ]));
            }

            public function latestRecord(): Company
            {
                return Company::query()->latest('id')->firstOrFail();
            }
        },
    };
}

/** @param  array<string, mixed>  $values */
function customFieldValuesFormState(array $values): array
{
    return collect($values)->mapWithKeys(fn (mixed $value, string $key): array => ["custom_field_values.{$key}" => $value])->all();
}

/** @param  array<int, string>  $keys */
function addCustomFieldsToForm(Testable $page, array $keys): Testable
{
    foreach ($keys as $key) {
        $page->set('data.custom_field_picker', $key);
    }

    return $page;
}

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

dataset('owners', ['contact', 'company']);

test('renders a matching input for every custom field type', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);

    $expectedComponents = [
        'text' => TextInput::class,
        'email' => TextInput::class,
        'url' => TextInput::class,
        'phone' => TextInput::class,
        'number' => TextInput::class,
        'textarea' => Textarea::class,
        'date' => DatePicker::class,
        'select' => Select::class,
        'multiselect' => Select::class,
        'boolean' => ToggleButtons::class,
        'money' => TextInput::class,
    ];

    $fields = collect($expectedComponents)->map(fn (string $component, string $type) => $owner->field([
        'name' => "My {$type} field",
        'type' => $type,
        'options' => in_array($type, ['select', 'multiselect']) ? [['label' => 'One', 'value' => 'one']] : null,
    ]));

    $page = addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), $fields->pluck('key')->all())
        ->fillForm($owner->formData());

    foreach ($fields as $type => $field) {
        $page->assertFormFieldExists(
            "custom_field_values.{$field->key}",
            fn (Field $component): bool => $component instanceof $expectedComponents[$type]
                && $component->getLabel() === "My {$type} field",
        );
    }
})->with('owners');

test('hides the custom fields section when there are no custom fields', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);

    Livewire::test($owner->createPage)
        ->fillForm($owner->formData())
        ->assertDontSee('Additional Information');
})->with('owners');

test('stores values under the immutable field key on create', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $industry = $owner->field(['name' => 'Industry']);
    $skills = $owner->field([
        'name' => 'Skills',
        'type' => 'multiselect',
        'options' => [['label' => 'PHP', 'value' => 'php'], ['label' => 'Go', 'value' => 'go']],
    ]);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$industry->key, $skills->key])
        ->fillForm([
            ...$owner->formData(),
            ...customFieldValuesFormState([$industry->key => 'Software', $skills->key => ['php', 'go']]),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toEqual([$industry->key => 'Software', $skills->key => ['php', 'go']]);
})->with('owners');

test('fills the edit form with the stored values', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $record = $owner->record([$field->key => 'Software']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormSet(customFieldValuesFormState([$field->key => 'Software']));
})->with('owners');

test('updates values on edit and keeps stored values of fields not in the form', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $record = $owner->record([$field->key => 'Software', 'legacy_field' => 'kept']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => 'Finance']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toEqual([$field->key => 'Finance', 'legacy_field' => 'kept']);
})->with('owners');

test('edit form only renders fields holding a value', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $used = $owner->field(['name' => 'Industry']);
    $unused = $owner->field(['name' => 'Region']);
    $record = $owner->record([$used->key => 'Software']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormFieldExists("custom_field_values.{$used->key}")
        ->assertFormFieldDoesNotExist("custom_field_values.{$unused->key}");
})->with('owners');

test('the picker only offers fields that are not displayed yet', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $used = $owner->field(['name' => 'Industry']);
    $unused = $owner->field(['name' => 'Region']);
    $record = $owner->record([$used->key => 'Software']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormFieldExists('custom_field_picker', fn (Select $picker): bool => $picker->getOptions() === [$unused->key => 'Region']);
})->with('owners');

test('adding a field from the picker displays it empty', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $first = $owner->field(['name' => 'Industry', 'order' => 1]);
    $second = $owner->field(['name' => 'Region', 'order' => 2]);
    $record = $owner->record([$second->key => 'EMEA']);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);
    addCustomFieldsToForm($page, [$first->key]);

    $page->assertFormFieldExists("custom_field_values.{$first->key}")
        ->assertFormSet(['custom_field_picker' => null]);
})->with('owners');

test('a multiselect added from the picker starts as an empty array and saves its selection', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field([
        'name' => 'Skills',
        'type' => 'multiselect',
        'options' => [['label' => 'PHP', 'value' => 'php'], ['label' => 'Go', 'value' => 'go']],
    ]);
    $record = $owner->record();

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);
    addCustomFieldsToForm($page, [$field->key])
        ->assertSet("data.custom_field_values.{$field->key}", [])
        ->fillForm(customFieldValuesFormState([$field->key => ['php', 'go']]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toEqual([$field->key => ['php', 'go']]);
})->with('owners');

test('a field added but left empty is not stored', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $used = $owner->field(['name' => 'Industry']);
    $added = $owner->field(['name' => 'Region']);
    $record = $owner->record([$used->key => 'Software']);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);
    addCustomFieldsToForm($page, [$added->key])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toEqual([$used->key => 'Software']);
})->with('owners');

test('a field added and filled is stored under its key', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $used = $owner->field(['name' => 'Industry']);
    $added = $owner->field(['name' => 'Region']);
    $record = $owner->record([$used->key => 'Software']);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);
    addCustomFieldsToForm($page, [$added->key])
        ->fillForm(customFieldValuesFormState([$added->key => 'EMEA']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toEqual([$used->key => 'Software', $added->key => 'EMEA']);
})->with('owners');

test('removing a field deletes its value from the record', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $removed = $owner->field(['name' => 'Industry']);
    $kept = $owner->field(['name' => 'Region']);
    $record = $owner->record([$removed->key => 'Software', $kept->key => 'EMEA']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->callFormComponentAction("custom_field_values.{$removed->key}", "remove_{$removed->key}")
        ->assertFormSet(['active_custom_field_keys' => [$kept->key]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toEqual([$kept->key => 'EMEA']);
})->with('owners');

test('a removed field can be added back empty', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $record = $owner->record([$field->key => 'Software']);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->callFormComponentAction("custom_field_values.{$field->key}", "remove_{$field->key}");
    addCustomFieldsToForm($page, [$field->key])
        ->assertFormFieldExists("custom_field_values.{$field->key}")
        ->assertFormSet(customFieldValuesFormState([$field->key => null]));
})->with('owners');

test('clearing a displayed value removes the key', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $record = $owner->record([$field->key => 'Software']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => null]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([]);
})->with('owners');

test('renaming a field keeps its stored values attached', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $record = $owner->record([$field->key => 'Software']);

    $field->update(['name' => 'Business Sector']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormFieldExists("custom_field_values.{$field->key}", fn (Field $component): bool => $component->getLabel() === 'Business Sector')
        ->assertFormSet(customFieldValuesFormState([$field->key => 'Software']));
})->with('owners');

test('validates values against the field type', function (string $owner, string $type, mixed $invalidValue, string $errorPath) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field([
        'name' => 'Checked',
        'type' => $type,
        'options' => [['label' => 'One', 'value' => 'one']],
    ]);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $invalidValue])])
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}{$errorPath}"]);
})->with('owners')->with([
    'email' => ['email', 'not-an-email', ''],
    'url' => ['url', 'not a url', ''],
    'number' => ['number', 'abc', ''],
    'select' => ['select', 'unknown-option', ''],
    'multiselect' => ['multiselect', ['unknown-option'], '.0'],
]);

test('unique fields reject a value used by another record of the organization', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Reference', 'unique' => true]);
    $owner->record([$field->key => 'REF-001']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => 'REF-001'])])
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}"]);
})->with('owners');

test('unique fields compare numbers stored as numbers with submitted strings', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Employee Number', 'type' => 'number', 'unique' => true]);
    $owner->record([$field->key => 42]);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => '42'])])
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}"]);
})->with('owners');

test('unique fields accept the record keeping its own value', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Reference', 'unique' => true]);
    $record = $owner->record([$field->key => 'REF-001']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => 'REF-001']))
        ->call('save')
        ->assertHasNoFormErrors();
})->with('owners');

test('unique fields accept a value used in another organization', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Reference', 'unique' => true]);
    $owner->record([$field->key => 'REF-001'], Organization::factory()->create());

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => 'REF-001'])])
        ->call('create')
        ->assertHasNoFormErrors();
})->with('owners');

test('non unique fields accept duplicated values', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $owner->record([$field->key => 'Software']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => 'Software'])])
        ->call('create')
        ->assertHasNoFormErrors();
})->with('owners');

test('a unique value taken between the form check and the save is refused with a notification', function (string $owner, string $page) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Customer number', 'unique' => true]);
    $record = $owner->record([$field->key => 'C-1']);
    $notification = Notification::make()->danger()->title('Not saved')->body('The Customer number must be unique.');

    if ($page === 'create') {
        $livewire = addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
            ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => 'C-2'])]);
        insertCompetingRowAfterUniquenessCheck($owner->table, $owner->storedRow([$field->key => 'C-2']), 'C-2');
        $livewire->call('create');
    } else {
        $livewire = Livewire::test($owner->editPage, ['record' => $record->getKey()])
            ->fillForm(customFieldValuesFormState([$field->key => 'C-2']));
        insertCompetingRowAfterUniquenessCheck($owner->table, $owner->storedRow([$field->key => 'C-2']), 'C-2');
        $livewire->call('save');
    }

    $livewire->assertNotified($notification);

    expect(DB::table($owner->table)->whereRaw('custom_field_values->>? = ?', [$field->key, 'C-2'])->count())->toBe(1)
        ->and($record->fresh()->customFieldValue($field->key))->toBe('C-1');
})->with('owners')->with(['create', 'edit']);

test('an existing definition defaults to not required', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Region']);

    expect($field->fresh()->required)->toBeFalse();
})->with('owners');

test('the create form always shows a required field', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $required = $owner->field(['name' => 'Industry', 'required' => true]);
    $optional = $owner->field(['name' => 'Region']);

    Livewire::test($owner->createPage)
        ->assertFormFieldExists("custom_field_values.{$required->key}")
        ->assertFormFieldDoesNotExist("custom_field_values.{$optional->key}")
        ->assertFormFieldExists('custom_field_picker', fn (Select $picker): bool => $picker->getOptions() === [$optional->key => 'Region']);
})->with('owners');

test('a required field has no remove action while an optional one has', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $required = $owner->field(['name' => 'Industry', 'required' => true]);
    $optional = $owner->field(['name' => 'Region']);
    $record = $owner->record([$optional->key => 'EMEA']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormComponentActionDoesNotExist("custom_field_values.{$required->key}", "remove_{$required->key}")
        ->assertFormComponentActionExists("custom_field_values.{$optional->key}", "remove_{$optional->key}");
})->with('owners');

test('saving a required field without a value is refused', function (string $owner, string $type, mixed $empty) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field([
        'name' => 'Industry',
        'type' => $type,
        'required' => true,
        'options' => in_array($type, ['select', 'multiselect'], true) ? [['label' => 'One', 'value' => 'one']] : null,
    ]);
    $before = DB::table($owner->table)->count();

    Livewire::test($owner->createPage)
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $empty])])
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}" => 'required']);

    expect(DB::table($owner->table)->count())->toBe($before);
})->with('owners')->with([
    'text' => ['text', null],
    'number' => ['number', null],
    'date' => ['date', null],
    'select' => ['select', null],
    'multiselect' => ['multiselect', []],
    'blank text' => ['text', ''],
]);

test('saving a required field with a value stores it', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry', 'required' => true]);

    Livewire::test($owner->createPage)
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => 'Software'])])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toEqual([$field->key => 'Software']);
})->with('owners');

test('a required multiselect with a pick is saved', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Skills', 'type' => 'multiselect', 'required' => true, 'options' => [['label' => 'PHP', 'value' => 'php']]]);

    Livewire::test($owner->createPage)
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => ['php']])])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toEqual([$field->key => ['php']]);
})->with('owners');

test('editing an old record with an empty required field asks for it', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry']);
    $record = $owner->record([]);
    $field->update(['required' => true]);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormFieldExists("custom_field_values.{$field->key}")
        ->call('save')
        ->assertHasFormErrors(["custom_field_values.{$field->key}" => 'required']);

    expect($record->fresh()->custom_field_values)->toEqual([]);

    $page->fillForm(customFieldValuesFormState([$field->key => 'Software']))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toEqual([$field->key => 'Software']);
})->with('owners');

test('a soft-deleted required field is not enforced', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry', 'required' => true]);
    $field->delete();

    Livewire::test($owner->createPage)
        ->assertFormFieldDoesNotExist("custom_field_values.{$field->key}")
        ->fillForm($owner->formData())
        ->call('create')
        ->assertHasNoFormErrors();
})->with('owners');

test("another organization's required field is not enforced", function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $other = Organization::factory()->create();
    $foreign = CustomField::factory()->create(['organization_id' => $other->id, 'type' => 'text', 'required' => true]);
    $foreignCompany = CompanyCustomField::factory()->create(['organization_id' => $other->id, 'type' => 'text', 'required' => true]);

    Livewire::test($owner->createPage)
        ->assertFormFieldDoesNotExist("custom_field_values.{$foreign->key}")
        ->assertFormFieldDoesNotExist("custom_field_values.{$foreignCompany->key}")
        ->fillForm($owner->formData())
        ->call('create')
        ->assertHasNoFormErrors();
})->with('owners');

test('a member forging the displayed fields list still gets the required error', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Industry', 'required' => true]);
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($member);
    Filament::setTenant($this->org);
    $before = DB::table($owner->table)->count();

    Livewire::test($owner->createPage)
        ->set('data.active_custom_field_keys', [])
        ->fillForm($owner->formData())
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}" => 'required']);

    expect(DB::table($owner->table)->count())->toBe($before);
})->with('owners');

test('saving a yes/no answer stores a JSON boolean', function (string $owner, int $state, bool $stored) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Newsletter', 'type' => 'boolean']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $state])])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with([
    'yes' => [1, true],
    'no' => [0, false],
]);

test('a yes/no field added but not answered stays not set', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Newsletter', 'type' => 'boolean']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm($owner->formData())
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([]);
})->with('owners');

test('a required yes/no must be answered and no is an answer', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Newsletter', 'type' => 'boolean', 'required' => true]);
    $before = DB::table($owner->table)->count();

    $page = Livewire::test($owner->createPage)
        ->fillForm($owner->formData())
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}" => 'required']);

    expect(DB::table($owner->table)->count())->toBe($before);
    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The Newsletter field is required.']);

    $page->fillForm(customFieldValuesFormState([$field->key => 0]))
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([$field->key => false]);
})->with('owners');

test('the edit form shows a stored no and keeps it on save', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Newsletter', 'type' => 'boolean']);
    $record = $owner->record([$field->key => false]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormSet(customFieldValuesFormState([$field->key => 0]))
        ->call('save')
        ->assertHasNoFormErrors();

    $values = $record->fresh()->custom_field_values;

    expect($values)->toHaveKey($field->key)
        ->and($values[$field->key])->toBeFalse();
})->with('owners');

test('removing an optional yes/no answer makes it not set', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Newsletter', 'type' => 'boolean']);
    $record = $owner->record([$field->key => true]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->callFormComponentAction("custom_field_values.{$field->key}", "remove_{$field->key}")
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([]);
})->with('owners');

test('a forged yes/no answer is refused and nothing is written', function (string $owner, mixed $forged) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Newsletter', 'type' => 'boolean']);
    $before = DB::table($owner->table)->count();

    $page = addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $forged])])
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}" => 'in']);

    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The selected Newsletter is invalid.'])
        ->and(DB::table($owner->table)->count())->toBe($before);
})->with('owners')->with([
    'maybe' => ['maybe'],
    'two' => [2],
]);

test('the money input is prefixed with the currency of the organization', function (string $owner) {
    $this->org->update(['currency' => Currency::Tnd]);
    $owner = customFieldValuesOwner($owner, $this->org->fresh());
    $field = $owner->field(['name' => 'Budget', 'type' => 'money']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->assertFormFieldExists("custom_field_values.{$field->key}", fn (TextInput $component): bool => $component->getPrefixLabel() === 'TND');
})->with('owners');

test('saving an amount stores a 2-decimal string', function (string $owner, string $input, string $stored) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Budget', 'type' => 'money']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $input])])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with([
    'one decimal' => ['1250.5', '1250.50'],
    'two decimals' => ['1250.50', '1250.50'],
    'zero' => ['0', '0.00'],
    'the largest amount' => ['99999999.99', '99999999.99'],
]);

test('a money field added but left empty stays not set', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Budget', 'type' => 'money']);

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => ''])])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([]);
})->with('owners');

test('a required money amount must be given and 0 counts', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Budget', 'type' => 'money', 'required' => true]);
    $before = DB::table($owner->table)->count();

    $page = Livewire::test($owner->createPage)
        ->fillForm($owner->formData())
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}" => 'required']);

    expect(DB::table($owner->table)->count())->toBe($before)
        ->and($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The Budget field is required.']);

    $page->fillForm(customFieldValuesFormState([$field->key => '0']))
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([$field->key => '0.00']);
})->with('owners');

test('the edit form keeps a stored amount on save', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Budget', 'type' => 'money']);
    $record = $owner->record([$field->key => '1250.50']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([$field->key => '1250.50']);
})->with('owners');

test('a forged or wrong money amount is refused and nothing is written', function (string $owner, mixed $forged, string $message) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Budget', 'type' => 'money']);
    $before = DB::table($owner->table)->count();

    $page = addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $forged])])
        ->call('create');

    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe([$message])
        ->and(DB::table($owner->table)->count())->toBe($before);
})->with('owners')->with([
    'negative' => ['-0.01', 'Enter an amount of 0 or more with at most 2 decimals.'],
    'three decimals' => ['12.345', 'Enter an amount of 0 or more with at most 2 decimals.'],
    'text' => ['abc', 'Enter an amount of 0 or more with at most 2 decimals.'],
    'exponent' => ['1e3', 'Enter an amount of 0 or more with at most 2 decimals.'],
    'array' => [['12'], 'The Budget field must be a single value.'],
    'above the maximum' => ['100000000', "The amount can't be more than 99,999,999.99."],
]);

test('validation messages keep the field name as typed', function (string $owner, string $name, string $type, bool $required, mixed $value, string $suffix, string $message) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field([
        'name' => $name,
        'type' => $type,
        'required' => $required,
        'options' => in_array($type, ['select', 'multiselect'], true) ? [['label' => 'One', 'value' => 'one']] : null,
    ]);
    $before = DB::table($owner->table)->count();

    $page = Livewire::test($owner->createPage)->fillForm($owner->formData());

    if (! $required) {
        $page = addCustomFieldsToForm($page, [$field->key]);
    }

    $page->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $value])])
        ->call('create');

    expect($page->errors()->get("data.custom_field_values.{$field->key}{$suffix}"))->toBe([$message])
        ->and(DB::table($owner->table)->count())->toBe($before);
})->with('owners')->with([
    'required text' => ['Job Title', 'text', true, null, '', 'The Job Title field is required.'],
    'long text' => ['VAT Number', 'text', false, str_repeat('a', 256), '', 'The VAT Number field must not be greater than 255 characters.'],
    'bad number' => ['Seat Count', 'number', false, 'abc', '', 'The Seat Count field must be a number.'],
    'unknown select option' => ['Lead Source', 'select', false, 'unknown-option', '', 'The selected Lead Source is invalid.'],
    'unknown multiselect option' => ['Topics', 'multiselect', false, ['unknown-option'], '.0', 'The selected Topics is invalid.'],
]);

test('a field name with HTML is shown as text in the validation message', function () {
    $owner = customFieldValuesOwner('contact', $this->org);
    $field = $owner->field(['name' => '<b>VIP</b>', 'type' => 'text', 'required' => true]);
    $before = DB::table($owner->table)->count();

    $page = Livewire::test($owner->createPage)
        ->fillForm($owner->formData())
        ->call('create');

    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The <b>VIP</b> field is required.'])
        ->and(DB::table($owner->table)->count())->toBe($before);

    $page->assertSeeHtml('&lt;b&gt;VIP&lt;/b&gt; field is required.')
        ->assertDontSeeHtml('<b>VIP</b> field is required.');
});

function longStoredBackground(): string
{
    return "  line one\r\nline two\n".str_repeat('é', 12000)."  \r\n";
}

test('a long text of exactly 10,000 characters is accepted, counted in characters', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $long = str_repeat('é', 9999)."\n";

    addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $long])])
        ->call('create')
        ->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([$field->key => $long]);
})->with('owners');

test('a long text of 10,001 characters is refused and stays in the form', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $tooLong = str_repeat('é', 10001);
    $before = DB::table($owner->table)->count();

    $page = addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $tooLong])])
        ->call('create')
        ->assertSet("data.custom_field_values.{$field->key}", $tooLong);

    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The Background field must not be greater than 10,000 characters.'])
        ->and(DB::table($owner->table)->count())->toBe($before);
})->with('owners');

test('a long text has no maxlength attribute, so the browser cuts nothing', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $record = $owner->record([$field->key => 'x']);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormFieldExists("custom_field_values.{$field->key}", fn (Textarea $component): bool => $component->getMaxLength() === null);
})->with('owners');

test('a longer stored text left untouched stays byte for byte when the record is saved', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $stored = longStoredBackground();
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->name)->toBe('Renamed')
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners');

test('a longer stored text sent back with other line breaks or outer spaces counts as unchanged and keeps its bytes', function (string $owner, Closure $sent) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $stored = longStoredBackground();
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(['name' => 'Renamed', ...customFieldValuesFormState([$field->key => $sent($stored)])])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->name)->toBe('Renamed')
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with([
    'line feeds' => [fn (string $stored): string => str_replace("\r\n", "\n", $stored)],
    'carriage returns and line feeds' => [fn (string $stored): string => str_replace(["\r\n", "\n"], ["\n", "\r\n"], $stored)],
    'trimmed' => [fn (string $stored): string => trim($stored)],
]);

test('a longer stored text that is edited must fit the maximum', function (string $owner, string $sent) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $stored = str_repeat('a', 12000);
    $record = $owner->record([$field->key => $stored]);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => $sent]))
        ->call('save');

    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The Background field must not be greater than 10,000 characters.'])
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with([
    'one character more' => [str_repeat('a', 12000).'b'],
    'shorter but still too long' => [str_repeat('a', 11000)],
]);

test('a longer stored text can be shortened or cleared', function (string $owner, ?string $sent, array $expected) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $record = $owner->record([$field->key => str_repeat('a', 12000)]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => $sent]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect(array_values($record->fresh()->custom_field_values))->toBe($expected);
})->with('owners')->with([
    'shortened' => ['short', ['short']],
    'cleared' => [null, []],
]);

test('a longer text stored in one field can\'t be copied into another', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $background = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $history = $owner->field(['name' => 'History', 'type' => 'textarea']);
    $stored = str_repeat('a', 12000);
    $record = $owner->record([$background->key => $stored, $history->key => 'x']);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$history->key => $stored]))
        ->call('save')
        ->assertHasNoFormErrors(["custom_field_values.{$background->key}"]);

    expect($page->errors()->get("data.custom_field_values.{$history->key}"))->toBe(['The History field must not be greater than 10,000 characters.'])
        ->and($record->fresh()->custom_field_values)->toEqual([$background->key => $stored, $history->key => 'x']);
})->with('owners');

test('a text within the maximum is stored as sent, even when only line breaks or outer spaces changed', function (string $owner, string $stored, string $sent) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Background', 'type' => 'textarea']);
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => $sent]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([$field->key => $sent]);
})->with('owners')->with([
    'another line break' => ["a\r\nb", "a\nb"],
    'added outer spaces' => ['ab', "  ab \n"],
    'exactly 10,000 characters' => [str_repeat('a', 9998)."\r\n", ' '.str_repeat('a', 9998)."\n"],
]);

test('the long text limit leaves an edited value and the other field types alone', function () {
    $tooLong = str_repeat('a', 10001);
    $select = CustomField::factory()->make(['type' => 'select']);
    $max = TextLengthLimit::LONG_TEXT;

    expect(TextLengthLimit::keptValue($tooLong, $max, 'old'))->toBe($tooLong)
        ->and(TextLengthLimit::keptValue($tooLong, $max, null))->toBe($tooLong)
        ->and(TextLengthLimit::keptValue(['seo'], $max, ['ads']))->toBe(['seo'])
        ->and(TextLengthLimit::importError('Nickname', $tooLong, TextLengthLimit::forField($select)))->toBeNull();
});

test('the maximum of each custom field type', function (string $model, string $type, ?int $max) {
    expect(TextLengthLimit::forField($model::factory()->make(['type' => $type])))->toBe($max);
})->with(['contact field' => CustomField::class, 'company field' => CompanyCustomField::class])->with([
    'text' => ['text', 255],
    'url' => ['url', 255],
    'phone' => ['phone', 50],
    'textarea' => ['textarea', 10000],
    'email' => ['email', null],
    'number' => ['number', null],
    'date' => ['date', null],
    'select' => ['select', null],
    'multiselect' => ['multiselect', null],
    'boolean' => ['boolean', null],
    'money' => ['money', null],
]);

dataset('short custom field maximums', [
    'text' => ['text', str_repeat('é', 255)],
    'url' => ['url', 'https://example.com/'.str_repeat('a', 235)],
    'phone' => ['phone', str_repeat('1', 50)],
]);

test('a short value takes its exact maximum and refuses one more', function (string $owner, string $type, string $max) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Nickname', 'type' => $type]);
    $tooLong = $max.mb_substr($max, -1);
    $create = fn (string $value): Testable => addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $value])])
        ->call('create');

    $create($max)->assertHasNoFormErrors();

    expect($owner->latestRecord()->custom_field_values)->toBe([$field->key => $max]);

    $before = DB::table($owner->table)->count();
    $page = $create($tooLong)->assertSet("data.custom_field_values.{$field->key}", $tooLong);

    expect($page->errors()->getMessages())->toBe(["data.custom_field_values.{$field->key}" => ['The Nickname field must not be greater than '.mb_strlen($max).' characters.']])
        ->and(DB::table($owner->table)->count())->toBe($before);
})->with('owners')->with('short custom field maximums');

test('a short value has no maxlength attribute, so the browser cuts nothing', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $maxLengths = ['text' => null, 'url' => null, 'phone' => null, 'email' => 255];
    $fields = collect($maxLengths)->map(fn (?int $maxLength, string $type): CustomField|CompanyCustomField => $owner->field(['name' => ucfirst($type), 'type' => $type]));
    $record = $owner->record($fields->mapWithKeys(fn (CustomField|CompanyCustomField $field): array => [$field->key => 'x'])->all());
    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);

    foreach ($maxLengths as $type => $maxLength) {
        $page->assertFormFieldExists("custom_field_values.{$fields[$type]->key}", fn (TextInput $component): bool => $component->getMaxLength() === $maxLength);
    }
})->with('owners');

test('a longer stored short value left alone does not block the record', function (string $owner, string $type, string $max) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Nickname', 'type' => $type]);
    $stored = $max.mb_substr($max, -1);
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->name)->toBe('Renamed')
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with('short custom field maximums');

test('a longer stored short text sent back without its outer spaces keeps its bytes', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Nickname']);
    $stored = '  '.str_repeat('a', 300).' ';
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => str_repeat('a', 300)]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners');

test('a longer stored short text that is edited must fit the maximum', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Nickname']);
    $stored = str_repeat('a', 300);
    $record = $owner->record([$field->key => $stored]);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => str_repeat('a', 299)]))
        ->call('save');

    expect($page->errors()->get("data.custom_field_values.{$field->key}"))->toBe(['The Nickname field must not be greater than 255 characters.'])
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners');

test('a longer stored short text can be shortened or cleared', function (string $owner, ?string $sent, array $expected) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Nickname']);
    $record = $owner->record([$field->key => str_repeat('a', 300)]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => $sent]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect(array_values($record->fresh()->custom_field_values))->toBe($expected);
})->with('owners')->with([
    'shortened' => ['short', ['short']],
    'cleared' => [null, []],
]);

test('a short text within the maximum that only gains or loses a space is saved as sent', function (string $owner, string $stored, string $sent) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Nickname']);
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => $sent]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([$field->key => $sent]);
})->with('owners')->with([
    'gains a space' => ['ab', 'ab '],
    'loses a space' => [' ab', 'ab'],
    'gains a space up to the maximum' => [str_repeat('a', 254), str_repeat('a', 254).' '],
]);

function refusedFormatMessage(string $type, string $name = 'Thing'): string
{
    return $type === 'phone'
        ? "The {$name} field format is invalid."
        : "The {$name} field must be a valid URL.";
}

dataset('refused stored formats', [
    'phone' => ['phone', '+33612+44', '+33612+45', '+33612'],
    'phone with a space added' => ['phone', '+33612+44', '+33612+44 ', '+33612'],
    'mailto URL' => ['url', 'mailto:a@b.co', 'mailto:b@b.co', 'https://a.co'],
    'URL with a space added' => ['url', 'foo://bar', 'foo://bar ', 'https://a.co'],
    'script URL' => ['url', 'javascript://x/%0aalert(1)', 'javascript://x/%0aalert(2)', 'https://a.co'],
]);

test('a stored value in a refused format left alone does not block the record', function (string $owner, string $type, string $stored) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Thing', 'type' => $type]);
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->name)->toBe('Renamed')
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with('refused stored formats');

test('a stored value in a refused format that is edited must meet the format', function (string $owner, string $type, string $stored, string $edited, string $valid) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Thing', 'type' => $type]);
    $record = $owner->record([$field->key => $stored]);
    $errors = ["data.custom_field_values.{$field->key}" => [refusedFormatMessage($type)]];
    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);
    $save = fn (string $value): Testable => $page->fillForm(customFieldValuesFormState([$field->key => $value]))->call('save');

    expect($save($edited)->errors()->getMessages())->toBe($errors)
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);

    $save($stored)->assertHasNoFormErrors();
    $save($valid)->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([$field->key => $valid])
        ->and($save($stored)->errors()->getMessages())->toBe($errors)
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $valid]);
})->with('owners')->with('refused stored formats');

test('a stored value in a refused format can be cleared', function (string $owner, string $type, string $stored) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Thing', 'type' => $type]);
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(customFieldValuesFormState([$field->key => null]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->custom_field_values)->toBe([]);
})->with('owners')->with('refused stored formats');

test('the format exception belongs to one field of one record', function (string $owner, string $type, string $stored, string $edited, string $valid) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $thing = $owner->field(['name' => 'Thing', 'type' => $type]);
    $other = $owner->field(['name' => 'Other', 'type' => $type]);
    $record = $owner->record([$other->key => $stored, $thing->key => $valid]);
    $colleague = $owner->record([$thing->key => $stored]);
    $before = $record->fresh()->only(['name', 'custom_field_values']);
    $errors = ["data.custom_field_values.{$thing->key}" => [refusedFormatMessage($type)]];

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(['name' => 'Renamed', ...customFieldValuesFormState([$thing->key => $stored])])
        ->call('save');

    expect($page->errors()->getMessages())->toBe($errors)
        ->and($record->fresh()->only(['name', 'custom_field_values']))->toBe($before)
        ->and($colleague->fresh()->custom_field_values)->toBe([$thing->key => $stored]);
})->with('owners')->with('refused stored formats');

test('a forged custom field state does not borrow the format exception', function (string $owner, string $type, string $stored) {
    config(['app.debug' => true]);
    $owner = customFieldValuesOwner($owner, $this->org);
    $thing = $owner->field(['name' => 'Thing', 'type' => $type]);
    $other = $owner->field(['name' => 'Other', 'type' => $type]);
    $record = $owner->record([$other->key => $stored]);
    $colleague = $owner->record([$thing->key => $stored]);
    $path = "data.custom_field_values.{$thing->key}";

    $page = addCustomFieldsToForm(Livewire::test($owner->editPage, ['record' => $record->getKey()]), [$thing->key])
        ->set('data.custom_field_values', [$other->key => $stored, $thing->key => $stored])
        ->call('save')
        ->assertOk();

    expect($page->errors()->getMessages())->toBe([$path => [refusedFormatMessage($type)]]);

    foreach ([[$stored], ['value' => $stored]] as $forged) {
        $page->set($path, $forged)->call('save')->assertOk();

        expect($page->errors()->get($path))->not->toBe([]);
    }

    expect(fn () => $page->set('record', (string) $colleague->getKey()))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and($record->fresh()->custom_field_values)->toBe([$other->key => $stored]);
})->with('owners')->with([
    'phone' => ['phone', '+33612+44'],
    'URL' => ['url', 'foo://bar'],
]);

test('the create form has no format exception', function (string $owner, string $type, string $stored) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Thing', 'type' => $type]);
    $owner->record([$field->key => $stored]);
    $before = DB::table($owner->table)->count();

    $page = addCustomFieldsToForm(Livewire::test($owner->createPage)->fillForm($owner->formData()), [$field->key])
        ->fillForm([...$owner->formData(), ...customFieldValuesFormState([$field->key => $stored])])
        ->call('create');

    expect($page->errors()->getMessages())->toBe(["data.custom_field_values.{$field->key}" => [refusedFormatMessage($type)]])
        ->and(DB::table($owner->table)->count())->toBe($before);
})->with('owners')->with('refused stored formats');

test('a stored value both too long and in a refused format does not block the record', function (string $owner, string $type, string $stored) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Thing', 'type' => $type]);
    $record = $owner->record([$field->key => $stored]);

    Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($record->fresh()->name)->toBe('Renamed')
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => $stored]);
})->with('owners')->with([
    'URL' => ['url', 'foo://bar/'.str_repeat('a', 310)],
    'phone' => ['phone', str_repeat('1', 60).'+44'],
]);

test('the phone and URL inputs keep their type when the stored value is in a refused format', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $url = $owner->field(['name' => 'Link', 'type' => 'url']);
    $phone = $owner->field(['name' => 'Line', 'type' => 'phone']);
    $record = $owner->record([$url->key => 'foo://bar', $phone->key => '+33612+44']);

    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()])
        ->assertFormFieldExists("custom_field_values.{$url->key}", fn (TextInput $component): bool => $component->getType() === 'url')
        ->assertFormFieldExists("custom_field_values.{$phone->key}", fn (TextInput $component): bool => $component->getType() === 'tel');

    foreach (['url' => $url->key, 'tel' => $phone->key] as $type => $key) {
        preg_match('/<input[^>]*wire:model="data\.custom_field_values\.'.$key.'"[^>]*>/s', $page->html(), $input);

        expect($input[0] ?? '')->toContain('type="'.$type.'"')->not->toContain('pattern=');
    }
})->with('owners');

test('a tab left open does not put a refused value back', function (string $owner) {
    $owner = customFieldValuesOwner($owner, $this->org);
    $field = $owner->field(['name' => 'Thing', 'type' => 'url']);
    $record = $owner->record([$field->key => 'foo://bar']);
    $page = Livewire::test($owner->editPage, ['record' => $record->getKey()]);

    $record->fresh()->update(['custom_field_values' => [$field->key => 'https://a.co']]);
    $page->fillForm(['name' => 'Renamed'])->call('save');

    expect($page->errors()->getMessages())->toBe(["data.custom_field_values.{$field->key}" => ['The Thing field must be a valid URL.']])
        ->and($record->fresh()->custom_field_values)->toBe([$field->key => 'https://a.co'])
        ->and($record->fresh()->name)->not->toBe('Renamed');
})->with('owners');
