<?php

use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->tier = CompanyCustomField::factory()->required()->select()->create(['organization_id' => $this->org->id, 'name' => 'Tier', 'unique' => false, 'order' => 1]);
    $this->region = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Region', 'type' => 'text', 'unique' => false, 'order' => 2]);

    $this->createOption = fn (array $data, string $page = CreateContact::class, array $parameters = []) => Livewire::test($page, $parameters)
        ->callAction(TestAction::make('createOption')->schemaComponent('companies'), data: $data);
    $this->novaCount = fn (): int => Company::forOrganization($this->org->id)->where('name', 'Nova Ltd')->count();
    $this->nova = fn (): ?Company => Company::forOrganization($this->org->id)->where('name', 'Nova Ltd')->first();
});

it('refuses a company without the required value', function () {
    $page = ($this->createOption)(['name' => 'Nova Ltd'])
        ->assertHasActionErrors(['custom_field_values.'.$this->tier->key => 'required']);

    expect($page->errors()->get('mountedActions.0.data.custom_field_values.'.$this->tier->key))->toBe(['The Tier field is required.'])
        ->and(($this->novaCount)())->toBe(0);
});

it('stores the required value', function () {
    ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [$this->tier->key => 'opt2']])
        ->assertHasNoActionErrors();

    expect(($this->nova)()->custom_field_values)->toEqual([$this->tier->key => 'opt2'])
        ->and(($this->nova)()->organization_id)->toBe($this->org->id);
});

it('renders only the required fields in the modal', function () {
    Livewire::test(CreateContact::class)
        ->mountAction(TestAction::make('createOption')->schemaComponent('companies'))
        ->assertSchemaComponentExists('custom_field_values.'.$this->tier->key, 'mountedActionSchema0')
        ->assertSchemaComponentDoesNotExist('custom_field_values.'.$this->region->key, 'mountedActionSchema0')
        ->assertSchemaComponentDoesNotExist('custom_field_picker', 'mountedActionSchema0');
});

it('leaves the modal unchanged without a required company field', function () {
    $this->tier->update(['required' => false]);

    ($this->createOption)(['name' => 'Nova Ltd'])->assertHasNoActionErrors();

    expect(($this->nova)()->custom_field_values)->toBe([]);
});

it('never stores a forged optional or unknown key', function () {
    ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [
        $this->tier->key => 'opt1',
        $this->region->key => 'North',
        'forged_key' => 'x',
    ]])->assertHasNoActionErrors();

    expect(($this->nova)()->custom_field_values)->toEqual([$this->tier->key => 'opt1']);
});

it('ignores a required field of another organization and a trashed one', function () {
    CompanyCustomField::factory()->required()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Code', 'type' => 'text', 'unique' => false]);
    CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Badge', 'type' => 'text', 'unique' => false, 'order' => 3])->delete();

    ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [$this->tier->key => 'opt1']])
        ->assertHasNoActionErrors();

    expect(($this->nova)()->custom_field_values)->toEqual([$this->tier->key => 'opt1']);
});

it('applies the same rule on the edit page', function () {
    $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann', 'email' => 'ann@example.test']);

    ($this->createOption)(['name' => 'Nova Ltd'], EditContact::class, ['record' => $ann->id])
        ->assertHasActionErrors(['custom_field_values.'.$this->tier->key => 'required']);

    expect(($this->novaCount)())->toBe(0);

    ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [$this->tier->key => 'opt1']], EditContact::class, ['record' => $ann->id])
        ->assertHasNoActionErrors();

    expect(($this->novaCount)())->toBe(1);
});

it('refuses a unique required value taken right before the save', function () {
    $this->tier->update(['required' => false]);
    $code = CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Account code', 'type' => 'text', 'unique' => true, 'order' => 3]);
    insertCompetingRowAfterUniquenessCheck('companies', storedRowOf(Company::factory()->make([
        'organization_id' => $this->org->id,
        'name' => 'Rival',
        'custom_field_values' => [$code->key => 'AC-7'],
    ])), 'AC-7');

    $page = ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [$code->key => 'AC-7']])
        ->assertActionMounted(TestAction::make('createOption')->schemaComponent('companies'));

    $center = sentFilamentNotifications();
    $notifications = $center;

    expect($notifications->last()->getTitle())->toBe('Not saved')
        ->and($notifications->last()->getBody())->toBe('The Account code must be unique.')
        ->and($page->get('data.companies'))->toBe([])
        ->and(($this->novaCount)())->toBe(0)
        ->and(Company::forOrganization($this->org->id)->whereCustomFieldValue($code->key, 'AC-7')->pluck('name')->all())->toBe(['Rival']);
});

it('refuses a unique required value already taken, as a field error', function () {
    $this->tier->update(['required' => false]);
    $code = CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Account code', 'type' => 'text', 'unique' => true, 'order' => 3]);
    Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Rival', 'custom_field_values' => [$code->key => 'AC-7']]);

    ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [$code->key => 'AC-7']])
        ->assertHasActionErrors(['custom_field_values.'.$code->key]);

    expect(($this->novaCount)())->toBe(0);
});

it('applies the maximum of a long text in the modal', function (string $page) {
    $background = CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Background', 'type' => 'textarea', 'unique' => false, 'order' => 3]);
    $tooLong = str_repeat('é', 10001);
    $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'custom_field_values' => [$background->key => $tooLong]]);
    $parameters = $page === EditContact::class ? ['record' => $ann->id] : [];
    $data = fn (string $text): array => ['name' => 'Nova Ltd', 'custom_field_values' => [$this->tier->key => 'opt1', $background->key => $text]];

    $modal = ($this->createOption)($data($tooLong), $page, $parameters);

    expect($modal->errors()->get('mountedActions.0.data.custom_field_values.'.$background->key))->toBe(['The Background field must not be greater than 10,000 characters.'])
        ->and(($this->novaCount)())->toBe(0);

    ($this->createOption)($data(str_repeat('é', 10000)), $page, $parameters)->assertHasNoActionErrors();

    expect(($this->nova)()->custom_field_values[$background->key])->toBe(str_repeat('é', 10000));
})->with([
    'from the create page' => [CreateContact::class],
    'from the edit page of a contact storing a longer value under the same key' => [EditContact::class],
]);

it('applies the maximum of a short value to a required company field', function () {
    $code = CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Code', 'type' => 'text', 'unique' => false, 'order' => 3]);
    $data = fn (string $value): array => ['name' => 'Nova Ltd', 'custom_field_values' => [$this->tier->key => 'opt1', $code->key => $value]];

    $page = ($this->createOption)($data(str_repeat('é', 256)))->assertHasActionErrors(['custom_field_values.'.$code->key]);

    expect($page->errors()->get('mountedActions.0.data.custom_field_values.'.$code->key))->toBe(['The Code field must not be greater than 255 characters.'])
        ->and(($this->novaCount)())->toBe(0);

    ($this->createOption)($data(str_repeat('é', 255)))->assertHasNoActionErrors();

    expect(($this->nova)()->custom_field_values)->toEqual([$this->tier->key => 'opt1', $code->key => str_repeat('é', 255)]);
});

it('gives the inline create no format exception, even for a value the contact stores under the same key', function (string $type, string $stored, string $message) {
    $thing = CompanyCustomField::factory()->required()->create(['organization_id' => $this->org->id, 'name' => 'Thing', 'type' => $type, 'unique' => false, 'order' => 3]);
    $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'custom_field_values' => [$thing->key => $stored]]);

    $page = ($this->createOption)(['name' => 'Nova Ltd', 'custom_field_values' => [$this->tier->key => 'opt1', $thing->key => $stored]], EditContact::class, ['record' => $ann->id]);

    expect($page->errors()->getMessages())->toBe(['mountedActions.0.data.custom_field_values.'.$thing->key => [$message]])
        ->and(($this->novaCount)())->toBe(0);
})->with([
    'URL' => ['url', 'foo://bar', 'The Thing field must be a valid URL.'],
    'phone' => ['phone', '+33612+44', 'The Thing field format is invalid.'],
]);
