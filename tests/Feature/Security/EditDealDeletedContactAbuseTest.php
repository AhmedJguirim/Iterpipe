<?php

use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\Pages\CreateDeal;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\User;
use App\Services\Contacts\ContactMerger;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * BUG-129: only the contact already stored on the deal is accepted once it is deleted.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->member);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);
    $this->tom = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tom Trash', 'deleted_at' => now()]);
    $this->deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'company_id' => null,
        'created_by' => $this->owner->id,
        'title' => 'Website redesign',
        'status' => DealStatus::Open,
        'value' => 85000,
        'won_at' => null,
        'lost_at' => null,
    ]);

    $this->deleteAda = fn () => Contact::findOrFail($this->ada->id)->delete();
    $this->editPage = fn () => Livewire::test(EditDeal::class, ['record' => $this->deal->id]);
    $this->contactField = fn ($page) => $page->instance()->form->getFlatFields()['contact_id'];
    $this->forgedContactId = function (string $forged): int {
        $globex = Organization::factory()->create();
        $contactId = match ($forged) {
            'tom' => $this->tom->id,
            'foreign live' => Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gina Globex'])->id,
            'foreign deleted' => Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gina Globex', 'deleted_at' => now()])->id,
        };
        Filament::setTenant($this->org);

        return $contactId;
    };
});

it('refuses a contact that is not the one stored on the deal', function (bool $adaIsDeleted, string $forged) {
    $contactId = ($this->forgedContactId)($forged);

    if ($adaIsDeleted) {
        ($this->deleteAda)();
    }

    $page = ($this->editPage)()
        ->set('data.contact_id', $contactId)
        ->set('data.title', 'Forged')
        ->call('save');

    expect($page->errors()->get('data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and(($this->contactField)($page)->getOptionLabel(withDefault: false))->toBeNull()
        ->and($this->deal->fresh())
        ->title->toBe('Website redesign')
        ->contact_id->toBe($this->ada->id);
})->with([
    'another deleted contact while the own one is live' => [false, 'tom'],
    'another deleted contact' => [true, 'tom'],
    'a live contact of another organization' => [true, 'foreign live'],
    'a deleted contact of another organization' => [true, 'foreign deleted'],
]);

it('refuses another deleted contact in the board drawer', function () {
    ($this->deleteAda)();
    $recordKey = ['recordKey' => (string) $this->deal->id];

    $page = Livewire::test(DealPipeline::class)
        ->call('mountAction', 'openDeal', [], $recordKey)
        ->call('mountAction', 'editDeal', [], $recordKey)
        ->set('mountedActions.1.data.title', 'Forged')
        ->set('mountedActions.1.data.contact_id', $this->tom->id)
        ->call('callMountedAction');

    expect($page->errors()->get('mountedActions.1.data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and($this->deal->fresh())
        ->title->toBe('Website redesign')
        ->contact_id->toBe($this->ada->id);
});

it('refuses a deleted contact on the create deal page', function () {
    $page = Livewire::test(CreateDeal::class)
        ->fillForm(['title' => 'New one'])
        ->set('data.contact_id', $this->tom->id)
        ->call('create');

    expect($page->errors()->get('data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and(Deal::withoutGlobalScopes()->where('title', 'New one')->exists())->toBeFalse();
});

it('refuses a deleted contact in the new deal window of the board', function () {
    $page = Livewire::test(DealPipeline::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.title', 'New one')
        ->set('mountedActions.0.data.contact_id', $this->tom->id)
        ->call('callMountedAction');

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and(Deal::withoutGlobalScopes()->where('title', 'New one')->exists())->toBeFalse();
});

it('refuses the save of a page left open while the contact was merged', function () {
    $grace = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Grace Hopper']);
    $page = ($this->editPage)();

    app(ContactMerger::class)->merge($grace, Contact::findOrFail($this->ada->id), [], $this->owner);

    $page->set('data.title', 'Late')->call('save');

    expect($page->errors()->get('data.contact_id'))->toBe(['The selected contact is invalid.'])
        ->and($this->deal->fresh())
        ->title->toBe('Website redesign')
        ->contact_id->toBe($grace->id);
});

it('never lists a contact of another organization in the contact select', function () {
    $ginaLocal = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gina Local']);
    $globex = Organization::factory()->create();
    Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gina Globex']);
    Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Gina Gone', 'deleted_at' => now()]);
    Filament::setTenant($this->org);

    $field = ($this->contactField)(($this->editPage)());

    expect($field->getOptions())->toEqual([$this->ada->id => 'Ada Lovelace', $ginaLocal->id => 'Gina Local'])
        ->and($field->getSearchResults('Gina'))->toBe([$ginaLocal->id => 'Gina Local']);
});
