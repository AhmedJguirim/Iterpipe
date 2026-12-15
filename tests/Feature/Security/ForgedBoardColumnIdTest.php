<?php

use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Models\Deal;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    config(['app.debug' => true]);

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->leadId = (string) pipelineStageNamed($this->org->id, 'Lead')->id;
    $this->log = fakeSecurityLog();
});

/**
 * @return list<array<string, mixed>>
 */
function boardColumnLines(TestHandler $log): array
{
    return array_values(collect(securityLogEntries($log))->where('event', 'request.forged_payload')->all());
}

/**
 * @param  array<string, mixed>  $line
 */
function expectBoardColumnRefusal(array $line, string $member): void
{
    expect($line['context']['guard'])->toBe('board_column')
        ->and($line['context']['member'])->toBe($member);
}

test('a forged column id on load more answers 419 and logs once', function (string $column) {
    Livewire::test(DealPipeline::class)->call('loadMoreItems', $column)->assertStatus(419);

    $lines = boardColumnLines($this->log);

    expect($lines)->toHaveCount(1);
    expectBoardColumnRefusal($lines[0], 'loadMoreItems');

    expect(array_values($lines[0]['context']))->not->toContain($column);
})->with([
    'text' => 'x',
    'sql' => '1 OR 1=1',
    'zero' => '0',
    'negative' => '-1',
    'overflow' => '99999999999999999999',
    'empty' => '',
    'padded' => ' 5',
]);

test("another organization's stage id is refused", function () {
    $other = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $foreignId = (string) pipelineStageNamed($other->personalOrganization()->id, 'Lead')->id;

    expect($foreignId)->not->toBe($this->leadId);

    Livewire::test(DealPipeline::class)->call('loadMoreItems', $foreignId)->assertStatus(419);

    $lines = boardColumnLines($this->log);

    expect($lines)->toHaveCount(1);
    expectBoardColumnRefusal($lines[0], 'loadMoreItems');
});

test('the other column id entry points refuse the same way', function (string $method) {
    Livewire::test(DealPipeline::class)->call($method, 'x')->assertStatus(419);

    $lines = boardColumnLines($this->log);

    expect($lines)->toHaveCount(1);
    expectBoardColumnRefusal($lines[0], $method);
})->with(['loadAllItems', 'isColumnFullyLoaded', 'getBoardPositionInColumn']);

test('a count below 1 is refused', function (int $count) {
    Livewire::test(DealPipeline::class)->call('loadMoreItems', $this->leadId, $count)->assertStatus(419);

    $lines = boardColumnLines($this->log);

    expect($lines)->toHaveCount(1);
    expectBoardColumnRefusal($lines[0], 'loadMoreItems');
})->with([0, -5]);

test('a real column still loads more and nothing is logged', function () {
    foreach (range(1, 21) as $number) {
        Deal::factory()->inStage('Lead')->create([
            'organization_id' => $this->org->id,
            'created_by' => $this->owner->id,
            'title' => "More Deal {$number}",
            'status' => DealStatus::Open,
        ]);
    }

    $page = Livewire::test(DealPipeline::class)->assertDontSee('More Deal 21');

    $page->call('loadMoreItems', $this->leadId)->assertOk()->assertSee('More Deal 21');

    expect(boardColumnLines($this->log))->toBe([]);
});

test('the real column entry points are not refused', function () {
    $page = Livewire::test(DealPipeline::class);

    $page->call('loadAllItems', $this->leadId)->assertOk();
    $page->call('isColumnFullyLoaded', $this->leadId)->assertOk();
    $page->call('getBoardPositionInColumn', $this->leadId)->assertOk();

    expect(boardColumnLines($this->log))->toBe([]);
});

test('a real column still reports whether it is fully loaded', function () {
    foreach (range(1, 21) as $number) {
        Deal::factory()->inStage('Lead')->create([
            'organization_id' => $this->org->id,
            'created_by' => $this->owner->id,
            'title' => "Paged Deal {$number}",
            'status' => DealStatus::Open,
        ]);
    }

    $page = Livewire::test(DealPipeline::class);
    $discoveryId = (string) pipelineStageNamed($this->org->id, 'Discovery')->id;

    expect($page->instance()->isColumnFullyLoaded($this->leadId))->toBeFalse()
        ->and($page->instance()->isColumnFullyLoaded($discoveryId))->toBeTrue();
});

test('a viewer loading more on a real column is not refused', function () {
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($viewer);

    Livewire::test(DealPipeline::class)->call('loadMoreItems', $this->leadId)->assertOk();

    expect(boardColumnLines($this->log))->toBe([]);
});
