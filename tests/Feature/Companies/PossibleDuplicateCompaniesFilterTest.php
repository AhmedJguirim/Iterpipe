<?php

use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Models\Company;
use App\Models\User;
use App\Services\Companies\PossibleDuplicateCompanies;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * FEAT-238: the "Possible duplicates" filter of the companies list shows exactly what the daily report counts.
 */
beforeEach(function () {
    $this->acmeOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->globexOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = $this->acmeOwner->personalOrganization();
    $this->globex = $this->globexOwner->personalOrganization();

    $this->company = fn ($organization, string $name, array $state = []) => Company::factory()->create([
        'organization_id' => $organization->id,
        'name' => $name,
        ...$state,
    ]);

    $this->actingAs($this->acmeOwner);
    Filament::setTenant($this->acme);
});

it('lists companies sharing a name, ignoring case and spacing, never trashed or other organizations', function () {
    $first = ($this->company)($this->acme, 'Initech  SA');
    $second = ($this->company)($this->acme, ' initech sa');
    $initrode = ($this->company)($this->acme, 'Initrode');
    $trashed = ($this->company)($this->acme, 'INITECH SA', ['deleted_at' => now()]);
    ($this->company)($this->globex, 'Initrode');

    Livewire::test(ListCompanies::class)
        ->filterTable('trashed', true)
        ->filterTable('possible_duplicates', PossibleDuplicateCompanies::FILTER_SAME_NAME)
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCanNotSeeTableRecords([$initrode, $trashed])
        ->assertCountTableRecords(2);
});

it('does not list a trashed company that shares its name with only one live company', function () {
    $live = ($this->company)($this->acme, 'Initech');
    $trashed = ($this->company)($this->acme, 'initech', ['deleted_at' => now()]);

    Livewire::test(ListCompanies::class)
        ->filterTable('trashed', true)
        ->filterTable('possible_duplicates', PossibleDuplicateCompanies::FILTER_SAME_NAME)
        ->assertCanNotSeeTableRecords([$live, $trashed])
        ->assertCountTableRecords(0);
});

it('never lets a company of another organization make ours a duplicate', function () {
    $ours = ($this->company)($this->acme, 'Initech');
    ($this->company)($this->globex, 'initech');

    Livewire::test(ListCompanies::class)
        ->filterTable('possible_duplicates', PossibleDuplicateCompanies::FILTER_SAME_NAME)
        ->assertCanNotSeeTableRecords([$ours])
        ->assertCountTableRecords(0);
});

it('shows the unfiltered list for a forged filter value', function () {
    $first = ($this->company)($this->acme, 'Initech');
    $second = ($this->company)($this->acme, 'Initrode');

    Livewire::withQueryParams(['filters' => ['possible_duplicates' => ['value' => "same_name' OR 1=1 --"]]])
        ->test(ListCompanies::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCountTableRecords(2);
});

it('opens already filtered from the link of the daily report', function () {
    $first = ($this->company)($this->acme, 'Initech');
    $second = ($this->company)($this->acme, 'initech');
    $other = ($this->company)($this->acme, 'Initrode');

    Livewire::withQueryParams(['filters' => ['possible_duplicates' => ['value' => PossibleDuplicateCompanies::FILTER_SAME_NAME]]])
        ->test(ListCompanies::class)
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCanNotSeeTableRecords([$other])
        ->assertCountTableRecords(2);
});
