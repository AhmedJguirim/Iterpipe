<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 08:00:00');

    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Alice Martin']);
    $this->org = $this->alice->personalOrganization();
    $this->org->update(['timezone' => 'Asia/Tokyo']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Stone']);
    $this->vera = User::factory()->onboardingCompleted()->create(['name' => 'Vera Viewer']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->org->members()->attach($this->vera, ['role' => OrganizationRole::Viewer->value]);

    $this->actingAs($this->bob);
    Filament::setTenant($this->org->fresh());

    $this->makeTask = fn (string $title, array $attributes = []): Task => Task::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->alice->id,
        'owner_id' => $this->bob->id,
        'title' => $title,
        'due_at' => '2026-10-13 08:00:00',
        ...$attributes,
    ]);

    $this->makeDoneTask = fn (string $title): Task => ($this->makeTask)($title, [
        'status' => TaskStatus::Done,
        'due_at' => '2026-10-01 00:00:00',
        'completed_at' => '2026-10-10 09:00:00',
        'updated_at' => '2026-10-10 09:00:00',
    ]);

    $this->list = fn () => Livewire::test(ListTasks::class)->removeTableFilter('status');
});

afterEach(function () {
    Carbon::setTestNow();
    Filament::setTenant(null);
});

test('pending tasks are marked done together, with one plain notification and no offers', function () {
    $tasks = [($this->makeTask)('T1'), ($this->makeTask)('T2'), ($this->makeTask)('T3')];

    Livewire::test(ListTasks::class)
        ->callTableBulkAction('markTasksDone', $tasks)
        ->assertHasNoTableBulkActionErrors()
        ->assertDispatched('deselectAllTableRecords');

    foreach ($tasks as $task) {
        expect($task->fresh()->status)->toBe(TaskStatus::Done)
            ->and($task->fresh()->completed_at->format('Y-m-d H:i:s'))->toBe('2026-10-12 08:00:00');
    }

    $notifications = sentFilamentNotificationData();

    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]['title'])->toBe('Marked 3 tasks as done')
        ->and($notifications[0]['status'])->toBe('success')
        ->and($notifications[0]['body'])->toBeNull()
        ->and($notifications[0]['actions'])->toBe([]);
});

test('opening "Mark done" asks first and changes nothing', function () {
    $task = ($this->makeTask)('T1');

    $page = Livewire::test(ListTasks::class)
        ->mountTableBulkAction('markTasksDone', [$task])
        ->assertTableBulkActionMounted('markTasksDone');

    $action = $page->instance()->getMountedAction();

    expect($action->isConfirmationRequired())->toBeTrue()
        ->and($action->getModalHeading())->toBe('Mark tasks as done')
        ->and($action->getModalDescription())->toBe('Every selected task that is still pending will be marked as done. To undo this, you have to reopen each task.')
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending);
});

test('done tasks in the selection are skipped and counted', function (int $done, string $body) {
    $pending = ($this->makeTask)('T1');
    $skipped = array_map(fn (int $i): Task => ($this->makeDoneTask)("Done {$i}"), range(1, $done));

    ($this->list)()->callTableBulkAction('markTasksDone', [$pending, ...$skipped]);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Marked 1 task as done')
        ->and($notification->getBody())->toBe($body);

    foreach ($skipped as $task) {
        expect($task->fresh()->completed_at->format('Y-m-d H:i:s'))->toBe('2026-10-10 09:00:00')
            ->and($task->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe('2026-10-10 09:00:00');
    }
})->with([
    'one' => [1, '1 task was already done.'],
    'two' => [2, '2 tasks were already done.'],
]);

test('rescheduling gives every pending task the same local date and time', function () {
    $dated = ($this->makeTask)('T1', ['due_at' => '2026-10-12 07:30:00']);
    $someday = ($this->makeTask)('T2', ['due_at' => null]);

    Livewire::test(ListTasks::class)
        ->callTableBulkAction('rescheduleTasks', [$dated, $someday], ['due_at' => '2026-10-20 10:00:00'])
        ->assertHasNoTableBulkActionErrors()
        ->assertDispatched('deselectAllTableRecords');

    expect($dated->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-20 01:00:00')
        ->and($someday->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-20 01:00:00')
        ->and($dated->fresh()->status)->toBe(TaskStatus::Pending);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Rescheduled 2 tasks to Oct 20, 2026 10:00 AM')
        ->and($notification->getStatus())->toBe('success')
        ->and($notification->getBody())->toBeNull();
});

test('done tasks are not rescheduled', function (int $done, string $body) {
    $pending = ($this->makeTask)('T1');
    $skipped = array_map(fn (int $i): Task => ($this->makeDoneTask)("Done {$i}"), range(1, $done));

    ($this->list)()->callTableBulkAction('rescheduleTasks', [$pending, ...$skipped], ['due_at' => '2026-10-20 10:00:00']);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Rescheduled 1 task to Oct 20, 2026 10:00 AM')
        ->and($notification->getBody())->toBe($body);

    foreach ($skipped as $task) {
        expect($task->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-01 00:00:00')
            ->and($task->fresh()->completed_at->format('Y-m-d H:i:s'))->toBe('2026-10-10 09:00:00')
            ->and($task->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe('2026-10-10 09:00:00');
    }
})->with([
    'one' => [1, '1 done task was left as it is.'],
    'two' => [2, '2 done tasks were left as they are.'],
]);

test('a selection of done tasks only changes nothing', function (string $action) {
    $done = ($this->makeDoneTask)('T2');

    ($this->list)()->callTableBulkAction($action, [$done], $action === 'rescheduleTasks' ? ['due_at' => '2026-10-20 10:00:00'] : []);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No task was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('The selected tasks are already done.')
        ->and($done->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-01 00:00:00')
        ->and($done->fresh()->updated_at->format('Y-m-d H:i:s'))->toBe('2026-10-10 09:00:00');
})->with(['markTasksDone', 'rescheduleTasks']);

test('a task deleted after the page loaded is reported as gone', function (string $action) {
    $task = ($this->makeTask)('T1');
    $page = Livewire::test(ListTasks::class);

    $task->delete();

    $page->set('selectedTableRecords', [(string) $task->id])
        ->call('mountAction', $action, [], ['table' => true, 'bulk' => true]);

    if ($action === 'rescheduleTasks') {
        $page->fillForm(['due_at' => '2026-10-20 10:00:00']);
    }

    $page->call('callMountedAction');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('No task was changed')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('The selected tasks are no longer in this list.');

    $deleted = Task::withTrashed()->findOrFail($task->id);

    expect($deleted->status)->toBe(TaskStatus::Pending)
        ->and($deleted->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-13 08:00:00');
})->with(['markTasksDone', 'rescheduleTasks']);

test('the new date is checked', function (?string $value, string $error) {
    $task = ($this->makeTask)('T1');

    Livewire::test(ListTasks::class)
        ->callTableBulkAction('rescheduleTasks', [$task], ['due_at' => $value])
        ->assertHasTableBulkActionErrors(['due_at' => $error]);

    expect($task->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-13 08:00:00');
})->with([
    'in the past' => ['2026-10-12 16:59:00', "The new due date can't be in the past."],
    'after the latest date' => ['2101-01-01 00:00:00', 'Choose an earlier due date.'],
    'missing' => [null, 'required'],
]);

test('the last accepted day is stored and read back, west of UTC too', function () {
    $this->org->update(['timezone' => 'America/New_York']);
    Filament::setTenant($this->org->fresh());
    $task = ($this->makeTask)('T1');

    Livewire::test(ListTasks::class)
        ->callTableBulkAction('rescheduleTasks', [$task], ['due_at' => '2100-12-31 23:59:00'])
        ->assertHasNoTableBulkActionErrors();

    expect($task->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2101-01-01 04:59:00');
});

test('the single "Custom" snooze has the same latest date', function (string $place) {
    $task = ($this->makeTask)('T1');

    if ($place === 'edit page') {
        Livewire::test(EditTask::class, ['record' => $task->id])
            ->callAction('snoozeCustom', ['due_at' => '2101-01-01 00:00:00'])
            ->assertHasActionErrors(['due_at' => 'Choose an earlier due date.']);
    } else {
        Livewire::test(ListTasks::class)
            ->callTableAction('snoozeCustom', $task, ['due_at' => '2101-01-01 00:00:00'])
            ->assertHasTableActionErrors(['due_at' => 'Choose an earlier due date.']);
    }

    expect($task->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-13 08:00:00');
})->with(['edit page', 'tasks table']);

test('"select all" follows the filters', function () {
    $first = ($this->makeTask)('T1');
    $deselected = ($this->makeTask)('T2');
    $alices = ($this->makeTask)('T3', ['owner_id' => $this->alice->id]);

    Livewire::test(ListTasks::class)
        ->filterTable('owner_id', $this->bob->id)
        ->set('isTrackingDeselectedTableRecords', true)
        ->set('deselectedTableRecords', [(string) $deselected->id])
        ->call('mountAction', 'markTasksDone', [], ['table' => true, 'bulk' => true])
        ->call('callMountedAction');

    expect($first->fresh()->status)->toBe(TaskStatus::Done)
        ->and($deselected->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($alices->fresh()->status)->toBe(TaskStatus::Pending);
});

test('"select all" on the "My tasks" tab leaves the others alone', function () {
    $mine = ($this->makeTask)('T1');
    $alices = ($this->makeTask)('T2', ['owner_id' => $this->alice->id]);

    Livewire::test(ListTasks::class)
        ->set('activeTab', 'mine')
        ->set('isTrackingDeselectedTableRecords', true)
        ->call('mountAction', 'markTasksDone', [], ['table' => true, 'bulk' => true])
        ->call('callMountedAction');

    expect($mine->fresh()->status)->toBe(TaskStatus::Done)
        ->and($alices->fresh()->status)->toBe(TaskStatus::Pending);
});

test('model events fire once per changed task and no reminder is sent', function (string $action) {
    Notification::fake();
    $tasks = [($this->makeTask)('T1'), ($this->makeTask)('T2'), ($this->makeTask)('T3')];
    $done = ($this->makeDoneTask)('Done');
    $updated = 0;
    Event::listen('eloquent.updated: '.Task::class, function () use (&$updated): void {
        $updated++;
    });

    ($this->list)()->callTableBulkAction($action, [...$tasks, $done], $action === 'rescheduleTasks' ? ['due_at' => '2026-10-20 10:00:00'] : []);

    expect($updated)->toBe(3);
    Notification::assertNothingSent();
})->with(['markTasksDone', 'rescheduleTasks']);

test('a failure halfway leaves every task as it was', function (string $action) {
    $first = ($this->makeTask)('T1');
    $second = ($this->makeTask)('T2', ['due_at' => '2026-10-14 08:00:00']);
    $updates = 0;
    Event::listen('eloquent.updating: '.Task::class, function () use (&$updates): void {
        if (++$updates === 2) {
            throw new RuntimeException('Second update failed.');
        }
    });

    expect(fn () => Livewire::test(ListTasks::class)
        ->callTableBulkAction($action, [$first, $second], $action === 'rescheduleTasks' ? ['due_at' => '2026-10-20 10:00:00'] : []))
        ->toThrow(RuntimeException::class);

    expect($updates)->toBe(2)
        ->and($first->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($first->fresh()->due_at->format('Y-m-d H:i:s'))->toBe('2026-10-13 08:00:00')
        ->and($second->fresh()->status)->toBe(TaskStatus::Pending);
})->with(['markTasksDone', 'rescheduleTasks']);

test('a rescheduled task gets the reminder of its new date', function () {
    $this->org->update(['timezone' => 'UTC']);
    Filament::setTenant($this->org->fresh());
    $this->bob->update(['task_reminder_mails' => false]);
    $task = ($this->makeTask)('T1', ['due_at' => '2026-10-13 09:00:00']);
    $keys = fn (): array => $this->bob->fresh()->notifications->pluck('data.notification_key')->filter()->sort()->values()->all();

    Artisan::call('tasks:send-reminders', ['--all' => true]);

    expect($keys())->toBe(["due-soon:{$task->id}:2026-10-13"]);

    Livewire::test(ListTasks::class)
        ->callTableBulkAction('rescheduleTasks', [$task], ['due_at' => '2026-10-20 10:00:00']);

    $this->travelTo(Carbon::parse('2026-10-19 07:00:00'));
    Artisan::call('tasks:send-reminders', ['--all' => true]);

    expect($keys())->toBe(["due-soon:{$task->id}:2026-10-13", "due-soon:{$task->id}:2026-10-20"]);
});

test('the two actions are offered to those who can edit tasks', function (string $who, bool $visible) {
    if ($who !== 'member') {
        $user = match ($who) {
            'owner' => $this->alice,
            'viewer' => $this->vera,
            'admin' => tap(User::factory()->onboardingCompleted()->create(), fn (User $admin) => $this->org->members()->attach($admin, ['role' => OrganizationRole::Admin->value])),
        };
        $this->actingAs($user);
    }

    $page = Livewire::test(ListTasks::class);

    foreach (['markTasksDone', 'rescheduleTasks'] as $action) {
        $visible ? $page->assertTableBulkActionVisible($action) : $page->assertTableBulkActionHidden($action);
    }
})->with([
    'owner' => ['owner', true],
    'admin' => ['admin', true],
    'member' => ['member', true],
    'viewer' => ['viewer', false],
]);

test('the two actions sit between assign and export in the bulk menu', function () {
    Livewire::test(ListTasks::class)
        ->assertTableBulkActionsExistInOrder(['assignTasks', 'markTasksDone', 'rescheduleTasks', 'exportSelected', 'delete']);
});
