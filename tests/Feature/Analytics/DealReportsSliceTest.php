<?php

use App\Enums\ReportPeriodPreset;
use App\Filament\Widgets\Reports\LostReasonsWidget;
use App\Filament\Widgets\Reports\SalesResultsWidget;
use App\Filament\Widgets\Reports\SalesVelocityWidget;
use App\Filament\Widgets\Reports\StageConversionWidget;
use App\Filament\Widgets\Reports\TimeInStageWidget;
use App\Models\Company;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\LostReason;
use App\Models\Segment;
use App\Models\Tag;
use App\Services\Deals\DefaultPipeline;
use App\Services\Reports\DashboardKpis;
use App\Services\Reports\SalesVelocity;
use App\Services\Reports\StageConversion;
use App\Services\Reports\TimeInStage;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportSlice;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Analytics\StageConversionFixture;

use function Livewire\invade;

beforeEach(function () {
    $this->team = StageConversionFixture::build(withDeals: false);
    $org = $this->team->org;
    $alice = $this->team->alice;
    $bob = $this->team->bob;

    $this->vip = Segment::factory()->published()->create(['organization_id' => $org->id, 'name' => 'VIP']);
    $this->draft = Segment::factory()->create(['organization_id' => $org->id, 'name' => 'Draft list']);
    $this->hot = Tag::factory()->create(['organization_id' => $org->id, 'name' => 'Hot']);
    $this->partner = CompanyType::factory()->create(['organization_id' => $org->id, 'name' => 'Partner']);
    $this->price = LostReason::factory()->create(['organization_id' => $org->id, 'name' => 'Price']);

    $ann = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Ann']);
    $ben = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Ben']);
    $cara = Contact::factory()->create(['organization_id' => $org->id, 'name' => 'Cara']);
    $acmeLtd = Company::factory()->create(['organization_id' => $org->id, 'name' => 'Acme Ltd', 'company_type_id' => $this->partner->id]);

    $ben->tags()->attach($this->hot);
    $ann->companies()->attach($acmeLtd);

    $deal = fn (string $title, string $createdAt, string $value, ?Contact $contact, $owner, array $path) => $this->team->deal(
        $title, $createdAt, 'Lead', $owner, $path, attributes: ['contact_id' => $contact?->id, 'value' => $value],
    );

    $deal('S1', '2026-10-01 08:00:00', '1000', $ann, $alice, [['2026-10-03 08:00:00', 'Discovery'], ['2026-10-05 08:00:00', 'Won']]);
    $deal('S2', '2026-10-02 08:00:00', '400', $ann, $alice, [['2026-10-06 08:00:00', 'Lost']]);
    $deal('S3', '2026-10-03 08:00:00', '2000', $ben, $alice, [['2026-10-10 08:00:00', 'Won']]);
    $deal('S4', '2026-10-04 08:00:00', '300', null, $alice, [['2026-10-08 08:00:00', 'Lost']]);
    $deal('S5', '2026-10-02 08:00:00', '500', $cara, $alice, [['2026-10-09 08:00:00', 'Won']]);
    $deal('S6', '2026-10-07 08:00:00', '800', $ann, $bob, [['2026-10-09 08:00:00', 'Discovery']]);
    $deal('S7', '2026-10-07 08:00:00', '600', null, $alice, [['2026-10-11 08:00:00', 'Discovery']]);

    $this->team->deals['S2']->update(['lost_reason_id' => $this->price->id]);

    Filament::setTenant($this->team->globex);
    $gus = Contact::factory()->create(['organization_id' => $this->team->globex->id, 'name' => 'Gus']);
    $this->globexVip = Segment::factory()->published()->create(['organization_id' => $this->team->globex->id, 'name' => 'Globex VIP']);
    $this->globexVip->contacts()->attach($gus);
    Filament::setTenant($org);

    $this->team->deal('G1', '2026-10-01 08:00:00', 'Lead', $this->team->carol, [['2026-10-05 08:00:00', 'Won']], $this->team->globex, ['contact_id' => $gus->id, 'value' => '9000']);

    $cara->delete();
    $this->vip->contacts()->attach([$ann->id, $cara->id]);
    $this->travelTo(StageConversionFixture::now());

    $this->thisMonth = fn (): ReportPeriod => ReportPeriod::forPreset(ReportPeriodPreset::ThisMonth);
    $this->slice = fn (string $value): ReportSlice => ReportSlice::fromFilterValue($value);
    $this->sliceOf = fn (string $kind, string $property): ReportSlice => ($this->slice)($kind.':'.$this->{$property}->id);
});

afterEach(function () {
    Filament::setTenant(null);
});

test('sales results follow the slice', function (?string $kind, ?string $property, bool $bobOnly, array $expected) {
    $slice = $kind === null ? null : ($this->sliceOf)($kind, $property);

    $result = DashboardKpis::salesResultsByPeriod([($this->thisMonth)()], $bobOnly ? $this->team->bob->id : null, $slice)[0];

    expect([$result['won_count'], $result['won_value'], $result['won_cycle_seconds'], $result['lost_count'], $result['lost_value']])->toBe($expected);
})->with([
    'no slice' => [null, null, false, [3, 3500.0, 1555200.0, 2, 700.0]],
    'a segment' => ['segment', 'vip', false, [1, 1000.0, 345600.0, 1, 400.0]],
    'a tag' => ['tag', 'hot', false, [1, 2000.0, 604800.0, 0, 0.0]],
    'a company type' => ['company-type', 'partner', false, [1, 1000.0, 345600.0, 1, 400.0]],
    'a segment and an owner' => ['segment', 'vip', true, [0, 0.0, 0.0, 0, 0.0]],
]);

test('lost reasons follow the slice', function () {
    $period = ($this->thisMonth)();

    expect(DashboardKpis::lostReasonCountsByPeriod([$period], null, null)[0])->toBe(['by_reason' => [$this->price->id => 1], 'no_reason' => 1])
        ->and(DashboardKpis::lostReasonCountsByPeriod([$period], null, ($this->sliceOf)('segment', 'vip'))[0])->toBe(['by_reason' => [$this->price->id => 1], 'no_reason' => 0])
        ->and(DashboardKpis::lostReasonCountsByPeriod([$period], null, ($this->sliceOf)('tag', 'hot'))[0])->toBe(['by_reason' => [], 'no_reason' => 0]);
});

test('stage conversion follows the slice', function () {
    $period = ($this->thisMonth)();
    $deals = fn (array $result): array => array_values(array_column($result['rows'], 'deals'));

    $all = StageConversion::forPeriod($period, null, null);
    $vip = StageConversion::forPeriod($period, null, ($this->sliceOf)('segment', 'vip'));

    expect($all['deals_created'])->toBe(7)
        ->and($deals($all))->toBe([7, 5, 3, 3, 3])
        ->and($all['rows']['won']['of_created'])->toBe('43%')
        ->and($vip['deals_created'])->toBe(3)
        ->and($deals($vip))->toBe([3, 2, 1, 1, 1])
        ->and($vip['rows']['won']['of_created'])->toBe('33%');
});

test('sales velocity follows the slice', function () {
    $period = ($this->thisMonth)();

    $all = SalesVelocity::forPeriod($period, null, null);
    $vip = SalesVelocity::forPeriod($period, null, ($this->sliceOf)('segment', 'vip'));
    $hot = SalesVelocity::forPeriod($period, null, ($this->sliceOf)('tag', 'hot'));

    expect([$all['open_deals'], $all['won_count'], $all['closed_count'], $all['win_rate'], $all['cycle_days']])->toBe([2, 3, 5, 0.6, 6.0])
        ->and($all['per_day'])->toEqualWithDelta(233.33, 0.01)
        ->and([$vip['open_deals'], $vip['won_count'], $vip['closed_count'], $vip['average_won_value'], $vip['win_rate'], $vip['cycle_days'], $vip['per_day']])->toBe([1, 1, 2, 1000.0, 0.5, 4.0, 125.0])
        ->and([$hot['open_deals'], $hot['won_count'], $hot['closed_count'], $hot['per_day']])->toBe([0, 1, 1, 0.0]);
});

test('time in stage follows the slice', function () {
    $period = ($this->thisMonth)();
    $figures = fn (array $rows): array => array_values(array_map(
        fn (array $row): array => [$row['stage'], $row['average_days'], $row['stays'], $row['in_stage_now'], $row['over_average']],
        $rows,
    ));

    expect($figures(TimeInStage::forPeriod($period, null, null)))->toBe([
        ['Lead', '4.3', 7, 0, '0'],
        ['Discovery', '2.0', 1, 2, '2'],
        ['Proposal Sent', '—', 0, 0, '—'],
        ['Negotiating', '—', 0, 0, '—'],
    ])->and($figures(TimeInStage::forPeriod($period, null, ($this->sliceOf)('segment', 'vip'))))->toBe([
        ['Lead', '2.7', 3, 0, '0'],
        ['Discovery', '2.0', 1, 1, '1'],
        ['Proposal Sent', '—', 0, 0, '—'],
        ['Negotiating', '—', 0, 0, '—'],
    ]);
});

test('a deal of a deleted contact is in no slice but still counts without one', function () {
    $period = ($this->thisMonth)();

    expect(Contact::withTrashed()->where('name', 'Cara')->first()->trashed())->toBeTrue()
        ->and(DashboardKpis::salesResultsByPeriod([$period], null, null)[0]['won_count'])->toBe(3)
        ->and(DashboardKpis::salesResultsByPeriod([$period], null, ($this->sliceOf)('segment', 'vip'))[0]['won_count'])->toBe(1);
});

test('the widgets pass the page slice', function () {
    $filters = ['slice' => 'segment:'.$this->vip->id];
    $stat = function (string $widget, string $label, array $pageFilters): string {
        foreach (invade(Livewire::test($widget, ['pageFilters' => $pageFilters])->instance())->getStats() as $stat) {
            if ((string) $stat->getLabel() === $label) {
                return (string) $stat->getValue();
            }
        }

        return 'missing';
    };

    expect($stat(SalesResultsWidget::class, 'Deals Won This Month', $filters))->toBe('1')
        ->and($stat(SalesResultsWidget::class, 'Deals Won This Month', []))->toBe('3')
        ->and($stat(SalesVelocityWidget::class, 'Sales Velocity This Month', $filters))->toContain('125.00 per day')
        ->and($stat(SalesVelocityWidget::class, 'Sales Velocity This Month', []))->toContain('233.33 per day');

    $reasons = fn (array $pageFilters): array => invade(Livewire::test(LostReasonsWidget::class, ['pageFilters' => $pageFilters])->instance())->getData();

    expect($reasons($filters)['labels'])->toBe(['Price'])
        ->and($reasons($filters)['datasets'][0]['data'])->toBe([1])
        ->and($reasons([])['labels'])->toBe(['Price', 'No reason given'])
        ->and($reasons([])['datasets'][0]['data'])->toBe([1, 1]);

    Livewire::test(StageConversionWidget::class, ['pageFilters' => $filters])->assertSee('(3) and the furthest stage each one reached');
    Livewire::test(StageConversionWidget::class, ['pageFilters' => []])->assertSee('(7) and the furthest stage each one reached');

    $discovery = DefaultPipeline::stagesOf($this->team->org->id)->firstWhere('name', 'Discovery');

    Livewire::test(TimeInStageWidget::class, ['pageFilters' => $filters])->assertTableColumnStateSet('in_stage_now', 1, record: "stage-{$discovery->id}");
    Livewire::test(TimeInStageWidget::class, ['pageFilters' => []])->assertTableColumnStateSet('in_stage_now', 2, record: "stage-{$discovery->id}");
});

test('a forged slice gives the unsliced figures, never another organization or an error', function (string $kind) {
    $value = match ($kind) {
        'other organization' => 'segment:'.$this->globexVip->id,
        'draft segment' => 'segment:'.$this->draft->id,
        'junk' => 'segment:abc',
        'array' => ['segment:'.$this->vip->id],
    };

    $won = '';

    foreach (invade(Livewire::test(SalesResultsWidget::class, ['pageFilters' => ['slice' => $value]])->instance())->getStats() as $stat) {
        if ((string) $stat->getLabel() === 'Deals Won This Month') {
            $won = (string) $stat->getValue();
        }
    }

    expect($won)->toBe('3');

    Livewire::test(StageConversionWidget::class, ['pageFilters' => ['slice' => $value]])
        ->assertSuccessful()
        ->assertSee('(7) and the furthest stage each one reached');
})->with(['other organization', 'draft segment', 'junk', 'array']);

test('without a slice the deal queries carry no contact condition', function () {
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    DashboardKpis::salesResultsByPeriod([($this->thisMonth)()], null);
    StageConversion::forPeriod(($this->thisMonth)(), null);
    TimeInStage::forPeriod(($this->thisMonth)(), null);

    expect(collect($sql)->filter(fn (string $query): bool => str_contains($query, 'from "contacts"') || str_contains($query, 'contact_segment')))->toBeEmpty();
});
