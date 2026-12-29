<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Support\CompletedTask;
use App\Filament\Widgets\MyTasksWidget;
use App\Models\Contact;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olga Owner']);
    $this->org = $this->olga->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->bob);
    Filament::setTenant($this->org->refresh());

    $this->task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'created_by' => $this->olga->id,
        'owner_id' => $this->olga->id,
        'title' => 'Call back',
        'status' => TaskStatus::Pending,
        'due_at' => now(),
    ]);

    $this->stored = fn (string $column = 'completed_by'): mixed => DB::table('tasks')->where('id', $this->task->id)->value($column);

    $this->saveInForm = fn (array $state) => Livewire::test(EditTask::class, ['record' => $this->task->id])
        ->fillForm($state)
        ->call('save')
        ->assertHasNoFormErrors();
});

test('every way to complete a task names the person who did it', function (string $place) {
    if ($place === 'widget') {
        DB::table('tasks')->where('id', $this->task->id)->update(['owner_id' => $this->bob->id]);
    }

    match ($place) {
        'list' => Livewire::test(ListTasks::class)->callAction(TestAction::make('markDone')->table($this->task)),
        'edit' => Livewire::test(EditTask::class, ['record' => $this->task->id])->callAction('markDone'),
        'widget' => Livewire::test(MyTasksWidget::class)->callAction(TestAction::make('markDone')->table($this->task)),
        'bulk' => Livewire::test(ListTasks::class)->selectTableRecords([$this->task->id])->callAction(TestAction::make('markTasksDone')->table()->bulk()),
        'status field' => ($this->saveInForm)(['status' => TaskStatus::Done]),
    };

    expect(($this->stored)('status'))->toBe(TaskStatus::Done->value)
        ->and(($this->stored)())->toBe($this->bob->id);
})->with(['list', 'edit', 'widget', 'bulk', 'status field']);

test('the first person stays when the done task is marked done or saved again', function () {
    CompletedTask::complete($this->task);

    $this->actingAs($this->olga);
    CompletedTask::complete($this->task->fresh());
    ($this->saveInForm)(['title' => 'Call back again']);

    expect(($this->stored)('title'))->toBe('Call back again')
        ->and(($this->stored)())->toBe($this->bob->id);
});

test('reopening empties the name and the next completion names its own person', function () {
    CompletedTask::complete($this->task);
    $this->actingAs($this->olga);

    ($this->saveInForm)(['status' => TaskStatus::Pending]);

    expect(($this->stored)())->toBeNull()
        ->and(($this->stored)('completed_at'))->toBeNull();

    CompletedTask::complete($this->task->fresh());

    expect(($this->stored)())->toBe($this->olga->id);
});

test('a task completed before this change stays without a name when it is edited', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['status' => TaskStatus::Done->value, 'completed_at' => '2026-12-01 09:00:00']);

    ($this->saveInForm)(['title' => 'Edited']);

    expect(($this->stored)('title'))->toBe('Edited')
        ->and(($this->stored)())->toBeNull();
});

test('an old name left on a pending row is replaced on completion', function () {
    DB::table('tasks')->where('id', $this->task->id)->update(['completed_by' => $this->olga->id]);

    CompletedTask::complete($this->task->fresh());

    expect(($this->stored)())->toBe($this->bob->id);
});

test('a completion without a signed-in user has a date and no name', function () {
    Auth::logout();

    $this->task->update(['status' => TaskStatus::Done]);

    expect(($this->stored)())->toBeNull()
        ->and(($this->stored)('completed_at'))->not->toBeNull();
});

test('a name forged by the browser on the edit page is ignored', function (bool $alreadyDone, TaskStatus $chosen, bool $namesBob) {
    if ($alreadyDone) {
        CompletedTask::complete($this->task);
    }

    Livewire::test(EditTask::class, ['record' => $this->task->id])
        ->set('data.completed_by', $this->olga->id)
        ->fillForm(['status' => $chosen])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->stored)('status'))->toBe($chosen->value)
        ->and(($this->stored)())->toBe($namesBob ? $this->bob->id : null);
})->with([
    'pending, saved as done' => [false, TaskStatus::Done, true],
    'done by Bob, saved as done' => [true, TaskStatus::Done, true],
    'pending, saved as pending' => [false, TaskStatus::Pending, false],
]);

test('a name passed to mass assignment is ignored', function () {
    $task = Task::create([
        'organization_id' => $this->org->id,
        'title' => 'Imported',
        'status' => TaskStatus::Done,
        'completed_by' => $this->olga->id,
    ]);

    expect(DB::table('tasks')->where('id', $task->id)->value('completed_by'))->toBe($this->bob->id);

    $task->update(['completed_by' => $this->olga->id]);

    expect(DB::table('tasks')->where('id', $task->id)->value('completed_by'))->toBe($this->bob->id);
});
