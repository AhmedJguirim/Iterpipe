<?php

use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\User;
use App\Services\Companies\PossibleDuplicateCompanies;
use App\Services\Contacts\PossibleDuplicateContacts;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * FEAT-239: the possible-duplicate filters and report counts answer within the statement timeout at 10,000 contacts,
 * even while the planner still believes the tables are empty (rows inserted in the test transaction are not analysed).
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->acme = $this->owner->personalOrganization();

    DB::statement("insert into contacts (organization_id, name, phone, custom_field_values, created_at, updated_at) select ?, 'Person ' || (g % 9000), '+33 6 ' || lpad((g % 9500)::text, 8, '0'), '{}', now(), now() from generate_series(1, 10000) as g", [$this->acme->id]);
    DB::statement("insert into companies (organization_id, name, created_at, updated_at) select ?, 'Company ' || (g % 1800), now(), now() from generate_series(1, 2000) as g", [$this->acme->id]);
    DB::statement('insert into company_contact (company_id, contact_id, created_at, updated_at) select ?, id, now(), now() from (select id, row_number() over (order by id) as position from contacts where organization_id = ?) as numbered where position <= 3000 or position > 9000', [
        DB::table('companies')->where('organization_id', $this->acme->id)->min('id'),
        $this->acme->id,
    ]);

    DB::statement("SET LOCAL statement_timeout = '5s'");

    $this->actingAs($this->owner);
    Filament::setTenant($this->acme);
});

it('counts the daily report groups right and fast at 10,000 contacts', function () {
    $counts = app(TenantContext::class)->run($this->acme->id, fn (): array => [
        PossibleDuplicateContacts::samePhoneGroupCount(),
        PossibleDuplicateContacts::sameNameAndCompanyGroupCount(),
        PossibleDuplicateCompanies::sameNameGroupCount(),
    ]);

    expect($counts)->toBe([500, 1000, 200]);
});

it('filters the contacts list on the same phone number right and fast', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCountTableRecords(1000);
});

it('filters the contacts list on the same name at the same company right and fast', function () {
    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY)
        ->assertCountTableRecords(2000);
});

it('filters the companies list on the same name right and fast', function () {
    Livewire::test(ListCompanies::class)
        ->filterTable('possible_duplicates', PossibleDuplicateCompanies::FILTER_SAME_NAME)
        ->assertCountTableRecords(400);
});

it('keeps another organization out of the filters at volume', function () {
    $other = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
    DB::statement("insert into contacts (organization_id, name, phone, custom_field_values, created_at, updated_at) select ?, 'Person ' || (g % 9000), '+33 6 ' || lpad((g % 9500)::text, 8, '0'), '{}', now(), now() from generate_series(1, 2000) as g", [$other->id]);

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCountTableRecords(1000);

    expect(app(TenantContext::class)->run($this->acme->id, fn (): int => PossibleDuplicateContacts::samePhoneGroupCount()))->toBe(500);
});
