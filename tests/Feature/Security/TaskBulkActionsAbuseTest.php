<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

dataset('task bulk actions', ['markTasksDone', 'rescheduleTasks']);

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 08:00:00');

    $this->alice = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Alice Martin']);
    $this->org = $this->alice->personalOrganization();
    $this->org->update(['timezone' => 'Asia/Tokyo']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Stone']);
    $this->vera = User::factory()->onboardingCompleted()->create(['name' => 'Vera Viewer']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->org->members()->attach($this->vera, ['role' => OrganizationRole::Viewer->value]);
    $this->eve = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Eve Other']);

    $this->actingAs($this->bob);
    Filament::setTenant($this->org->fresh());

    $this->attributes = [
        'organization_id' => $this->org->id,
        'created_by' => $this->alice->id,
        'owner_id' => $this->bob->id,
        'status' => TaskStatus::Pending,
        'due_at' => '2026-10-13 08:00:00',
    ];

    $this->t1 = Task::factory()->create([...$this->attributes, 'title' => 'T1']);

    $this->mount = fn (Testable $page, string $action): Testable => $page->call('mountAction', $action, [], ['table' => true, 'bulk' => true]);

    $this->submit = function (Testable $page, string $action): Testable {
        if ($action === 'rescheduleTasks') {
            $page->fillForm(['due_at' => '2026-10-20 10:00:00']);
        }

        return $page->call('callMountedAction');
    };

    $this->untouched = fn (Task $task): bool => Task::query()->withoutGlobalScopes()
        ->whereKey($task->id)
        ->where('status', TaskStatus::Pending)
        ->whereNull('completed_at')
        ->whereNull('completed_by')
        ->where('due_at', '2026-10-13 08:00:00')
        ->exists();
});

afterEach(function () {
    Carbon::setTestNow();
    Filament::setTenant(null);
});

test('a viewer forging the bulk action changes nothing', function (string $action) {
    $this->actingAs($this->vera);

    $page = Livewire::test(ListTasks::class)->set('selectedTableRecords', [(string) $this->t1->id]);

    ($this->mount)($page, $action)
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect(($this->untouched)($this->t1))->toBeTrue()
        ->and(sentFilamentNotificationData())->toBe([]);
})->with('task bulk actions');

test('a member demoted to viewer while the window is open changes nothing', function (string $action) {
    $page = Livewire::test(ListTasks::class)->set('selectedTableRecords', [(string) $this->t1->id]);
    ($this->mount)($page, $action)->assertTableBulkActionMounted($action);

    $this->org->members()->updateExistingPivot($this->bob->id, ['role' => OrganizationRole::Viewer->value]);
    $this->actingAs($this->bob->fresh());

    ($this->submit)($page, $action);

    expect(($this->untouched)($this->t1))->toBeTrue()
        ->and(sentFilamentNotifications()->filter(fn ($notification): bool => $notification->getStatus() === 'success'))->toBeEmpty();
})->with('task bulk actions');

test('forged ids of another organization are ignored', function (string $action) {
    $spy = Task::factory()->create([
        ...$this->attributes,
        'organization_id' => $this->eve->personalOrganization()->id,
        'created_by' => $this->eve->id,
        'owner_id' => $this->eve->id,
        'title' => 'Spy',
    ]);

    $page = Livewire::test(ListTasks::class)->set('selectedTableRecords', [(string) $this->t1->id, (string) $spy->id]);
    ($this->submit)(($this->mount)($page, $action), $action);

    expect(($this->untouched)($spy))->toBeTrue()
        ->and(($this->untouched)($this->t1))->toBeFalse()
        ->and(sentFilamentNotifications()->sole()->getTitle())->toStartWith($action === 'markTasksDone' ? 'Marked 1 task as done' : 'Rescheduled 1 task to ');
})->with('task bulk actions');

test('junk record keys in the selection are ignored, never a 500', function (string $action) {
    $page = Livewire::test(ListTasks::class)
        ->set('selectedTableRecords', ['abc', '99999999999999999999', '-1', "{$this->t1->id} OR 1=1", (string) $this->t1->id]);
    ($this->submit)(($this->mount)($page, $action), $action);

    expect(($this->untouched)($this->t1))->toBeFalse()
        ->and(sentFilamentNotifications()->sole()->getTitle())->toStartWith($action === 'markTasksDone' ? 'Marked 1 task as done' : 'Rescheduled 1 task to ');
})->with('task bulk actions');

test('a selection above the cap is refused as a whole, without loading the tasks', function (string $action) {
    Task::factory()->count(100)->create($this->attributes);

    $page = Livewire::test(ListTasks::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->mount)($page, $action);

    $retrieved = 0;
    Event::listen('eloquent.retrieved: '.Task::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    ($this->submit)($page, $action)->assertDispatched('deselectAllTableRecords');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Too many tasks selected')
        ->and($notification->getStatus())->toBe('warning')
        ->and($notification->getBody())->toBe('Select at most 100 tasks at a time. You selected 101. Nothing was changed.')
        ->and($retrieved)->toBeLessThan(101)
        ->and(Task::query()->where('status', TaskStatus::Pending)->where('due_at', '2026-10-13 08:00:00')->count())->toBe(101);
})->with('task bulk actions');

test('exactly 100 tasks are accepted', function (string $action) {
    Task::factory()->count(99)->create($this->attributes);

    $page = Livewire::test(ListTasks::class)->set('isTrackingDeselectedTableRecords', true);
    ($this->submit)(($this->mount)($page, $action), $action);

    expect(sentFilamentNotifications()->sole()->getTitle())->toStartWith($action === 'markTasksDone' ? 'Marked 100 tasks' : 'Rescheduled 100 tasks')
        ->and(Task::query()->where('status', TaskStatus::Pending)->where('due_at', '2026-10-13 08:00:00')->count())->toBe(0);
})->with('task bulk actions');

test('a forged date is a field error, never a 500', function (mixed $value) {
    $page = Livewire::test(ListTasks::class)->set('selectedTableRecords', [(string) $this->t1->id]);

    ($this->mount)($page, 'rescheduleTasks')
        ->set('mountedActions.0.data.due_at', $value)
        ->call('callMountedAction')
        ->assertHasErrors(['mountedActions.0.data.due_at']);

    expect(($this->untouched)($this->t1))->toBeTrue()
        ->and(sentFilamentNotificationData())->toBe([]);
})->with([
    'words' => ['not-a-date'],
    'a day that does not exist' => ['2026-02-30 10:00:00'],
    'an array' => [['x']],
    'a huge number' => [99999999999999999999],
    'a year the database could not give back' => ['9999-12-31 23:59:00'],
]);
