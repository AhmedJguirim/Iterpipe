<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\CompanyIndustry;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Exceptions\CompanyMergeRefused;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Segments\SegmentResource;
use App\Models\Activity;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\User;
use App\Services\Companies\CompanyMerger;
use App\Support\NotificationText;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

const COMPANY_MERGE_UI_STALE = 'One of these companies was deleted or merged in the meantime. Refresh the page and try again.';
/**
 * The "Not merged" notification the page sent, as the array Filament renders from.
 *
 * @return array<string, mixed>
 */
function companyMergeUiSentNotification(): array
{
    $component = sentFilamentNotifications();

    return $component->first(fn (Notification $notification): bool => $notification->getTitle() === 'Not merged')->toArray();
}

const COMPANY_MERGE_UI_TWO = 'Select exactly two companies to merge.';

beforeEach(function () {
    $this->travelTo('2026-11-27 10:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olive Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->userWith = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->admin = ($this->userWith)(OrganizationRole::Admin, 'Adam Admin');
    $this->member = ($this->userWith)(OrganizationRole::Member, 'Mia Member');
    $this->viewer = ($this->userWith)(OrganizationRole::Viewer, 'Vic Viewer');

    $this->agency = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Agency']);
    $this->client = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => 'Client']);
    $this->paris = Address::factory()->create(['organization_id' => $this->org->id, 'street' => '1 Main St', 'city' => 'Paris', 'zip' => '75001', 'country' => 'France']);
    $this->lyon = Address::factory()->create(['organization_id' => $this->org->id, 'street' => '9 Rue Neuve', 'city' => 'Lyon', 'zip' => '69001', 'country' => 'France']);

    $this->a = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Globex',
        'website' => 'https://globex.test',
        'phone' => null,
        'industry' => CompanyIndustry::Software,
        'employees' => 12,
        'annual_revenue' => '1200000.00',
        'notes' => null,
        'company_type_id' => $this->agency->id,
        'address_id' => $this->paris->id,
        'owner_id' => $this->member->id,
        'created_at' => '2026-11-01 09:00:00',
    ]);
    $this->b = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Globex SARL',
        'website' => 'https://globex.fr',
        'phone' => '+33 1 23 45 67 89',
        'industry' => CompanyIndustry::Software,
        'employees' => 40,
        'annual_revenue' => null,
        'notes' => null,
        'company_type_id' => $this->client->id,
        'address_id' => $this->lyon->id,
        'owner_id' => $this->admin->id,
        'created_at' => '2026-11-20 09:00:00',
    ]);
    $this->c = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Third Corp',
        'notes' => null,
        'created_at' => '2026-11-10 09:00:00',
    ]);

    config(['companies.merge_max_moved_rows' => 3]);

    $this->actingAs($this->admin);

    $this->list = fn () => Livewire::test(ListCompanies::class);

    $this->defaultsA = fn (): array => [
        'survivor' => (string) $this->a->id,
        'values' => [
            'name' => (string) $this->a->id,
            'website' => (string) $this->a->id,
            'phone' => (string) $this->b->id,
            'employees' => (string) $this->a->id,
            'annual_revenue' => (string) $this->a->id,
            'owner_id' => (string) $this->a->id,
            'company_type_id' => (string) $this->a->id,
            'address_id' => (string) $this->a->id,
        ],
    ];

    $this->defaultsB = fn (): array => [
        'survivor' => (string) $this->b->id,
        'values' => [
            'name' => (string) $this->b->id,
            'website' => (string) $this->b->id,
            'phone' => (string) $this->b->id,
            'employees' => (string) $this->b->id,
            'annual_revenue' => (string) $this->a->id,
            'owner_id' => (string) $this->b->id,
            'company_type_id' => (string) $this->b->id,
            'address_id' => (string) $this->b->id,
        ],
    ];

    $this->world = fn (): array => [
        'companies' => Company::withTrashed()->withoutGlobalScopes()->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->orderBy('id')->get()->map->getAttributes()->all(),
        'addresses' => Address::withTrashed()->withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all(),
        'activities' => Activity::withoutGlobalScopes()->orderBy('id')->pluck('company_id', 'id')->all(),
        'deals' => Deal::withoutGlobalScopes()->orderBy('id')->pluck('company_id', 'id')->all(),
        'links' => DB::table('company_contact')->orderBy('company_id')->orderBy('contact_id')->get()->map(fn (object $row): array => [$row->company_id, $row->contact_id])->all(),
    ];

    $this->modalHtml = fn ($page): string => (fn () => $this->getMountedActionSchema()->toHtml())->call($page->instance());

    $this->notMerged = fn (string $body): Notification => Notification::make()->title('Not merged')->body($body)->danger();

    $this->rowsOn = function (Company $company, int $activities, int $deals): void {
        Activity::factory()->count($activities)->onlyOnCompany($company)->create(['user_id' => $this->admin->id]);
        Deal::factory()->count($deals)->create(['organization_id' => $this->org->id, 'company_id' => $company->id, 'created_by' => $this->admin->id]);
    };

    $this->customField = fn (string $name, bool $unique = false): CompanyCustomField => CompanyCustomField::factory()->create([
        'organization_id' => $this->org->id,
        'name' => $name,
        'type' => 'text',
        'unique' => $unique,
    ]);

    $this->segmentUsing = function (string $name, Company $company, bool $published = true): Segment {
        $rules = [new SegmentRuleData('rule-1', 'Rule', [SegmentConditionData::make(SegmentConditionType::Company, null, SegmentOperator::BelongsToAnyOf, ['values' => [$company->id]])])];
        $factory = Segment::factory()->for($this->org)->state(['name' => $name]);

        return $published
            ? $factory->published()->withRules($rules)->create()
            : $factory->state(['draft_rules' => collect($rules)->map(fn (SegmentRuleData $rule): array => $rule->toArray())->all()])->create();
    };
});

describe('who sees the action', function () {
    it('renders the list with the merge action', function () {
        ($this->list)()
            ->assertOk()
            ->assertTableBulkActionExists('merge')
            ->assertTableBulkActionHasLabel('merge', 'Merge');
    });

    it('is shown to admins and the owner only', function (string $user, bool $visible) {
        $this->actingAs($this->{$user});
        Filament::setTenant($this->org);

        $page = ($this->list)();

        $visible ? $page->assertTableBulkActionVisible('merge') : $page->assertTableBulkActionHidden('merge');
    })->with([
        'owner' => ['owner', true],
        'admin' => ['admin', true],
        'member' => ['member', false],
        'viewer' => ['viewer', false],
    ]);
});

describe('the modal', function () {
    it('opens with the defaults of the oldest company', function () {
        $page = ($this->list)()->mountTableBulkAction('merge', [$this->b, $this->a]);

        $page->assertTableBulkActionDataSet(($this->defaultsA)())->assertTableBulkActionMounted('merge');

        $html = ($this->modalHtml)($page);

        expect($html)->toContain('Globex')->toContain('Globex SARL')->toContain('https://globex.test')->toContain('https://globex.fr')
            ->toContain('1,200,000')->toContain('(empty)')
            ->toContain('1 Main St, 75001 Paris, France')->toContain('9 Rue Neuve, 69001 Lyon, France')
            ->toContain('Agency')->toContain('Client')->toContain('Mia Member')->toContain('Adam Admin')
            ->not->toContain('values.industry')->not->toContain('values.notes');
    });

    it('resets the values when the survivor changes, blank fields default to the older company', function () {
        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $page->setTableBulkActionData(['survivor' => (string) $this->b->id])
            ->assertTableBulkActionDataSet(($this->defaultsB)());
    });

    it('does not list two rows with the same address text', function () {
        $twin = Address::factory()->create(['organization_id' => $this->org->id, 'street' => '1 Main St', 'city' => 'Paris', 'zip' => '75001', 'country' => 'France']);
        $this->b->forceFill(['address_id' => $twin->id])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        expect(($this->modalHtml)($page))->not->toContain('values.address_id');
    });

    it('treats employees 0 as a value and not as blank', function () {
        $this->a->forceFill(['employees' => 0])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $defaults = ($this->defaultsA)();

        $page->assertTableBulkActionDataSet($defaults);

        expect(($this->modalHtml)($page))->toContain('values.employees');
    });

    it('says so when the two companies are identical', function () {
        $this->b->forceFill([
            'name' => $this->a->name, 'website' => $this->a->website, 'phone' => null, 'employees' => 12, 'annual_revenue' => '1200000.00',
            'company_type_id' => $this->agency->id, 'address_id' => $this->paris->id, 'owner_id' => $this->member->id,
        ])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        expect(($this->modalHtml)($page))->toContain('The two companies have the same values in every field.')
            ->not->toContain('values.name');
    });

    it('lists a live custom field with its formatted values and skips a deleted one', function () {
        $code = ($this->customField)('Account code');
        $old = ($this->customField)('Old');
        $this->a->forceFill(['custom_field_values' => [$code->key => 'AC-1', $old->key => 'x']])->save();
        $this->b->forceFill(['custom_field_values' => [$old->key => 'y']])->save();
        $old->delete();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $defaults = ($this->defaultsA)();
        $defaults['values']['custom'] = [$code->key => (string) $this->a->id];

        $page->assertTableBulkActionDataSet($defaults);

        expect(($this->modalHtml)($page))->toContain('Account code')->toContain('AC-1')->not->toContain($old->key);
    });

    it('shows a company name with HTML as text', function (string $payload) {
        $this->b->forceFill(['name' => $payload])->save();

        $page = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        SecurityPayloads::assertHtmlIsInert(($this->modalHtml)($page), $payload);
    })->with(SecurityPayloads::xss());
});

describe('merging', function () {
    it('merges with the defaults', function () {
        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)())
            ->assertHasNoTableBulkActionErrors()
            ->assertNotified(Notification::make()->title('Companies merged')->body('Globex SARL was merged into Globex.')->success())
            ->assertDispatched('deselectAllTableRecords');

        $b = Company::withTrashed()->find($this->b->id);
        $a = $this->a->fresh();

        expect($b->trashed())->toBeTrue()
            ->and($b->merged_into_id)->toBe($this->a->id)
            ->and($b->merged_by_id)->toBe($this->admin->id)
            ->and($a->phone)->toBe('+33 1 23 45 67 89')
            ->and($a->employees)->toBe(12)
            ->and($a->company_type_id)->toBe($this->agency->id)
            ->and($a->address_id)->toBe($this->paris->id)
            ->and($a->owner_id)->toBe($this->member->id);
    });

    it('keeps the newer company with the older one\'s name and address', function () {
        $data = ($this->defaultsB)();
        $data['values']['name'] = (string) $this->a->id;
        $data['values']['address_id'] = (string) $this->a->id;

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], $data)
            ->assertNotified(Notification::make()->title('Companies merged')->body('Globex was merged into Globex.')->success());

        $a = Company::withTrashed()->find($this->a->id);
        $b = $this->b->fresh();

        expect($a->trashed())->toBeTrue()
            ->and($a->merged_into_id)->toBe($this->b->id)
            ->and($b->name)->toBe('Globex')
            ->and($b->address_id)->toBe($this->paris->id)
            ->and($b->phone)->toBe('+33 1 23 45 67 89');
    });

    it('moves the linked rows to the survivor', function () {
        ($this->rowsOn)($this->b, 1, 1);
        $ann = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ann']);
        $this->b->contacts()->attach($ann);
        $activity = Activity::withoutGlobalScopes()->where('company_id', $this->b->id)->firstOrFail();
        $deal = Deal::withoutGlobalScopes()->where('company_id', $this->b->id)->firstOrFail();

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());

        expect($activity->fresh()->company_id)->toBe($this->a->id)
            ->and($deal->fresh()->company_id)->toBe($this->a->id)
            ->and($this->a->fresh()->contacts->pluck('id')->all())->toContain($ann->id);
    });

    it('lets the owner merge', function () {
        $this->actingAs($this->owner);
        Filament::setTenant($this->org);

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());

        expect(Company::withTrashed()->find($this->b->id)->merged_into_id)->toBe($this->a->id);
    });

    it('sends the side of every choice from the server', function () {
        $seen = null;
        $this->mock(CompanyMerger::class)
            ->shouldReceive('merge')
            ->once()
            ->andReturnUsing(function (Company $survivor, Company $loser, array $choices) use (&$seen): Company {
                $seen = [$survivor->id, $loser->id, array_map(fn ($side) => $side->value, $choices)];

                return $survivor;
            });

        $data = ($this->defaultsB)();
        $data['values']['name'] = (string) $this->a->id;

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], $data);

        expect($seen)->toBe([$this->b->id, $this->a->id, [
            'name' => 'loser',
            'website' => 'survivor',
            'phone' => 'survivor',
            'employees' => 'survivor',
            'annual_revenue' => 'loser',
            'owner_id' => 'survivor',
            'company_type_id' => 'survivor',
            'address_id' => 'survivor',
        ]]);
    });
});

describe('the threshold', function () {
    it('merges a loser exactly at the threshold', function () {
        ($this->rowsOn)($this->b, 2, 1);

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());

        expect(Company::withTrashed()->find($this->b->id)->merged_into_id)->toBe($this->a->id);
    });

    it('refuses a loser over the threshold and keeps the modal open, then merges the other way', function () {
        ($this->rowsOn)($this->b, 3, 1);
        ($this->rowsOn)($this->a, 1, 0);
        $state = ($this->world)();

        $page = ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData(($this->defaultsA)())
            ->callMountedTableBulkAction()
            ->assertNotified(($this->notMerged)('"Globex SARL" has 4 activities and deals, more than the 3 a merge can move at once. Keep "Globex SARL" instead: the other company\'s records then move to it.'))
            ->assertTableBulkActionHalted('merge')
            ->assertNotDispatched('deselectAllTableRecords');

        expect(($this->world)())->toEqual($state);

        $page->setTableBulkActionData(($this->defaultsB)())->callMountedTableBulkAction();

        $a = Company::withTrashed()->find($this->a->id);

        expect($a->merged_into_id)->toBe($this->b->id)
            ->and(Activity::withoutGlobalScopes()->where('company_id', $this->b->id)->count() + Deal::withoutGlobalScopes()->where('company_id', $this->b->id)->count())->toBe(5);
    });

    it('offers to keep the other company when the survivor is exactly at the threshold', function () {
        ($this->rowsOn)($this->a, 3, 0);
        ($this->rowsOn)($this->b, 3, 1);
        $state = ($this->world)();

        ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData(($this->defaultsA)())
            ->callMountedTableBulkAction()
            ->assertNotified(($this->notMerged)('"Globex SARL" has 4 activities and deals, more than the 3 a merge can move at once. Keep "Globex SARL" instead: the other company\'s records then move to it.'))
            ->assertTableBulkActionHalted('merge')
            ->assertNotDispatched('deselectAllTableRecords');

        expect(($this->world)())->toEqual($state);
    });

    it('counts the loser and not the survivor', function () {
        ($this->rowsOn)($this->a, 4, 0);
        ($this->rowsOn)($this->b, 1, 0);

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());

        expect(Company::withTrashed()->find($this->b->id)->merged_into_id)->toBe($this->a->id);
    });

    it('refuses when both companies are over the threshold', function () {
        ($this->rowsOn)($this->a, 4, 0);
        ($this->rowsOn)($this->b, 4, 0);
        $state = ($this->world)();

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)())
            ->assertNotified(($this->notMerged)('"Globex" and "Globex SARL" each have more than 3 activities and deals. Companies this large can\'t be merged here yet.'))
            ->assertTableBulkActionNotMounted('merge');

        expect(($this->world)())->toEqual($state);
    });

    it('formats big numbers with separators', function () {
        config(['companies.merge_max_moved_rows' => 1000]);
        ($this->rowsOn)($this->b, 1001, 0);

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)())
            ->assertNotified(($this->notMerged)('"Globex SARL" has 1,001 activities and deals, more than the 1,000 a merge can move at once. Keep "Globex SARL" instead: the other company\'s records then move to it.'));
    });

    it('ships a measured threshold', function () {
        config(['companies.merge_max_moved_rows' => (require base_path('config/companies.php'))['merge_max_moved_rows']]);

        expect(config('companies.merge_max_moved_rows'))->toBeInt()->toBeGreaterThanOrEqual(500)->toBeLessThanOrEqual(20000);
    });
});

describe('refusals when the modal opens', function () {
    it('refuses a selection that is not exactly two companies', function (string $selection) {
        $records = match ($selection) {
            'one' => [$this->a],
            'three' => [$this->a, $this->b, $this->c],
        };
        $state = ($this->world)();

        ($this->list)()
            ->mountTableBulkAction('merge', $records)
            ->assertNotified(($this->notMerged)(COMPANY_MERGE_UI_TWO))
            ->assertTableBulkActionNotMounted('merge');

        expect(($this->world)())->toEqual($state);
    })->with(['one', 'three']);

    it('refuses "select all" across pages before fetching any record', function () {
        $mock = $this->mock(CompanyMerger::class);
        $mock->shouldReceive('merge')->never();

        $page = ($this->list)()
            ->set('selectedTableRecords', [(string) $this->a->id, (string) $this->b->id])
            ->set('isTrackingDeselectedTableRecords', true)
            ->set('deselectedTableRecords', [(string) $this->c->id]);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $page->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertNotified(($this->notMerged)(COMPANY_MERGE_UI_TWO))
            ->assertActionNotMounted();

        $fetches = collect($queries)->filter(fn (string $sql): bool => preg_match('/^select \* from "companies" .*"companies"\."id" not in/', $sql) === 1);

        expect($fetches)->toBeEmpty();
    });

    it('refuses a deleted company in the selection', function () {
        $this->b->delete();
        $state = ($this->world)();

        ($this->list)()
            ->filterTable('trashed', true)
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->assertNotified(($this->notMerged)('Deleted companies can\'t be merged. Pick two companies that aren\'t deleted.'))
            ->assertTableBulkActionNotMounted('merge');

        expect(($this->world)())->toEqual($state);
    });
});

describe('segments', function () {
    it('refuses a loser used in a segment condition and links to the segments', function () {
        $draft = ($this->segmentUsing)('<b>Old</b> list', $this->b, false);
        $published = ($this->segmentUsing)('EU leads', $this->b);
        $state = ($this->world)();

        $page = ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)())
            ->assertTableBulkActionHalted('merge')
            ->assertNotDispatched('deselectAllTableRecords');

        $message = 'The company "Globex SARL" is used in the conditions of the segments "<b>Old</b> list" and "EU leads". Switch those conditions to "Globex" first, then merge.';
        $notification = companyMergeUiSentNotification();

        expect($notification['body'])->toBe(NotificationText::plain($message))
            ->and($notification['duration'])->toBe('persistent')
            ->and($notification['actions'])->toHaveCount(2)
            ->and($notification['actions'][0]['label'])->toBe('Edit "<b>Old</b> list"')
            ->and($notification['actions'][0]['url'])->toBe(SegmentResource::getUrl('rules', ['record' => $draft]))
            ->and($notification['actions'][1]['label'])->toBe('Edit "EU leads"')
            ->and($notification['actions'][1]['url'])->toBe(SegmentResource::getUrl('rules', ['record' => $published]))
            ->and(($this->world)())->toEqual($state);

        $page->setTableBulkActionData(($this->defaultsB)())->callMountedTableBulkAction();

        expect(Company::withTrashed()->find($this->a->id)->merged_into_id)->toBe($this->b->id);
    });

    it('links to at most three segments, in name order', function () {
        foreach (['Zeta', 'Alpha', 'Mid', 'Beta'] as $name) {
            ($this->segmentUsing)($name, $this->b);
        }

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());

        expect(array_column(companyMergeUiSentNotification()['actions'], 'label'))->toBe(['Edit "Alpha"', 'Edit "Beta"', 'Edit "Mid"']);
    });

    it('shows a segment name with HTML as text in the notification', function () {
        ($this->segmentUsing)('<b>Old</b> list', $this->b);

        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());

        $notification = companyMergeUiSentNotification();

        expect($notification['body'])->toContain('&lt;b&gt;Old&lt;/b&gt;')->not->toContain('<b>Old</b>')
            ->and($notification['actions'][0]['label'])->toBeString()->toBe('Edit "<b>Old</b> list"');
    });
});

describe('hostile requests', function () {
    it('drops the company of another organization a forged selection adds', function () {
        $globex = Organization::factory()->create(['name' => 'Globex Demo']);
        $globex->members()->attach($this->admin, ['role' => OrganizationRole::Admin->value]);
        $x = Company::factory()->create(['organization_id' => $globex->id, 'name' => 'Xavier Corp']);
        $state = ($this->world)();
        $xState = Company::withoutGlobalScopes()->find($x->id)->getAttributes();

        ($this->list)()
            ->set('selectedTableRecords', [(string) $this->a->id, (string) $x->id])
            ->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertNotified(($this->notMerged)(COMPANY_MERGE_UI_TWO))
            ->assertActionNotMounted();

        expect(($this->world)())->toEqual($state)
            ->and(Company::withoutGlobalScopes()->find($x->id)->getAttributes())->toEqual($xState);
    });

    it('refuses a survivor that is not one of the two companies', function () {
        $state = ($this->world)();
        $data = ($this->defaultsA)();
        $data['survivor'] = (string) $this->c->id;

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], $data)
            ->assertHasTableBulkActionErrors(['survivor']);

        expect(($this->world)())->toEqual($state);
    });

    it('refuses a value that is not one of the two companies', function () {
        $state = ($this->world)();
        $data = ($this->defaultsA)();
        $data['values']['name'] = (string) $this->c->id;

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], $data)
            ->assertHasTableBulkActionErrors(['values.name']);

        expect(($this->world)())->toEqual($state);
    });

    it('refuses an array sent to the survivor', function () {
        $state = ($this->world)();
        $data = ($this->defaultsA)();
        $data['survivor'] = [(string) $this->a->id, (string) $this->b->id];

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], $data)
            ->assertHasTableBulkActionErrors(['survivor']);

        expect(($this->world)())->toEqual($state);
    });

    it('refuses a forged call by a member', function () {
        $this->actingAs($this->member);
        Filament::setTenant($this->org);
        $state = ($this->world)();

        ($this->list)()
            ->set('selectedTableRecords', [(string) $this->a->id, (string) $this->b->id])
            ->call('mountAction', 'merge', [], ['table' => true, 'bulk' => true])
            ->assertActionNotMounted()
            ->call('callMountedAction')
            ->assertNotNotified('Companies merged');

        expect(($this->world)())->toEqual($state);
    });

    it('merges nothing when the admin was demoted while the modal was open', function () {
        $page = ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData(($this->defaultsA)());

        $this->org->members()->updateExistingPivot($this->admin->id, ['role' => OrganizationRole::Member->value]);
        $this->admin->forgetRoles();
        $state = ($this->world)();

        $page->callMountedTableBulkAction()->assertNotNotified('Companies merged');

        expect(($this->world)())->toEqual($state);
    });

    it('answers the second tab with the stale message', function () {
        $tab1 = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);
        $tab2 = ($this->list)()->mountTableBulkAction('merge', [$this->a, $this->b]);

        $tab1->setTableBulkActionData(($this->defaultsA)())->callMountedTableBulkAction()->assertNotified('Companies merged');
        $tab2->setTableBulkActionData(($this->defaultsB)())->callMountedTableBulkAction()
            ->assertNotified(($this->notMerged)(COMPANY_MERGE_UI_STALE));

        expect(Company::withTrashed()->find($this->b->id)->merged_into_id)->toBe($this->a->id)
            ->and($this->a->fresh()->trashed())->toBeFalse();
    });

    it('closes the modal when the service refuses', function () {
        $this->mock(CompanyMerger::class)
            ->shouldReceive('merge')
            ->once()
            ->andThrow(new CompanyMergeRefused(COMPANY_MERGE_UI_STALE));

        ($this->list)()
            ->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)())
            ->assertNotified(($this->notMerged)(COMPANY_MERGE_UI_STALE))
            ->assertTableBulkActionNotMounted('merge');
    });

    it('keeps the modal open when a third company holds the unique value', function () {
        $vat = ($this->customField)('VAT number');
        $this->b->forceFill(['custom_field_values' => [$vat->key => 'FR123']])->save();
        $this->c->forceFill(['custom_field_values' => [$vat->key => 'FR123']])->save();
        $vat->update(['unique' => true]);

        $withVat = function (Company $side): array {
            $data = ($this->defaultsA)();
            $data['values']['custom'] = [$vat = CompanyCustomField::query()->withoutGlobalScopes()->where('organization_id', $this->org->id)->firstOrFail()->key => (string) $side->id];

            return $data;
        };
        $state = ($this->world)();

        $page = ($this->list)()
            ->mountTableBulkAction('merge', [$this->a, $this->b])
            ->setTableBulkActionData($withVat($this->b))
            ->callMountedTableBulkAction()
            ->assertNotified(($this->notMerged)('Another company already has this VAT number. Keep the other value for VAT number, or change that company first.'))
            ->assertTableBulkActionHalted('merge')
            ->assertNotDispatched('deselectAllTableRecords');

        expect(($this->world)())->toEqual($state);

        $page->setTableBulkActionData($withVat($this->a))->callMountedTableBulkAction()->assertNotified('Companies merged');

        expect(Company::withTrashed()->find($this->b->id)->merged_into_id)->toBe($this->a->id);
    });
});

describe('the merged-into link', function () {
    beforeEach(function () {
        ($this->list)()->callTableBulkAction('merge', [$this->a, $this->b], ($this->defaultsA)());
    });

    it('links a merged company to the survivor and hides restore', function () {
        Livewire::test(EditCompany::class, ['record' => $this->b->id])
            ->assertActionVisible('mergedInto')
            ->assertActionHasLabel('mergedInto', 'Merged into Globex')
            ->assertActionHasUrl('mergedInto', CompanyResource::getUrl('edit', ['record' => $this->a]))
            ->assertActionHidden(RestoreAction::class);
    });

    it('does not show the link on a company that was not merged', function () {
        Livewire::test(EditCompany::class, ['record' => $this->a->id])->assertActionHidden('mergedInto');
    });

    it('still links when the survivor was deleted afterwards', function () {
        $this->a->delete();

        Livewire::test(EditCompany::class, ['record' => $this->b->id])
            ->assertActionVisible('mergedInto')
            ->assertActionHasLabel('mergedInto', 'Merged into Globex');

        Livewire::test(EditCompany::class, ['record' => $this->a->id])->assertOk();
    });
});
