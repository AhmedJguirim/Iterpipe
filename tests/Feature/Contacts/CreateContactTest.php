<?php

use App\Enums\ContactStatus;
use App\Enums\LeadSource;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Models\Company;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Tag;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

// Successful creation
test('user can create a contact with name and email only', function () {
    Livewire::test(CreateContact::class)
        ->fillForm([
            'name' => 'John Doe',
            'email' => 'john@example.com',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $contact = Contact::where('email', 'john@example.com')->first();

    expect($contact)->not->toBeNull()
        ->and($contact->organization_id)->toBe($this->org->id)
        ->and($contact->name)->toBe('John Doe')
        ->and($contact->phone)->toBeNull();
});

test('user can create a contact with all fields', function () {
    Livewire::test(CreateContact::class)
        ->fillForm([
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'status' => ContactStatus::Prospect,
            'phone' => '+1234567890',
            'lead_source' => LeadSource::Referral,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $contact = Contact::where('email', 'jane@example.com')->first();

    expect($contact->phone)->toBe('+1234567890')
        ->and($contact->status)->toBe(ContactStatus::Prospect)
        ->and($contact->lead_source)->toBe(LeadSource::Referral);
});

test('create form defaults status to lead', function () {
    Livewire::test(CreateContact::class)
        ->assertFormSet([
            'status' => ContactStatus::Lead,
        ]);
});

test('user can create a contact with null status and null lead source', function () {
    Livewire::test(CreateContact::class)
        ->fillForm([
            'name' => 'Null Lifecycle Contact',
            'email' => 'null-lifecycle@example.com',
            'status' => null,
            'lead_source' => null,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $contact = Contact::where('email', 'null-lifecycle@example.com')->first();

    expect($contact->status)->toBeNull()
        ->and($contact->lead_source)->toBeNull();
});

test('user can create a contact with tags', function () {
    $tag = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => 'VIP']);

    Livewire::test(CreateContact::class)
        ->fillForm([
            'name' => 'Tagged Contact',
            'email' => 'tagged@example.com',
            'tags' => [$tag->id],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $contact = Contact::where('email', 'tagged@example.com')->first();

    expect($contact->tags()->count())->toBe(1)
        ->and($contact->tags()->first()->id)->toBe($tag->id);
});

test('created contact is scoped to the current organization via observer', function () {
    Livewire::test(CreateContact::class)
        ->fillForm([
            'name' => 'Scoped Contact',
            'email' => 'scoped@example.com',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Contact::where('email', 'scoped@example.com')->first()->organization_id)->toBe($this->org->id);
});

// Validation
test('creation requires name', function () {
    Livewire::test(CreateContact::class)
        ->fillForm(['name' => '', 'email' => 'test@example.com'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'required']);
});

test('creation needs only a name: email and phone are optional', function () {
    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Nora Name', 'email' => '', 'phone' => ''])
        ->call('create')
        ->assertHasNoFormErrors();

    $contact = Contact::where('name', 'Nora Name')->sole();

    expect($contact->email)->toBeNull()
        ->and($contact->phone)->toBeNull()
        ->and($contact->organization_id)->toBe($this->org->id);
});

test('two contacts without an email can live in the same organization', function () {
    Contact::factory()->withoutEmail()->create(['organization_id' => $this->org->id, 'name' => 'Nora Name']);

    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Omar Name', 'email' => ''])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Contact::whereNull('email')->pluck('name')->sort()->values()->all())->toBe(['Nora Name', 'Omar Name']);
});

test('a whitespace-only email is stored as null', function () {
    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Pia Space', 'email' => '   '])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Contact::where('name', 'Pia Space')->sole()->email)->toBeNull();
});

test('creation rejects invalid email', function () {
    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Test', 'email' => 'not-an-email'])
        ->call('create')
        ->assertHasFormErrors(['email' => 'email']);
});

test('name cannot exceed 255 characters', function () {
    Livewire::test(CreateContact::class)
        ->fillForm(['name' => str_repeat('a', 256), 'email' => 'test@example.com'])
        ->call('create')
        ->assertHasFormErrors(['name' => 'max']);
});

test('creation rejects duplicate email in the same organization', function () {
    Contact::factory()->create([
        'organization_id' => $this->org->id,
        'email' => 'existing@example.com',
    ]);

    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Dup', 'email' => 'existing@example.com'])
        ->call('create')
        ->assertHasFormErrors(['email']);

    expect(Contact::where('email', 'existing@example.com')->count())->toBe(1);
});

// Organization-scoped uniqueness
test('same email is allowed in a different organization', function () {
    $otherUser = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $otherOrg = $otherUser->personalOrganization();

    Contact::factory()->create([
        'organization_id' => $otherOrg->id,
        'email' => 'shared@example.com',
    ]);

    Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Cross Org', 'email' => 'shared@example.com'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Contact::withoutGlobalScope('organization')->where('email', 'shared@example.com')->count())->toBe(2);
});

// Custom field unique constraint
test('unique custom field is validated on create', function () {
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

    Livewire::test(CreateContact::class)
        ->set('data.custom_field_picker', $field->key)
        ->fillForm([
            'name' => 'New Contact',
            'email' => 'new@example.com',
            "custom_field_values.{$field->key}" => 'EMP001',
        ])
        ->call('create')
        ->assertHasFormErrors(["custom_field_values.{$field->key}"]);
});

test('multiselect custom field is stored as array', function () {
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

    Livewire::test(CreateContact::class)
        ->set('data.custom_field_picker', $field->key)
        ->fillForm([
            'name' => 'Multi Contact',
            'email' => 'multi@example.com',
            "custom_field_values.{$field->key}" => ['sports', 'tech'],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $contact = Contact::where('email', 'multi@example.com')->first();

    expect($contact->custom_field_values[$field->key])->toBe(['sports', 'tech']);
});

test('an inline company create keeps the chosen company type', function () {
    $type = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'SME']);

    Livewire::test(CreateContact::class)
        ->callAction(TestAction::make('createOption')->schemaComponent('companies'), data: [
            'name' => 'Nova Ltd',
            'company_type_id' => (string) $type->id,
        ])
        ->assertHasNoActionErrors();

    $company = Company::query()->where('name', 'Nova Ltd')->firstOrFail();

    expect($company->organization_id)->toBe($this->org->id)
        ->and($company->company_type_id)->toBe($type->id);
});

// Merged contacts keep their email
describe('merged contact emails', function () {
    beforeEach(function () {
        $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
        $this->adaOld = Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada L.', 'email' => 'ada.l@example.test']);
        $this->emailError = fn ($page): ?string => $page->errors()->get('data.email')[0] ?? null;
    });

    test('creating a contact with a merged contact email names the survivor', function () {
        $page = Livewire::test(CreateContact::class)
            ->fillForm(['name' => 'New Ada', 'email' => '  ADA.L@example.test '])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique']);

        expect(($this->emailError)($page))->toBe('This email belongs to a contact merged into Ada Lovelace. Use that contact instead.')
            ->and(Contact::withTrashed()->where('name', 'New Ada')->exists())->toBeFalse();
    });

    test('a live or plain trashed contact email keeps the default message', function (string $email) {
        Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash', 'email' => 'tom@example.test'])->delete();

        $page = Livewire::test(CreateContact::class)
            ->fillForm(['name' => 'New', 'email' => $email])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique']);

        expect(($this->emailError)($page))->toBe('The email has already been taken.')
            ->and(Contact::withTrashed()->where('name', 'New')->exists())->toBeFalse();
    })->with(['plain trashed' => 'tom@example.test', 'live' => 'ada@example.test']);

    test('a survivor name with markup is shown as text', function () {
        $this->ada->update(['name' => '<img src=x onerror=alert(1)>']);

        $page = Livewire::test(CreateContact::class)
            ->fillForm(['name' => 'New Ada', 'email' => 'ada.l@example.test'])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique']);

        expect(($this->emailError)($page))->toBe('This email belongs to a contact merged into <img src=x onerror=alert(1)>. Use that contact instead.');
        $page->assertSee('<img src=x onerror=alert(1)>')->assertDontSeeHtml('<img src=x onerror=alert(1)>');
    });

    test('a survivor name that looks like a validator placeholder is not substituted', function (string $name) {
        $this->ada->update(['name' => $name]);

        $page = Livewire::test(CreateContact::class)
            ->fillForm(['name' => 'New Ada', 'email' => 'ada.l@example.test'])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique']);

        expect(str_replace("\u{200B}", '', ($this->emailError)($page)))->toBe("This email belongs to a contact merged into {$name}. Use that contact instead.");
    })->with(['Acme :attribute', 'Acme :ATTRIBUTE', 'Acme :input']);

    test('a merged contact of another organization does not change the message of a live duplicate', function () {
        $otherOrg = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
        $zara = Contact::factory()->create(['organization_id' => $otherOrg->id, 'name' => 'Zara', 'email' => 'zara@example.test']);
        Contact::factory()->mergedInto($zara)->create(['name' => 'Zed', 'email' => 'dup@example.test']);
        Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Dup', 'email' => 'dup@example.test']);

        $page = Livewire::test(CreateContact::class)
            ->fillForm(['name' => 'New', 'email' => 'dup@example.test'])
            ->call('create')
            ->assertHasFormErrors(['email' => 'unique']);

        expect(($this->emailError)($page))->toBe('The email has already been taken.');
    });

    test('a forged array email gives a form error and not a server error', function () {
        $page = Livewire::test(CreateContact::class)
            ->set('data.name', 'New')
            ->set('data.email', ['ada.l@example.test'])
            ->call('create')
            ->assertHasFormErrors(['email']);

        expect(Contact::withTrashed()->where('name', 'New')->exists())->toBeFalse();
    });

    test('a merged contact of another organization does not block the email', function () {
        $otherOrg = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
        $zara = Contact::factory()->create(['organization_id' => $otherOrg->id, 'name' => 'Zara', 'email' => 'zara@example.test']);
        Contact::factory()->mergedInto($zara)->create(['name' => 'Zed', 'email' => 'zed@example.test']);

        Livewire::test(CreateContact::class)
            ->fillForm(['name' => 'Zed', 'email' => 'zed@example.test'])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Contact::where('email', 'zed@example.test')->count())->toBe(1);
    });
});

test('a forged lead source keeps the label as shown in the validation message', function () {
    $page = Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Jane Forged', 'lead_source' => 'martian'])
        ->call('create');

    expect($page->errors()->get('data.lead_source'))->toContain('The selected Lead Source is invalid.')
        ->and(Contact::query()->where('name', 'Jane Forged')->exists())->toBeFalse();
});

test('the contact phone takes exactly 50 characters and refuses one more', function () {
    $create = fn (string $email, string $phone) => Livewire::test(CreateContact::class)
        ->fillForm(['name' => 'Phone', 'email' => $email, 'phone' => $phone])
        ->call('create');

    $create('max@example.test', str_repeat('1', 50))->assertHasNoFormErrors();
    $page = $create('over@example.test', str_repeat('1', 51))->assertSet('data.phone', str_repeat('1', 51));

    expect($page->errors()->getMessages())->toBe(['data.phone' => ['The phone field must not be greater than 50 characters.']])
        ->and(Contact::query()->pluck('phone', 'email')->all())->toBe(['max@example.test' => str_repeat('1', 50)]);
});

test('the contact phone input has no maxlength attribute on the create form', function () {
    Livewire::test(CreateContact::class)
        ->assertFormFieldExists('phone', fn (TextInput $component): bool => $component->getMaxLength() === null);
});
