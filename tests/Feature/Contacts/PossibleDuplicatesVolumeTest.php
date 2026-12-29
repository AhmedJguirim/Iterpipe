<?php

use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Models\User;
use App\Services\Companies\PossibleDuplicateCompanies;
use App\Services\Contacts\PossibleDuplicateContacts;
use App\Support\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * FEAT-239: the possible-duplicate filters and report counts answer within the statement timeout at 10,000 contacts,
 * both with no statistics on the three tables ('none', as for rows that were never analysed) and with accurate ones
 * ('fresh').
 *
 * BUG-143: the truncate that opens each test resets the statistics, whatever an earlier ANALYZE left there, and locks
 * the tables until the rollback, so autovacuum cannot record "0 rows" for the uncommitted rows mid-test. It only runs
 * once the server itself confirms a testing database and a transaction is open to roll it back.
 */
dataset('statistics', ['none', 'fresh']);

beforeEach(function () {
    expect(DB::scalar('select current_database()'))->toMatch('/^'.preg_quote(TestCase::TESTING_DATABASE, '/').'(_test_\d+)?\z/')
        ->and(DB::transactionLevel())->toBeGreaterThan(0);

    DB::statement('TRUNCATE contacts, companies, company_contact CASCADE');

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

    $this->useStatistics = function (string $statistics): void {
        if ($statistics === 'fresh') {
            DB::statement('ANALYZE contacts, companies, company_contact');
        }
    };
});

it('counts the daily report groups right and fast at 10,000 contacts', function (string $statistics) {
    ($this->useStatistics)($statistics);

    $counts = app(TenantContext::class)->run($this->acme->id, fn (): array => [
        PossibleDuplicateContacts::samePhoneGroupCount(),
        PossibleDuplicateContacts::sameNameAndCompanyGroupCount(),
        PossibleDuplicateCompanies::sameNameGroupCount(),
    ]);

    expect($counts)->toBe([500, 1000, 200]);
})->with('statistics');

it('filters the contacts list on the same phone number right and fast', function (string $statistics) {
    ($this->useStatistics)($statistics);

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCountTableRecords(1000);
})->with('statistics');

it('filters the contacts list on the same name at the same company right and fast', function (string $statistics) {
    ($this->useStatistics)($statistics);

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_NAME_AT_COMPANY)
        ->assertCountTableRecords(2000);
})->with('statistics');

it('filters the companies list on the same name right and fast', function (string $statistics) {
    ($this->useStatistics)($statistics);

    Livewire::test(ListCompanies::class)
        ->filterTable('possible_duplicates', PossibleDuplicateCompanies::FILTER_SAME_NAME)
        ->assertCountTableRecords(400);
})->with('statistics');

it('keeps another organization out of the filters at volume', function (string $statistics) {
    $other = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
    DB::statement("insert into contacts (organization_id, name, phone, custom_field_values, created_at, updated_at) select ?, 'Person ' || (g % 9000), '+33 6 ' || lpad((g % 9500)::text, 8, '0'), '{}', now(), now() from generate_series(1, 2000) as g", [$other->id]);

    ($this->useStatistics)($statistics);

    Livewire::test(ListContacts::class)
        ->filterTable('possible_duplicates', PossibleDuplicateContacts::FILTER_SAME_PHONE)
        ->assertCountTableRecords(1000);

    expect(app(TenantContext::class)->run($this->acme->id, fn (): int => PossibleDuplicateContacts::samePhoneGroupCount()))->toBe(500);
})->with('statistics');

it('runs on the statistics it asked for', function (string $statistics, int $companies, int $links, int $contacts) {
    ($this->useStatistics)($statistics);

    $tuples = collect(DB::select("select relname, reltuples from pg_class where oid in ('companies'::regclass, 'company_contact'::regclass, 'contacts'::regclass)"))
        ->mapWithKeys(fn (object $table): array => [$table->relname => (int) $table->reltuples])
        ->all();

    expect($tuples)->toEqual(['companies' => $companies, 'company_contact' => $links, 'contacts' => $contacts]);
})->with([
    'none' => ['none', -1, -1, -1],
    'fresh' => ['fresh', 2000, 4000, 10000],
]);

it('keeps another session from changing the statistics during the test', function (string $table) {
    config(['database.connections.statistics_probe' => config('database.connections.pgsql')]);

    try {
        DB::connection('statistics_probe')->statement("SET lock_timeout = '200ms'");

        expect(fn () => DB::connection('statistics_probe')->statement('ANALYZE '.$table))
            ->toThrow(QueryException::class, 'SQLSTATE[55P03]');
    } finally {
        DB::purge('statistics_probe');
    }
})->with(['contacts', 'companies', 'company_contact']);
