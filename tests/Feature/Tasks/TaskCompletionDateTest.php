<?php

use App\Enums\TaskStatus;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Support\CompletedTask;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 08:00:00');

    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->alice->personalOrganization();
    $this->actingAs($this->alice);
    Filament::setTenant($this->org->fresh());

    $this->task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->alice->id,
        'owner_id' => $this->alice->id,
        'title' => 'Call back',
        'status' => TaskStatus::Pending,
        'due_at' => '2026-10-15 00:00:00',
    ]);

    $this->stored = function (TaskStatus $status, ?string $completedAt): void {
        DB::table('tasks')->where('id', $this->task->id)->update(['status' => $status->value, 'completed_at' => $completedAt]);
    };

    $this->saveForm = function (array $data): Testable {
        return Livewire::test(EditTask::class, ['record' => $this->task->id])
            ->fillForm($data)
            ->call('save')
            ->assertHasNoFormErrors();
    };

    $this->completedAt = fn (): ?string => $this->task->fresh()->completed_at?->format('Y-m-d H:i:s');
});

afterEach(function () {
    Filament::setTenant(null);
    Carbon::setTestNow();
});

test('setting a task to Done in the edit form dates its completion', function () {
    ($this->saveForm)(['status' => TaskStatus::Done]);

    expect($this->task->fresh()->status)->toBe(TaskStatus::Done)
        ->and(($this->completedAt)())->toBe('2026-10-12 08:00:00');
});

test('reopening a task in the edit form clears its completion date', function () {
    ($this->stored)(TaskStatus::Done, '2026-10-10 09:00:00');

    ($this->saveForm)(['status' => TaskStatus::Pending]);

    expect($this->task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and(($this->completedAt)())->toBeNull();
});

test('editing a task that is already Done keeps its completion date', function () {
    ($this->stored)(TaskStatus::Done, '2026-10-10 09:00:00');

    ($this->saveForm)(['title' => 'Call back (done)']);

    expect($this->task->fresh()->title)->toBe('Call back (done)')
        ->and(($this->completedAt)())->toBe('2026-10-10 09:00:00');
});

test('editing an old Done task without a date does not date it', function () {
    ($this->stored)(TaskStatus::Done, null);

    ($this->saveForm)(['title' => 'Call back (done)']);

    expect($this->task->fresh()->title)->toBe('Call back (done)')
        ->and(($this->completedAt)())->toBeNull();
});

test('a task done, reopened and done again holds the last completion date', function () {
    ($this->saveForm)(['status' => TaskStatus::Done]);

    Carbon::setTestNow('2026-10-13 08:00:00');
    ($this->saveForm)(['status' => TaskStatus::Pending]);

    Carbon::setTestNow('2026-10-14 08:00:00');
    ($this->saveForm)(['status' => TaskStatus::Done]);

    expect(($this->completedAt)())->toBe('2026-10-14 08:00:00');
});

test('a Pending task still holding an old date gets a new one when done', function () {
    ($this->stored)(TaskStatus::Pending, '2026-09-01 09:00:00');

    ($this->saveForm)(['status' => TaskStatus::Done]);

    expect(($this->completedAt)())->toBe('2026-10-12 08:00:00');
});

test('a task created in code holds a date only when Done', function (?TaskStatus $status, ?string $given, TaskStatus $storedStatus, ?string $stored) {
    $attributes = ['organization_id' => $this->org->id, 'title' => 'Created in code'];

    if ($status !== null) {
        $attributes['status'] = $status;
        $attributes['completed_at'] = $given;
    }

    $task = Task::create($attributes)->fresh();

    expect($task->status)->toBe($storedStatus)
        ->and($task->completed_at?->format('Y-m-d H:i:s'))->toBe($stored);
})->with([
    'done without a date' => [TaskStatus::Done, null, TaskStatus::Done, '2026-10-12 08:00:00'],
    'done with a date' => [TaskStatus::Done, '2026-10-01 09:00:00', TaskStatus::Done, '2026-10-01 09:00:00'],
    'pending without a date' => [TaskStatus::Pending, null, TaskStatus::Pending, null],
    'pending with a date' => [TaskStatus::Pending, '2026-10-01 09:00:00', TaskStatus::Pending, null],
    'no status' => [null, null, TaskStatus::Pending, null],
]);

test('a date given in the save that completes a task is kept', function () {
    $this->task->update(['status' => TaskStatus::Done, 'completed_at' => '2026-10-11 15:00:00']);

    expect(($this->completedAt)())->toBe('2026-10-11 15:00:00');
});

test('marking a done task done again does not move its date', function () {
    ($this->stored)(TaskStatus::Done, '2026-10-10 09:00:00');

    CompletedTask::complete($this->task->fresh());

    expect(($this->completedAt)())->toBe('2026-10-10 09:00:00');
});

test('a completion date forged by the browser is ignored', function (TaskStatus $storedStatus, ?string $storedDate, TaskStatus $chosen, ?string $expected) {
    ($this->stored)($storedStatus, $storedDate);

    Livewire::test(EditTask::class, ['record' => $this->task->id])
        ->set('data.completed_at', '2020-01-01 00:00:00')
        ->fillForm(['status' => $chosen])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->task->fresh()->status)->toBe($chosen)
        ->and(($this->completedAt)())->toBe($expected);
})->with([
    'while completing' => [TaskStatus::Pending, null, TaskStatus::Done, '2026-10-12 08:00:00'],
    'on a done task' => [TaskStatus::Done, '2026-10-10 09:00:00', TaskStatus::Done, '2026-10-10 09:00:00'],
    'on a pending task' => [TaskStatus::Pending, null, TaskStatus::Pending, null],
]);
