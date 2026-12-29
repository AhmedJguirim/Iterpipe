<?php

use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Deals\Pages\CreateDeal;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\Task;
use App\Models\User;
use App\Services\Deals\DefaultPipeline;
use App\Services\Deals\PipelineStageOrder;
use App\Services\Tasks\StageTasks;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-29 10:00:00');

    $this->olivia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olivia']);
    $this->org = $this->olivia->personalOrganization();
    $this->sam = User::factory()->create(['name' => 'Sam']);
    $this->org->members()->attach($this->sam, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->olivia);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada']);
    $this->engine = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'title' => 'Engine',
        'owner_id' => $this->sam->id,
        'created_by' => $this->olivia->id,
    ]);

    $this->stage = fn (string $name): PipelineStage => pipelineStageNamed($this->org->id, $name)->refresh();
    $this->giveTask = function (string $stage, string $title = 'Send the proposal', TaskType $type = TaskType::Email, int $days = 2): PipelineStage {
        $record = ($this->stage)($stage);
        $record->update(['task_title' => $title, 'task_type' => $type, 'task_due_in_days' => $days]);

        return $record;
    };
    $this->move = function (Deal $deal, string $stage): void {
        $deal->update(['pipeline_stage_id' => ($this->stage)($stage)->id]);
    };
    $this->tasks = fn () => Task::query()->orderBy('id')->get();
    ($this->giveTask)('Proposal Sent');
});

it('creates the task of the stage for the owner of the deal', function () {
    ($this->move)($this->engine, 'Proposal Sent');

    $task = ($this->tasks)()->sole();

    expect($task->title)->toBe('Send the proposal')
        ->and($task->type)->toBe(TaskType::Email)
        ->and($task->priority)->toBe(TaskPriority::Medium)
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and($task->due_at->toDateTimeString())->toBe('2026-12-31 10:00:00')
        ->and($task->owner_id)->toBe($this->sam->id)
        ->and($task->created_by)->toBe($this->olivia->id)
        ->and($task->contact_id)->toBe($this->ada->id)
        ->and($task->deal_id)->toBe($this->engine->id)
        ->and($task->organization_id)->toBe($this->org->id)
        ->and($task->createdByStage->is(($this->stage)('Proposal Sent')))->toBeTrue()
        ->and($task->notes)->toBe('Created automatically when the deal "Engine" entered the stage "Proposal Sent".');
});

it('creates exactly one task for every way into a stage', function (string $path) {
    $stageName = match ($path) {
        'moveToWon' => 'Won',
        'moveToLost' => 'Lost',
        default => 'Proposal Sent',
    };
    ($this->giveTask)($stageName);
    $stageId = ($this->stage)($stageName)->id;

    match ($path) {
        'board' => Livewire::test(DealPipeline::class)->call('moveCard', (string) $this->engine->id, (string) $stageId),
        'edit page' => Livewire::test(EditDeal::class, ['record' => $this->engine->id])
            ->fillForm(['pipeline_stage_id' => $stageId])
            ->call('save')
            ->assertHasNoFormErrors(),
        'moveToWon', 'moveToLost' => Livewire::test(ViewDeal::class, ['record' => $this->engine->id])
            ->callAction($path)
            ->assertHasNoActionErrors(),
        'create page' => Livewire::test(CreateDeal::class)
            ->fillForm(['title' => 'Turbine', 'pipeline_stage_id' => $stageId])
            ->call('create')
            ->assertHasNoFormErrors(),
    };

    $dealId = $path === 'create page' ? Deal::query()->where('title', 'Turbine')->sole()->id : $this->engine->id;

    expect(($this->tasks)()->map(fn (Task $task): array => [$task->deal_id, $task->created_by_stage_id])->all())->toBe([[$dealId, $stageId]]);
})->with(['board', 'edit page', 'moveToWon', 'moveToLost', 'create page']);

it('creates nothing when the deal enters a stage without a task', function () {
    ($this->move)($this->engine, 'Negotiating');

    expect(($this->tasks)())->toBeEmpty();
});

it('creates nothing when the deal is saved or reordered inside its stage', function () {
    ($this->giveTask)('Lead');
    $lead = (string) ($this->stage)('Lead')->id;
    $other = app(StageTasks::class)->withoutCreating(fn (): Deal => Deal::factory()->inStage('Lead')->create(['organization_id' => $this->org->id]));

    $this->engine->update(['title' => 'Engine v2']);
    Livewire::test(DealPipeline::class)->call('moveCard', (string) $this->engine->id, $lead, (string) $other->id);

    expect(($this->tasks)())->toBeEmpty();
});

it('creates a new task on coming back only once the earlier one is done or deleted', function (Closure $before, int $count) {
    ($this->move)($this->engine, 'Proposal Sent');
    $before(($this->tasks)()->sole(), $this);

    ($this->move)($this->engine, 'Lead');
    ($this->move)($this->engine, 'Proposal Sent');

    expect(Task::withTrashed()->where('created_by_stage_id', ($this->stage)('Proposal Sent')->id)->count())->toBe($count);
})->with([
    'pending' => [fn (Task $task) => null, 1],
    'pending, renamed, reassigned and rescheduled' => [fn (Task $task, $test) => $task->update(['title' => 'Other', 'owner_id' => $test->olivia->id, 'due_at' => '2027-03-01 09:00:00']), 1],
    'done' => [fn (Task $task) => $task->update(['status' => TaskStatus::Done]), 2],
    'deleted' => [fn (Task $task) => $task->delete(), 2],
]);

it('is not blocked by a task written by hand or created by another stage', function () {
    ($this->giveTask)('Discovery', 'Send the proposal');
    ($this->move)($this->engine, 'Discovery');
    Task::factory()->create(['organization_id' => $this->org->id, 'deal_id' => $this->engine->id, 'title' => 'Send the proposal']);

    ($this->move)($this->engine, 'Proposal Sent');

    expect(Task::query()->where('created_by_stage_id', ($this->stage)('Proposal Sent')->id)->count())->toBe(1);
});

it('is not blocked by the open task of the same stage on another deal', function () {
    $turbine = Deal::factory()->inStage('Lead')->create(['organization_id' => $this->org->id]);

    ($this->move)($turbine, 'Proposal Sent');
    ($this->move)($this->engine, 'Proposal Sent');

    expect(($this->tasks)()->pluck('deal_id')->all())->toBe([$turbine->id, $this->engine->id]);
});

it('leaves the task unassigned or without a contact when there is nobody to give it to', function (Closure $situation, bool $assigned, bool $withContact) {
    $situation($this);

    ($this->move)($this->engine->fresh(), 'Proposal Sent');

    $task = ($this->tasks)()->sole();

    expect($task->owner_id)->toBe($assigned ? $this->sam->id : null)
        ->and($task->contact_id)->toBe($withContact ? $this->ada->id : null)
        ->and($task->deal_id)->toBe($this->engine->id);
})->with([
    'no owner' => [fn ($test) => $test->engine->update(['owner_id' => null]), false, true],
    'an owner removed from the members' => [fn ($test) => $test->org->members()->detach($test->sam), false, true],
    'no contact' => [fn ($test) => $test->engine->update(['contact_id' => null]), true, false],
    'a soft-deleted contact' => [fn ($test) => $test->ada->delete(), true, false],
]);

it('creates again after a skipped callback, even one that threw', function () {
    $stageTasks = app(StageTasks::class);

    expect(fn () => $stageTasks->withoutCreating(fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class);

    ($this->move)($this->engine, 'Proposal Sent');

    expect(($this->tasks)())->toHaveCount(1);
});

it('keeps skipping after a nested skip ends', function () {
    $stageTasks = app(StageTasks::class);

    $stageTasks->withoutCreating(function () use ($stageTasks): void {
        $stageTasks->withoutCreating(fn () => null);
        ($this->move)($this->engine, 'Proposal Sent');
    });

    expect(($this->tasks)())->toBeEmpty();
});

it('keeps the tasks of a stage that is deleted later', function () {
    ($this->move)($this->engine, 'Proposal Sent');

    PipelineStageOrder::deleteOpenStage(DefaultPipeline::ensureFor($this->org), ($this->stage)('Proposal Sent'), ($this->stage)('Lead')->id);

    $task = ($this->tasks)()->sole();

    expect($task->created_by_stage_id)->toBeNull()
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and($this->engine->fresh()->status)->toBe(DealStatus::Open);
});
