<?php

use App\Enums\OrganizationRole;
use App\Enums\ReportPeriodPreset;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Reports;
use App\Filament\Widgets\Reports\LeadSourcesWidget;
use App\Filament\Widgets\Reports\LostReasonsWidget;
use App\Filament\Widgets\Reports\ReceivablesByClientWidget;
use App\Filament\Widgets\Reports\RevenueByClientWidget;
use App\Filament\Widgets\Reports\SalesResultsWidget;
use App\Filament\Widgets\Reports\SalesVelocityWidget;
use App\Filament\Widgets\Reports\StageConversionWidget;
use App\Filament\Widgets\Reports\TeamActivityWidget;
use App\Filament\Widgets\Reports\TimeInStageWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Analytics\TeamActivityFixture;

beforeEach(function () {
    $this->travelTo(TeamActivityFixture::now());
    $this->team = TeamActivityFixture::build();
});

test('every role opens the Reports page', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->team->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->team->org);

    $this->get(Reports::getUrl(tenant: $this->team->org))
        ->assertOk()
        ->assertSee('Reports')
        ->assertSeeLivewire(SalesResultsWidget::class)
        ->assertSeeLivewire(LostReasonsWidget::class)
        ->assertSeeLivewire(StageConversionWidget::class)
        ->assertSeeLivewire(SalesVelocityWidget::class)
        ->assertSeeLivewire(TimeInStageWidget::class)
        ->assertSeeLivewire(RevenueByClientWidget::class)
        ->assertSeeLivewire(ReceivablesByClientWidget::class)
        ->assertSeeLivewire(LeadSourcesWidget::class)
        ->assertSeeLivewire(TeamActivityWidget::class);
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);

test('a user of another organization cannot open the Reports page', function () {
    $this->actingAs($this->team->carol);
    $expected = $this->get(Filament::getUrl($this->team->org))->status();

    expect($expected)->toBeIn([403, 404]);

    $this->get(Reports::getUrl(tenant: $this->team->org))->assertStatus($expected);
});

test('the dashboard stays the home page', function () {
    $this->get(Filament::getUrl($this->team->org))
        ->assertOk()
        ->assertSeeLivewire(Dashboard::class)
        ->assertDontSeeLivewire(Reports::class);

    expect(Reports::getNavigationSort())->toBeGreaterThan(Dashboard::getNavigationSort());
});

test('the page has the shared filter form', function () {
    Livewire::test(Reports::class)
        ->assertFormFieldExists('period', 'filtersForm')
        ->assertFormFieldExists('owner', 'filtersForm')
        ->assertFormFieldExists('slice', 'filtersForm')
        ->assertFormFieldHidden('from', 'filtersForm')
        ->assertFormFieldHidden('to', 'filtersForm')
        ->fillForm(['period' => ReportPeriodPreset::Custom], 'filtersForm')
        ->assertFormFieldVisible('from', 'filtersForm')
        ->assertFormFieldVisible('to', 'filtersForm');

    expect(Livewire::test(Reports::class)->instance()->getWidgets())->toBe([SalesResultsWidget::class, LostReasonsWidget::class, StageConversionWidget::class, SalesVelocityWidget::class, TimeInStageWidget::class, RevenueByClientWidget::class, ReceivablesByClientWidget::class, LeadSourcesWidget::class, TeamActivityWidget::class]);
});

test('the Reports filters are remembered separately from the dashboard', function () {
    Livewire::test(Reports::class)->set('filters.period', ReportPeriodPreset::LastMonth->value);

    expect(session(md5(Reports::class).'_filters_'.$this->team->org->id)['period'])->toBe(ReportPeriodPreset::LastMonth->value)
        ->and(session(md5(Dashboard::class).'_filters_'.$this->team->org->id))->toBeNull();
});

test('forged URL filters never break the page', function (array $filters) {
    $this->get(Reports::getUrl(['filters' => $filters], tenant: $this->team->org))->assertOk();

    Livewire::withQueryParams(['filters' => $filters])->test(Reports::class)->assertSuccessful();
})->with([
    'arrays and junk' => [['period' => ['x'], 'from' => ['x'], 'to' => 'junk', 'owner' => ['1']]],
    'impossible date and injection' => [['period' => 'custom', 'from' => '2026-99-99', 'owner' => '1 OR 1=1']],
    'nested arrays' => [['period' => ['a' => ['b' => 'c']], 'owner' => ['a' => ['b']]]],
    'a slice array' => [['slice' => ['x']]],
]);

test('every reports widget renders with far dates', function (string $widget, string $from, string $to) {
    Livewire::test($widget, ['pageFilters' => ['period' => 'custom', 'from' => $from, 'to' => $to]])->assertSuccessful();
})->with(function (): Generator {
    foreach ((new Reports)->getWidgets() as $widget) {
        foreach (['0001-01-01 to 9999-12-31' => ['0001-01-01', '9999-12-31'], 'the widest allowed range' => ['1900-01-01', '2100-12-31']] as $name => [$from, $to]) {
            yield class_basename($widget).' '.$name => [$widget, $from, $to];
        }
    }
});

test('the sidebar links to Reports', function () {
    $this->get(Filament::getUrl($this->team->org))->assertSee(Reports::getUrl(tenant: $this->team->org));
});

test('the page shows six tabs, Sales results first', function () {
    $this->get(Reports::getUrl(tenant: $this->team->org))
        ->assertOk()
        ->assertSeeHtmlInOrder(['Sales results', 'Conversion', 'Velocity', 'Money', 'Sources', 'Team activity'])
        ->assertSeeLivewire(SalesResultsWidget::class)
        ->assertSeeLivewire(LostReasonsWidget::class)
        ->assertSeeLivewire(StageConversionWidget::class)
        ->assertSeeLivewire(SalesVelocityWidget::class)
        ->assertSeeLivewire(TimeInStageWidget::class)
        ->assertSeeLivewire(RevenueByClientWidget::class)
        ->assertSeeLivewire(ReceivablesByClientWidget::class)
        ->assertSeeLivewire(LeadSourcesWidget::class)
        ->assertSeeLivewire(TeamActivityWidget::class);
});

test('tab query strings never break the page', function (mixed $tab) {
    $this->get(Reports::getUrl(['tab' => $tab], tenant: $this->team->org))
        ->assertOk()
        ->assertSeeLivewire(SalesResultsWidget::class);
})->with([
    'team activity' => 'team-activity',
    'sales results' => 'sales-results',
    'conversion' => 'conversion',
    'velocity' => 'velocity',
    'money' => 'money',
    'sources' => 'sources',
    'unknown' => 'unknown',
    'array' => [['x']],
    'nested array' => [['a' => ['b']]],
]);

test('the tabs have stable keys and are kept in the query string', function () {
    $response = $this->get(Reports::getUrl(tenant: $this->team->org))
        ->assertOk()
        ->assertSee('isTabPersistedInQueryString: true', false)
        ->assertSee("tabQueryStringKey: 'tab'", false);

    $html = $response->getContent();
    $order = [];

    foreach (['sales-results', 'conversion', 'velocity', 'money', 'sources', 'team-activity'] as $key) {
        $response->assertSee("isTabSelected('{$key}')", false);
        $order[$key] = strpos($html, "isTabSelected('{$key}')");
    }

    expect(array_values($order))->toBe(collect($order)->sort()->values()->all());
});
