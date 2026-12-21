<?php

use App\Enums\OrganizationRole;
use App\Filament\Actions\ExportReportTableAction;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Reports;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Widgets\Reports\ReceivablesByClientWidget;
use App\Filament\Widgets\Reports\RevenueByClientWidget;
use App\Filament\Widgets\Reports\SalesResultsWidget;
use App\Filament\Widgets\Reports\TeamActivityWidget;
use App\Models\Organization;
use App\Models\User;
use App\Support\Reports\DashboardFilters;
use App\Support\Reports\DealListLink;
use App\Support\Reports\ReportSlice;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Analytics\ReportSliceFixture;

use function Livewire\invade;

beforeEach(function () {
    $this->data = ReportSliceFixture::build();
    $this->team = $this->data->team;
    $this->sessionKey = fn (?Organization $organization = null): string => md5(Reports::class).'_filters_'.($organization ?? $this->team->org)->id;

    $this->stats = function (array $pageFilters): array {
        $stats = [];

        foreach (invade(Livewire::test(SalesResultsWidget::class, ['pageFilters' => $pageFilters])->instance())->getStats() as $stat) {
            $stats[(string) $stat->getLabel()] = ['value' => (string) $stat->getValue(), 'url' => $stat->getUrl()];
        }

        return $stats;
    };
});

afterEach(function () {
    Filament::setTenant(null);
});

test('the Reports page has the slice select, the dashboard does not', function () {
    $page = Livewire::test(Reports::class)->assertFormFieldExists('slice', 'filtersForm');

    $field = $page->instance()->getFiltersForm()->getComponent('slice');

    expect($field->getOptions())->toBe([
        'Segments' => [$this->data->vipValue() => 'VIP'],
        'Tags' => [$this->data->hotValue() => 'Hot'],
        'Company types' => [$this->data->partnerValue() => 'Partner'],
    ])->and($field->getPlaceholder())->toBe('All records')
        ->and(json_encode($field->getOptions()))->not->toContain('Draft list')->not->toContain('Globex VIP');

    Livewire::test(Dashboard::class)->assertFormFieldDoesNotExist('slice', 'filtersForm');
});

test('every role can pick a slice', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->team->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);

    Livewire::test(Reports::class)
        ->set('filters.slice', $this->data->vipValue())
        ->assertSuccessful()
        ->assertSet('filters.slice', $this->data->vipValue());
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);

test('the slice is remembered per organization', function () {
    $second = Organization::factory()->create();
    $second->members()->attach($this->team->alice, ['role' => OrganizationRole::Owner->value]);

    Livewire::test(Reports::class)->set('filters.slice', $this->data->vipValue());

    expect(session(($this->sessionKey)())['slice'])->toBe($this->data->vipValue());

    Livewire::test(Reports::class)->assertSet('filters.slice', $this->data->vipValue());

    Filament::setTenant($second);

    Livewire::test(Reports::class)->assertSet('filters.slice', null);
});

test('a link with the slice opens the sliced page', function () {
    Livewire::withQueryParams(['filters' => ['slice' => $this->data->vipValue()]])->test(Reports::class)
        ->assertSet('filters.slice', $this->data->vipValue());

    $this->get(Reports::getUrl(['filters' => ['slice' => $this->data->vipValue()]], tenant: $this->team->org))->assertOk();
});

test('a remembered slice that is gone is emptied when the page opens', function (string $slice, Closure $change) {
    session([($this->sessionKey)() => ['slice' => ($this->data)->{$slice}(), 'period' => 'last_month']]);
    $change($this->data);

    Livewire::test(Reports::class)
        ->assertSet('filters.slice', null)
        ->assertSet('filters.period', 'last_month');

    expect(session(($this->sessionKey)())['slice'])->toBeNull()
        ->and(session(($this->sessionKey)())['period'])->toBe('last_month');
})->with([
    'a deleted segment' => ['vipValue', fn ($data) => $data->vip->delete()],
    'an unpublished segment' => ['vipValue', fn ($data) => $data->vip->update(['is_published' => false])],
    'a deleted tag' => ['hotValue', fn ($data) => $data->hot->delete()],
    'a deleted company type' => ['partnerValue', fn ($data) => $data->partner->delete()],
]);

test('a remembered slice that still exists is kept', function () {
    session([($this->sessionKey)() => ['slice' => $this->data->vipValue()]]);

    Livewire::test(Reports::class)->assertSet('filters.slice', $this->data->vipValue());
});

test('a slice of another organization is not offered or kept', function () {
    session([($this->sessionKey)() => ['slice' => 'segment:'.$this->data->globexVip->id]]);

    Livewire::test(Reports::class)->assertSet('filters.slice', null);
});

test('the sentence and label of each slice', function (string $value, string $sentence, string $label) {
    $slice = ReportSlice::fromFilterValue(($this->data)->{$value}());

    expect($slice->sentence())->toBe($sentence)->and($slice->label())->toBe($label);
})->with([
    'segment' => ['vipValue', 'Slice applied: only records linked to a contact in the segment "VIP" are counted.', 'Segment: VIP'],
    'tag' => ['hotValue', 'Slice applied: only records linked to a contact with the tag "Hot" are counted.', 'Tag: Hot'],
    'company type' => ['partnerValue', 'Slice applied: only records linked to a contact in a company of type "Partner" are counted.', 'Company type: Partner'],
]);

test('describe adds the sentence only with a slice', function () {
    expect(DashboardFilters::fromPageFilters([])->describe('Text.'))->toBe('Text.')
        ->and(DashboardFilters::fromPageFilters(['slice' => $this->data->hotValue()])->describe('Text.'))
        ->toBe('Text. Slice applied: only records linked to a contact with the tag "Hot" are counted.');
});

test('every report names the slice', function (string $widget) {
    $sentence = 'Slice applied: only records linked to a contact in the segment "VIP" are counted.';

    Livewire::test($widget, ['pageFilters' => ['slice' => $this->data->vipValue()]])->assertSee($sentence);
    Livewire::test($widget, ['pageFilters' => []])->assertDontSee('Slice applied');
})->with(fn (): array => array_map(fn (string $widget): array => [$widget], (new Reports)->getWidgets()));

test('the export modal names the filters', function (string $widget, string $text) {
    Livewire::test($widget, ['pageFilters' => ['slice' => $this->data->vipValue()]])
        ->mountAction(TestAction::make('exportTable')->table())
        ->assertMountedActionModalSee($text);
})->with([
    'team activity' => [TeamActivityWidget::class, 'Exports the rows the table shows now, with the period, owner and slice filters applied.'],
    'revenue by client' => [RevenueByClientWidget::class, 'Exports the rows the table shows now, with the period, owner and slice filters applied.'],
    'receivables by client' => [ReceivablesByClientWidget::class, 'Exports the rows the table shows now, as of today, with the owner and slice filters applied.'],
]);

test('the export modal keeps its old text without a slice', function () {
    Livewire::test(TeamActivityWidget::class, ['pageFilters' => []])
        ->mountAction(TestAction::make('exportTable')->table())
        ->assertMountedActionModalSee('Exports the rows the table shows now, with the period and owner filters applied.')
        ->assertMountedActionModalDontSee('slice');

    expect(ExportReportTableAction::periodModalText(DashboardFilters::fromPageFilters([])))
        ->toBe('Exports the rows the table shows now, with the period and owner filters applied.');
});

test('a member sees what their own export holds', function () {
    $this->actingAs($this->team->bob);

    Livewire::test(TeamActivityWidget::class, ['pageFilters' => ['slice' => $this->data->vipValue()]])
        ->mountAction(TestAction::make('exportTable')->table())
        ->assertMountedActionModalSee('Exports your own row for the selected period and slice. The owner filter does not apply.')
        ->assertMountedActionModalDontSee('Exports the rows the table shows now');

    Livewire::test(TeamActivityWidget::class, ['pageFilters' => []])
        ->mountAction(TestAction::make('exportTable')->table())
        ->assertMountedActionModalSee('Exports your own row for the selected period. The owner filter does not apply.');
});

test('the list behind each won and lost figure shows as many deals as the figure counts', function (array $filters, string $label, int $count) {
    $pageFilters = [];

    foreach ($filters as $key => $value) {
        $pageFilters[$key] = match ($value) {
            'vip' => $this->data->vipValue(),
            'hot' => $this->data->hotValue(),
            'partner' => $this->data->partnerValue(),
            'bob' => (string) $this->team->bob->id,
            default => $value,
        };
    }

    $stat = ($this->stats)($pageFilters)[$label];

    parse_str((string) parse_url($stat['url'], PHP_URL_QUERY), $query);

    expect((int) $stat['value'])->toBe($count);

    Livewire::withQueryParams($query)->test(ListDeals::class)->assertCountTableRecords($count);
})->with([
    'won, no slice' => [[], 'Deals Won This Month', 3],
    'lost, no slice' => [[], 'Deals Lost This Month', 2],
    'won, segment' => [['slice' => 'vip'], 'Deals Won This Month', 1],
    'lost, segment' => [['slice' => 'vip'], 'Deals Lost This Month', 1],
    'won, tag' => [['slice' => 'hot'], 'Deals Won This Month', 1],
    'lost, tag' => [['slice' => 'hot'], 'Deals Lost This Month', 0],
    'won, company type' => [['slice' => 'partner'], 'Deals Won This Month', 1],
    'won, segment and owner' => [['slice' => 'vip', 'owner' => 'bob'], 'Deals Won This Month', 0],
]);

test('the won url carries the slice after the owner', function () {
    $filters = DashboardFilters::fromPageFilters(['slice' => $this->data->vipValue(), 'owner' => (string) $this->team->bob->id]);

    expect(DealListLink::won($filters))->toEndWith('&filters[owner_id][value]='.$this->team->bob->id.'&filters[slice][value]='.$this->data->vipValue())
        ->and(DealListLink::lost($filters))->toEndWith('&filters[slice][value]='.$this->data->vipValue());
});

test('no slice and a foreign slice add nothing to the url', function (mixed $slice) {
    $value = $slice === 'globex' ? 'segment:'.$this->data->globexVip->id : $slice;

    expect(DealListLink::won(DashboardFilters::fromPageFilters(['slice' => $value])))->not->toContain('filters[slice]');
})->with(['none' => [null], 'globex' => ['globex'], 'draft' => ['segment:999999']]);

test('the created link keeps no slice', function () {
    expect(DealListLink::created(DashboardFilters::fromPageFilters(['slice' => $this->data->vipValue()])))->not->toContain('slice');
});
