<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe'])->id,
        'created_by' => $this->user->id,
        'title' => 'Retainer',
    ]);

    $dom = new DOMDocument;
    @$dom->loadHTML(Livewire::test(DealPipeline::class)->html(), LIBXML_NOERROR);

    $this->elements = collect(iterator_to_array($dom->getElementsByTagName('*')));

    $this->openDrawer = fn (): Testable => Livewire::test(DealPipeline::class)
        ->call('mountAction', 'openDeal', [], ['recordKey' => (string) $this->deal->id]);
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

test('on a phone the footer keeps Log Activity and Add Task, and hides the buttons the menu holds and Close', function () {
    $drawer = ($this->openDrawer)()->instance()->getMountedAction();
    $extra = $drawer->getExtraModalFooterActions();
    $classes = fn (string $name): ?string => $extra[$name]->getExtraAttributes()['class'] ?? null;

    foreach (['moveStage', 'editDeal', 'createQuote', 'openFullPage'] as $name) {
        expect($classes($name))->toBe('max-sm:hidden', $name);
    }

    expect($classes('logActivity'))->toBeNull()
        ->and($classes('addTask'))->toBeNull()
        ->and($drawer->getModalAction('cancel')->getExtraAttributes()['class'] ?? null)->toBe('max-sm:hidden')
        ->and($extra[0]->isVisible())->toBeTrue()
        ->and($extra[0]->getExtraDropdownAttributes()['class'] ?? null)->toBe('order-last sm:hidden')
        ->and($extra[0]->getDropdownPlacement())->toBe('top-end');
});

test('the menu links open the quote form and the page of the open deal', function () {
    $menu = ($this->openDrawer)()->instance()->getMountedAction()->getExtraModalFooterActions()[0]->getFlatActions();

    expect($menu['createQuote']->getUrl())->toBe(QuoteResource::getUrl('create', ['deal' => $this->deal->id]))
        ->and($menu['openFullPage']->getUrl())->toBe(DealResource::getUrl('view', ['record' => $this->deal]));
});

test('a viewer gets the full page button, not a menu with one entry', function () {
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($viewer);
    Filament::setTenant($this->org);

    $extra = ($this->openDrawer)()->instance()->getMountedAction()->getExtraModalFooterActions();

    expect($extra[0]->isVisible())->toBeFalse()
        ->and($extra['openFullPage']->isVisible())->toBeTrue()
        ->and($extra['openFullPage']->getExtraAttributes())->not->toHaveKey('class');
});

test('the new deal window carries the class the phone theme rules target', function (string $action) {
    $component = ($this->openDrawer)()
        ->call('mountAction', $action, [], ['recordKey' => (string) $this->deal->id])
        ->mountAction(TestAction::make('createOption')->schemaComponent('deal_id'));

    expect($component->instance()->mountedActions)->toHaveCount(3)
        ->and($component->instance()->getMountedAction()->getExtraModalWindowAttributes()['class'] ?? null)->toBe('new-deal-window')
        ->and(file_get_contents(resource_path('css/filament/admin/theme.css')))->toContain('.new-deal-window');
})->with(['logActivity', 'addTask']);

test('the deal drawer carries the class the theme rules target', function () {
    $drawer = ($this->openDrawer)()->instance()->getMountedAction();

    expect($drawer->getExtraModalWindowAttributes()['class'] ?? null)->toBe('deal-drawer-window')
        ->and(file_get_contents(resource_path('css/filament/admin/theme.css')))->toContain('.deal-drawer-window');
});
