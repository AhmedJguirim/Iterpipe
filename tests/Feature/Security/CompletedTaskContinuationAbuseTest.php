<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Support\CompletedTask;
use App\Filament\Widgets\MyTasksWidget;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->member = User::factory()->onboardingCompleted()->create();
    $this->viewer = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->member, ['role' => OrganizationRole::Member->value]);
    $this->org->members()->attach($this->viewer, ['role' => OrganizationRole::Viewer->value]);

    $this->signIn = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->org->refresh());
    };
    ($this->signIn)($this->member);
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'UTC'));

    $this->ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana', 'email' => 'ana@example.com']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->ana->id, 'title' => 'Retainer']);

    $this->doneTask = fn (array $attributes = []): Task => Task::factory()->done()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->member->id,
        'owner_id' => $this->member->id,
        'contact_id' => $this->ana->id,
        'deal_id' => $this->deal->id,
        'title' => 'Call Ana',
        'type' => TaskType::Call,
        ...$attributes,
    ]);

    $this->openWindow = function (string $window, Task $task): Testable {
        return Livewire::test(ListTasks::class)
            ->dispatch($window, task: $task->id)
            ->assertActionMounted($window)
            ->fillForm($window === 'scheduleNextTask' ? ['title' => 'Send offer'] : ['notes' => 'Spoke']);
    };
});

/**
 * Activities and tasks of every organization, soft-deleted ones included.
 *
 * @return array{activities: int, tasks: int}
 */
function continuationRowCounts(): array
{
    return [
        'activities' => Activity::query()->withoutGlobalScopes()->count(),
        'tasks' => Task::query()->withoutGlobalScopes()->count(),
    ];
}

test('a task the user cannot continue opens nothing', function (string $case) {
    $other = Organization::factory()->create();

    $task = match ($case) {
        'another organization' => Task::factory()->done()->create([
            'organization_id' => $other->id,
            'contact_id' => Contact::factory()->create(['organization_id' => $other->id])->id,
        ]),
        'pending' => ($this->doneTask)(['status' => TaskStatus::Pending, 'completed_at' => null]),
        'deleted' => tap(($this->doneTask)(), fn (Task $task) => $task->delete()),
        'viewer on the list', 'viewer on the widget' => ($this->doneTask)(),
    };

    if (str_starts_with($case, 'viewer')) {
        ($this->signIn)($this->viewer);
    }

    $counts = continuationRowCounts();

    expect(CompletedTask::find($task->id))->toBeNull();

    $component = $case === 'viewer on the widget' ? MyTasksWidget::class : ListTasks::class;

    foreach (['logTaskActivity', 'scheduleNextTask'] as $event) {
        $page = Livewire::test($component)
            ->dispatch($event, task: $task->id)
            ->assertOk()
            ->assertActionNotMounted();

        $warning = sentFilamentNotifications()->sole();

        expect($warning->getTitle())->toBe('This is no longer possible for this task')
            ->and($warning->getBody())->toBe('The task was reopened or deleted, its contact was deleted, or your access changed.')
            ->and($warning->getStatus())->toBe('warning');

        $page->call('mountAction', $event, ['task' => $task->id])
            ->assertOk()
            ->assertActionNotMounted()
            ->call('callMountedAction')
            ->assertOk();
    }

    expect(continuationRowCounts())->toBe($counts);
})->with(['another organization', 'pending', 'deleted', 'viewer on the list', 'viewer on the widget']);

test('a malformed id in the event is refused', function (string $event, mixed $id, int $status) {
    config(['app.debug' => true]);
    ($this->doneTask)();
    $counts = continuationRowCounts();

    $page = Livewire::test(ListTasks::class)->dispatch($event, task: $id)->assertStatus($status);

    if ($status === 200) {
        $page->assertActionNotMounted();

        expect(sentFilamentNotifications()->sole()->getTitle())->toBe('This is no longer possible for this task');
    }

    expect(continuationRowCounts())->toBe($counts);
})->with(['logTaskActivity', 'scheduleNextTask'])->with([
    'an array' => [['x'], 419],
    'text' => ['abc', 419],
    'too big' => ['99999999999999999999', 419],
    'negative' => [-1, 200],
    'unknown' => [999999999, 200],
]);

test('a malformed id given straight to the action mounts nothing', function (string $action, mixed $arguments) {
    config(['app.debug' => true]);
    $task = ($this->doneTask)();
    $counts = continuationRowCounts();

    if ($arguments === 'padded') {
        $arguments = ['task' => " {$task->id}"];
    }

    Livewire::test(ListTasks::class)
        ->call('mountAction', $action, $arguments)
        ->assertOk()
        ->assertActionNotMounted()
        ->call('callMountedAction')
        ->assertOk();

    expect(continuationRowCounts())->toBe($counts);
})->with(['logTaskActivity', 'scheduleNextTask'])->with([
    'no argument' => [[]],
    'an array' => [['task' => ['x']]],
    'text' => [['task' => 'abc']],
    'too big' => [['task' => '99999999999999999999']],
    'negative' => [['task' => -1]],
    'unknown' => [['task' => 999999999]],
    'a boolean' => [['task' => true]],
    'a padded real id' => ['padded'],
]);

test('the action method cannot be called from the browser', function (string $method) {
    config(['app.debug' => true]);
    $counts = continuationRowCounts();

    Livewire::test(ListTasks::class)->call($method)->assertStatus(419);

    expect(continuationRowCounts())->toBe($counts);
})->with(['logTaskActivityAction', 'scheduleNextTaskAction']);

test('a window left open writes nothing', function (string $window, string $change) {
    $task = ($this->doneTask)();
    $page = ($this->openWindow)($window, $task);
    $counts = continuationRowCounts();

    if ($change === 'contact and deal deleted') {
        $this->ana->delete();
        $this->deal->delete();
    }

    if ($change === 'viewer') {
        $this->org->members()->updateExistingPivot($this->member->id, ['role' => OrganizationRole::Viewer->value]);
        $this->member->forgetRoles();
    }

    if ($change === 'reopened') {
        $task->update(['status' => TaskStatus::Pending, 'completed_at' => null]);
    }

    $page->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect(continuationRowCounts())->toBe($counts);
})->with(['logTaskActivity', 'scheduleNextTask'])->with(['contact and deal deleted', 'viewer', 'reopened']);

test('a forged deal is refused', function (string $window, string $whose, bool $withContact) {
    $task = ($this->doneTask)($withContact ? [] : ['contact_id' => null]);
    $other = Organization::factory()->create();

    $forged = match ($whose) {
        'another contact' => Deal::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        ]),
        'another organization' => Deal::factory()->create([
            'organization_id' => $other->id,
            'contact_id' => Contact::factory()->create(['organization_id' => $other->id])->id,
        ]),
    };

    $page = ($this->openWindow)($window, $task);
    $counts = continuationRowCounts();

    $page->set('mountedActions.0.data.deal_id', $forged->id)->call('callMountedAction')->assertOk();

    expect($page->errors()->get('mountedActions.0.data.deal_id'))->toBe(['The selected deal is invalid.'])
        ->and(continuationRowCounts())->toBe($counts);
})->with([
    'log, another contact' => ['logTaskActivity', 'another contact', true],
    'log, another organization' => ['logTaskActivity', 'another organization', true],
    'log on a deal only, another contact' => ['logTaskActivity', 'another contact', false],
    'log on a deal only, another organization' => ['logTaskActivity', 'another organization', false],
    'next task, another contact' => ['scheduleNextTask', 'another contact', true],
    'next task, another organization' => ['scheduleNextTask', 'another organization', true],
]);

test('a forged contact in the next task window is refused', function () {
    $other = Organization::factory()->create();
    $foreign = Contact::factory()->create(['organization_id' => $other->id]);
    $page = ($this->openWindow)('scheduleNextTask', ($this->doneTask)(['deal_id' => null]));
    $counts = continuationRowCounts();

    $page->set('mountedActions.0.data.contact_id', $foreign->id)->call('callMountedAction')->assertOk();

    expect($page->errors()->has('mountedActions.0.data.contact_id'))->toBeTrue()
        ->and(continuationRowCounts())->toBe($counts);
});

test('a contact and a deal forged into the window of a task without a contact are ignored', function () {
    $page = ($this->openWindow)('scheduleNextTask', ($this->doneTask)(['contact_id' => null, 'deal_id' => null]));

    $page->set('mountedActions.0.data.contact_id', $this->ana->id)
        ->set('mountedActions.0.data.deal_id', $this->deal->id)
        ->call('callMountedAction')
        ->assertOk();

    $next = Task::query()->where('title', 'Send offer')->sole();

    expect($next->contact_id)->toBeNull()
        ->and($next->deal_id)->toBeNull();
});

test('a task title with HTML shows as typed', function () {
    $task = ($this->doneTask)(['title' => '<b>Call</b>', 'status' => TaskStatus::Pending, 'completed_at' => null]);

    CompletedTask::complete($task);

    expect(sentFilamentNotifications()->sole()->getBody())->toBe('&lt;b&gt;Call&lt;/b&gt;');
});
