<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\CompanyIndustry;
use App\Enums\ContactAttribute;
use App\Enums\MergeSide;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Exceptions\CompanyMergeRefused;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Jobs\ResyncContactSegments;
use App\Jobs\SyncSegmentMembership;
use App\Models\Activity;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Segment;
use App\Models\User;
use App\Services\Companies\CompanyMerger;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

const COMPANY_MERGE_STALE = 'One of these companies was deleted or merged in the meantime. Refresh the page and try again.';
const COMPANY_MERGE_OUT_OF_DATE = 'The merge form is out of date. Refresh the page and try again.';

/**
 * Everything a refused merge must leave alone, for the two companies: their attributes, the company_id of every linked
 * row, the pivot rows, every address and the trashed state.
 *
 * @return array<string, mixed>
 */
function companyMergeWorldState(Company ...$companies): array
{
    $ids = array_map(fn (Company $company): int => $company->id, $companies);

    return [
        'companies' => Company::withTrashed()->withoutGlobalScopes()->whereIn('id', $ids)->orderBy('id')->get()->map->getAttributes()->all(),
        'addresses' => Address::withTrashed()->withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all(),
        'activities' => Activity::withoutGlobalScopes()->orderBy('id')->pluck('company_id', 'id')->all(),
        'deals' => Deal::withoutGlobalScopes()->orderBy('id')->pluck('company_id', 'id')->all(),
        'links' => DB::table('company_contact')->orderBy('company_id')->orderBy('contact_id')->get()->map(fn (object $row): array => [$row->company_id, $row->contact_id])->all(),
    ];
}

/**
 * @return array<int, int>
 */
function companyMergeMemberIds(Segment $segment): array
{
    return $segment->contacts()->pluck('contacts.id')->sort()->values()->all();
}

function companyMergeSegmentUsing(Organization $org, string $name, Company $company, SegmentOperator $operator = SegmentOperator::BelongsToAnyOf, bool $published = true): Segment
{
    $rules = [new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::Company, null, $operator, ['values' => [$company->id]])])];
    $factory = Segment::factory()->for($org)->state(['name' => $name]);

    return $published
        ? $factory->published()->withRules($rules)->create()
        : $factory->state(['draft_rules' => collect($rules)->map(fn (SegmentRuleData $rule): array => $rule->toArray())->all()])->create();
}

/**
 * @param  array<int, SegmentConditionData>  $conditions
 */
function companyMergeConditionSegment(Organization $org, string $name, array $conditions, bool $published = true): Segment
{
    $rules = [new SegmentRuleData('rule-1', 'Rule', $conditions)];
    $factory = Segment::factory()->for($org)->state(['name' => $name]);

    return $published
        ? $factory->published()->withRules($rules)->create(['last_synced_at' => null])
        : $factory->withRules($rules)->create(['last_synced_at' => null]);
}

function companyMergeCondition(SegmentConditionType $type, SegmentOperator $operator): SegmentConditionData
{
    return SegmentConditionData::make($type, null, $operator);
}

/**
 * @return array<int, Contact>
 */
function companyMergeMovedContacts(Organization $org, Company $loser, int $count): array
{
    $contacts = Contact::factory()->count($count)->create(['organization_id' => $org->id]);

    foreach ($contacts as $contact) {
        Activity::factory()->create(['organization_id' => $org->id, 'company_id' => $loser->id, 'contact_id' => $contact->id]);
    }

    return $contacts->all();
}

beforeEach(function () {
    $this->travelTo('2026-11-26 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->userWith = function (OrganizationRole $role): User {
        $user = User::factory()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->admin = ($this->userWith)(OrganizationRole::Admin);
    $this->member = ($this->userWith)(OrganizationRole::Member);
    $this->viewer = ($this->userWith)(OrganizationRole::Viewer);

    $this->agency = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Agency']);
    $this->client = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client']);

    $this->parisAddress = Address::factory()->create(['organization_id' => $this->org->id, 'street' => '1 Main St', 'city' => 'Paris', 'zip' => '75001', 'country' => 'France']);
    $this->lyonAddress = Address::factory()->create(['organization_id' => $this->org->id, 'street' => '9 Rue Neuve', 'city' => 'Lyon', 'zip' => '69001', 'country' => 'France']);

    $this->survivor = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Globex',
        'website' => 'globex.com',
        'phone' => null,
        'billing_email' => null,
        'industry' => null,
        'employees' => 50,
        'annual_revenue' => null,
        'notes' => null,
        'company_type_id' => $this->client->id,
        'owner_id' => $this->member->id,
        'address_id' => $this->parisAddress->id,
    ]);
    $this->loser = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Globex SARL',
        'website' => 'https://www.globex.fr',
        'phone' => '+33 1 23 45 67 89',
        'billing_email' => 'billing@globex.fr',
        'industry' => CompanyIndustry::Software,
        'employees' => 0,
        'annual_revenue' => '1200000.00',
        'notes' => null,
        'company_type_id' => $this->agency->id,
        'owner_id' => $this->admin->id,
        'address_id' => $this->lyonAddress->id,
    ]);

    $this->merge = fn (array $choices = [], ?User $by = null, ?Company $survivor = null, ?Company $loser = null): Company => app(CompanyMerger::class)->merge(
        $survivor ?? $this->survivor,
        $loser ?? $this->loser,
        $choices,
        $by ?? $this->admin,
    );
    $this->trashedLoser = fn (): Company => Company::withTrashed()->find($this->loser->id);
});

describe('linked rows', function () {
    it('moves activities and deals and makes the contacts a union', function () {
        $contactActivity = Activity::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id]);
        $companyActivity = Activity::factory()->onlyOnCompany($this->loser)->create();
        $own = Activity::factory()->onlyOnCompany($this->survivor)->create();
        $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id]);
        $bystander = Company::factory()->create(['organization_id' => $this->org->id]);
        $bystanderActivity = Activity::factory()->onlyOnCompany($bystander)->create();
        $bystanderDeal = Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $bystander->id]);
        $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann']);
        $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob']);
        $cid = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Cid']);
        $eve = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Eve']);
        $this->survivor->contacts()->attach([$ann->id, $eve->id]);
        $this->loser->contacts()->attach([$ann->id, $bob->id, $cid->id]);
        $cid->delete();

        ($this->merge)();

        expect(Activity::where('company_id', $this->survivor->id)->count())->toBe(3)
            ->and(Deal::where('company_id', $this->survivor->id)->count())->toBe(1)
            ->and(Activity::where('company_id', $this->loser->id)->count())->toBe(0)
            ->and(Deal::where('company_id', $this->loser->id)->count())->toBe(0)
            ->and($contactActivity->fresh()->company_id)->toBe($this->survivor->id)
            ->and($contactActivity->fresh()->contact_id)->toBe($contactActivity->contact_id)
            ->and($companyActivity->fresh()->company_id)->toBe($this->survivor->id)
            ->and($own->fresh()->company_id)->toBe($this->survivor->id)
            ->and($deal->fresh()->company_id)->toBe($this->survivor->id)
            ->and(DB::table('company_contact')->where('company_id', $this->survivor->id)->pluck('contact_id')->sort()->values()->all())
            ->toBe(collect([$ann->id, $bob->id, $cid->id, $eve->id])->sort()->values()->all())
            ->and(DB::table('company_contact')->where('company_id', $this->survivor->id)->count())->toBe(4)
            ->and(DB::table('company_contact')->where('company_id', $this->loser->id)->count())->toBe(3)
            ->and(($this->trashedLoser)()->merge_snapshot['added_to_survivor']['contacts'])
            ->toBe(collect([$bob->id, $cid->id])->sort()->values()->all())
            ->and($bystanderActivity->fresh()->company_id)->toBe($bystander->id)
            ->and($bystanderDeal->fresh()->company_id)->toBe($bystander->id);
    });

    it('does not touch the rows of another organization', function () {
        $other = Organization::factory()->create();
        $foreignCompany = Company::factory()->create(['organization_id' => $other->id]);
        $foreignActivity = Activity::factory()->onlyOnCompany($foreignCompany)->create();

        ($this->merge)();

        expect($foreignActivity->fresh()->company_id)->toBe($foreignCompany->id);
    });

    it('queues the resync of each moved row\'s contact exactly once and snapshots the moved ids', function () {
        Segment::factory()->for($this->org)->published()->create();
        $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann']);
        $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob']);
        $dan = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Dan']);
        $bystander = Company::factory()->create(['organization_id' => $this->org->id]);
        $activities = [
            Activity::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => $ann->id]),
            Activity::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => $bob->id]),
            Activity::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => $bob->id]),
            Activity::factory()->onlyOnCompany($this->loser)->create(),
        ];
        $deals = [
            Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => $ann->id]),
            Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => null]),
        ];
        Activity::factory()->create(['organization_id' => $this->org->id, 'company_id' => $bystander->id, 'contact_id' => $dan->id]);
        Queue::fake();

        ($this->merge)();

        Queue::assertPushed(ResyncContactSegments::class, 2);
        Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $ann->id);
        Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $bob->id);
        Queue::assertNotPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $dan->id);
        expect(($this->trashedLoser)()->merge_snapshot['moved'])->toEqual([
            'activities' => collect($activities)->map->getKey()->sort()->values()->all(),
            'deals' => collect($deals)->map->getKey()->sort()->values()->all(),
            'invoices' => [],
            'quotes' => [],
            'recurring_invoices' => [],
        ]);
    });

    it('queues the resync of a contact that only has a deal on the loser', function () {
        Segment::factory()->for($this->org)->published()->create();
        $eve = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Eve']);
        Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => $eve->id]);
        Queue::fake();

        ($this->merge)();

        Queue::assertPushed(ResyncContactSegments::class, 1);
        Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $eve->id);
    });

    it('counts the limit on the distinct contacts of activities and deals together', function (int $extra) {
        $contacts = companyMergeMovedContacts($this->org, $this->loser, CompanyMerger::MAX_CONTACT_RESYNCS + $extra);
        Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => $contacts[0]->id]);
        Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id, 'contact_id' => null]);
        $callers = companyMergeConditionSegment($this->org, 'Callers', [companyMergeCondition(SegmentConditionType::Activity, SegmentOperator::HasHadActivity)]);
        $winners = companyMergeConditionSegment($this->org, 'Winners', [companyMergeCondition(SegmentConditionType::Deal, SegmentOperator::HasDeal)]);
        $atGlobex = companyMergeConditionSegment($this->org, 'At Globex', [companyMergeCondition(SegmentConditionType::Company, SegmentOperator::HasAnyCompany)]);
        $plain = companyMergeConditionSegment($this->org, 'Plain', [SegmentConditionData::make(SegmentConditionType::Attribute, ContactAttribute::Email->value, SegmentOperator::IsNotBlank)]);
        Queue::fake();

        ($this->merge)();

        Queue::assertPushed(ResyncContactSegments::class, $extra === 0 ? CompanyMerger::MAX_CONTACT_RESYNCS : 0);
        Queue::assertPushed(SyncSegmentMembership::class, $extra === 0 ? 1 : 3);
        Queue::assertPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => $job->segmentId === $atGlobex->id);
        Queue::assertNotPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => $job->segmentId === $plain->id);
        foreach ([$callers, $winners] as $segment) {
            $extra === 0
                ? Queue::assertNotPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => $job->segmentId === $segment->id)
                : Queue::assertPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => $job->segmentId === $segment->id);
        }
    })->with([
        'at the limit' => [0],
        'one above the limit' => [1],
    ]);

    it('skips drafts, unpublished segments and other organizations on the bulk path', function () {
        companyMergeMovedContacts($this->org, $this->loser, CompanyMerger::MAX_CONTACT_RESYNCS + 1);
        Segment::factory()->for($this->org)->state(['name' => 'Draft callers'])->published()->create([
            'rules' => [],
            'draft_rules' => [(new SegmentRuleData('rule-1', 'Rule', [companyMergeCondition(SegmentConditionType::Activity, SegmentOperator::HasHadActivity)]))->toArray()],
        ]);
        companyMergeConditionSegment($this->org, 'Old callers', [companyMergeCondition(SegmentConditionType::Activity, SegmentOperator::HasHadActivity)], false);
        companyMergeConditionSegment(Organization::factory()->create(), 'Their callers', [companyMergeCondition(SegmentConditionType::Activity, SegmentOperator::HasHadActivity)]);
        Queue::fake();

        ($this->merge)();

        Queue::assertNothingPushed();
    });

    it('queues a segment reached by both paths once', function () {
        companyMergeMovedContacts($this->org, $this->loser, CompanyMerger::MAX_CONTACT_RESYNCS + 1);
        $mixed = companyMergeConditionSegment($this->org, 'Mixed', [companyMergeCondition(SegmentConditionType::Company, SegmentOperator::HasAnyCompany), companyMergeCondition(SegmentConditionType::Activity, SegmentOperator::HasHadActivity)]);
        Queue::fake();

        ($this->merge)();

        Queue::assertPushed(SyncSegmentMembership::class, 1);
        Queue::assertPushed(SyncSegmentMembership::class, fn (SyncSegmentMembership $job): bool => $job->segmentId === $mixed->id);
        Queue::assertNotPushed(ResyncContactSegments::class);
    });

    it('queues nothing above the limit when no segment exists', function () {
        companyMergeMovedContacts($this->org, $this->loser, CompanyMerger::MAX_CONTACT_RESYNCS + 1);
        Queue::fake();

        ($this->merge)();

        Queue::assertNothingPushed();
    });

    it('runs the queued segment syncs for real above the limit', function () {
        $contacts = companyMergeMovedContacts($this->org, $this->loser, CompanyMerger::MAX_CONTACT_RESYNCS + 1);
        $callers = companyMergeConditionSegment($this->org, 'Callers', [companyMergeCondition(SegmentConditionType::Activity, SegmentOperator::HasHadActivity)]);
        expect(companyMergeMemberIds($callers))->toBe([]);

        ($this->merge)();

        expect(companyMergeMemberIds($callers))->toBe(collect($contacts)->map->getKey()->sort()->values()->all())
            ->and($callers->fresh()->last_synced_at?->toDateTimeString())->toBe('2026-11-26 10:00:00');
    });

    it('runs the same number of queries whatever the number of moved rows', function () {
        Segment::factory()->for($this->org)->published()->create();
        Queue::fake();
        $organizationId = $this->org->id;
        $pair = function (string $name, int $activities, int $deals) use ($organizationId): array {
            $survivor = Company::factory()->create(['organization_id' => $organizationId, 'name' => "{$name} survivor", 'notes' => null, 'address_id' => null]);
            $loser = Company::factory()->create(['organization_id' => $organizationId, 'name' => "{$name} loser", 'notes' => null, 'address_id' => null]);
            Activity::factory()->count($activities)->create(['organization_id' => $organizationId, 'company_id' => $loser->id]);
            Deal::factory()->count($deals)->state(fn (): array => [
                'contact_id' => Contact::factory()->create(['organization_id' => $organizationId])->id,
            ])->create(['organization_id' => $organizationId, 'company_id' => $loser->id]);

            return [Company::find($survivor->id), Company::find($loser->id)];
        };
        [$smallSurvivor, $smallLoser] = $pair('Small', 2, 1);
        [$bigSurvivor, $bigLoser] = $pair('Big', 40, 20);

        $queries = 0;
        $counting = false;
        DB::listen(function () use (&$queries, &$counting): void {
            if ($counting) {
                $queries++;
            }
        });
        $counts = [];

        foreach ([[$smallSurvivor, $smallLoser], [$bigSurvivor, $bigLoser]] as [$survivor, $loser]) {
            $queries = 0;
            $counting = true;
            ($this->merge)([], null, $survivor, $loser);
            $counting = false;
            $counts[] = $queries;
        }

        expect(Activity::where('company_id', $bigSurvivor->id)->count())->toBe(40)
            ->and($counts[1])->toBe($counts[0])
            ->and($counts[1])->toBeLessThan(30);
    });

    it('moves the loser\'s invoices to the survivor and snapshots their ids', function () {
        $other = Company::factory()->create(['organization_id' => $this->org->id]);
        $moved = Invoice::factory()->billedToCompany($this->loser)->create();
        $withContact = Invoice::factory()->billedToCompany($this->loser, true)->create();
        $own = Invoice::factory()->billedToCompany($this->survivor)->create();
        $bystander = Invoice::factory()->billedToCompany($other)->create();
        $contactOnly = Invoice::factory()->create(['organization_id' => $this->org->id]);
        Queue::fake();

        ($this->merge)();

        expect($moved->fresh()->company_id)->toBe($this->survivor->id)
            ->and($withContact->fresh()->company_id)->toBe($this->survivor->id)
            ->and($withContact->fresh()->contact_id)->not->toBeNull()
            ->and($own->fresh()->company_id)->toBe($this->survivor->id)
            ->and($bystander->fresh()->company_id)->toBe($other->id)
            ->and($contactOnly->fresh()->company_id)->toBeNull()
            ->and(($this->trashedLoser)()->merge_snapshot['moved']['invoices'])->toBe(collect([$moved->id, $withContact->id])->sort()->values()->all());
        Queue::assertNothingPushed();
    });

    it('never moves an invoice of another organization that points at the loser', function () {
        $globex = Organization::factory()->create();
        $foreign = Invoice::factory()->billedToCompany(Company::factory()->create(['organization_id' => $globex->id]))->create();
        DB::table('invoices')->where('id', $foreign->id)->update(['company_id' => $this->loser->id]);

        ($this->merge)();

        expect($foreign->fresh()->company_id)->toBe($this->loser->id)
            ->and(($this->trashedLoser)()->merge_snapshot['moved']['invoices'])->toBe([]);
    });

    it('moves the loser\'s quotes to the survivor and snapshots their ids', function () {
        $other = Company::factory()->create(['organization_id' => $this->org->id]);
        $moved = Quote::factory()->billedToCompany($this->loser)->create();
        $withContact = Quote::factory()->billedToCompany($this->loser, true)->create();
        $own = Quote::factory()->billedToCompany($this->survivor)->create();
        $bystander = Quote::factory()->billedToCompany($other)->create();
        $contactOnly = Quote::factory()->create(['organization_id' => $this->org->id]);
        Queue::fake();

        ($this->merge)();

        $companyIdOf = fn (Quote $quote): ?int => DB::table('quotes')->where('id', $quote->id)->value('company_id');

        expect($companyIdOf($moved))->toBe($this->survivor->id)
            ->and($companyIdOf($withContact))->toBe($this->survivor->id)
            ->and(DB::table('quotes')->where('id', $withContact->id)->value('contact_id'))->not->toBeNull()
            ->and($companyIdOf($own))->toBe($this->survivor->id)
            ->and($companyIdOf($bystander))->toBe($other->id)
            ->and($companyIdOf($contactOnly))->toBeNull()
            ->and(($this->trashedLoser)()->merge_snapshot['moved']['quotes'])->toBe(collect([$moved->id, $withContact->id])->sort()->values()->all());
        Queue::assertNothingPushed();
    });

    it('never moves a quote of another organization that points at the loser', function () {
        $globex = Organization::factory()->create();
        $foreign = Quote::factory()->billedToCompany(Company::factory()->create(['organization_id' => $globex->id]))->create();
        DB::table('quotes')->where('id', $foreign->id)->update(['company_id' => $this->loser->id]);

        ($this->merge)();

        expect(DB::table('quotes')->where('id', $foreign->id)->value('company_id'))->toBe($this->loser->id)
            ->and(($this->trashedLoser)()->merge_snapshot['moved']['quotes'])->toBe([]);
    });

    it('moves the loser\'s recurring invoice templates to the survivor and snapshots their ids', function () {
        $other = Company::factory()->create(['organization_id' => $this->org->id]);
        $moved = RecurringInvoice::factory()->billedToCompany($this->loser)->create();
        $withContact = RecurringInvoice::factory()->billedToCompany($this->loser, true)->create();
        $own = RecurringInvoice::factory()->billedToCompany($this->survivor)->create();
        $bystander = RecurringInvoice::factory()->billedToCompany($other)->create();
        $contactOnly = RecurringInvoice::factory()->create(['organization_id' => $this->org->id]);
        Queue::fake();

        ($this->merge)();

        $companyIdOf = fn (RecurringInvoice $template): ?int => DB::table('recurring_invoices')->where('id', $template->id)->value('company_id');

        expect($companyIdOf($moved))->toBe($this->survivor->id)
            ->and($companyIdOf($withContact))->toBe($this->survivor->id)
            ->and(DB::table('recurring_invoices')->where('id', $withContact->id)->value('contact_id'))->not->toBeNull()
            ->and($companyIdOf($own))->toBe($this->survivor->id)
            ->and($companyIdOf($bystander))->toBe($other->id)
            ->and($companyIdOf($contactOnly))->toBeNull()
            ->and(($this->trashedLoser)()->merge_snapshot['moved']['recurring_invoices'])->toBe(collect([$moved->id, $withContact->id])->sort()->values()->all());
        Queue::assertNothingPushed();
    });

    it('never moves a recurring invoice template of another organization that points at the loser', function () {
        $globex = Organization::factory()->create();
        $foreign = RecurringInvoice::factory()->billedToCompany(Company::factory()->create(['organization_id' => $globex->id]))->create();
        DB::table('recurring_invoices')->where('id', $foreign->id)->update(['company_id' => $this->loser->id]);

        ($this->merge)();

        expect(DB::table('recurring_invoices')->where('id', $foreign->id)->value('company_id'))->toBe($this->loser->id)
            ->and(($this->trashedLoser)()->merge_snapshot['moved']['recurring_invoices'])->toBe([]);
    });

    it('moves updated_at with the bulk update', function () {
        $this->travelTo('2026-11-20 08:00:00');
        $activity = Activity::factory()->onlyOnCompany($this->loser)->create();
        $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id]);
        $this->travelTo('2026-11-26 10:00:00');

        ($this->merge)();

        expect($activity->fresh()->company_id)->toBe($this->survivor->id)
            ->and($activity->fresh()->updated_at->toDateTimeString())->toBe('2026-11-26 10:00:00')
            ->and($deal->fresh()->company_id)->toBe($this->survivor->id)
            ->and($deal->fresh()->updated_at->toDateTimeString())->toBe('2026-11-26 10:00:00');
    });

    it('links the contacts with the same number of queries for 2 and for 40 linked contacts', function () {
        Segment::factory()->for($this->org)->published()->create();
        Queue::fake();
        $organizationId = $this->org->id;
        $pair = function (string $name, int $contacts) use ($organizationId): array {
            $survivor = Company::factory()->create(['organization_id' => $organizationId, 'name' => "{$name} survivor", 'notes' => null, 'address_id' => null]);
            $loser = Company::factory()->create(['organization_id' => $organizationId, 'name' => "{$name} loser", 'notes' => null, 'address_id' => null]);
            $loser->contacts()->attach(Contact::factory()->count($contacts)->create(['organization_id' => $organizationId])->modelKeys());

            return [Company::find($survivor->id), Company::find($loser->id)];
        };
        [$smallSurvivor, $smallLoser] = $pair('Small', 2);
        [$bigSurvivor, $bigLoser] = $pair('Big', 40);

        $queries = 0;
        $counting = false;
        DB::listen(function () use (&$queries, &$counting): void {
            if ($counting) {
                $queries++;
            }
        });
        $counts = [];

        foreach ([[$smallSurvivor, $smallLoser], [$bigSurvivor, $bigLoser]] as [$survivor, $loser]) {
            $queries = 0;
            $counting = true;
            ($this->merge)([], null, $survivor, $loser);
            $counting = false;
            $counts[] = $queries;
        }

        expect(DB::table('company_contact')->where('company_id', $smallSurvivor->id)->count())->toBe(2)
            ->and(DB::table('company_contact')->where('company_id', $bigSurvivor->id)->count())->toBe(40)
            ->and($counts[1])->toBe($counts[0]);
    });

    it('gives the new links the merge time and leaves the old links their own', function () {
        $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann']);
        $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob']);
        $this->travelTo('2026-11-20 08:00:00');
        $this->survivor->contacts()->attach($ann->id);
        $this->loser->contacts()->attach([$ann->id, $bob->id]);
        $this->travelTo('2026-11-26 10:00:00');

        ($this->merge)();

        $link = fn (Contact $contact, string $column): mixed => DB::table('company_contact')
            ->where('company_id', $this->survivor->id)->where('contact_id', $contact->id)->value($column);

        expect($link($bob, 'created_at'))->toBe('2026-11-26 10:00:00')
            ->and($link($bob, 'updated_at'))->toBe('2026-11-26 10:00:00')
            ->and($link($ann, 'created_at'))->toBe('2026-11-20 08:00:00')
            ->and($link($ann, 'updated_at'))->toBe('2026-11-20 08:00:00')
            ->and(($this->trashedLoser)()->merge_snapshot['added_to_survivor']['contacts'])->toBe([$bob->id]);
    });

    it('does not copy a forced link to a contact of another organization', function () {
        $mallory = Contact::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Mallory']);
        $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob']);
        $this->loser->contacts()->attach($bob->id);
        DB::table('company_contact')->insert(['company_id' => $this->loser->id, 'contact_id' => $mallory->id, 'created_at' => now(), 'updated_at' => now()]);

        ($this->merge)();

        expect(DB::table('company_contact')->where('company_id', $this->survivor->id)->pluck('contact_id')->all())->toBe([$bob->id])
            ->and(($this->trashedLoser)()->merge_snapshot['added_to_survivor']['contacts'])->toBe([$bob->id]);
    });

    it('adds nothing when every contact of the loser is already linked to the survivor', function () {
        $ann = Contact::factory()->create(['organization_id' => $this->org->id]);
        $bob = Contact::factory()->create(['organization_id' => $this->org->id]);
        $this->survivor->contacts()->attach([$ann->id, $bob->id]);
        $this->loser->contacts()->attach([$ann->id, $bob->id]);

        $inserts = 0;
        DB::listen(function ($query) use (&$inserts): void {
            if (str_starts_with(strtolower($query->sql), 'insert into "company_contact"')) {
                $inserts++;
            }
        });

        ($this->merge)();

        expect(DB::table('company_contact')->where('company_id', $this->survivor->id)->count())->toBe(2)
            ->and($inserts)->toBe(0)
            ->and(($this->trashedLoser)()->merge_snapshot['added_to_survivor']['contacts'])->toBe([]);
    });

    it('snapshots the linked contacts in ascending id order whatever the order they were linked in', function () {
        $contacts = Contact::factory()->count(3)->create(['organization_id' => $this->org->id])->sortBy('id')->values();
        $this->loser->contacts()->attach($contacts->reverse()->pluck('id')->all());

        ($this->merge)();

        expect(($this->trashedLoser)()->merge_snapshot['added_to_survivor']['contacts'])->toBe($contacts->pluck('id')->all());
    });
});

describe('values', function () {
    it('takes the survivor first, else the loser', function () {
        $result = ($this->merge)();

        expect($result->name)->toBe('Globex')
            ->and($result->website)->toBe('globex.com')
            ->and($result->domain)->toBe('globex.com')
            ->and($result->phone)->toBe('+33 1 23 45 67 89')
            ->and($result->industry)->toBe(CompanyIndustry::Software)
            ->and($result->employees)->toBe(50)
            ->and($result->annual_revenue)->toBe('1200000.00')
            ->and($result->company_type_id)->toBe($this->client->id)
            ->and($result->owner_id)->toBe($this->member->id)
            ->and($result->address_id)->toBe($this->parisAddress->id);
    });

    it('fills a blank survivor billing email with the loser one and keeps it in the snapshot', function () {
        $result = ($this->merge)();

        $snapshot = ($this->trashedLoser)()->merge_snapshot;

        expect($result->billing_email)->toBe('billing@globex.fr')
            ->and($snapshot['loser']['billing_email'])->toBe('billing@globex.fr')
            ->and($snapshot['survivor_before']['billing_email'])->toBeNull();
    });

    it('keeps the survivor billing email when both are set, unless the loser one is chosen', function () {
        $this->survivor->forceFill(['billing_email' => 'ap@globex.com'])->save();

        expect(($this->merge)()->billing_email)->toBe('ap@globex.com');
    });

    it('takes the loser billing email when it is chosen', function () {
        $this->survivor->forceFill(['billing_email' => 'ap@globex.com'])->save();

        expect(($this->merge)(['billing_email' => MergeSide::Loser])->billing_email)->toBe('billing@globex.fr');
    });

    it('keeps an employees count of 0 and a revenue of 0.00 on the survivor (not blank)', function () {
        $this->survivor->forceFill(['employees' => 0, 'annual_revenue' => '0.00'])->save();
        $this->loser->forceFill(['employees' => 12, 'annual_revenue' => '99.00'])->save();

        $result = ($this->merge)();

        expect($result->employees)->toBe(0)
            ->and($result->annual_revenue)->toBe('0.00');
    });

    it('takes the loser value of the chosen fields: owner, type and website included', function () {
        $result = ($this->merge)([
            'name' => MergeSide::Loser,
            'website' => MergeSide::Loser,
            'owner_id' => MergeSide::Loser,
            'company_type_id' => MergeSide::Loser,
        ]);

        expect($result->name)->toBe('Globex SARL')
            ->and($result->website)->toBe('https://www.globex.fr')
            ->and($result->domain)->toBe('globex.fr')
            ->and($result->owner_id)->toBe($this->admin->id)
            ->and($result->company_type_id)->toBe($this->agency->id);
    });

    it('takes a blank value when the chosen side is blank', function () {
        $result = ($this->merge)(['phone' => MergeSide::Survivor, 'industry' => MergeSide::Survivor]);

        expect($result->phone)->toBeNull()
            ->and($result->industry)->toBeNull();
    });

    it('keeps a deleted company type that is already on the survivor', function () {
        $this->client->delete();

        $result = ($this->merge)();

        expect($result->company_type_id)->toBe($this->client->id);
    });

    it('moves a unique custom field value without a duplicate error', function () {
        $siret = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'SIRET', 'type' => 'text', 'unique' => true]);
        $notes = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Notes2', 'type' => 'text', 'unique' => false]);
        $this->loser->forceFill(['custom_field_values' => [$siret->key => '552 100 554', $notes->key => 'from L']])->save();

        $result = ($this->merge)();

        $loser = ($this->trashedLoser)();

        expect($result->custom_field_values)->toEqual([$siret->key => '552 100 554', $notes->key => 'from L'])
            ->and($loser->custom_field_values)->toEqual([$notes->key => 'from L'])
            ->and($loser->merge_snapshot['loser']['custom_field_values'])->toEqual([$siret->key => '552 100 554', $notes->key => 'from L']);
    });

    it('lets the survivor take a chosen custom value and removes the key when the chosen side lacks it', function () {
        $plan = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Plan', 'type' => 'text', 'unique' => false]);
        $site = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Site', 'type' => 'text', 'unique' => false]);
        $this->survivor->forceFill(['custom_field_values' => [$plan->key => 'basic', $site->key => 'globex.test', 'orphan' => 'kept']])->save();
        $this->loser->forceFill(['custom_field_values' => [$plan->key => 'pro']])->save();

        $result = ($this->merge)(['custom.'.$plan->key => MergeSide::Loser, 'custom.'.$site->key => MergeSide::Loser]);

        expect($result->custom_field_values)->toEqual([$plan->key => 'pro', 'orphan' => 'kept']);
    });

    it('applies the default rule to the value of a deleted custom field and refuses to choose it', function () {
        $gone = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gone', 'type' => 'text', 'unique' => false]);
        $this->loser->forceFill(['custom_field_values' => [$gone->key => 'from L']])->save();
        $gone->delete();

        expect(fn () => ($this->merge)(['custom.'.$gone->key => MergeSide::Loser]))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_OUT_OF_DATE);

        $result = ($this->merge)();

        expect($result->custom_field_values)->toEqual([$gone->key => 'from L']);
    });
});

describe('addresses', function () {
    it('keeps the survivor address and soft-deletes the loser one, which stays as a trail', function () {
        ($this->merge)();

        expect($this->survivor->fresh()->address_id)->toBe($this->parisAddress->id)
            ->and(Address::withTrashed()->find($this->lyonAddress->id)->trashed())->toBeTrue()
            ->and(Address::find($this->parisAddress->id))->not->toBeNull()
            ->and(($this->trashedLoser)()->address_id)->toBe($this->lyonAddress->id)
            ->and(($this->trashedLoser)()->merge_snapshot['removed_address_ids'])->toBe([$this->lyonAddress->id]);
    });

    it('lets the survivor take the loser address and soft-deletes its own', function () {
        ($this->merge)(['address_id' => MergeSide::Loser]);

        $loser = ($this->trashedLoser)();

        expect($this->survivor->fresh()->address_id)->toBe($this->lyonAddress->id)
            ->and(Address::find($this->lyonAddress->id))->not->toBeNull()
            ->and(Address::withTrashed()->find($this->parisAddress->id)->trashed())->toBeTrue()
            ->and($loser->address_id)->toBeNull()
            ->and($loser->merge_snapshot['survivor_before']['address'])->toEqual(['street' => '1 Main St', 'city' => 'Paris', 'zip' => '75001', 'country' => 'France'])
            ->and($loser->merge_snapshot['removed_address_ids'])->toBe([$this->parisAddress->id]);
    });

    it('takes the loser address by default when the survivor has none', function () {
        $this->survivor->forceFill(['address_id' => null])->save();

        ($this->merge)();

        expect($this->survivor->fresh()->address_id)->toBe($this->lyonAddress->id)
            ->and(($this->trashedLoser)()->address_id)->toBeNull()
            ->and(Address::onlyTrashed()->count())->toBe(0)
            ->and(($this->trashedLoser)()->merge_snapshot['removed_address_ids'])->toBe([]);
    });

    it('does not delete an address another company still uses', function () {
        Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech', 'address_id' => $this->lyonAddress->id]);

        ($this->merge)();

        expect(Address::find($this->lyonAddress->id))->not->toBeNull()
            ->and(($this->trashedLoser)()->merge_snapshot['removed_address_ids'])->toBe([]);
    });

    it('does not delete a shared address of the survivor when it takes the loser address', function () {
        Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech', 'address_id' => $this->parisAddress->id]);

        ($this->merge)(['address_id' => MergeSide::Loser]);

        expect(Address::find($this->parisAddress->id))->not->toBeNull();
    });

    it('keeps one address when both companies share it', function () {
        $this->loser->forceFill(['address_id' => $this->parisAddress->id])->save();

        ($this->merge)();

        expect(Address::onlyTrashed()->count())->toBe(0)
            ->and($this->survivor->fresh()->address_id)->toBe($this->parisAddress->id)
            ->and(($this->trashedLoser)()->address_id)->toBeNull();
    });
});

describe('the loser', function () {
    it('is soft-deleted, linked and snapshotted', function () {
        $activity = Activity::factory()->onlyOnCompany($this->loser)->create();
        $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id]);
        $bob = Contact::factory()->create(['organization_id' => $this->org->id]);
        $ann = Contact::factory()->create(['organization_id' => $this->org->id]);
        $this->loser->contacts()->attach([$bob->id, $ann->id]);
        $this->survivor->contacts()->attach($ann->id);

        $result = ($this->merge)(['name' => MergeSide::Loser]);

        $loser = ($this->trashedLoser)();

        expect($result->name)->toBe('Globex SARL')
            ->and($result->is($this->survivor))->toBeTrue()
            ->and($loser->trashed())->toBeTrue()
            ->and($loser->merged_into_id)->toBe($this->survivor->id)
            ->and($loser->merged_by_id)->toBe($this->admin->id)
            ->and($loser->merged_at->toDateTimeString())->toBe('2026-11-26 10:00:00')
            ->and($loser->isMerged())->toBeTrue()
            ->and($loser->mergedInto->is($this->survivor))->toBeTrue()
            ->and($loser->mergedBy->is($this->admin))->toBeTrue()
            ->and($loser->merge_snapshot)->toEqual([
                'survivor_id' => $this->survivor->id,
                'loser' => [
                    'name' => 'Globex SARL',
                    'website' => 'https://www.globex.fr',
                    'phone' => '+33 1 23 45 67 89',
                    'billing_email' => 'billing@globex.fr',
                    'industry' => 'software',
                    'employees' => 0,
                    'annual_revenue' => '1200000.00',
                    'notes' => null,
                    'owner_id' => $this->admin->id,
                    'company_type_id' => $this->agency->id,
                    'address_id' => $this->lyonAddress->id,
                    'address' => ['street' => '9 Rue Neuve', 'city' => 'Lyon', 'zip' => '69001', 'country' => 'France'],
                    'custom_field_values' => [],
                ],
                'survivor_before' => [
                    'name' => 'Globex',
                    'website' => 'globex.com',
                    'phone' => null,
                    'billing_email' => null,
                    'industry' => null,
                    'employees' => 50,
                    'annual_revenue' => null,
                    'notes' => null,
                    'owner_id' => $this->member->id,
                    'company_type_id' => $this->client->id,
                    'address_id' => $this->parisAddress->id,
                    'address' => ['street' => '1 Main St', 'city' => 'Paris', 'zip' => '75001', 'country' => 'France'],
                    'custom_field_values' => [],
                ],
                'moved' => ['activities' => [$activity->id], 'deals' => [$deal->id], 'invoices' => [], 'quotes' => [], 'recurring_invoices' => []],
                'added_to_survivor' => ['contacts' => [$bob->id]],
                'removed_address_ids' => [$this->lyonAddress->id],
            ]);
    });

    it('can not be loaded through the forged merge columns of a form', function () {
        $company = new Company;
        $company->fill(['name' => 'Forged', 'merged_into_id' => $this->survivor->id, 'merged_by_id' => $this->admin->id, 'merged_at' => now(), 'merge_snapshot' => ['x' => 1]]);

        expect($company->merged_into_id)->toBeNull()
            ->and($company->merged_by_id)->toBeNull()
            ->and($company->merged_at)->toBeNull()
            ->and($company->merge_snapshot)->toBeNull();
    });

    it('is never linked to itself', function () {
        expect(fn () => DB::transaction(fn () => DB::table('companies')->where('id', $this->loser->id)->update(['merged_into_id' => $this->loser->id])))
            ->toThrow(QueryException::class, 'companies_not_merged_into_itself_check');
    });

    it('works without a tenant context', function () {
        Activity::factory()->onlyOnCompany($this->loser)->create();
        Filament::setTenant(null);

        expect(app(TenantContext::class)->id())->toBeNull();

        ($this->merge)();

        expect(Activity::withoutGlobalScopes()->where('company_id', $this->survivor->id)->count())->toBe(1)
            ->and(Company::withTrashed()->withoutGlobalScopes()->find($this->loser->id)->merged_into_id)->toBe($this->survivor->id);
    });
});

describe('segments', function () {
    it('has the right members after the merge', function (SegmentOperator $operator, array $choices, array $before, array $after) {
        $contacts = [
            'ann' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann']),
            'bob' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob']),
            'cid' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Cid']),
            'dan' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Dan']),
        ];
        $this->survivor->contacts()->attach($contacts['ann']->id);
        $this->loser->contacts()->attach([$contacts['ann']->id, $contacts['bob']->id, $contacts['cid']->id]);
        $contacts['cid']->delete();

        $values = $operator === SegmentOperator::CompanyTypeIsAnyOf ? [$this->agency->id] : [$this->survivor->id];
        $segment = Segment::factory()->for($this->org)->published()->withRules([
            new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::Company, null, $operator, ['values' => $values])]),
        ])->create();
        SyncSegmentMembership::dispatchSync($segment->id);

        $ids = fn (array $names): array => collect($names)->map(fn (string $name): int => $contacts[$name]->id)->sort()->values()->all();
        expect(companyMergeMemberIds($segment))->toBe($ids($before));

        ($this->merge)(array_map(fn (string $side): MergeSide => MergeSide::from($side), $choices));

        expect(companyMergeMemberIds($segment))->toBe($ids($after));
    })->with([
        'belongs to the survivor' => [SegmentOperator::BelongsToAnyOf, [], ['ann'], ['ann', 'bob']],
        'belongs to none of the survivor' => [SegmentOperator::BelongsToNoneOf, [], ['bob', 'dan'], ['dan']],
        'type agency, survivor takes the loser type' => [SegmentOperator::CompanyTypeIsAnyOf, ['company_type_id' => 'loser'], ['ann', 'bob'], ['ann', 'bob']],
        'type agency, survivor keeps its type' => [SegmentOperator::CompanyTypeIsAnyOf, [], ['ann', 'bob'], []],
    ]);

    it('syncs every published segment with a company condition, and only those', function () {
        $rule = fn (): array => [new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::Company, null, SegmentOperator::HasAnyCompany)])];
        $published = Segment::factory()->for($this->org)->published()->withRules($rule())->create(['last_synced_at' => null]);
        $draft = Segment::factory()->for($this->org)->withRules($rule())->create();
        $other = Segment::factory()->for(Organization::factory()->create())->published()->withRules($rule())->create(['last_synced_at' => null]);

        ($this->merge)();

        expect($published->fresh()->last_synced_at?->toDateTimeString())->toBe('2026-11-26 10:00:00')
            ->and($draft->fresh()->last_synced_at)->toBeNull()
            ->and($other->fresh()->last_synced_at)->toBeNull();
    });
});

describe('locking', function () {
    it('locks both rows in id order', function () {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        ($this->merge)();

        $locking = collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'from "companies"') && str_contains($sql, 'for update'));

        expect($locking)->toHaveCount(1)
            ->and($locking->first())->toContain('order by "id"');
    });
});

describe('refusals', function () {
    it('refuses the same company twice', function () {
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)([], null, $this->survivor, $this->survivor))->toThrow(CompanyMergeRefused::class, 'Pick two different companies to merge.');
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    });

    it('refuses a company of another organization', function () {
        $globex = Organization::factory()->create();
        $globex->members()->attach($this->admin, ['role' => OrganizationRole::Admin->value]);
        $foreign = Company::factory()->create(['organization_id' => $globex->id]);
        Activity::factory()->onlyOnCompany($foreign)->create();
        $state = companyMergeWorldState($this->survivor, $foreign);

        expect(fn () => ($this->merge)([], null, $this->survivor, $foreign))->toThrow(CompanyMergeRefused::class, 'Only companies of the same organization can be merged.');
        expect(fn () => ($this->merge)([], null, $foreign, $this->survivor))->toThrow(CompanyMergeRefused::class, 'Only companies of the same organization can be merged.');
        expect(companyMergeWorldState($this->survivor, $foreign))->toEqual($state);
    });

    it('refuses a role that can not merge', function (string $who) {
        Activity::factory()->onlyOnCompany($this->loser)->create();
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)([], $this->{$who}))->toThrow(CompanyMergeRefused::class, 'Only admins and the owner can merge companies.');
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    })->with(['member', 'viewer']);

    it('refuses a user of another organization', function () {
        $stranger = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)([], $stranger))->toThrow(CompanyMergeRefused::class, 'Only admins and the owner can merge companies.');
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    });

    it('refuses a user removed from the organization after the page was loaded', function () {
        expect($this->admin->roleIn($this->org->id))->toBe(OrganizationRole::Admin);
        $this->org->members()->detach($this->admin->id);
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)())->toThrow(CompanyMergeRefused::class, 'Only admins and the owner can merge companies.');
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    });

    it('refuses a user demoted after the role was read', function () {
        expect($this->admin->roleIn($this->org->id))->toBe(OrganizationRole::Admin);
        $this->org->members()->updateExistingPivot($this->admin->id, ['role' => OrganizationRole::Member->value]);
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)())->toThrow(CompanyMergeRefused::class, 'Only admins and the owner can merge companies.');
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    });

    it('lets the owner merge', function () {
        ($this->merge)([], $this->owner);

        expect(($this->trashedLoser)()->merged_into_id)->toBe($this->survivor->id)
            ->and(($this->trashedLoser)()->trashed())->toBeTrue();
    });

    it('refuses a forged choice', function (array $choices) {
        Activity::factory()->onlyOnCompany($this->loser)->create();
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)($choices))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_OUT_OF_DATE);
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    })->with([
        'organization_id' => [['organization_id' => MergeSide::Loser]],
        'domain' => [['domain' => MergeSide::Loser]],
        'merged_into_id' => [['merged_into_id' => MergeSide::Loser]],
        'deleted_at' => [['deleted_at' => MergeSide::Loser]],
        'a string, not a side' => [['name' => 'loser']],
        'a list' => [['name' => [MergeSide::Loser]]],
        'null' => [['name' => null]],
        'a custom field that does not exist' => [['custom.does_not_exist' => MergeSide::Loser]],
        'an empty custom key' => [['custom.' => MergeSide::Loser]],
    ]);

    it('refuses the custom field of another organization', function () {
        $foreign = CompanyCustomField::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Foreign', 'type' => 'text']);

        expect(fn () => ($this->merge)(['custom.'.$foreign->key => MergeSide::Loser]))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_OUT_OF_DATE);
    });

    it('refuses a stale pair', function (string $change) {
        $survivor = Company::find($this->survivor->id);
        $loser = Company::find($this->loser->id);
        $third = Company::factory()->create(['organization_id' => $this->org->id]);

        match ($change) {
            'loser trashed' => Company::find($this->loser->id)->delete(),
            'survivor trashed' => Company::find($this->survivor->id)->delete(),
            'loser merged elsewhere' => Company::whereKey($this->loser->id)->first()->forceFill(['merged_into_id' => $third->id])->save(),
            'survivor merged elsewhere' => Company::whereKey($this->survivor->id)->first()->forceFill(['merged_into_id' => $third->id])->save(),
        };
        Activity::factory()->onlyOnCompany($this->loser)->create();
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)([], null, $survivor, $loser))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_STALE);
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    })->with(['loser trashed', 'survivor trashed', 'loser merged elsewhere', 'survivor merged elsewhere']);

    it('refuses a pair whose rows were forced out of the organization', function () {
        $survivor = Company::find($this->survivor->id);
        $loser = Company::find($this->loser->id);
        DB::table('companies')->where('id', $this->loser->id)->update(['organization_id' => Organization::factory()->create()->id]);

        expect(fn () => ($this->merge)([], null, $survivor, $loser))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_STALE);
    });

    it('refuses the same merge twice and changes nothing the second time', function () {
        Activity::factory()->onlyOnCompany($this->loser)->count(2)->create();
        $survivor = Company::find($this->survivor->id);
        $loser = Company::find($this->loser->id);

        ($this->merge)([], null, $survivor, $loser);
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)([], null, $survivor, $loser))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_STALE);
        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state)
            ->and(Activity::where('company_id', $this->survivor->id)->count())->toBe(2);
    });

    it('refuses a merge into a company that was itself merged', function () {
        $third = Company::factory()->create(['organization_id' => $this->org->id]);
        ($this->merge)();

        expect(fn () => ($this->merge)([], null, $third, Company::withTrashed()->find($this->loser->id)))->toThrow(CompanyMergeRefused::class, COMPANY_MERGE_STALE);
    });

    it('rolls everything back when a write fails midway', function () {
        Activity::factory()->onlyOnCompany($this->loser)->create();
        Deal::factory()->create(['organization_id' => $this->org->id, 'company_id' => $this->loser->id]);
        $thrown = false;
        DB::listen(function ($query) use (&$thrown): void {
            if (! $thrown && str_starts_with($query->sql, 'update "deals"')) {
                $thrown = true;

                throw new RuntimeException('boom');
            }
        });
        $state = companyMergeWorldState($this->survivor, $this->loser);

        expect(fn () => ($this->merge)())->toThrow(RuntimeException::class, 'boom');

        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    });
});

describe('a loser used in a segment condition', function () {
    it('is refused with the segment named and nothing changed', function (SegmentOperator $operator, bool $published) {
        $segment = companyMergeSegmentUsing($this->org, 'EU leads', $this->loser, $operator, $published);
        Activity::factory()->onlyOnCompany($this->loser)->create();
        $state = companyMergeWorldState($this->survivor, $this->loser);

        try {
            ($this->merge)();
            $this->fail('The merge should have been refused.');
        } catch (CompanyMergeRefused $refused) {
            expect($refused->getMessage())->toBe('The company "Globex SARL" is used in the conditions of the segment "EU leads". Switch those conditions to "Globex" first, then merge.')
                ->and($refused->segmentIds)->toBe([$segment->id]);
        }

        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    })->with([
        'published, belongs to any of' => [SegmentOperator::BelongsToAnyOf, true],
        'published, belongs to none of' => [SegmentOperator::BelongsToNoneOf, true],
        'draft only, belongs to any of' => [SegmentOperator::BelongsToAnyOf, false],
    ]);

    it('lists every segment in name order', function () {
        $eu = companyMergeSegmentUsing($this->org, 'EU leads', $this->loser);
        $agencies = companyMergeSegmentUsing($this->org, 'Agencies', $this->loser, SegmentOperator::BelongsToNoneOf);

        try {
            ($this->merge)();
            $this->fail('The merge should have been refused.');
        } catch (CompanyMergeRefused $refused) {
            expect($refused->getMessage())->toContain('the segments "Agencies" and "EU leads"')
                ->and($refused->segmentIds)->toBe([$agencies->id, $eu->id]);
        }
    });

    it('does not block when only the survivor is used', function () {
        companyMergeSegmentUsing($this->org, 'EU leads', $this->survivor);

        ($this->merge)();

        expect(($this->trashedLoser)()->merged_into_id)->toBe($this->survivor->id);
    });

    it('is not blocked by a segment of another organization', function () {
        companyMergeSegmentUsing(Organization::factory()->create(), 'Their leads', $this->loser);

        ($this->merge)();

        expect(($this->trashedLoser)()->merged_into_id)->toBe($this->survivor->id);
    });

    it('turns a segment that started using the loser during the merge into a refusal and rolls back', function () {
        Activity::factory()->onlyOnCompany($this->loser)->create();
        $state = companyMergeWorldState($this->survivor, $this->loser);
        $created = null;
        DB::listen(function ($query) use (&$created): void {
            if ($created === null && str_starts_with($query->sql, 'update "contact_activities"')) {
                $created = companyMergeSegmentUsing($this->org, 'Late segment', $this->loser);
            }
        });

        try {
            ($this->merge)();
            $this->fail('The merge should have been refused.');
        } catch (CompanyMergeRefused $refused) {
            expect($refused->getMessage())->toContain('the segment "Late segment"')
                ->and($refused->segmentIds)->toBe([$created->id]);
        }

        expect(companyMergeWorldState($this->survivor, $this->loser))->toEqual($state);
    });

    it('does not turn another exception of the delete into a refusal', function () {
        Company::deleting(function (): never {
            throw new LogicException('not a segment problem');
        });

        try {
            expect(fn () => ($this->merge)())->toThrow(LogicException::class, 'not a segment problem');
        } finally {
            Company::flushEventListeners();
        }
    });
});

describe('restoring a merged company', function () {
    it('is refused to every role', function () {
        ($this->merge)();
        $merged = ($this->trashedLoser)();
        $plain = Company::factory()->create(['organization_id' => $this->org->id, 'deleted_at' => now()]);

        expect(Gate::forUser($this->admin)->allows('restore', $merged))->toBeFalse()
            ->and(Gate::forUser($this->owner)->allows('restore', $merged))->toBeFalse()
            ->and(Gate::forUser($this->admin)->allows('restore', $plain))->toBeTrue()
            ->and(Gate::forUser($this->owner)->allows('restore', $plain))->toBeTrue();
    });

    it('hides the restore action on the company page', function () {
        ($this->merge)();
        $this->actingAs($this->admin);

        Livewire::test(EditCompany::class, ['record' => $this->loser->id])
            ->assertActionHidden(RestoreAction::class);
    });

    it('shows the restore action of a company that was only deleted', function () {
        $plain = Company::factory()->create(['organization_id' => $this->org->id, 'deleted_at' => now()]);
        $this->actingAs($this->admin);

        Livewire::test(EditCompany::class, ['record' => $plain->id])
            ->assertActionVisible(RestoreAction::class);
    });

    it('is skipped by the bulk restore, which restores the other companies', function () {
        ($this->merge)();
        $merged = ($this->trashedLoser)();
        $plain = Company::factory()->create(['organization_id' => $this->org->id, 'deleted_at' => now()]);
        $this->actingAs($this->admin);

        Livewire::test(ListCompanies::class)
            ->filterTable('trashed', true)
            ->callTableBulkAction('restore', [$merged, $plain]);

        expect(Company::withTrashed()->find($plain->id)->trashed())->toBeFalse()
            ->and(($this->trashedLoser)()->trashed())->toBeTrue()
            ->and(($this->trashedLoser)()->merged_into_id)->toBe($this->survivor->id);
    });
});
