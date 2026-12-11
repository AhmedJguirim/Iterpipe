<?php

use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-11-27 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->creator = User::factory()->onboardingCompleted()->create(['name' => 'Della Creator', 'email' => 'deal.creator@example.test']);
    $this->org->members()->attach($this->creator, ['role' => OrganizationRole::Member->value]);

    $contact = Contact::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Board Contact',
        'email' => 'board.contact@example.test',
        'phone' => '+216 71 000 417',
    ]);
    $company = Company::factory()->create([
        'organization_id' => $this->org->id,
        'name' => 'Board Co',
        'notes' => 'Company secret note 5521',
    ]);
    $contact->companies()->attach($company->id);

    $this->makeBoardDeal = fn (string $title, string $stage, ?User $creator = null, array $extra = []): Deal => Deal::factory()->inStage($stage)->create([
        'organization_id' => $this->org->id,
        'created_by' => ($creator ?? $this->user)->id,
        'title' => $title,
        'status' => DealStatus::Open,
        ...$extra,
    ]);

    ($this->makeBoardDeal)('Board Deal A', 'Lead', $this->creator, [
        'value' => 1500,
        'contact_id' => $contact->id,
        'company_id' => $company->id,
        'notes' => 'Deal secret note 4417',
    ]);
    ($this->makeBoardDeal)('Board Deal B', 'Lead');
    ($this->makeBoardDeal)('Board Deal C', 'Discovery');

    $this->stageNames = ['Lead', 'Discovery', 'Proposal Sent', 'Negotiating', 'Won', 'Lost'];

    $this->boardXData = function (string $html): string {
        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();

        foreach ((new DOMXPath($document))->query('//*[@x-data]') as $element) {
            $xData = trim($element->getAttribute('x-data'));

            if (str_starts_with($xData, 'flowforge(')) {
                return $xData;
            }
        }

        throw new RuntimeException('The board element was not found.');
    };

    $this->boardState = function (string $html): array {
        $xData = ($this->boardXData)($html);

        preg_match("/columns: JSON\.parse\('(.*?)'\),/s", $xData, $match);

        return json_decode(json_decode('"'.$match[1].'"'), true);
    };

    $this->secretStrings = ['Deal secret note 4417', 'board.contact@example.test', 'Company secret note 5521', 'deal.creator@example.test'];
});

afterEach(function () {
    Carbon::setTestNow();
});

test('the state has one entry per stage with only the header keys', function () {
    $state = ($this->boardState)(Livewire::test(DealPipeline::class)->html());

    $stageIds = collect($this->stageNames)->map(fn (string $name): string => (string) pipelineStageNamed($this->org->id, $name)->id)->all();

    expect(array_map('strval', array_keys($state)))->toBe($stageIds)
        ->and($state)->toHaveCount(6);

    foreach ($state as $column) {
        expect(array_keys($column))->toEqualCanonicalizing(['id', 'label', 'color', 'icon', 'total', 'isCollapsed', 'canToggleCollapse', 'isCollapsedByAll', 'summary', 'limit', 'limitTotal', 'isFull'])
            ->and($column['summary'])->toBeNull();
    }

    expect($state[$stageIds[0]]['label'])->toBe('Lead')
        ->and($state[$stageIds[0]]['total'])->toBe(2)
        ->and($state[$stageIds[1]]['total'])->toBe(1)
        ->and($state[$stageIds[4]]['total'])->toBe(0);
});

test('the cards still render from the full column data', function () {
    Livewire::test(DealPipeline::class)
        ->assertSee('Board Deal A')
        ->assertSee('Board Deal B')
        ->assertSee('Board Deal C')
        ->assertSee('Board Contact · Board Co');
});

test('the page source does not leak card data the card does not show', function () {
    $html = Livewire::test(DealPipeline::class)->html();
    $xData = ($this->boardXData)($html);
    $stateJson = json_encode(($this->boardState)($html));

    foreach ([...$this->secretStrings, 'merge_snapshot', 'model', 'items'] as $needle) {
        expect($xData)->not->toContain($needle)
            ->and($stateJson)->not->toContain($needle);
    }

    foreach ($this->secretStrings as $secret) {
        expect($html)->not->toContain($secret);
    }
});

test('a viewer gets the same headers-only state', function () {
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($viewer);
    Filament::setTenant($this->org);

    $html = Livewire::test(DealPipeline::class)->html();
    $state = ($this->boardState)($html);

    expect($state)->toHaveCount(6);

    foreach ($state as $column) {
        expect(array_keys($column))->toEqualCanonicalizing(['id', 'label', 'color', 'icon', 'total', 'isCollapsed', 'canToggleCollapse', 'isCollapsedByAll', 'summary', 'limit', 'limitTotal', 'isFull'])
            ->and($column['summary'])->toBeNull();
    }

    expect($html)->not->toContain('Deal secret note 4417');
});

test('loading more cards keeps the state headers-only', function () {
    foreach (range(1, 21) as $number) {
        ($this->makeBoardDeal)("More Deal {$number}", 'Lead');
    }

    $leadId = (string) pipelineStageNamed($this->org->id, 'Lead')->id;

    $page = Livewire::test(DealPipeline::class)->assertDontSee('More Deal 21');

    $page->call('loadMoreItems', $leadId)->assertSee('More Deal 21');

    $state = ($this->boardState)($page->html());

    foreach ($state as $column) {
        expect(array_keys($column))->toEqualCanonicalizing(['id', 'label', 'color', 'icon', 'total', 'isCollapsed', 'canToggleCollapse', 'isCollapsedByAll', 'summary', 'limit', 'limitTotal', 'isFull'])
            ->and($column['summary'])->toBeNull();
    }

    expect($state[$leadId]['total'])->toBe(23);
});
