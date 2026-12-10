<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function () {
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->jane->id, 'created_by' => $this->owner->id]);

    $this->otherOrg = Organization::factory()->create();
    $this->foreignContact = Contact::factory()->create(['organization_id' => $this->otherOrg->id]);
    $this->foreignCompany = Company::factory()->create(['organization_id' => $this->otherOrg->id]);
    $this->foreignDeal = Deal::factory()->create([
        'organization_id' => $this->otherOrg->id,
        'contact_id' => $this->foreignContact->id,
        'company_id' => $this->foreignCompany->id,
        'title' => 'Foreign secret deal',
    ]);
});

test('another organization\'s record prefills nothing', function (string $param) {
    $ids = ['deal' => $this->foreignDeal->id, 'contact' => $this->foreignContact->id, 'company' => $this->foreignCompany->id];

    $this->get(QuoteResource::getUrl('create').'?'.$param.'='.$ids[$param])
        ->assertOk()
        ->assertDontSee('Foreign secret deal');

    Livewire::withQueryParams([$param => (string) $ids[$param]])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => null, 'contact_id' => null, 'deal_id' => null, 'lines.0.description' => null]);

    expect(Quote::query()->withoutGlobalScopes()->count())->toBe(0);
})->with(['deal', 'contact', 'company']);

test('a forged other-organization contact is still refused on save', function () {
    Livewire::withQueryParams(['contact' => (string) $this->foreignContact->id])->test(CreateQuote::class)
        ->set('data.contact_id', $this->foreignContact->id)
        ->fillForm(['lines' => [invoiceLineState('Retainer', '1', '100.00')]])
        ->call('create')
        ->assertHasFormErrors(['contact_id']);

    expect(Quote::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('a malformed parameter answers 200 with an empty form and saves nothing', function (string $query) {
    $this->get(QuoteResource::getUrl('create').'?'.$query)->assertOk();

    expect(Quote::query()->withoutGlobalScopes()->count())->toBe(0);
})->with([
    'deal=abc',
    'deal=0',
    'contact=-5',
    'company=1.5',
    'deal[]=1',
    'contact[a]=1',
    'company[]=1&deal=%00',
    'deal=99999999999999999999',
]);

test('a malformed parameter fills nothing on the component', function (string $param, string $value) {
    Livewire::withQueryParams([$param => $value])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => null, 'contact_id' => null, 'deal_id' => null, 'lines.0.description' => null]);
})->with([
    ['deal', 'abc'],
    ['deal', '0'],
    ['contact', '-5'],
    ['company', '1.5'],
    ['company', ' 1'],
    ['deal', '1 '],
]);

test('a viewer opening the prefilled link is refused', function () {
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($viewer);
    Filament::setTenant($this->org);

    $this->get(QuoteResource::getUrl('create', ['deal' => $this->deal->id]))->assertForbidden();

    expect(Quote::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('a soft-deleted contact or company in the link prefills nothing', function () {
    $company = Company::factory()->create(['organization_id' => $this->org->id]);
    $this->jane->delete();
    $company->delete();

    Livewire::withQueryParams(['contact' => (string) $this->jane->id])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => null, 'contact_id' => null]);

    Livewire::withQueryParams(['company' => (string) $company->id])->test(CreateQuote::class)
        ->assertFormSet(['company_id' => null, 'contact_id' => null]);
});
