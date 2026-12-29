<?php

use App\Enums\DealStatus;
use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Exceptions\DealNoLongerExists;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Jobs\ResyncContactSegments;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\OwnerChange;
use App\Models\PipelineStage;
use App\Models\Segment;
use App\Models\User;
use App\Services\DealImportService;
use App\Services\Deals\DefaultPipeline;
use App\Services\Deals\PipelineStageOrder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olga Owner', 'email' => 'olga@example.com']);
    $this->org = $this->olga->personalOrganization();
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member', 'email' => 'bob@example.com']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->org);

    $this->stageId = fn (string $name): int => pipelineStageNamed($this->org->id, $name)->id;

    [$this->a, $this->b, $this->c, $this->d] = collect(['Alpha deal', 'Bravo deal', 'Charlie deal', 'Delta deal'])
        ->map(fn (string $title, int $index): Deal => Deal::factory()->inStage('Lead')->create([
            'organization_id' => $this->org->id,
            'created_by' => $this->olga->id,
            'owner_id' => $this->olga->id,
            'title' => $title,
            'position' => (string) (($index + 1) * 1000),
        ]))
        ->all();

    sentFilamentNotificationData();
});

/**
 * Deletes the deals, the way another request would, when the first save of each starts.
 */
function deleteDealsWhenSaved(Deal ...$deals): void
{
    $pending = array_map(fn (Deal $deal): int => $deal->id, $deals);

    Deal::saving(function (Deal $deal) use (&$pending): void {
        if (in_array($deal->id, $pending, true)) {
            $pending = array_diff($pending, [$deal->id]);
            DB::table('deals')->where('id', $deal->id)->delete();
        }
    });
}

/**
 * Deletes the deal right after the board has looked it up, so the board holds a model of a deal that is gone.
 */
function deleteDealWhenFound(Deal $deal): void
{
    $deleted = false;

    DB::listen(function ($query) use (&$deleted, $deal): void {
        if (! $deleted && str_contains($query->sql, 'select * from "deals" where "deals"."id" = ?')) {
            $deleted = true;
            DB::table('deals')->where('id', $deal->id)->delete();
        }
    });
}

/**
 * @return array<int, string>
 */
function dealGoneTitles(): array
{
    return array_column(sentFilamentNotificationData(), 'title');
}

/**
 * Records, while the callback runs, the queries on deals and their history with the transaction level above the test's.
 *
 * @return array<int, array{sql: string, level: int, bindings: array<int, mixed>}>
 */
function dealHistoryQueries(Closure $callback): array
{
    $base = DB::transactionLevel();
    $queries = [];
    $recording = true;

    DB::listen(function ($query) use (&$queries, &$recording, $base): void {
        if ($recording) {
            $queries[] = ['sql' => $query->sql, 'level' => DB::transactionLevel() - $base, 'bindings' => $query->bindings];
        }
    });

    $callback();
    $recording = false;

    return $queries;
}

/**
 * @param  array<int, array{sql: string, level: int, bindings: array<int, mixed>}>  $queries
 * @return array<int, string>
 */
function summarisedDealQueries(array $queries): array
{
    return collect($queries)
        ->map(function (array $query): ?string {
            if (preg_match('/^(select|update|insert)(?:.*? from| into)? "(deals|deal_stage_changes|owner_changes)"/', $query['sql'], $match) !== 1) {
                return null;
            }

            $lock = str_ends_with($query['sql'], 'for no key update') ? ' for no key update' : '';

            return "{$match[1]} {$match[2]}{$lock} @{$query['level']}";
        })
        ->filter()
        ->values()
        ->all();
}

test('the bulk assign skips a deal deleted meanwhile and finishes', function (bool $toBob, string $title) {
    deleteDealsWhenSaved($this->c);
    $owner = $toBob ? $this->bob->id : null;

    Livewire::test(ListDeals::class)->callTableBulkAction('assignOwner', [$this->a, $this->b, $this->c, $this->d], ['owner_id' => $owner]);

    $sent = sentFilamentNotificationData();

    expect(array_column($sent, 'title'))->toBe([$title])
        ->and($sent[0]['body'])->toBe('1 deal no longer exists and was skipped.')
        ->and($sent[0]['status'])->toBe('success')
        ->and(Deal::query()->whereKey($this->c->id)->exists())->toBeFalse();

    foreach ([$this->a, $this->b, $this->d] as $deal) {
        expect($deal->fresh()->owner_id)->toBe($owner)
            ->and(OwnerChange::query()->where('deal_id', $deal->id)->count())->toBe(1);
    }
})->with([
    'to Bob' => [true, 'Assigned 3 deals to Bob Member'],
    'to nobody' => [false, 'Removed the owner of 3 deals'],
]);

test('the bulk assign words two skipped deals in the plural', function () {
    deleteDealsWhenSaved($this->b, $this->c);

    Livewire::test(ListDeals::class)->callTableBulkAction('assignOwner', [$this->a, $this->b, $this->c, $this->d], ['owner_id' => $this->bob->id]);

    $sent = sentFilamentNotificationData();

    expect(array_column($sent, 'title'))->toBe(['Assigned 2 deals to Bob Member'])
        ->and($sent[0]['body'])->toBe('2 deals no longer exist and were skipped.');
});

test('the bulk assign warns when every deal is gone', function () {
    deleteDealsWhenSaved($this->a, $this->b);

    Livewire::test(ListDeals::class)->callTableBulkAction('assignOwner', [$this->a, $this->b], ['owner_id' => $this->bob->id]);

    $sent = sentFilamentNotificationData();

    expect(array_column($sent, 'title'))->toBe(['No deal was changed'])
        ->and($sent[0]['status'])->toBe('warning')
        ->and($sent[0]['body'])->toBe('2 deals no longer exist and were skipped.')
        ->and(OwnerChange::query()->count())->toBe(0);
});

test('the bulk assign has no body when no deal is gone', function () {
    Livewire::test(ListDeals::class)->callTableBulkAction('assignOwner', [$this->a, $this->b], ['owner_id' => $this->bob->id]);

    $sent = sentFilamentNotificationData();

    expect(array_column($sent, 'title'))->toBe(['Assigned 2 deals to Bob Member'])
        ->and($sent[0]['body'] ?? null)->toBeNull();
});

test('a change of one deal deleted meanwhile says so and goes back to the list', function (string $change) {
    $isEdit = str_starts_with($change, 'edit');
    $page = Livewire::test($isEdit ? EditDeal::class : ViewDeal::class, ['record' => $this->a->id]);
    sentFilamentNotificationData();
    deleteDealsWhenSaved($this->a);

    match ($change) {
        'edit owner' => $page->fillForm(['owner_id' => $this->bob->id])->call('save'),
        'edit stage' => $page->fillForm(['pipeline_stage_id' => ($this->stageId)('Won')])->call('save'),
        'move to won' => $page->callAction('moveToWon'),
        'move to lost' => $page->callAction('moveToLost', []),
    };

    $sent = sentFilamentNotificationData();

    expect(array_column($sent, 'title'))->toBe(['This deal no longer exists'])
        ->and($sent[0]['body'])->toBe('It was deleted in the meantime. Nothing was changed.')
        ->and($sent[0]['status'])->toBe('warning')
        ->and(OwnerChange::query()->count())->toBe(0);

    $page->assertRedirect(DealResource::getUrl('index'))->assertNotDispatched('dealUpdated');
})->with(['edit owner', 'edit stage', 'move to won', 'move to lost']);

test('the board says a deal deleted meanwhile no longer exists and closes what was open', function (string $change) {
    $page = Livewire::test(DealPipeline::class);

    if (str_starts_with($change, 'drawer')) {
        $action = $change === 'drawer move stage' ? 'moveStage' : 'editDeal';
        $page->call('mountAction', 'openDeal', [], ['recordKey' => (string) $this->a->id])
            ->call('mountAction', $action, [], ['recordKey' => (string) $this->a->id])
            ->fillForm($action === 'moveStage' ? ['pipeline_stage_id' => ($this->stageId)('Won')] : ['owner_id' => $this->bob->id]);
    }

    sentFilamentNotificationData();
    $change === 'drawer edit' ? deleteDealsWhenSaved($this->a) : deleteDealWhenFound($this->a);

    match ($change) {
        'drag to won' => $page->call('moveCard', (string) $this->a->id, (string) ($this->stageId)('Won')),
        'drag to lost' => $page->call('moveCard', (string) $this->a->id, (string) ($this->stageId)('Lost')),
        'drag inside lead' => $page->call('moveCard', (string) $this->a->id, (string) ($this->stageId)('Lead'), (string) $this->b->id, (string) $this->c->id),
        default => $page->call('callMountedAction'),
    };

    $page->assertOk()
        ->assertSet('mountedActions', [])
        ->assertDontSee('Alpha deal')
        ->assertSee('Bravo deal');

    expect(dealGoneTitles())->toBe(['This deal no longer exists'])
        ->and(OwnerChange::query()->count())->toBe(0);
})->with(['drag to won', 'drag to lost', 'drag inside lead', 'drawer move stage', 'drawer edit']);

test('dragging a card that is gone or not the organization\'s says it no longer exists', function (string $case) {
    $page = Livewire::test(DealPipeline::class);
    $eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $foreign = Deal::factory()->create(['organization_id' => $eve->personalOrganization()->id, 'created_by' => $eve->id, 'title' => 'Eve deal']);
    $key = $case === 'deleted before the drag' ? $this->a->id : $foreign->id;

    if ($case === 'deleted before the drag') {
        DB::table('deals')->where('id', $this->a->id)->delete();
    }

    $stored = fn (): array => DB::table('deals')->orderBy('id')->get(['id', 'pipeline_stage_id', 'position', 'owner_id'])->map(fn (object $row): array => (array) $row)->all();
    $before = [$stored(), DB::table('deal_stage_changes')->count()];
    sentFilamentNotificationData();

    $page->call('moveCard', (string) $key, (string) ($this->stageId)('Won'))->assertOk();

    expect(dealGoneTitles())->toBe(['This deal no longer exists'])
        ->and([$stored(), DB::table('deal_stage_changes')->count()])->toBe($before);
})->with(['deleted before the drag', 'deal of another organization']);

test('deleting a stage skips a deal deleted meanwhile and counts only the moved ones', function () {
    $lead = pipelineStageNamed($this->org->id, 'Lead');
    $target = PipelineStage::query()->where('pipeline_id', $lead->pipeline_id)->where('type', DealStatus::Open->value)->whereKeyNot($lead->id)->orderBy('position')->firstOrFail();
    deleteDealsWhenSaved($this->b);

    $moved = PipelineStageOrder::deleteOpenStage(DefaultPipeline::ensureFor($this->org), $lead, $target->id);

    expect($moved)->toBe(3)
        ->and(PipelineStage::query()->whereKey($lead->id)->exists())->toBeFalse();

    foreach ([$this->a, $this->c, $this->d] as $deal) {
        expect($deal->fresh()->pipeline_stage_id)->toBe($target->id)
            ->and(DealStageChange::query()->where('deal_id', $deal->id)->count())->toBe(2)
            ->and(DealStageChange::query()->where('deal_id', $deal->id)->where('to_pipeline_stage_id', $target->id)->count())->toBe(1);
    }
});

test('deleting a stage locks its deals before the stage', function () {
    $lead = pipelineStageNamed($this->org->id, 'Lead');
    $targetId = PipelineStage::query()->where('pipeline_id', $lead->pipeline_id)->where('type', DealStatus::Open->value)->whereKeyNot($lead->id)->value('id');
    $pipeline = DefaultPipeline::ensureFor($this->org);

    $queries = dealHistoryQueries(fn () => PipelineStageOrder::deleteOpenStage($pipeline, $lead, $targetId));

    $dealsLock = collect($queries)->search(fn (array $query): bool => str_starts_with($query['sql'], 'select "id" from "deals"')
        && str_contains($query['sql'], '"pipeline_stage_id" = ?')
        && str_ends_with($query['sql'], 'for no key update'));
    $stageLock = collect($queries)->search(fn (array $query): bool => str_contains($query['sql'], 'from "pipeline_stages"')
        && str_ends_with($query['sql'], 'for update'));

    expect($dealsLock)->toBeInt()
        ->and($stageLock)->toBeInt()
        ->and($dealsLock)->toBeLessThan($stageLock)
        ->and($queries[$dealsLock]['level'])->toBeGreaterThan(0)
        ->and($queries[$dealsLock]['bindings'])->toBe([$this->org->id, $lead->id]);
});

test('the import fails the row of a deal deleted meanwhile and goes on', function () {
    deleteDealsWhenSaved($this->a);
    $service = new DealImportService($this->org->id, $this->olga->id, null, ImportMode::UpdateOnly);

    $gone = $service->processRow(['id' => (string) $this->a->id, 'owner' => 'bob@example.com']);

    expect($gone)->toBe(['success' => false, 'error' => "No deal with id {$this->a->id}.", 'warning' => null])
        ->and($service->updatedDealsCount())->toBe(0)
        ->and(OwnerChange::query()->count())->toBe(0);

    $next = $service->processRow(['id' => (string) $this->b->id, 'title' => 'Renamed']);

    expect($next['success'])->toBeTrue()
        ->and($this->b->fresh()->title)->toBe('Renamed')
        ->and($service->updatedDealsCount())->toBe(1);
});

test('a surrounding transaction stays usable after a skipped deal', function () {
    deleteDealsWhenSaved($this->a);
    $caught = false;

    DB::transaction(function () use (&$caught): void {
        try {
            $this->a->update(['pipeline_stage_id' => ($this->stageId)('Won')]);
        } catch (DealNoLongerExists) {
            $caught = true;
        }

        $this->b->update(['title' => 'Still stored']);
    });

    expect($caught)->toBeTrue()
        ->and($this->b->fresh()->title)->toBe('Still stored');
});

test('another database error still stops the action and stores nothing', function (string $table, string $change) {
    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT refuse_history CHECK (false) NOT VALID");
    $rows = DB::table($table)->count();

    $run = match ($change) {
        'bulk' => fn () => Livewire::test(ListDeals::class)->callTableBulkAction('assignOwner', [$this->a], ['owner_id' => $this->bob->id]),
        'import' => fn () => (new DealImportService($this->org->id, $this->olga->id, null, ImportMode::UpdateOnly))->processRow(['id' => (string) $this->a->id, 'owner' => 'bob@example.com']),
        'stage' => fn () => $this->a->update(['pipeline_stage_id' => ($this->stageId)('Won')]),
    };

    expect($run)->toThrow(QueryException::class);

    expect($this->a->fresh()->owner_id)->toBe($this->olga->id)
        ->and($this->a->fresh()->pipeline_stage_id)->toBe(($this->stageId)('Lead'))
        ->and(DB::table($table)->count())->toBe($rows);
})->with([
    'owner history, bulk assign' => ['owner_changes', 'bulk'],
    'owner history, import' => ['owner_changes', 'import'],
    'stage history, save' => ['deal_stage_changes', 'stage'],
]);

test('a save of owner and stage stores both histories or neither', function () {
    DB::statement('ALTER TABLE owner_changes ADD CONSTRAINT refuse_history CHECK (false) NOT VALID');
    $rows = DealStageChange::query()->count();

    expect(fn () => $this->a->update(['owner_id' => $this->bob->id, 'pipeline_stage_id' => ($this->stageId)('Won')]))->toThrow(QueryException::class);

    expect($this->a->fresh()->pipeline_stage_id)->toBe(($this->stageId)('Lead'))
        ->and($this->a->fresh()->owner_id)->toBe($this->olga->id)
        ->and(DealStageChange::query()->count())->toBe($rows);
});

test('a save refused by a model listener stores no history', function () {
    Deal::updating(fn (): bool => false);
    $rows = DealStageChange::query()->count();

    expect($this->a->update(['owner_id' => $this->bob->id]))->toBeFalse()
        ->and($this->a->fresh()->owner_id)->toBe($this->olga->id)
        ->and(OwnerChange::query()->count())->toBe(0)
        ->and(DealStageChange::query()->count())->toBe($rows);
});

test('an owner or a stage deleted meanwhile still fails and stores nothing', function (string $gone, string $exception) {
    $parked = PipelineStageOrder::addOpenStage(DefaultPipeline::ensureFor($this->org), ['name' => 'Parked', 'color' => 'gray', 'probability' => 10]);
    $change = $gone === 'owner' ? ['owner_id' => $this->bob->id] : ['pipeline_stage_id' => $parked->id];
    $rows = DealStageChange::query()->count();

    Deal::saving(function () use ($gone, $parked): void {
        $gone === 'owner'
            ? DB::table('users')->where('id', $this->bob->id)->delete()
            : DB::table('pipeline_stages')->where('id', $parked->id)->delete();
    });

    expect(fn () => $this->a->update($change))->toThrow($exception);

    expect($this->a->fresh()->owner_id)->toBe($this->olga->id)
        ->and($this->a->fresh()->pipeline_stage_id)->toBe(($this->stageId)('Lead'))
        ->and(OwnerChange::query()->count())->toBe(0)
        ->and(DealStageChange::query()->count())->toBe($rows);
})->with([
    'owner' => ['owner', QueryException::class],
    'stage' => ['stage', ModelNotFoundException::class],
]);

test('only a change of the owner or the stage locks the deal and writes history in one transaction', function (string $attribute, array $expected) {
    $value = match ($attribute) {
        'title' => 'Renamed',
        'owner_id' => $this->bob->id,
        'pipeline_stage_id' => ($this->stageId)('Won'),
    };

    $queries = dealHistoryQueries(fn () => $this->a->update([$attribute => $value]));

    expect(summarisedDealQueries($queries))->toBe($expected);
})->with([
    'title' => ['title', ['update deals @0']],
    'owner' => ['owner_id', ['select deals for no key update @1', 'update deals @1', 'insert owner_changes @1']],
    'stage' => ['pipeline_stage_id', ['select deals for no key update @1', 'update deals @1', 'insert deal_stage_changes @1']],
]);

test('the lock finds the deal whatever organization the context names', function () {
    $eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    Filament::setTenant($eve->personalOrganization());
    $won = PipelineStage::forOrganization($this->org->id)->where('type', DealStatus::Won->value)->value('id');

    $this->a->update(['pipeline_stage_id' => $won]);

    expect(Deal::forOrganization($this->org->id)->findOrFail($this->a->id)->pipeline_stage_id)->toBe($won);
});

test('model events and the segment resync of a save are unchanged, and a skipped deal has neither', function () {
    Segment::factory()->published()->create(['organization_id' => $this->org->id]);
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $this->a->update(['contact_id' => $contact->id]);
    $events = [];

    foreach (['saving', 'updating', 'updated', 'saved'] as $event) {
        Deal::{$event}(function () use (&$events, $event): void {
            $events[] = $event;
        });
    }

    Queue::fake([ResyncContactSegments::class]);

    $this->a->update(['owner_id' => $this->bob->id, 'pipeline_stage_id' => ($this->stageId)('Won')]);

    expect($events)->toBe(['saving', 'updating', 'updated', 'saved']);
    Queue::assertPushed(ResyncContactSegments::class, 1);

    $events = [];
    DB::table('deals')->where('id', $this->a->id)->delete();

    expect(fn () => $this->a->update(['owner_id' => null]))->toThrow(DealNoLongerExists::class, 'This deal no longer exists.')
        ->and($events)->toBe(['saving']);
    Queue::assertPushed(ResyncContactSegments::class, 1);
});
