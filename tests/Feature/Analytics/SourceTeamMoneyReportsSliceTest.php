<?php

use App\Enums\ActivityType;
use App\Enums\DealStatus;
use App\Enums\ExportFormat;
use App\Enums\InvoiceStatus;
use App\Enums\ReportPeriodPreset;
use App\Enums\TaskStatus;
use App\Filament\Widgets\Reports\LeadSourcesWidget;
use App\Filament\Widgets\Reports\ReceivablesByClientWidget;
use App\Filament\Widgets\Reports\RevenueByClientWidget;
use App\Filament\Widgets\Reports\TeamActivityWidget;
use App\Models\Activity;
use App\Models\Company;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\Tag;
use App\Services\Imports\TextPreservingExcelReader;
use App\Services\Reports\LeadSources;
use App\Services\Reports\Receivables;
use App\Services\Reports\RevenueByClient;
use App\Services\Reports\TeamActivity;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportSlice;
use App\Support\TemporaryFile;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Analytics\LeadSourcesFixture;
use Tests\Feature\Analytics\RevenueByClientFixture;
use Tests\Feature\Analytics\TeamActivityFixture;

beforeEach(function () {
    $this->exportDirectory = sys_get_temp_dir().'/crm-test-slice-export-'.Str::random(12);
    mkdir($this->exportDirectory);

    $this->exportRows = function (Testable $component): array {
        $path = $this->exportDirectory.'/read-back.xlsx';
        file_put_contents($path, base64_decode((string) data_get($component->effects, 'download.content')));

        $rows = TextPreservingExcelReader::create($path, 'xlsx')->noHeaderRow()->getRows()->values()->all();

        unlink($path);

        return $rows;
    };

    $this->exportOf = fn (string $widget, array $pageFilters): Testable => Livewire::test($widget, ['pageFilters' => $pageFilters])
        ->callAction(TestAction::make('exportTable')->table(), data: ['format' => ExportFormat::Xlsx->value]);

    $this->thisMonth = fn (): ReportPeriod => ReportPeriod::forPreset(ReportPeriodPreset::ThisMonth);
    $this->sliceOf = fn (string $kind, string $property): ReportSlice => ReportSlice::fromFilterValue($kind.':'.$this->{$property}->id);

    $this->createSlices = function (Organization $org, Organization $globex): void {
        $this->vip = Segment::factory()->published()->create(['organization_id' => $org->id, 'name' => 'VIP']);
        $this->draft = Segment::factory()->create(['organization_id' => $org->id, 'name' => 'Draft list']);
        $this->hot = Tag::factory()->create(['organization_id' => $org->id, 'name' => 'Hot']);
        $this->partner = CompanyType::factory()->create(['organization_id' => $org->id, 'name' => 'Partner']);

        Filament::setTenant($globex);
        $this->globexVip = Segment::factory()->published()->create(['organization_id' => $globex->id, 'name' => 'Globex VIP']);
        Filament::setTenant($org);
    };

    $this->attachMembers = function (Organization $org, Organization $globex, array $vipContacts, Contact $draftContact, Contact $gus): void {
        $this->vip->contacts()->attach(array_map(fn (Contact $contact): int => $contact->id, $vipContacts));
        $this->draft->contacts()->attach($draftContact);

        Filament::setTenant($globex);
        $this->globexVip->contacts()->attach($gus);
        Filament::setTenant($org);
    };

    $this->setupSources = function () {
        $this->travelTo(LeadSourcesFixture::now());
        $fixture = LeadSourcesFixture::build();
        $contacts = $fixture->contacts;

        ($this->createSlices)($fixture->org, $fixture->globex);

        $partnerCompany = Company::factory()->create(['organization_id' => $fixture->org->id, 'name' => 'Acme Ltd', 'company_type_id' => $this->partner->id]);
        $contacts['Ann Lee']->companies()->attach($partnerCompany);
        $contacts['Cat Moe']->tags()->attach($this->hot);
        $contacts['Dan Poe']->tags()->attach($this->hot);

        ($this->attachMembers)($fixture->org, $fixture->globex, [$contacts['Ann Lee'], $contacts['Eve Roe'], $contacts['Fay Sun']], $contacts['Ann Lee'], $contacts['Gus Globex']);

        return $fixture;
    };

    $this->setupTeam = function () {
        $this->travelTo(TeamActivityFixture::now());
        $team = TeamActivityFixture::build();
        $org = $team->org;

        ($this->createSlices)($org, $team->globex);

        $ann = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Ann']);
        $cara = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Cara']);
        $gus = Contact::factory()->create(['organization_id' => $team->globex->id, 'name' => 'Gus Globex']);

        $onContact = fn (Contact $contact, ?Activity $activity): ?Activity => tap($activity)?->update(['contact_id' => $contact->id]);

        $activity = fn ($user, ActivityType $type, string $at, Contact $contact) => $team->activity($user, $type, $at)->update(['contact_id' => $contact->id]);
        $activity($team->alice, ActivityType::Call, '2026-10-05 09:00:00', $ann);
        $activity($team->alice, ActivityType::Email, '2026-10-06 09:00:00', $ann);
        $activity($team->bob, ActivityType::Meeting, '2026-10-07 09:00:00', $ann);
        $activity(null, ActivityType::Call, '2026-10-08 09:00:00', $ann);
        $activity($team->alice, ActivityType::WhatsApp, '2026-10-10 09:00:00', $cara);
        $activity($team->alice, ActivityType::Call, '2026-09-15 09:00:00', $ann);

        $task = fn ($owner, TaskStatus $status, Contact $contact, ?string $completedAt, ?string $dueAt) => $team->task($owner, $status, $completedAt, $dueAt)->update(['contact_id' => $contact->id]);
        $task($team->alice, TaskStatus::Done, $ann, '2026-10-10 09:00:00', null);
        $task($team->bob, TaskStatus::Pending, $ann, null, '2026-10-19 10:00:00');
        $task($team->alice, TaskStatus::Pending, $cara, null, '2026-10-19 10:00:00');

        $deal = fn (DealStatus $status, string $value, $owner, Contact $contact, string $createdAt, ?string $closedAt = null) => tap($team->deal($status, $value, $owner, $createdAt, $closedAt))->update(['contact_id' => $contact->id]);
        $wonOnAnn = $deal(DealStatus::Won, '1200', $team->alice, $ann, '2026-10-02 10:00:00', '2026-10-10 10:00:00');
        $deal(DealStatus::Lost, '700', $team->bob, $ann, '2026-10-04 10:00:00', '2026-10-12 10:00:00');
        $deal(DealStatus::Open, '100', null, $ann, '2026-10-05 10:00:00');
        $deal(DealStatus::Won, '900', $team->alice, $cara, '2026-10-02 10:00:00', '2026-10-11 10:00:00');

        Activity::factory()->type(ActivityType::Call)->onlyOnDeal($wonOnAnn)->create(['user_id' => $team->alice->id, 'occurred_at' => '2026-10-09 09:00:00']);

        $cara->delete();

        ($this->attachMembers)($org, $team->globex, [$ann, $cara], $ann, $gus);

        return $team;
    };

    $this->setupMoney = function () {
        $this->travelTo(RevenueByClientFixture::now());
        $money = RevenueByClientFixture::build();
        $contacts = $money->contacts;

        ($this->createSlices)($money->org, $money->globex);

        $money->lateInvoices();

        $kept = Invoice::factory()->billedToCompany($money->companies['Hooli'])->create([
            'created_by' => $money->alice->id,
            'status' => InvoiceStatus::Partial,
            'amount' => '1000',
            'amount_paid' => '400',
            'due_at' => '2026-11-15',
        ]);
        $money->ledger($kept, '400', '2026-10-06');

        $money->companies['Hooli']->update(['company_type_id' => $this->partner->id]);
        $contacts['Ivan Ivanov']->tags()->attach($this->hot);
        $contacts['Zoe Zimmer']->tags()->attach($this->hot);
        $contacts['Zoe Zimmer']->delete();

        ($this->attachMembers)($money->org, $money->globex, [$contacts['Nora Nash'], $contacts['Zoe Zimmer']], $contacts['Nora Nash'], $contacts['Gus Globex']);

        return $money;
    };

    $this->sourceFigures = fn (array $rows): array => array_map(
        fn (array $row): array => [$row['source'], $row['new_contacts'], $row['won_count'], $row['won_value'], $row['share']],
        array_values($rows),
    );

    $this->revenueFigures = fn (array $rows): array => array_map(
        fn (array $row): array => [$row['client'], $row['collected'], $row['share'], $row['outstanding']],
        array_values($rows),
    );

    $this->receivableFigures = fn (array $rows): array => array_map(
        fn (array $row): array => [$row['client'], $row['invoices'], $row['not_due'], $row['days_1_30'], $row['over_90'], $row['total']],
        array_values($rows),
    );

    $this->teamFigures = fn (array $rows): array => array_map(
        fn (array $row): array => [$row['member'], $row['activities'], $row['activities_breakdown'], $row['tasks_completed'], $row['tasks_overdue'], $row['deals_created'], $row['deals_won'], $row['won_value'], $row['deals_lost'], $row['win_rate']],
        array_values($rows),
    );
});

afterEach(function () {
    Filament::setTenant(null);
    TemporaryFile::useDirectory(null);

    array_map('unlink', glob($this->exportDirectory.'/*') ?: []);
    rmdir($this->exportDirectory);
});

test('leads and deals by source follow the slice', function (?string $kind, ?string $property, bool $bobOnly, array $expected) {
    $fixture = ($this->setupSources)();
    $slice = $kind === null ? null : ($this->sliceOf)($kind, $property);

    $rows = LeadSources::forPeriod(($this->thisMonth)(), $bobOnly ? $fixture->bob->id : null, $slice);

    expect(($this->sourceFigures)($rows))->toBe($expected);
})->with([
    'no slice' => [null, null, false, [
        ['Referral', 2, 1, 5000.0, '32%'],
        ['Upwork', 0, 1, 4000.0, '26%'],
        ['Website', 0, 1, 3000.0, '19%'],
        ['LinkedIn', 1, 1, 2000.0, '13%'],
        ['Conference', 1, 0, 0.0, '0%'],
        ['Unknown source', 1, 2, 1500.0, '10%'],
        ['Total', 5, 6, 15500.0, '100%'],
    ]],
    'a segment' => ['segment', 'vip', false, [
        ['Referral', 1, 1, 5000.0, '63%'],
        ['Website', 0, 1, 3000.0, '38%'],
        ['Total', 1, 2, 8000.0, '100%'],
    ]],
    'a segment and an owner' => ['segment', 'vip', true, [
        ['Website', 0, 1, 3000.0, '100%'],
        ['Total', 0, 1, 3000.0, '100%'],
    ]],
    'a tag' => ['tag', 'hot', false, [
        ['LinkedIn', 1, 1, 2000.0, '100%'],
        ['Unknown source', 1, 1, 0.0, '0%'],
        ['Total', 2, 2, 2000.0, '100%'],
    ]],
    'a company type' => ['company-type', 'partner', false, [
        ['Referral', 1, 1, 5000.0, '100%'],
        ['Total', 1, 1, 5000.0, '100%'],
    ]],
]);

test('team activity follows the slice', function () {
    ($this->setupTeam)();

    $rows = TeamActivity::forPeriod(($this->thisMonth)(), null, ($this->sliceOf)('segment', 'vip'));
    $alice = array_key_first($rows);

    expect(array_map(fn (string $key): string => preg_replace('/\d+/', '{id}', $key), array_keys($rows)))->toBe(['user-{id}', 'user-{id}', 'no-owner', 'total'])
        ->and(($this->teamFigures)($rows))->toBe([
            ['Alice Anders', 2, 'Call 1 · Email 1', 1, 0, 1, 1, 1200.0, 0, '100% (1 of 1)'],
            ['Bob Brown', 1, 'Meeting 1', 0, 1, 1, 0, 0.0, 1, '0% (0 of 1)'],
            ['No owner', 1, 'Call 1', 0, 0, 1, 0, 0.0, 0, '—'],
            ['Total', 4, 'Call 2 · Email 1 · Meeting 1', 1, 1, 3, 1, 1200.0, 1, '50% (1 of 2)'],
        ])
        ->and($alice)->toStartWith('user-');
});

test('team activity without a slice is unchanged', function () {
    ($this->setupTeam)();

    $rows = TeamActivity::forPeriod(($this->thisMonth)(), null);
    $figures = ($this->teamFigures)($rows);

    expect(array_last($figures))->toBe(['Total', 12, 'Call 6 · Email 2 · Meeting 2 · WhatsApp 2', 3, 4, 9, 7, 10900.0, 2, '78% (7 of 9)'])
        ->and(array_column($figures, 0))->toContain('Fred Former (no longer a member)');
});

test('a slice nobody is in keeps the member rows with zeros', function () {
    $team = ($this->setupTeam)();

    $rows = TeamActivity::forPeriod(($this->thisMonth)(), null, ($this->sliceOf)('tag', 'hot'));

    expect(array_keys($rows))->toBe(["user-{$team->alice->id}", "user-{$team->bob->id}", 'total'])
        ->and(array_map(fn (array $row): int => $row['activities'] + $row['tasks_completed'] + $row['tasks_overdue'] + $row['deals_created'] + $row['deals_won'] + $row['deals_lost'], $rows))->each->toBe(0);
});

test('an activity or a task without a contact drops out even when its deal has one', function () {
    $team = ($this->setupTeam)();
    $deal = $team->deal(DealStatus::Open, '10', $team->alice, '2026-09-01 10:00:00');
    $ann = Contact::query()->where('name', 'Ann')->firstOrFail();
    $deal->update(['contact_id' => $ann->id]);
    $task = $team->task($team->alice, TaskStatus::Pending, null, '2026-10-01 10:00:00');
    $task->update(['deal_id' => $deal->id]);
    $this->vip->contacts()->sync([$ann->id]);

    $rows = TeamActivity::forPeriod(($this->thisMonth)(), $team->alice->id, ($this->sliceOf)('segment', 'vip'));

    expect($rows["user-{$team->alice->id}"]['activities'])->toBe(2)
        ->and($rows["user-{$team->alice->id}"]['tasks_overdue'])->toBe(0)
        ->and($task->refresh()->contact_id)->toBeNull();
});

test('revenue by client follows the slice', function (?string $kind, ?string $property, bool $bobOnly, array $expected) {
    $money = ($this->setupMoney)();
    $slice = $kind === null ? null : ($this->sliceOf)($kind, $property);

    $rows = RevenueByClient::forPeriod(($this->thisMonth)(), $bobOnly ? $money->bob->id : null, $slice);

    expect(($this->revenueFigures)($rows))->toBe($expected);
})->with([
    'no slice' => [null, null, false, [
        ['Northwind', 6000.0, '40%', 3000.0],
        ['Umbrella (deleted)', 4000.0, '27%', 0.0],
        ['Ivan Ivanov', 2500.0, '17%', 2900.0],
        ['Zoe Zimmer (deleted)', 2000.0, '13%', 1600.0],
        ['Hooli', 400.0, '3%', 600.0],
        ['Initech', 0.0, '0%', 1500.0],
        ['Total', 14900.0, '100%', 9600.0],
    ]],
    'a segment' => ['segment', 'vip', false, [
        ['Northwind', 6000.0, '100%', 3000.0],
        ['Initech', 0.0, '0%', 1500.0],
        ['Total', 6000.0, '100%', 4500.0],
    ]],
    'a segment and an owner' => ['segment', 'vip', true, [
        ['Initech', 0.0, '—', 1500.0],
        ['Total', 0.0, '—', 1500.0],
    ]],
    'a tag' => ['tag', 'hot', false, [
        ['Ivan Ivanov', 2500.0, '100%', 2900.0],
        ['Total', 2500.0, '100%', 2900.0],
    ]],
    'a company type' => ['company-type', 'partner', false, [
        ['Umbrella (deleted)', 4000.0, '62%', 0.0],
        ['Ivan Ivanov', 2500.0, '38%', 2900.0],
        ['Total', 6500.0, '100%', 2900.0],
    ]],
]);

test('receivables by client follow the slice', function (?string $kind, ?string $property, array $expected) {
    ($this->setupMoney)();
    $slice = $kind === null ? null : ($this->sliceOf)($kind, $property);

    $rows = Receivables::byClient('2026-10-21', null, $slice);

    expect(($this->receivableFigures)($rows))->toBe($expected)
        ->and(array_sum(array_column($rows, 'days_31_60')) + array_sum(array_column($rows, 'days_61_90')))->toBe(0.0);
})->with([
    'a segment' => ['segment', 'vip', [
        ['Northwind', 1, 3000.0, 0.0, 0.0, 3000.0],
        ['Initech', 1, 1500.0, 0.0, 0.0, 1500.0],
        ['Total', 2, 4500.0, 0.0, 0.0, 4500.0],
    ]],
    'a tag' => ['tag', 'hot', [
        ['Ivan Ivanov', 2, 2500.0, 400.0, 0.0, 2900.0],
        ['Total', 2, 2500.0, 400.0, 0.0, 2900.0],
    ]],
    'a company type' => ['company-type', 'partner', [
        ['Ivan Ivanov', 2, 2500.0, 400.0, 0.0, 2900.0],
        ['Total', 2, 2500.0, 400.0, 0.0, 2900.0],
    ]],
]);

test('receivables without a slice still equal the aging', function () {
    ($this->setupMoney)();

    $total = Receivables::byClient('2026-10-21', null)['total'];
    $aging = Receivables::aging('2026-10-21');

    expect([$total['invoices'], $total['not_due'], $total['days_1_30'], $total['over_90'], $total['total']])->toBe([7, 8600.0, 400.0, 600.0, 9600.0])
        ->and($total['not_due'])->toBe($aging['not_due']['balance'])
        ->and($total['over_90'])->toBe($aging['over_90']['balance']);
});

test('an invoice billed to a company without a contact is in no slice', function () {
    ($this->setupMoney)();

    $rows = RevenueByClient::forPeriod(($this->thisMonth)(), null, ($this->sliceOf)('company-type', 'partner'));

    expect(array_column($rows, 'client'))->not->toContain('Hooli');
});

test('the widgets pass the page slice', function () {
    $filters = fn (): array => ['slice' => 'segment:'.$this->vip->id];

    ($this->setupSources)();

    Livewire::test(LeadSourcesWidget::class, ['pageFilters' => $filters()])
        ->assertSee('Top source: Referral, 63% of the value won this month.')
        ->assertTableColumnStateSet('won_value', 8000.0, 'total');
    Livewire::test(LeadSourcesWidget::class, ['pageFilters' => []])
        ->assertTableColumnStateSet('won_value', 15500.0, 'total');

    ($this->setupTeam)();

    Livewire::test(TeamActivityWidget::class, ['pageFilters' => $filters()])->assertTableColumnStateSet('activities', 4, 'total');
    Livewire::test(TeamActivityWidget::class, ['pageFilters' => []])->assertTableColumnStateSet('activities', 12, 'total');

    ($this->setupMoney)();

    Livewire::test(RevenueByClientWidget::class, ['pageFilters' => $filters()])
        ->assertSee('Top client: Northwind, 100% of the revenue collected this month.')
        ->assertTableColumnStateSet('collected', 6000.0, 'total');
    Livewire::test(RevenueByClientWidget::class, ['pageFilters' => []])->assertTableColumnStateSet('collected', 14900.0, 'total');

    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => $filters()])->assertTableColumnStateSet('total', 4500.0, 'total');
    Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => []])->assertTableColumnStateSet('total', 9600.0, 'total');
});

test('the exports follow the slice', function () {
    $team = ($this->setupTeam)();
    $filters = ['slice' => 'segment:'.$this->vip->id];

    $rows = ($this->exportRows)(($this->exportOf)(TeamActivityWidget::class, $filters));

    expect($rows)->toEqual([
        ['Member', 'Activities', 'Activities by type', 'Tasks done', 'Overdue tasks', 'New deals', 'Deals won', 'Won value (USD)', 'Win rate'],
        ['Alice Anders', 2, 'Call 1 · Email 1', 1, 0, 1, 1, 1200, '100% (1 of 1)'],
        ['Bob Brown', 1, 'Meeting 1', 0, 1, 1, 0, 0, '0% (0 of 1)'],
        ['No owner', 1, 'Call 1', 0, 0, 1, 0, 0, '—'],
        ['Total', 4, 'Call 2 · Email 1 · Meeting 1', 1, 1, 3, 1, 1200, '50% (1 of 2)'],
    ]);

    ($this->setupMoney)();
    $filters = ['slice' => 'segment:'.$this->vip->id];

    expect(($this->exportRows)(($this->exportOf)(RevenueByClientWidget::class, $filters)))->toEqual([
        ['Client', 'Type', 'Collected net of tax (USD)', 'Share', 'Outstanding tax incl. (USD)'],
        ['Northwind', 'Company', 6000, '100%', 3000],
        ['Initech', 'Company', 0, '0%', 1500],
        ['Total', '', 6000, '100%', 4500],
    ]);

    $receivables = ($this->exportRows)(($this->exportOf)(ReceivablesByClientWidget::class, $filters));

    expect(array_column($receivables, 0))->toBe(['Client', 'Northwind', 'Initech', 'Total'])
        ->and(array_column($receivables, 8))->toEqual(['Total (USD)', 3000, 1500, 4500]);
});

test('a member exporting a sliced team activity gets only their own row', function (string $owner) {
    $team = ($this->setupTeam)();
    $this->actingAs($team->bob);

    $component = ($this->exportOf)(TeamActivityWidget::class, [
        'slice' => 'segment:'.$this->vip->id,
        'owner' => $owner === 'alice' ? (string) $team->alice->id : $owner,
    ]);

    expect(($this->exportRows)($component))->toEqual([
        ['Member', 'Activities', 'Activities by type', 'Tasks done', 'Overdue tasks', 'New deals', 'Deals won', 'Won value (USD)', 'Win rate'],
        ['Bob Brown', 1, 'Meeting 1', 0, 1, 1, 0, 0, '0% (0 of 1)'],
    ]);
})->with(['alice', 'junk' => '1 OR 1=1', 'zero' => '0']);

test('a forged slice gives the unsliced figures, never another organization or an error', function (string $part, string $kind) {
    $setup = match ($part) {
        'sources' => $this->setupSources,
        'team' => $this->setupTeam,
        'money' => $this->setupMoney,
    };
    $setup();

    $value = match ($kind) {
        'other organization' => 'segment:'.$this->globexVip->id,
        'draft segment' => 'segment:'.$this->draft->id,
        'junk' => 'segment:abc',
        'array' => ['segment:'.$this->vip->id],
    };

    $pageFilters = ['slice' => $value];

    $html = match ($part) {
        'sources' => Livewire::test(LeadSourcesWidget::class, ['pageFilters' => $pageFilters])->assertSuccessful()->assertTableColumnStateSet('won_value', 15500.0, 'total')->html(),
        'team' => Livewire::test(TeamActivityWidget::class, ['pageFilters' => $pageFilters])->assertSuccessful()->assertTableColumnStateSet('activities', 12, 'total')->html(),
        'money' => Livewire::test(RevenueByClientWidget::class, ['pageFilters' => $pageFilters])->assertSuccessful()->assertTableColumnStateSet('collected', 14900.0, 'total')->html()
            .Livewire::test(ReceivablesByClientWidget::class, ['pageFilters' => $pageFilters])->assertSuccessful()->assertTableColumnStateSet('total', 9600.0, 'total')->html(),
    };

    expect($html)->not->toContain('Gus Globex');
})->with(['sources', 'team', 'money'])->with(['other organization', 'draft segment', 'junk', 'array']);

test('without a slice the queries carry no slice condition', function () {
    ($this->setupMoney)();

    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $period = ($this->thisMonth)();
    LeadSources::forPeriod($period, null);
    TeamActivity::forPeriod($period, null);
    RevenueByClient::forPeriod($period, null);
    Receivables::byClient('2026-10-21', null);

    $withCondition = fn (array $queries): int => collect($queries)->filter(fn (string $query): bool => str_contains($query, ' exists (') || str_contains($query, 'contact_segment'))->count();

    expect($sql)->not->toBeEmpty()
        ->and($withCondition($sql))->toBe(0);

    $sql = [];
    Receivables::byClient('2026-10-21', null, ($this->sliceOf)('segment', 'vip'));

    expect($withCondition($sql))->toBeGreaterThan(0);
});
