<?php

use App\Filament\Resources\Deals\Pages\ListDeals;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Analytics\ReportSliceFixture;

beforeEach(function () {
    $this->data = ReportSliceFixture::build();
    $this->deals = fn (string ...$titles): array => array_values(array_map(fn (string $title) => $this->data->team->deals[$title], $titles));
    $this->allDeals = ($this->deals)('S1', 'S2', 'S3', 'S4', 'S5', 'S6', 'S7');
});

afterEach(function () {
    Filament::setTenant(null);
});

test('the filter keeps the deals linked to a contact in the slice', function (string $value, array $titles, string $indicator) {
    $list = Livewire::withQueryParams(['filters' => ['slice' => ['value' => ($this->data)->{$value}()]]])->test(ListDeals::class);

    $list->assertCanSeeTableRecords(($this->deals)(...$titles), inOrder: false)
        ->assertCountTableRecords(count($titles));

    expect(array_map(fn ($indicator) => $indicator->getLabel(), $list->instance()->getTable()->getFilterIndicators()))->toContain($indicator);
})->with([
    'segment' => ['vipValue', ['S1', 'S2', 'S6'], 'Segment: VIP'],
    'tag' => ['hotValue', ['S3'], 'Tag: Hot'],
    'company type' => ['partnerValue', ['S1', 'S2', 'S6'], 'Company type: Partner'],
]);

test('clearing the filter shows every deal again', function () {
    $list = Livewire::withQueryParams(['filters' => ['slice' => ['value' => $this->data->vipValue()]]])->test(ListDeals::class)
        ->assertCountTableRecords(3)
        ->removeTableFilter('slice', 'value')
        ->assertCountTableRecords(7)
        ->assertCanSeeTableRecords($this->allDeals, inOrder: false);

    $labels = array_map(fn ($indicator) => $indicator->getLabel(), $list->instance()->getTable()->getFilterIndicators());

    expect(implode('|', $labels))->not->toContain('Segment:');
});

test('a segment deleted after the link was copied shows every deal and no indicator', function () {
    $this->data->vip->delete();

    $list = Livewire::withQueryParams(['filters' => ['slice' => ['value' => $this->data->vipValue()]]])->test(ListDeals::class)
        ->assertSuccessful()
        ->assertSet('tableFilters.slice.value', null)
        ->assertCountTableRecords(7);

    $labels = array_map(fn ($indicator) => $indicator->getLabel(), $list->instance()->getTable()->getFilterIndicators());

    expect(implode('|', $labels))->not->toContain('Segment:');
});

test('a segment of another organization in the link is emptied from the select', function () {
    Livewire::withQueryParams(['filters' => ['slice' => ['value' => 'segment:'.$this->data->globexVip->id]]])->test(ListDeals::class)
        ->assertSuccessful()
        ->assertSet('tableFilters.slice.value', null)
        ->assertCountTableRecords(7);
});

test('the filter offers the grouped slices and sits after the owner filter', function () {
    $list = Livewire::test(ListDeals::class);
    $filters = array_keys($list->instance()->getTable()->getFilters());

    expect(array_search('slice', $filters))->toBe(array_search('owner_id', $filters) + 1)
        ->and($list->instance()->getTableFiltersForm()->getComponent('slice.value')->getOptions())->toBe([
            'Segments' => [$this->data->vipValue() => 'VIP'],
            'Tags' => [$this->data->hotValue() => 'Hot'],
            'Company types' => [$this->data->partnerValue() => 'Partner'],
        ]);
});

test('a forged slice set on the open list changes nothing', function (string $name) {
    $value = [
        'a Globex segment' => 'segment:'.$this->data->globexVip->id,
        'a draft segment' => 'segment:'.$this->data->draft->id,
        'an array' => ['x'],
    ][$name];

    $list = Livewire::test(ListDeals::class)
        ->set('tableFilters.slice.value', $value)
        ->assertSuccessful()
        ->assertCountTableRecords(7)
        ->assertDontSee('Globex VIP')
        ->assertCanNotSeeTableRecords([$this->data->team->deals['G1']]);

    $labels = array_map(fn ($indicator) => $indicator->getLabel(), $list->instance()->getTable()->getFilterIndicators());

    expect(implode('|', $labels))->not->toContain('Segment:');
})->with(['a Globex segment', 'a draft segment', 'an array']);
