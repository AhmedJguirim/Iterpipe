<?php

use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Quote;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 10:00:00');
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['default_tax_rate' => '20.00']);
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex']);
    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->jane->companies()->attach($this->globex);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->jane->id,
        'company_id' => $this->globex->id,
        'created_by' => $this->owner->id,
        'title' => 'Website redesign',
        'value' => '1234.50',
    ]);

    $this->asRole = function (OrganizationRole $role): void {
        $member = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($member, ['role' => $role->value]);
        $this->actingAs($member);
        Filament::setTenant($this->org);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('the deal link fills the form and saves a quote with the deal totals', function () {
    Livewire::withQueryParams(['deal' => (string) $this->deal->id])->test(CreateQuote::class)
        ->assertFormSet([
            'company_id' => $this->globex->id,
            'contact_id' => $this->jane->id,
            'deal_id' => $this->deal->id,
            'lines.0.description' => 'Website redesign',
            'lines.0.quantity' => '1',
            'lines.0.unit_price' => '1234.50',
            'lines.0.tax_rate' => '20.00',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $quote = Quote::query()->sole();

    expect($quote->status)->toBe(QuoteStatus::Draft)
        ->and($quote->deal_id)->toBe($this->deal->id)
        ->and($quote->contact_id)->toBe($this->jane->id)
        ->and($quote->company_id)->toBe($this->globex->id)
        ->and($quote->amount)->toBe('1481.40')
        ->and($quote->tax_total)->toBe('246.90')
        ->and($quote->lines)->toHaveCount(1);
});

test('a deal whose contact is deleted bills its company and carries no deal id', function () {
    $this->jane->delete();

    Livewire::withQueryParams(['deal' => (string) $this->deal->id])->test(CreateQuote::class)
        ->assertFormSet([
            'company_id' => $this->globex->id,
            'contact_id' => null,
            'deal_id' => null,
            'lines.0.description' => 'Website redesign',
            'lines.0.unit_price' => '1234.50',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $quote = Quote::query()->sole();

    expect($quote->deal_id)->toBeNull()
        ->and($quote->contact_id)->toBeNull()
        ->and($quote->company_id)->toBe($this->globex->id);
});

test('a deal without a company and a deleted contact prefills the line only', function () {
    $this->jane->delete();
    $this->deal->update(['company_id' => null]);

    Livewire::withQueryParams(['deal' => (string) $this->deal->id])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => null, 'contact_id' => null, 'deal_id' => null, 'lines.0.description' => 'Website redesign']);
});

test('a deal without a value leaves the unit price blank', function () {
    $this->deal->update(['value' => null]);

    Livewire::withQueryParams(['deal' => (string) $this->deal->id])->test(CreateQuote::class)
        ->assertFormSet(['deal_id' => $this->deal->id, 'lines.0.unit_price' => null]);
});

test('the contact link fills the contact and its only company', function () {
    Livewire::withQueryParams(['contact' => (string) $this->jane->id])->test(CreateQuote::class)
        ->assertFormSet(['contact_id' => $this->jane->id, 'company_id' => $this->globex->id, 'deal_id' => null, 'lines.0.description' => null]);
});

test('the company link fills the bill-to only and saves a company quote without a contact', function () {
    Livewire::withQueryParams(['company' => (string) $this->globex->id])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => $this->globex->id, 'contact_id' => null, 'deal_id' => null])
        ->fillForm(['lines' => [invoiceLineState('Retainer', '1', '100.00')]])
        ->call('create')
        ->assertHasNoFormErrors();

    $quote = Quote::query()->sole();

    expect($quote->company_id)->toBe($this->globex->id)
        ->and($quote->contact_id)->toBeNull();
});

test('an unresolved deal falls through to the contact, then to the company', function () {
    Livewire::withQueryParams(['deal' => '999999', 'contact' => (string) $this->jane->id])->test(CreateQuote::class)
        ->assertFormSet(['contact_id' => $this->jane->id, 'deal_id' => null]);

    Livewire::withQueryParams(['deal' => 'abc', 'contact' => '999999', 'company' => (string) $this->globex->id])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => $this->globex->id, 'contact_id' => null, 'deal_id' => null]);
});

test('the first parameter that resolves wins', function () {
    $other = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Poe']);

    Livewire::withQueryParams(['deal' => (string) $this->deal->id, 'contact' => (string) $other->id])->test(CreateQuote::class)
        ->assertFormSet(['contact_id' => $this->jane->id, 'deal_id' => $this->deal->id]);

    Livewire::withQueryParams(['contact' => (string) $other->id, 'company' => (string) $this->globex->id])->test(CreateQuote::class)
        ->assertFormSet(['contact_id' => $other->id]);
});

test('who sees Create Quote on the deal, contact and company pages', function (OrganizationRole $role, bool $visible) {
    ($this->asRole)($role);

    $pages = [
        Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]),
        Livewire::test(ViewContact::class, ['record' => $this->jane->getRouteKey()]),
    ];

    foreach ($pages as $page) {
        $visible ? $page->assertActionVisible('createQuote') : $page->assertActionHidden('createQuote');
    }

    if (! $visible) {
        Livewire::test(EditCompany::class, ['record' => $this->globex->getRouteKey()])->assertForbidden();

        return;
    }

    Livewire::test(EditCompany::class, ['record' => $this->globex->getRouteKey()])->assertActionVisible('createQuote');
})->with([
    [OrganizationRole::Owner, true],
    [OrganizationRole::Admin, true],
    [OrganizationRole::Member, true],
    [OrganizationRole::Viewer, false],
]);

test('the buttons point at the prefilled create page', function () {
    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->assertActionHasUrl('createQuote', QuoteResource::getUrl('create', ['deal' => $this->deal->id]));

    Livewire::test(ViewContact::class, ['record' => $this->jane->getRouteKey()])
        ->assertActionHasUrl('createQuote', QuoteResource::getUrl('create', ['contact' => $this->jane->id]));

    Livewire::test(EditCompany::class, ['record' => $this->globex->getRouteKey()])
        ->assertActionHasUrl('createQuote', QuoteResource::getUrl('create', ['company' => $this->globex->id]));
});

test('no button on a merged, erased or deleted record', function () {
    $survivor = Contact::factory()->create(['organization_id' => $this->org->id]);
    $merged = Contact::factory()->mergedInto($survivor)->create(['name' => 'Merged Contact']);
    $erased = Contact::factory()->erased()->create(['organization_id' => $this->org->id]);
    $deleted = Contact::factory()->create(['organization_id' => $this->org->id]);
    $deleted->delete();

    foreach ([$merged, $erased, $deleted] as $contact) {
        Livewire::test(ViewContact::class, ['record' => $contact->getRouteKey()])->assertActionHidden('createQuote');
    }

    Livewire::test(ViewContact::class, ['record' => $survivor->getRouteKey()])->assertActionVisible('createQuote');

    $survivingCompany = Company::factory()->create(['organization_id' => $this->org->id]);
    $mergedCompany = Company::factory()->mergedInto($survivingCompany)->create();
    $deletedCompany = Company::factory()->create(['organization_id' => $this->org->id]);
    $deletedCompany->delete();

    foreach ([$mergedCompany, $deletedCompany] as $company) {
        Livewire::test(EditCompany::class, ['record' => $company->getRouteKey()])->assertActionHidden('createQuote');
    }

    Livewire::test(EditCompany::class, ['record' => $survivingCompany->getRouteKey()])->assertActionVisible('createQuote');
});
