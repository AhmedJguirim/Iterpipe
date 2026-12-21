<?php

use App\Filament\Pages\Reports;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Widgets\Reports\LostReasonsWidget;
use App\Filament\Widgets\Reports\SalesResultsWidget;
use App\Filament\Widgets\Reports\TeamActivityWidget;
use App\Models\CompanyType;
use App\Models\Segment;
use App\Models\Tag;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Analytics\ReportSliceFixture;
use Tests\Feature\Security\SecurityPayloads;

use function Livewire\invade;

beforeEach(function () {
    $this->data = ReportSliceFixture::build();
    $this->team = $this->data->team;

    $this->forged = fn (): array => [
        'a Globex segment' => 'segment:'.$this->data->globexVip->id,
        'a draft segment' => 'segment:'.$this->data->draft->id,
        'a non numeric id' => 'segment:abc',
        'an injection' => 'segment:1 OR 1=1',
        'a huge id' => 'segment:99999999999999999999',
        'an array' => ['segment:'.$this->data->vip->id],
        'a nested array' => ['a' => ['b' => 'c']],
    ];

    $this->wonCount = function (array $pageFilters): array {
        $stats = [];

        foreach (invade(Livewire::test(SalesResultsWidget::class, ['pageFilters' => $pageFilters])->instance())->getStats() as $stat) {
            $stats[(string) $stat->getLabel()] = (string) $stat->getValue();
        }

        return $stats;
    };
});

afterEach(function () {
    Filament::setTenant(null);
});

test('a forged slice in the Reports URL or a Livewire update is ignored', function (string $name) {
    $value = ($this->forged)()[$name];

    $this->get(Reports::getUrl(['filters' => ['slice' => $value]], tenant: $this->team->org))
        ->assertOk()
        ->assertDontSee('Globex VIP');

    Livewire::withQueryParams(['filters' => ['slice' => $value]])->test(Reports::class)
        ->assertSuccessful()
        ->assertSet('filters.slice', null);

    Livewire::test(Reports::class)->set('filters.slice', $value)->assertHasNoErrors();

    $stats = ($this->wonCount)(['slice' => $value]);

    expect($stats['Deals Won This Month'])->toBe('3');

    Livewire::test(SalesResultsWidget::class, ['pageFilters' => ['slice' => $value]])->assertDontSee('Slice applied');
})->with(array_map(fn (string $name): array => [$name], [
    'a Globex segment', 'a draft segment', 'a non numeric id', 'an injection', 'a huge id', 'an array', 'a nested array',
]));

test('a forged slice in the deals list URL is ignored', function (array $query) {
    $list = Livewire::withQueryParams(['filters' => $query])->test(ListDeals::class)
        ->assertSuccessful()
        ->assertCountTableRecords(7)
        ->assertCanNotSeeTableRecords([$this->team->deals['G1']]);

    $labels = array_map(fn ($indicator) => $indicator->getLabel(), $list->instance()->getTable()->getFilterIndicators());

    expect(implode('|', $labels))->not->toContain('Segment:')->not->toContain('Tag:')->not->toContain('Company type:');

    $this->get(DealResource::getUrl('index', ['filters' => $query], tenant: $this->team->org))->assertOk();
})->with([
    'a Globex segment' => fn () => [['slice' => ['value' => 'segment:'.$this->data->globexVip->id]]],
    'a draft segment' => fn () => [['slice' => ['value' => 'segment:'.$this->data->draft->id]]],
    'a non numeric id' => [['slice' => ['value' => 'segment:abc']]],
    'an array' => fn () => [['slice' => ['value' => ['segment:'.$this->data->vip->id]]]],
    'a nested array' => [['slice' => ['value' => ['a' => ['b' => '1']]]]],
    'a scalar instead of the filter state' => [['slice' => 'segment:1']],
]);

test('an SQL payload in the deals list slice filter reaches no query', function (string $payload) {
    $sql = SecurityPayloads::queriesDuring(function () use ($payload): void {
        Livewire::withQueryParams(['filters' => ['slice' => ['value' => $payload]]])->test(ListDeals::class)->assertSuccessful();
    });

    SecurityPayloads::assertSqlIsClean($sql, $payload);
})->with(SecurityPayloads::sql());

test('an SQL payload in the Reports slice reaches no query', function (string $payload) {
    $sql = SecurityPayloads::queriesDuring(function () use ($payload): void {
        Livewire::withQueryParams(['filters' => ['slice' => $payload]])->test(Reports::class)->assertSuccessful();
        Livewire::test(SalesResultsWidget::class, ['pageFilters' => ['slice' => $payload]])->assertSuccessful();
    });

    SecurityPayloads::assertSqlIsClean($sql, $payload);
})->with(SecurityPayloads::sql());

test('a slice name is shown as text, never as markup', function (string $payload) {
    $segment = Segment::factory()->published()->create(['organization_id' => $this->team->org->id, 'name' => $payload]);
    $tag = Tag::factory()->create(['organization_id' => $this->team->org->id, 'name' => $payload]);
    $type = CompanyType::factory()->create(['organization_id' => $this->team->org->id, 'name' => $payload]);

    foreach (['segment:'.$segment->id, 'tag:'.$tag->id, 'company-type:'.$type->id] as $value) {
        $filters = ['slice' => $value];

        SecurityPayloads::assertHtmlIsInert(Livewire::test(TeamActivityWidget::class, ['pageFilters' => $filters])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(SalesResultsWidget::class, ['pageFilters' => $filters])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(LostReasonsWidget::class, ['pageFilters' => $filters])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(
            Livewire::withQueryParams(['filters' => ['slice' => ['value' => $value]]])->test(ListDeals::class)->html(),
            $payload,
        );
    }

    $page = $this->get(Reports::getUrl(tenant: $this->team->org))->assertOk()->getContent();

    foreach (['<script>alert(1)', '<img src=x onerror=alert(2)', '<svg onload=alert(3)', 'href="https://evil.example"'] as $marker) {
        expect($page)->not->toContain($marker);
    }
})->with(SecurityPayloads::xss());

test('another organization cannot see this organization slices', function () {
    $this->actingAs($this->team->carol);
    Filament::setTenant($this->team->globex);

    $options = Livewire::test(Reports::class)->instance()->getFiltersForm()->getComponent('slice')->getOptions();

    expect(json_encode($options))->toContain('Globex VIP')->not->toContain(':"VIP"')->not->toContain('Hot')->not->toContain('Partner');

    Livewire::test(Reports::class)->set('filters.slice', $this->data->vipValue())->assertHasNoErrors();

    expect(($this->wonCount)(['slice' => $this->data->vipValue()])['Deals Won This Month'])->toBe('1');
});
