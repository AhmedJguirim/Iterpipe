<?php

use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContactImportService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
    $this->service = new ContactImportService($this->org->id);
});

// Successful processing
test('valid row creates a contact', function () {
    $result = $this->service->processRow([
        'name' => 'John Doe',
        'email' => 'john@example.com',
        'phone' => '+1234567890',
        'tags' => '',
    ], []);

    expect($result['success'])->toBeTrue();

    $contact = Contact::where('email', 'john@example.com')->first();
    expect($contact)->not->toBeNull()
        ->and($contact->name)->toBe('John Doe')
        ->and($contact->phone)->toBe('+1234567890')
        ->and($contact->organization_id)->toBe($this->org->id);
});

test('duplicate email returns error', function () {
    Contact::factory()->create([
        'organization_id' => $this->org->id,
        'email' => 'existing@example.com',
        'name' => 'Old Name',
    ]);

    $result = $this->service->processRow([
        'name' => 'New Name',
        'email' => 'existing@example.com',
        'phone' => '',
        'tags' => '',
    ], []);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('existing@example.com')
        ->and($result['error'])->toContain('already exists');

    expect(Contact::where('email', 'existing@example.com')->count())->toBe(1);
    expect(Contact::where('email', 'existing@example.com')->first()->name)->toBe('Old Name');
});

// Validation errors
test('missing name returns error', function () {
    $result = $this->service->processRow([
        'name' => '',
        'email' => 'test@example.com',
        'tags' => '',
    ], []);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toBe('Name is required.');
});

test('creates a contact without an email', function (array $emailCell) {
    $result = $this->service->processRow(['name' => 'Zoe Name', 'phone' => '+33 1 22', 'tags' => '', ...$emailCell], []);

    $contact = Contact::where('name', 'Zoe Name')->sole();

    expect($result['success'])->toBeTrue()
        ->and($contact->email)->toBeNull()
        ->and($contact->phone)->toBe('+33 1 22');
})->with([
    'empty cell' => [['email' => '']],
    'whitespace cell' => [['email' => '   ']],
    'no email column' => [[]],
]);

test('two rows without an email and the same name create two contacts', function () {
    $this->service->processRow(['name' => 'Sam', 'email' => '', 'tags' => ''], []);
    $this->service->processRow(['name' => 'Sam', 'email' => '', 'tags' => ''], []);

    expect(Contact::where('name', 'Sam')->whereNull('email')->count())->toBe(2);
});

test('an email-less row whose id names a contact of another organization is created, whatever the current tenant', function () {
    $globex = Organization::factory()->create();
    $foreign = Contact::factory()->withoutEmail()->create(['organization_id' => $globex->id, 'name' => 'Globex Gus']);
    Filament::setTenant($globex);

    $result = $this->service->processRow(['id' => (string) $foreign->id, 'name' => 'Nora', 'email' => '', 'tags' => ''], []);

    expect($result['success'])->toBeTrue()
        ->and(Contact::withoutGlobalScope('organization')->where('organization_id', $this->org->id)->where('name', 'Nora')->count())->toBe(1);
});

test('a row without an email still needs a name', function () {
    $result = $this->service->processRow(['name' => '', 'email' => '', 'tags' => ''], []);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toBe('Name is required.')
        ->and(Contact::count())->toBe(0);
});

test('invalid email returns error', function () {
    $result = $this->service->processRow([
        'name' => 'Test',
        'email' => 'not-an-email',
        'tags' => '',
    ], []);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Invalid email');
});

// Tag auto-creation — tags are semicolon-separated
test('tags are auto-created and synced using semicolon separator', function () {
    $result = $this->service->processRow([
        'name' => 'Tagged',
        'email' => 'tagged@example.com',
        'tags' => 'VIP;Newsletter',
    ], []);

    expect($result['success'])->toBeTrue();

    $contact = Contact::where('email', 'tagged@example.com')->first();
    expect($contact->tags()->count())->toBe(2);

    $tagNames = $contact->tags()->pluck('name')->toArray();
    expect($tagNames)->toContain('VIP')
        ->toContain('Newsletter');
});

test('single tag without separator works', function () {
    $result = $this->service->processRow([
        'name' => 'Tagged',
        'email' => 'tagged@example.com',
        'tags' => 'VIP',
    ], []);

    expect($result['success'])->toBeTrue();

    $contact = Contact::where('email', 'tagged@example.com')->first();
    expect($contact->tags()->count())->toBe(1);
});

test('existing tags are reused instead of duplicated', function () {
    Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'Existing']);

    $this->service->processRow([
        'name' => 'Contact',
        'email' => 'contact@example.com',
        'tags' => 'Existing',
    ], []);

    expect(Tag::where('organization_id', $this->org->id)->where('name', 'Existing')->count())->toBe(1);
});

// Custom field processing
test('text custom field value is stored', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Company',
        'type' => 'text',
        'unique' => false,
        'order' => 1,
    ]);

    $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Company' => 'Acme Corp',
    ], [$field->name => $field]);

    $contact = Contact::where('email', 'test@example.com')->first();
    expect($contact->custom_field_values[$field->key])->toBe('Acme Corp');
});

test('number custom field is cast to float', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Score',
        'type' => 'number',
        'unique' => false,
        'order' => 1,
    ]);

    $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Score' => '42.5',
    ], [$field->name => $field]);

    $contact = Contact::where('email', 'test@example.com')->first();
    expect($contact->custom_field_values[$field->key])->toBe(42.5);
});

test('non-numeric number field value returns error', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Score',
        'type' => 'number',
        'unique' => false,
        'order' => 1,
    ]);

    $result = $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Score' => 'abc',
    ], [$field->name => $field]);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Score');
});

test('date custom field parsed with d-m-Y format is stored', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Birthday',
        'type' => 'date',
        'unique' => false,
        'order' => 1,
    ]);

    $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Birthday' => '15-01-2024',
    ], [$field->name => $field]);

    $contact = Contact::where('email', 'test@example.com')->first();
    expect($contact->custom_field_values[$field->key])->toBe('2024-01-15');
});

test('invalid date format returns error', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Birthday',
        'type' => 'date',
        'unique' => false,
        'order' => 1,
    ]);

    $result = $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Birthday' => 'not-a-date',
    ], [$field->name => $field]);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Birthday');
});

test('unique field collision returns error', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Employee ID',
        'type' => 'text',
        'unique' => true,
        'order' => 1,
    ]);

    Contact::factory()->withCustomFields([$field->key => 'EMP001'])->create([
        'organization_id' => $this->org->id,
    ]);

    $result = $this->service->processRow([
        'name' => 'Dup',
        'email' => 'dup@example.com',
        'tags' => '',
        'Employee ID' => 'EMP001',
    ], [$field->name => $field]);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Employee ID');
});

test('select value not in allowed options returns error', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Status',
        'type' => 'select',
        'unique' => false,
        'options' => [
            ['label' => 'Active', 'value' => 'active'],
            ['label' => 'Inactive', 'value' => 'inactive'],
        ],
        'order' => 1,
    ]);

    $result = $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Status' => 'unknown_value',
    ], [$field->name => $field]);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Status');
});

test('valid select value is stored', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Status',
        'type' => 'select',
        'unique' => false,
        'options' => [
            ['label' => 'Active', 'value' => 'active'],
        ],
        'order' => 1,
    ]);

    $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Status' => 'active',
    ], [$field->name => $field]);

    $contact = Contact::where('email', 'test@example.com')->first();
    expect($contact->custom_field_values[$field->key])->toBe('active');
});

// parseMultiselectValue — semicolon-separated, validates options
test('parseMultiselectValue splits by semicolon and validates options', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Interests',
        'type' => 'multiselect',
        'unique' => false,
        'options' => [
            ['label' => 'Sports', 'value' => 'sports'],
            ['label' => 'Tech', 'value' => 'tech'],
        ],
        'order' => 1,
    ]);

    $result = $this->service->parseMultiselectValue($field, 'sports;tech');

    expect($result)->toBe(['sports', 'tech']);
});

test('parseMultiselectValue returns null when value not in allowed options', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Interests',
        'type' => 'multiselect',
        'unique' => false,
        'options' => [
            ['label' => 'Sports', 'value' => 'sports'],
        ],
        'order' => 1,
    ]);

    $result = $this->service->parseMultiselectValue($field, 'sports;invalid');

    expect($result)->toBeNull();
});

test('multiselect values are stored as array', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Interests',
        'type' => 'multiselect',
        'unique' => false,
        'options' => [
            ['label' => 'Sports', 'value' => 'sports'],
            ['label' => 'Tech', 'value' => 'tech'],
        ],
        'order' => 1,
    ]);

    $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Interests' => 'sports;tech',
    ], [$field->name => $field]);

    $contact = Contact::where('email', 'test@example.com')->first();
    expect($contact->custom_field_values[$field->key])->toBe(['sports', 'tech']);
});

test('multiselect with invalid option returns error', function () {
    $field = CustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Interests',
        'type' => 'multiselect',
        'unique' => false,
        'options' => [
            ['label' => 'Sports', 'value' => 'sports'],
        ],
        'order' => 1,
    ]);

    $result = $this->service->processRow([
        'name' => 'Test',
        'email' => 'test@example.com',
        'tags' => '',
        'Interests' => 'sports;invalid',
    ], [$field->name => $field]);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Interests');
});

// resolveTagIds
test('resolveTagIds returns empty array for blank input', function () {
    expect($this->service->resolveTagIds(''))->toBe([]);
});

test('resolveTagIds splits by semicolon and creates tags', function () {
    $ids = $this->service->resolveTagIds('Alpha;Beta');

    expect(count($ids))->toBe(2);
    expect(Tag::whereIn('id', $ids)->where('organization_id', $this->org->id)->count())->toBe(2);
});

// parseDate
test('parseDate accepts d-m-Y format', function () {
    $result = $this->service->parseDate('15-01-2024');

    expect($result)->not->toBeFalse();
});

test('parseDate accepts the ISO format and a time', function (string $input) {
    expect($this->service->parseDate($input))->not->toBeFalse();
})->with(['2024-01-15', '15-01-2024 10:30:00']);

test('parseDate rejects invalid formats and impossible dates', function (string $input) {
    expect($this->service->parseDate($input))->toBeFalse();
})->with(['15/01/2024', '2024-02-31', '31-02-2024', 'tomorrow', '2024-1-5']);

test('row matching a soft-deleted contact is reported instead of crashing', function () {
    $trashed = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'gone@example.com']);
    $trashed->delete();

    $result = $this->service->processRow([
        'name' => 'Gone Again',
        'email' => 'gone@example.com',
        'phone' => '',
        'tags' => '',
    ], []);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('Restore it from the trash');
    expect(Contact::withTrashed()->where('email', 'gone@example.com')->count())->toBe(1);
});

// Separators and formats told to users
test('tags are split on the separator shown in the template', function () {
    $this->service->processRow(['name' => 'Jane', 'email' => 'jane@example.com', 'tags' => 'VIP;Newsletter'], []);

    expect(Contact::where('email', 'jane@example.com')->first()->tags()->pluck('name')->sort()->values()->all())->toBe(['Newsletter', 'VIP']);
});

test('a date field stores every accepted format as an ISO date', function (string $input) {
    $field = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Birthday', 'type' => 'date', 'unique' => false, 'order' => 1]);

    $result = $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Birthday' => $input], [$field->name => $field]);

    expect($result['success'])->toBeTrue()
        ->and(Contact::where('email', 'test@example.com')->first()->custom_field_values[$field->key])->toBe('2024-01-15');
})->with(['15-01-2024', '15-01-2024 10:30:00', '2024-01-15']);

test('a date field stores a date older than 1900', function (string $input, string $stored) {
    $field = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Birthday', 'type' => 'date', 'unique' => false, 'order' => 1]);

    $result = $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Birthday' => $input], [$field->name => $field]);

    expect($result['success'])->toBeTrue()
        ->and(Contact::where('email', 'test@example.com')->first()->custom_field_values[$field->key])->toBe($stored);
})->with([
    'founding year' => ['01-06-1850', '1850-06-01'],
    'the first year' => ['0001-01-01', '0001-01-01'],
]);

test('a date field rejects other formats and impossible dates', function (string $input) {
    $field = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Birthday', 'type' => 'date', 'unique' => false, 'order' => 1]);

    $result = $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Birthday' => $input], [$field->name => $field]);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toBe("Invalid value for field 'Birthday': {$input}")
        ->and(Contact::where('email', 'test@example.com')->exists())->toBeFalse();
})->with(['15/01/2024', '2024-02-31', '31-02-2024', 'tomorrow', '01-01-0000', '0000-01-01', '01-01-0000 10:00:00']);

test('a phone field rejects a value without digits and keeps a valid one', function () {
    $field = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Mobile', 'type' => 'phone', 'unique' => false, 'order' => 1]);

    $rejected = $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Mobile' => 'example value'], [$field->name => $field]);
    $accepted = $this->service->processRow(['name' => 'Test', 'email' => 'other@example.com', 'Mobile' => '+33 6 12 34 56 78'], [$field->name => $field]);

    expect($rejected['success'])->toBeFalse()
        ->and($rejected['error'])->toContain('Invalid value for field')
        ->and($accepted['success'])->toBeTrue()
        ->and(Contact::where('email', 'other@example.com')->first()->custom_field_values[$field->key])->toBe('+33612345678');
});

// Multi-select cells with empty parts
test('a multi-select cell is stored as a list whatever its empty parts', function (string $cell, array $expected) {
    $field = CustomField::factory()->multiselect()->create(['organization_id' => $this->org->id, 'name' => 'Tech Stack', 'unique' => false, 'order' => 1, 'options' => [
        ['label' => 'laravel', 'value' => 'laravel'], ['label' => 'react', 'value' => 'react'], ['label' => 'vue', 'value' => 'vue'],
    ]]);

    $result = $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Tech Stack' => $cell], [$field->name => $field]);

    $stored = DB::table('contacts')->where('email', 'test@example.com')->value('custom_field_values');

    expect($result['success'])->toBeTrue()
        ->and(json_decode($stored, true)[$field->key])->toBe($expected)
        ->and($stored)->toContain('"'.$field->key.'": [');
})->with([
    'plain' => ['laravel;react', ['laravel', 'react']],
    'empty part in the middle' => ['laravel;;react', ['laravel', 'react']],
    'leading separator' => [';laravel', ['laravel']],
    'trailing separator' => ['laravel;', ['laravel']],
    'spaces' => [' laravel ; react ', ['laravel', 'react']],
]);

test('a multi-select cell with only separators stores nothing and does not fail', function () {
    $field = CustomField::factory()->multiselect()->create(['organization_id' => $this->org->id, 'name' => 'Tech Stack', 'unique' => false, 'order' => 1]);

    $result = $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Tech Stack' => ';;'], [$field->name => $field]);

    expect($result['success'])->toBeTrue()
        ->and(Contact::where('email', 'test@example.com')->first()->custom_field_values)->not->toHaveKey($field->key);
});

test('a multi-select option whose value is zero is kept', function () {
    $field = CustomField::factory()->multiselect()->create(['organization_id' => $this->org->id, 'name' => 'Tech Stack', 'unique' => false, 'order' => 1, 'options' => [
        ['label' => 'Zero', 'value' => '0'], ['label' => 'laravel', 'value' => 'laravel'],
    ]]);

    $this->service->processRow(['name' => 'Test', 'email' => 'test@example.com', 'Tech Stack' => '0;laravel'], [$field->name => $field]);

    expect(Contact::where('email', 'test@example.com')->first()->custom_field_values[$field->key])->toBe(['0', 'laravel']);
});

// Values longer than their column
test('a name, a phone or a tag name over its maximum fails the row without the whole value', function (string $column, string $letter, string $error) {
    $row = ['name' => 'Long', 'email' => 'long@example.test', 'phone' => '', 'tags' => ''];
    $row[$column] = $column === 'tags' ? 'Newtag;'.str_repeat($letter, 300) : str_repeat($letter, 300);

    $result = $this->service->processRow($row, []);

    expect($result)->toBe(['success' => false, 'error' => $error])
        ->and(Contact::where('email', 'long@example.test')->exists())->toBeFalse();
})->with([
    'name' => ['name', 'n', "Invalid value for field 'name': ".str_repeat('n', 50).'...'],
    'phone' => ['phone', '1', "The value of 'phone' can't be longer than 50 characters."],
    'tag name' => ['tags', 't', "Invalid value for field 'tags': ".str_repeat('t', 50).'...'],
]);

test('a failed tag cell creates no tag at all', function () {
    $this->service->processRow(['name' => 'Tags', 'email' => 'tags@example.test', 'tags' => 'Newtag;'.str_repeat('t', 300)], []);

    expect(Tag::withTrashed()->count())->toBe(0);
});

test('a name and a tag name of 255 characters and a phone of 50 are accepted, a longer name is not', function () {
    $result = $this->service->processRow([
        'name' => str_repeat('é', 255),
        'email' => 'limit@example.test',
        'phone' => str_repeat('1', 50),
        'tags' => str_repeat('t', 255),
    ], []);

    $contact = Contact::where('email', 'limit@example.test')->first();

    expect($result['success'])->toBeTrue()
        ->and($contact->name)->toBe(str_repeat('é', 255))
        ->and($contact->phone)->toBe(str_repeat('1', 50))
        ->and(Tag::where('name', str_repeat('t', 255))->exists())->toBeTrue()
        ->and($this->service->processRow(['name' => str_repeat('n', 256), 'email' => 'over@example.test'], [])['success'])->toBeFalse();
});

test('an email over 254 characters is still an invalid email', function () {
    $email = str_repeat('a', 300).'@example.test';

    expect($this->service->processRow(['name' => 'Long Email', 'email' => $email], []))
        ->toBe(['success' => false, 'error' => "Invalid email: {$email}"]);
});

it('takes a long text of exactly 10,000 characters and fails the row at 10,001', function () {
    $background = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Background', 'type' => 'textarea', 'unique' => false, 'required' => false]);
    $row = fn (string $email, string $text): array => ['name' => 'Jane', 'email' => $email, 'Background' => $text];
    $emails = fn (): array => Contact::query()->pluck('email')->all();

    $tooLong = $this->service->processRow($row('long@example.test', str_repeat('é', 10001)), ['Background' => $background]);

    expect($tooLong)->toBe(['success' => false, 'error' => "The value of 'Background' can't be longer than 10,000 characters."])
        ->and($emails())->toBe([]);

    $fits = $this->service->processRow($row('fits@example.test', str_repeat('é', 10000)), ['Background' => $background]);

    expect($fits)->toBe(['success' => true, 'error' => null])
        ->and($emails())->toBe(['fits@example.test'])
        ->and(Contact::query()->sole()->custom_field_values)->toBe([$background->key => str_repeat('é', 10000)]);
});

it('takes a short value at its maximum and fails the row at one more', function (string $column, ?string $type, string $max) {
    $fields = $type === null ? [] : [$column => CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => $column, 'type' => $type, 'unique' => false, 'required' => false])];
    $row = fn (string $email, string $value): array => ['name' => 'Jane', 'email' => $email, $column => $value];

    $tooLong = $this->service->processRow($row('long@example.test', $max.mb_substr($max, -1)), $fields);

    expect($tooLong)->toBe(['success' => false, 'error' => "The value of '{$column}' can't be longer than ".mb_strlen($max).' characters.'])
        ->and(Contact::query()->count())->toBe(0);

    $fits = $this->service->processRow($row('fits@example.test', $max), $fields);
    $contact = Contact::query()->sole();

    expect($fits)->toBe(['success' => true, 'error' => null])
        ->and($type === null ? $contact->phone : $contact->custom_field_values[$fields[$column]->key])->toBe($max);
})->with([
    'a text field' => ['Nickname', 'text', str_repeat('é', 255)],
    'a url field' => ['Link', 'url', 'https://example.com/'.str_repeat('a', 235)],
    'a phone field' => ['Mobile', 'phone', str_repeat('1', 50)],
    'the contact phone' => ['phone', null, str_repeat('1', 50)],
]);

it('measures what would be stored of a short value, not the cell', function () {
    $mobile = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Mobile', 'type' => 'phone', 'unique' => false, 'required' => false]);
    $nickname = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Nickname', 'type' => 'text', 'unique' => false, 'required' => false]);

    $result = $this->service->processRow([
        'name' => 'Jane',
        'email' => 'stored@example.test',
        'phone' => '  '.str_repeat('2', 50).'  ',
        'Mobile' => implode(' ', str_split(str_repeat('1', 50))),
        'Nickname' => '  '.str_repeat('é', 255).'  ',
    ], ['Mobile' => $mobile, 'Nickname' => $nickname]);

    expect($result)->toBe(['success' => true, 'error' => null])
        ->and(Contact::query()->sole()->phone)->toBe(str_repeat('2', 50))
        ->and(Contact::query()->sole()->custom_field_values)->toEqual([$mobile->key => str_repeat('1', 50), $nickname->key => str_repeat('é', 255)]);
});

test('an imported contact can be saved with its phone and URL in refused formats', function () {
    $line = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Line', 'type' => 'phone', 'unique' => false, 'order' => 1]);
    $link = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Link', 'type' => 'url', 'unique' => false, 'order' => 2]);

    $result = $this->service->processRow(
        ['name' => 'Nora', 'email' => 'nora@example.com', 'tags' => '', 'Line' => '+33612+44', 'Link' => 'mailto:a@b.co'],
        [$line->name => $line, $link->name => $link],
    );
    $nora = Contact::where('email', 'nora@example.com')->sole();
    $values = [$line->key => '+33612+44', $link->key => 'mailto:a@b.co'];

    expect($result['success'])->toBeTrue()
        ->and($nora->custom_field_values)->toEqual($values);

    Livewire::test(EditContact::class, ['record' => $nora->id])
        ->fillForm(['name' => 'Nora Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($nora->fresh()->name)->toBe('Nora Renamed')
        ->and($nora->fresh()->custom_field_values)->toEqual($values);
});
