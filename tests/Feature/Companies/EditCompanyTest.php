<?php

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\RelationManagers\ContactsRelationManager;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Organization;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
    $this->companyType = CompanyType::factory()->create(['organization_id' => $this->org->id]);
    $this->company = Company::factory()->create([
        'organization_id' => $this->org->id,
        'company_type_id' => $this->companyType->id,
        'name' => 'Acme Corp',
        'address_id' => Address::factory()->create(['organization_id' => $this->org->id, 'city' => 'Paris'])->id,
    ]);
});

test('edit page renders with the contacts relation manager', function () {
    $this->get(CompanyResource::getUrl('edit', ['record' => $this->company]))->assertOk();

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertSeeLivewire(ContactsRelationManager::class);
});

test('fills the form with the company and its address', function () {
    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertFormSet([
            'name' => 'Acme Corp',
            'company_type_id' => $this->companyType->id,
            'address.city' => 'Paris',
        ]);
});

test('can update the company and its address', function () {
    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->fillForm([
            'name' => 'Acme International',
            'address.city' => 'Lyon',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $this->company->refresh();

    expect($this->company->name)->toBe('Acme International')
        ->and($this->company->address->city)->toBe('Lyon')
        ->and(Address::query()->count())->toBe(1);
});

test('adds an address to a company that had none', function () {
    $company = Company::factory()->create(['organization_id' => $this->org->id]);

    Livewire::test(EditCompany::class, ['record' => $company->id])
        ->fillForm(['address.city' => 'Berlin', 'address.country' => 'Germany'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($company->fresh()->address->only(['city', 'country', 'organization_id']))
        ->toBe(['city' => 'Berlin', 'country' => 'Germany', 'organization_id' => $this->org->id]);
});

test('every company shows the same fields, whatever its type', function () {
    $website = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Website', 'type' => 'url', 'unique' => false]);
    $agency = CompanyType::factory()->create(['organization_id' => $this->org->id]);
    $companies = [
        $this->company,
        Company::factory()->create(['organization_id' => $this->org->id, 'company_type_id' => $agency->id]),
        Company::factory()->create(['organization_id' => $this->org->id, 'company_type_id' => null]),
    ];

    foreach ($companies as $company) {
        Livewire::test(EditCompany::class, ['record' => $company->id])
            ->assertFormFieldExists('custom_field_picker', fn ($picker): bool => $picker->getOptions() === [$website->key => 'Website']);
    }

    $company->update(['custom_field_values' => [$website->key => 'https://c.test']]);

    Livewire::test(EditCompany::class, ['record' => $company->id])
        ->assertFormSet(["custom_field_values.{$website->key}" => 'https://c.test']);
});

test('changing the type keeps the values', function () {
    $website = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Website', 'type' => 'url', 'unique' => false]);
    $startup = CompanyType::factory()->create(['organization_id' => $this->org->id]);
    $this->company->update(['custom_field_values' => [$website->key => 'https://a.test']]);

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->fillForm(['company_type_id' => $startup->id])
        ->assertFormFieldExists("custom_field_values.{$website->key}")
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->fresh()->company_type_id)->toBe($startup->id)
        ->and($this->company->fresh()->custom_field_values)->toEqual([$website->key => 'https://a.test']);
});

test('can soft delete, restore and force delete a company', function () {
    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->callAction(DeleteAction::class)
        ->assertRedirect();

    $this->assertSoftDeleted($this->company);

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertActionHidden(DeleteAction::class)
        ->callAction(RestoreAction::class);

    $this->assertNotSoftDeleted($this->company);
});

test('companies cannot be force deleted, only restored once trashed', function () {
    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertActionDoesNotExist(ForceDeleteAction::class)
        ->assertActionHidden(RestoreAction::class);

    $this->company->delete();

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertActionDoesNotExist(ForceDeleteAction::class)
        ->assertActionVisible(RestoreAction::class);

    $this->assertSoftDeleted($this->company);
});

test('cannot open a company from another organization', function () {
    $foreign = Company::factory()->create(['organization_id' => Organization::factory()->create()->id]);

    $this->get(CompanyResource::getUrl('edit', ['record' => $foreign->id]))->assertNotFound();
});

test('a member changes and clears the billing email', function () {
    $this->company->update(['billing_email' => 'billing@globex.fr']);

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertFormSet(['billing_email' => 'billing@globex.fr'])
        ->fillForm(['billing_email' => 'accounts@globex.fr'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->fresh()->billing_email)->toBe('accounts@globex.fr');

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->fillForm(['billing_email' => ''])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->fresh()->billing_email)->toBeNull();
});

test('a member forging a billing email with a header break', function (string $value) {
    $this->company->update(['billing_email' => 'billing@globex.fr']);

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->fillForm(['billing_email' => $value])
        ->call('save')
        ->assertHasFormErrors(['billing_email']);

    expect($this->company->fresh()->billing_email)->toBe('billing@globex.fr');
})->with([
    'crlf bcc' => "a@b.test\r\nBcc: x@evil.test",
    'two addresses' => 'a@b.test, c@d.test',
    'angle brackets' => 'Evil <a@b.test>',
    'a quoted local part with a space' => '"a b"@c.test',
]);

dataset('refused stored company phones', ['+33 1 11 ext. 5', '+33 (0)1 11 22', 'call me']);

test('a stored phone in a refused format does not block the company', function (string $stored) {
    $this->company->update(['phone' => $stored]);

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->assertFormFieldExists('phone', fn (TextInput $component): bool => $component->getType() === 'tel' && $component->getMaxLength() === 50)
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->fresh()->name)->toBe('Renamed')
        ->and($this->company->fresh()->phone)->toBe($stored);
})->with('refused stored company phones');

test('a stored phone in a refused format that is edited must meet the format', function (string $stored) {
    $this->company->update(['phone' => $stored]);

    foreach ([$stored.'x', $stored.' '] as $edited) {
        $page = Livewire::test(EditCompany::class, ['record' => $this->company->id])
            ->fillForm(['name' => 'Renamed', 'phone' => $edited])
            ->call('save');

        expect($page->errors()->getMessages())->toBe(['data.phone' => ['The phone field format is invalid.']])
            ->and($this->company->fresh()->only(['name', 'phone']))->toBe(['name' => 'Acme Corp', 'phone' => $stored]);
    }
})->with('refused stored company phones');

test('the stored phone of one company gives no exception to another', function (string $stored) {
    $this->company->update(['phone' => $stored]);
    $other = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex', 'phone' => '+33 1']);

    $page = Livewire::test(EditCompany::class, ['record' => $other->id])
        ->fillForm(['name' => 'Renamed', 'phone' => $stored])
        ->call('save');

    expect($page->errors()->getMessages())->toBe(['data.phone' => ['The phone field format is invalid.']])
        ->and($other->fresh()->only(['name', 'phone']))->toBe(['name' => 'Globex', 'phone' => '+33 1']);
})->with('refused stored company phones');

test('a stored phone in a refused format can be cleared', function (string $stored) {
    $this->company->update(['phone' => $stored]);

    Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->fillForm(['phone' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->company->fresh()->phone)->toBeNull();
})->with('refused stored company phones');

test('a forged phone state does not borrow the format exception', function () {
    config(['app.debug' => true]);
    $this->company->update(['phone' => 'call me']);
    $other = Company::factory()->create(['organization_id' => $this->org->id, 'phone' => '+33 1']);
    $page = Livewire::test(EditCompany::class, ['record' => $other->id]);

    foreach ([['call me'], ['value' => 'call me'], 'call me'] as $forged) {
        $page->set('data.phone', $forged)->call('save')->assertOk();

        expect($page->errors()->get('data.phone'))->not->toBe([]);
    }

    expect(fn () => $page->set('record', (string) $this->company->id))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and($other->fresh()->phone)->toBe('+33 1')
        ->and($this->company->fresh()->phone)->toBe('call me');
});

test('a tab left open does not put a refused phone back', function () {
    $this->company->update(['phone' => 'call me']);
    $page = Livewire::test(EditCompany::class, ['record' => $this->company->id]);

    $this->company->fresh()->update(['phone' => '+33 1']);
    $page->fillForm(['name' => 'Renamed'])->call('save');

    expect($page->errors()->getMessages())->toBe(['data.phone' => ['The phone field format is invalid.']])
        ->and($this->company->fresh()->only(['name', 'phone']))->toBe(['name' => 'Acme Corp', 'phone' => '+33 1']);
});
