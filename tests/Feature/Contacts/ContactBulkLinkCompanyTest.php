<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Jobs\ResyncContactSegments;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Alice Martin']);
    $this->org = $this->alice->personalOrganization();
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Stone']);
    $this->vera = User::factory()->onboardingCompleted()->create(['name' => 'Vera Viewer']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->org->members()->attach($this->vera, ['role' => OrganizationRole::Viewer->value]);
    $this->eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Eve Other']);

    $this->actingAs($this->bob);
    Filament::setTenant($this->org->fresh());

    $this->acme = Company::factory()->for($this->org)->create(['name' => 'Acme', 'website' => 'https://acme.com']);
    $this->globex = Company::factory()->for($this->org)->create(['name' => 'Globex', 'website' => null]);
    $this->spyCorp = Company::factory()->for($this->eve->personalOrganization())->create(['name' => 'Spy Corp']);

    $this->contact = fn (string $name, array $attributes = []): Contact => Contact::factory()
        ->for($this->org)
        ->create(['name' => $name, ...$attributes]);

    $this->linkToCompany = fn (array $contacts, Company $company, ?Testable $page = null): Testable => ($page ?? Livewire::test(ListContacts::class))
        ->set('selectedTableRecords', array_map(fn (Contact $contact): string => (string) $contact->id, $contacts))
        ->call('mountAction', 'linkToCompany', [], ['table' => true, 'bulk' => true])
        ->fillForm(['company_id' => $company->id])
        ->call('callMountedAction');

    $this->window = fn (Contact $contact): Testable => Livewire::test(ListContacts::class)
        ->set('selectedTableRecords', [(string) $contact->id])
        ->call('mountAction', 'linkToCompany', [], ['table' => true, 'bulk' => true]);
});

afterEach(function () {
    Filament::setTenant(null);
});

/**
 * @return array<int, string>
 */
function linkCompanyNamesOf(Contact $contact): array
{
    return DB::table('company_contact')
        ->join('companies', 'companies.id', '=', 'company_contact.company_id')
        ->where('company_contact.contact_id', $contact->id)
        ->orderBy('companies.name')
        ->pluck('companies.name')
        ->all();
}

/**
 * @param  array<int, int>  $companyIds
 */
function linkCompanySegment(string $name, SegmentOperator $operator, array $companyIds = []): Segment
{
    $payload = $companyIds === [] ? [] : ['values' => $companyIds];

    return Segment::factory()->for(test()->org)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::Company, null, $operator, $payload)]),
    ])->create(['name' => $name]);
}

/**
 * @return array<int, int>
 */
function linkCompanyMemberIds(Segment $segment): array
{
    return DB::table('contact_segment')
        ->where('segment_id', $segment->id)
        ->orderBy('contact_id')
        ->pluck('contact_id')
        ->all();
}

/**
 * The options the company field offers, and what it finds for a typed text.
 *
 * @return array<int, string>
 */
function linkCompanyFieldOptions(Testable $page, ?string $search = null): array
{
    return (function () use ($search): array {
        $field = $this->getMountedActionSchema()->getFlatFields()['company_id'];

        return $search === null ? $field->getOptions() : $field->getSearchResults($search);
    })->call($page->instance());
}

test('contacts are linked and keep their other companies', function () {
    $ada = ($this->contact)('Ada');
    $ada->companies()->attach($this->globex->id);
    $ben = ($this->contact)('Ben');
    $this->travelTo('2026-02-01 09:00:00');

    ($this->linkToCompany)([$ada, $ben], $this->acme)->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect(linkCompanyNamesOf($ada))->toBe(['Acme', 'Globex'])
        ->and(linkCompanyNamesOf($ben))->toBe(['Acme'])
        ->and(DB::table('company_contact')->where('company_id', $this->acme->id)->pluck('created_at')->all())->toBe(['2026-02-01 09:00:00', '2026-02-01 09:00:00'])
        ->and($notification->getTitle())->toBe('Linked 2 contacts to Acme')
        ->and($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBeNull();
});

test('contacts already linked are counted apart and their link is untouched', function () {
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben');
    $this->travelTo('2026-01-05 10:00:00');
    $ada->companies()->attach($this->acme->id);
    $this->travelTo('2026-03-01 08:00:00');

    ($this->linkToCompany)([$ada, $ben], $this->acme);

    $notification = sentFilamentNotifications()->sole();
    $link = DB::table('company_contact')->where('contact_id', $ada->id)->get();

    expect($notification->getTitle())->toBe('Linked 1 contact to Acme')
        ->and($notification->getBody())->toBe('1 contact was already linked.')
        ->and($link)->toHaveCount(1)
        ->and($link[0]->created_at)->toBe('2026-01-05 10:00:00')
        ->and($link[0]->updated_at)->toBe('2026-01-05 10:00:00');
});

test('a contact that must not change is not linked', function (string $state) {
    $ada = ($this->contact)('Ada');
    $factory = Contact::factory()->for($this->org);
    $zed = match ($state) {
        'deleted' => $factory->create(['deleted_at' => now()]),
        'merged into Ada' => $factory->mergedInto($ada)->create(),
        'erased' => $factory->erased()->create(),
        'merged but not deleted' => $factory->mergedInto($ada)->create(['deleted_at' => null]),
        'erased but not deleted' => $factory->erased()->create(['deleted_at' => null]),
    };

    ($this->linkToCompany)([$ada, $zed], $this->acme, Livewire::test(ListContacts::class)->filterTable('trashed', true));

    $notification = sentFilamentNotifications()->sole();

    expect(linkCompanyNamesOf($ada))->toBe(['Acme'])
        ->and(linkCompanyNamesOf($zed))->toBe([])
        ->and($notification->getTitle())->toBe('Linked 1 contact to Acme')
        ->and($notification->getBody())->toBe('1 contact was left unchanged: it is deleted, merged or erased.');
})->with(['deleted', 'merged into Ada', 'erased', 'merged but not deleted', 'erased but not deleted']);

test('already linked and left unchanged contacts are both reported', function () {
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben');
    $cleo = ($this->contact)('Cleo');
    $this->acme->contacts()->attach([$ben->id, $cleo->id]);
    $zed = ($this->contact)('Zed', ['deleted_at' => now()]);
    $yan = ($this->contact)('Yan', ['deleted_at' => now()]);

    ($this->linkToCompany)([$ada, $ben, $cleo, $zed, $yan], $this->acme, Livewire::test(ListContacts::class)->filterTable('trashed', true));

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Linked 1 contact to Acme')
        ->and($notification->getBody())->toBe('2 contacts were already linked. 2 contacts were left unchanged: they are deleted, merged or erased.');
});

test('nothing to link is a warning', function () {
    $ada = ($this->contact)('Ada');
    $ada->companies()->attach($this->acme->id);

    ($this->linkToCompany)([$ada], $this->acme);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was linked')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('1 contact was already linked.')
        ->and(linkCompanyNamesOf($ada))->toBe(['Acme']);
});

test('a contact deleted after the window opened is no longer in the list', function () {
    $ada = ($this->contact)('Ada');

    $page = ($this->window)($ada)->fillForm(['company_id' => $this->acme->id]);
    $ada->delete();
    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No contact was linked')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('The selected contacts are no longer in this list.')
        ->and(linkCompanyNamesOf($ada))->toBe([]);
});

test('company segments follow the new links', function () {
    $atAcme = linkCompanySegment('At Acme', SegmentOperator::BelongsToAnyOf, [$this->acme->id]);
    $noCompany = linkCompanySegment('No company', SegmentOperator::HasNoCompany);
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben');
    $ben->companies()->attach($this->acme->id);
    ResyncContactSegments::dispatchForContacts($this->org->id, [$ben->id]);
    $cleo = ($this->contact)('Cleo');

    expect(linkCompanyMemberIds($atAcme))->toBe([$ben->id])
        ->and(linkCompanyMemberIds($noCompany))->toBe([$ada->id, $cleo->id]);

    ($this->linkToCompany)([$ada, $ben], $this->acme);

    expect(linkCompanyMemberIds($atAcme))->toBe([$ada->id, $ben->id])
        ->and(linkCompanyMemberIds($noCompany))->toBe([$cleo->id]);
});

test('only the newly linked contacts are resynced', function () {
    linkCompanySegment('At Acme', SegmentOperator::BelongsToAnyOf, [$this->acme->id]);
    $ada = ($this->contact)('Ada');
    $ben = ($this->contact)('Ben');
    $ben->companies()->attach($this->acme->id);
    Queue::fake();

    ($this->linkToCompany)([$ada, $ben], $this->acme);

    Queue::assertPushed(ResyncContactSegments::class, 1);
    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $ada->id);
});

test('select all follows the filters and the deselected rows', function () {
    $ada = ($this->contact)('Ada', ['owner_id' => $this->bob->id]);
    $ben = ($this->contact)('Ben', ['owner_id' => $this->bob->id]);
    $cleo = ($this->contact)('Cleo', ['owner_id' => $this->alice->id]);

    Livewire::test(ListContacts::class)
        ->filterTable('owner_id', $this->bob->id)
        ->set('isTrackingDeselectedTableRecords', true)
        ->set('deselectedTableRecords', [(string) $ben->id])
        ->call('mountAction', 'linkToCompany', [], ['table' => true, 'bulk' => true])
        ->fillForm(['company_id' => $this->acme->id])
        ->call('callMountedAction');

    expect(linkCompanyNamesOf($ada))->toBe(['Acme'])
        ->and(linkCompanyNamesOf($ben))->toBe([])
        ->and(linkCompanyNamesOf($cleo))->toBe([])
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Linked 1 contact to Acme');
});

test('the field offers the live companies of the organization', function () {
    $this->globex->delete();
    Company::factory()->for($this->org)->mergedInto($this->acme)->create(['name' => 'Old Acme', 'deleted_at' => null]);

    $page = ($this->window)(($this->contact)('Ada'));

    expect(linkCompanyFieldOptions($page))->toBe([$this->acme->id => 'Acme (acme.com)'])
        ->and(linkCompanyFieldOptions($page, 'spy'))->toBe([])
        ->and(linkCompanyFieldOptions($page, 'globex'))->toBe([])
        ->and(linkCompanyFieldOptions($page, 'old'))->toBe([])
        ->and(linkCompanyFieldOptions($page, "' OR 1=1 --"))->toBe([])
        ->and(linkCompanyFieldOptions($page, 'ACM'))->toBe([$this->acme->id => 'Acme (acme.com)']);
});

test('the search finds a company beyond the first 50 and takes the typed text literally', function () {
    foreach (range(1, 51) as $number) {
        Company::factory()->for($this->org)->create(['name' => sprintf('Aaa %02d', $number), 'website' => null]);
    }
    $ada = ($this->contact)('Ada');

    $page = ($this->window)($ada);
    $options = linkCompanyFieldOptions($page);

    expect($options)->toHaveCount(50)
        ->and(array_values($options)[0])->toBe('Aaa 01')
        ->and(array_values($options)[49])->toBe('Aaa 50')
        ->and($options)->not->toHaveKey($this->globex->id)
        ->and(linkCompanyFieldOptions($page, 'Aaa'))->toHaveCount(50)
        ->and(linkCompanyFieldOptions($page, 'GLOB'))->toBe([$this->globex->id => 'Globex'])
        ->and(linkCompanyFieldOptions($page, 'acme.com'))->toBe([$this->acme->id => 'Acme (acme.com)'])
        ->and(linkCompanyFieldOptions($page, '%'))->toBe([])
        ->and(linkCompanyFieldOptions($page, '_'))->toBe([]);

    $page->fillForm(['company_id' => $this->globex->id])->call('callMountedAction');

    expect(linkCompanyNamesOf($ada))->toBe(['Globex']);
});

test('a percent sign, an underscore and a backslash are found as typed', function (string $name, string $search) {
    $company = Company::factory()->for($this->org)->create(['name' => $name, 'website' => null]);

    $page = ($this->window)(($this->contact)('Ada'));

    expect(linkCompanyFieldOptions($page, $search))->toBe([$company->id => $name]);
})->with([
    'percent' => ['50% Off', '%'],
    'underscore' => ['Under_score', '_'],
    'backslash' => ['Back\\Slash', 'k\\s'],
]);

test('two companies with one name are told apart by their domain', function () {
    $other = Company::factory()->for($this->org)->create(['name' => 'Acme', 'website' => 'https://acme.io']);

    $page = ($this->window)(($this->contact)('Ada'));

    expect(array_slice(linkCompanyFieldOptions($page), 0, 2, true))->toBe([
        $this->acme->id => 'Acme (acme.com)',
        $other->id => 'Acme (acme.io)',
    ]);
});

test('a large selection costs one insert', function (int $count) {
    $contacts = Contact::factory()->for($this->org)->count($count)->create();
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        if (str_starts_with($query->sql, 'insert into "company_contact"')) {
            $inserts++;
        }
    });

    ($this->linkToCompany)($contacts->all(), $this->acme);

    expect($inserts)->toBe(1)
        ->and(DB::table('company_contact')->where('company_id', $this->acme->id)->count())->toBe($count);
})->with([5, 50]);

test('the contacts are locked before the company, both inside the transaction', function () {
    $ada = ($this->contact)('Ada');
    $queries = [];
    $outerLevel = DB::transactionLevel();
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
    });

    ($this->linkToCompany)([$ada], $this->acme);

    $position = fn (Closure $matches): int|false => array_search(true, array_map(fn (array $query): bool => $matches($query['sql']), $queries), true);
    $contacts = $position(fn (string $sql): bool => str_contains($sql, 'from "contacts"') && str_ends_with($sql, 'for no key update'));
    $company = $position(fn (string $sql): bool => str_contains($sql, 'from "companies"') && str_ends_with($sql, 'for share'));
    $links = $position(fn (string $sql): bool => str_starts_with($sql, 'select "contact_id" from "company_contact"'));
    $insert = $position(fn (string $sql): bool => str_starts_with($sql, 'insert into "company_contact"'));

    expect($contacts)->toBeInt()
        ->and($company)->toBeInt()
        ->and($links)->toBeInt()
        ->and($insert)->toBeInt()
        ->and($contacts)->toBeLessThan($company)
        ->and($company)->toBeLessThan($links)
        ->and($links)->toBeLessThan($insert)
        ->and($queries[$contacts]['sql'])->toContain('order by "id" asc')
        ->and($queries[$contacts]['level'])->toBe($outerLevel + 1)
        ->and($queries[$insert]['level'])->toBe($outerLevel + 1);
});

test('who sees the action', function (OrganizationRole $role, bool $visible) {
    $user = $this->alice;

    if ($role !== OrganizationRole::Owner) {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
    }

    $this->actingAs($user);

    $page = Livewire::test(ListContacts::class);

    $visible ? $page->assertTableBulkActionVisible('linkToCompany') : $page->assertTableBulkActionHidden('linkToCompany');
})->with([
    'owner' => [OrganizationRole::Owner, true],
    'admin' => [OrganizationRole::Admin, true],
    'member' => [OrganizationRole::Member, true],
    'viewer' => [OrganizationRole::Viewer, false],
]);
