<?php

use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Services\Contacts\PossibleDuplicateContacts;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * FEAT-238: the "Possible duplicates" filter of the contacts list shows exactly what the daily report counts.
 */
beforeEach(function () {
    $this->acmeOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->globexOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = $this->acmeOwner->personalOrganization();
    $this->globex = $this->globexOwner->personalOrganization();

    $this->contact = fn ($organization, string $name, ?string $phone = null, array $state = []) => Contact::factory()->create([
        'organization_id' => $organization->id,
        'name' => $name,
        'phone' => $phone,
        ...$state,
    ]);

    $this->company = fn ($organization, string $name, array $state = []) => Company::factory()->create([
        'organization_id' => $organization->id,
        'name' => $name,
        ...$state,
    ]);

    $this->forgeLink = fn (Company $company, Contact $contact) => DB::table('company_contact')->insert([
        'company_id' => $company->id,
        'contact_id' => $contact->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->acmeOwner);
    Filament::setTenant($this->acme);
});

it('lists contacts sharing a phone number written differently', function () {
    $ann = ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    $bob = ($this->contact)($this->acme, 'Bob Ray', '216-22-333-444');
    $cy = ($this->contact)($this->acme, 'Cy Doe', '+216 99 000 111');
    $di = ($this->contact)($this->acme, 'Di Fox');

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCanSeeTableRecords([$ann, $bob])
        ->assertCanNotSeeTableRecords([$cy, $di])
        ->assertCountTableRecords(2);
});

it('does not compare short phone numbers', function () {
    ($this->contact)($this->acme, 'Ann Lee', '12-345');
    ($this->contact)($this->acme, 'Bob Ray', '12-345');

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCountTableRecords(0);
});

it('lists the same name at the same live company, ignoring case and outer spaces', function () {
    $initech = ($this->company)($this->acme, 'Initech');
    $initrode = ($this->company)($this->acme, 'Initrode');

    $peter = ($this->contact)($this->acme, 'Peter Gibbons');
    $lowerPeter = ($this->contact)($this->acme, ' peter gibbons ');
    $otherPeter = ($this->contact)($this->acme, 'Peter Gibbons');
    $milton = ($this->contact)($this->acme, 'Milton Waddams');

    $peter->companies()->attach($initech);
    $lowerPeter->companies()->attach($initech);
    $otherPeter->companies()->attach($initrode);
    $milton->companies()->attach($initech);

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY)
        ->assertCanSeeTableRecords([$peter, $lowerPeter])
        ->assertCanNotSeeTableRecords([$otherPeter, $milton])
        ->assertCountTableRecords(2);
});

it('lists a contact once even when the name is shared at two companies', function () {
    $initech = ($this->company)($this->acme, 'Initech');
    $initrode = ($this->company)($this->acme, 'Initrode');

    $first = ($this->contact)($this->acme, 'Peter Gibbons');
    $second = ($this->contact)($this->acme, 'Peter Gibbons');

    foreach ([$first, $second] as $contact) {
        $contact->companies()->attach([$initech->id, $initrode->id]);
    }

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY)
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCountTableRecords(2);
});

it('never lists trashed, merged or erased contacts, even with the trashed filter on with trashed', function () {
    $ann = ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    $bob = ($this->contact)($this->acme, 'Bob Ray', '+216 22 333 444', ['deleted_at' => now()]);

    $survivor = ($this->contact)($this->acme, 'Cy Doe', '+216 55 666 777');
    $merged = Contact::factory()->mergedInto($survivor)->create(['name' => 'Cy Doe', 'phone' => '+216 55 666 777']);
    $erased = Contact::factory()->erased()->create(['organization_id' => $this->acme->id, 'phone' => '+216 11 000 999']);
    $erasedToo = Contact::factory()->erased()->create(['organization_id' => $this->acme->id, 'phone' => '+216 11 000 999']);

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCanNotSeeTableRecords([$ann, $bob, $survivor, $merged, $erased, $erasedToo])
        ->assertCountTableRecords(0);
});

it('hides a trashed third contact but shows the two live ones sharing the phone', function () {
    $ann = ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    $bob = ($this->contact)($this->acme, 'Bob Ray', '+216 22 333 444');
    $cy = ($this->contact)($this->acme, 'Cy Doe', '+216 22 333 444', ['deleted_at' => now()]);

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCanSeeTableRecords([$ann, $bob])
        ->assertCanNotSeeTableRecords([$cy]);
});

it('hides a trashed third contact of a name shared at a company', function () {
    $initech = ($this->company)($this->acme, 'Initech');

    $first = ($this->contact)($this->acme, 'Peter Gibbons');
    $second = ($this->contact)($this->acme, 'Peter Gibbons');
    $trashed = ($this->contact)($this->acme, 'peter gibbons', null, ['deleted_at' => now()]);

    foreach ([$first, $second, $trashed] as $contact) {
        $contact->companies()->attach($initech);
    }

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY)
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCanNotSeeTableRecords([$trashed]);
});

it('shows nothing for a name shared at a company that is soft-deleted', function () {
    $initech = ($this->company)($this->acme, 'Initech', ['deleted_at' => now()]);

    $first = ($this->contact)($this->acme, 'Peter Gibbons');
    $second = ($this->contact)($this->acme, 'Peter Gibbons');
    $first->companies()->attach($initech);
    $second->companies()->attach($initech);

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY)
        ->assertCanNotSeeTableRecords([$first, $second])
        ->assertCountTableRecords(0);
});

it('never lets another organization make one of our contacts a duplicate', function (string $option) {
    $ann = ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    ($this->contact)($this->globex, 'Gil Moe', '+216 22 333 444');

    $acmeInitech = ($this->company)($this->acme, 'Initech');
    $acmePeter = ($this->contact)($this->acme, 'Peter Gibbons');
    $acmePeter->companies()->attach($acmeInitech);
    ($this->forgeLink)($acmeInitech, ($this->contact)($this->globex, 'Peter Gibbons'));

    $globexCorp = ($this->company)($this->globex, 'Globex Corp');
    $forgedOne = ($this->contact)($this->acme, 'Paul Forged');
    $forgedTwo = ($this->contact)($this->acme, 'Paul Forged');
    ($this->forgeLink)($globexCorp, $forgedOne);
    ($this->forgeLink)($globexCorp, $forgedTwo);

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', $option)
        ->assertCanNotSeeTableRecords([$ann, $acmePeter, $forgedOne, $forgedTwo])
        ->assertCountTableRecords(0);
})->with([
    'same phone' => PossibleDuplicateContacts::FILTER_SAME_PHONE,
    'same name at company' => PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY,
]);

it('shows the unfiltered list for a forged filter value', function () {
    $ann = ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    $cy = ($this->contact)($this->acme, 'Cy Doe', '+216 99 000 111');

    Livewire::withQueryParams(['filters' => ['possible_duplicates' => ['value' => "same_phone' OR 1=1 --"]]])
        ->test(ListContacts::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$ann, $cy])
        ->assertCountTableRecords(2);
});

it('opens already filtered from the link of the daily report', function () {
    $ann = ($this->contact)($this->acme, 'Ann Lee', '+216 22 333 444');
    $bob = ($this->contact)($this->acme, 'Bob Ray', '+216 22 333 444');
    $cy = ($this->contact)($this->acme, 'Cy Doe', '+216 99 000 111');

    Livewire::withQueryParams(['filters' => ['possible_duplicates' => ['value' => PossibleDuplicateContacts::FILTER_SAME_PHONE]]])
        ->test(ListContacts::class)
        ->assertCanSeeTableRecords([$ann, $bob])
        ->assertCanNotSeeTableRecords([$cy])
        ->assertCountTableRecords(2);
});
