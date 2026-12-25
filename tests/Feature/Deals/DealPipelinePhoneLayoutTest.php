<?php

use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Models\Deal;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->user->id,
        'title' => 'Retainer',
    ]);

    $dom = new DOMDocument;
    @$dom->loadHTML(Livewire::test(DealPipeline::class)->html(), LIBXML_NOERROR);

    $this->elements = collect(iterator_to_array($dom->getElementsByTagName('*')));
});

test('every column switches dragging off below 640 px when it starts and on every resize', function () {
    $columns = $this->elements->filter(fn (DOMElement $element): bool => $element->hasAttribute('x-sortable'))->values();

    expect($columns)->toHaveCount(6)
        ->and($columns->map(fn (DOMElement $column): string => $column->getAttribute('x-init'))->unique()->all())
        ->toBe([<<<'JS'
            $nextTick(() => $el.sortable?.option('disabled', window.matchMedia('(width < 40rem)').matches))
            JS])
        ->and($columns->map(fn (DOMElement $column): string => $column->getAttribute('x-on:resize.window'))->unique()->all())
        ->toBe([<<<'JS'
            $el.sortable?.option('disabled', window.matchMedia('(width < 40rem)').matches)
            JS]);
});

test('a card shows the grabbing hand only from 640 px up', function () {
    $card = $this->elements->first(fn (DOMElement $element): bool => $element->getAttribute('data-card-id') === (string) $this->deal->id);

    expect($card)->not->toBeNull()
        ->and(explode(' ', $card->getAttribute('class')))
        ->toContain('sm:active:cursor-grabbing')
        ->not->toContain('active:cursor-grabbing');
});

test('Filament still exposes the sortable instance the board switches off', function () {
    expect(file_get_contents(base_path('vendor/filament/support/resources/js/sortable.js')))
        ->toContain('el.sortable = Sortable.create(el');
});
