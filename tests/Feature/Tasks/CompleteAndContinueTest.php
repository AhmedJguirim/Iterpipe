<?php

use App\Enums\ActivityType;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Widgets\MyTasksWidget;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->me = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->me->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->actingAs($this->me);
    Filament::setTenant($this->org->refresh());
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'UTC'));

    $this->ana = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ana', 'email' => 'ana@example.com']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->ana->id, 'title' => 'Retainer']);

    $this->continuationTask = fn (array $attributes = []): Task => Task::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->me->id,
        'owner_id' => $this->me->id,
        'contact_id' => $this->ana->id,
        'deal_id' => $this->deal->id,
        'title' => 'Call Ana',
        'type' => TaskType::Call,
        'due_at' => '2026-12-28 11:00:00',
        ...$attributes,
    ]);

    $this->markDoneFrom = function (string $place, Task $task): Testable {
        return match ($place) {
            'list' => Livewire::test(ListTasks::class)->callAction(TestAction::make('markDone')->table($task)),
            'edit' => Livewire::test(EditTask::class, ['record' => $task->id])->callAction('markDone'),
            'widget' => Livewire::test(MyTasksWidget::class)->callAction(TestAction::make('markDone')->table($task)),
        };
    };
});

/**
 * The buttons of a sent notification, as the browser receives them.
 *
 * @return array<int, array{name: ?string, label: mixed, event: ?string, data: array<mixed>, close: bool}>
 */
function continuationButtons(Notification $notification): array
{
    return collect($notification->getActions())
        ->map(fn ($action): array => [
            'name' => $action->getName(),
            'label' => $action->getLabel(),
            'event' => $action->getEvent(),
            'data' => $action->getEventData(),
            'close' => $action->shouldClose(),
        ])
        ->values()
        ->all();
}

/**
 * The value of a field in the open window, with an enum read as its value.
 */
function continuationFieldValue(Testable $page, string $field): mixed
{
    $value = data_get($page->instance()->mountedActions, "0.data.{$field}");

    return $value instanceof BackedEnum ? $value->value : $value;
}

dataset('mark done places', ['list', 'edit', 'widget']);

test('one click completes the task and offers both next steps', function (string $place) {
    $task = ($this->continuationTask)();

    $page = ($this->markDoneFrom)($place, $task);

    $page->assertActionNotMounted();

    $task = $task->fresh();

    expect($task->status)->toBe(TaskStatus::Done)
        ->and($task->completed_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-28 12:00:00');

    $notifications = sentFilamentNotifications();

    expect($notifications)->toHaveCount(1);

    $notification = $notifications->first();

    expect($notification->getTitle())->toBe('Task marked as done')
        ->and($notification->getBody())->toBe('Call Ana')
        ->and($notification->getDuration())->toBe(10000)
        ->and(continuationButtons($notification))->toBe([
            ['name' => 'logTaskActivity', 'label' => 'Log what happened', 'event' => 'logTaskActivity', 'data' => ['task' => $task->id], 'close' => true],
            ['name' => 'scheduleNextTask', 'label' => 'Schedule next task', 'event' => 'scheduleNextTask', 'data' => ['task' => $task->id], 'close' => true],
        ]);
})->with('mark done places');

test('log what happened, then schedule the next task', function (string $place) {
    $task = ($this->continuationTask)();
    $page = ($this->markDoneFrom)($place, $task);
    sentFilamentNotifications();

    $page->dispatch('logTaskActivity', task: $task->id)->assertActionMounted('logTaskActivity');

    expect($page->instance()->getMountedAction()->getModalHeading())->toBe('Log what happened')
        ->and($page->instance()->getMountedAction()->getModalDescription())->toBe('Contact: Ana')
        ->and(continuationFieldValue($page, 'type'))->toBe(ActivityType::Call->value)
        ->and(continuationFieldValue($page, 'subject'))->toBe('Call Ana')
        ->and((int) continuationFieldValue($page, 'deal_id'))->toBe($this->deal->id);

    $page->fillForm(['notes' => 'Spoke'])->callMountedAction()->assertHasNoFormErrors();

    expect(Activity::query()->count())->toBe(1);

    $activity = Activity::query()->sole();

    expect($activity->type)->toBe(ActivityType::Call)
        ->and($activity->contact_id)->toBe($this->ana->id)
        ->and($activity->deal_id)->toBe($this->deal->id)
        ->and($activity->subject)->toBe('Call Ana')
        ->and($activity->notes)->toBe('Spoke')
        ->and($activity->user_id)->toBe($this->me->id)
        ->and($activity->occurred_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-28 12:00:00');

    $logged = sentFilamentNotifications()->last();

    expect($logged->getTitle())->toBe('Activity logged')
        ->and($logged->getDuration())->toBe(10000)
        ->and(continuationButtons($logged))->toBe([
            ['name' => 'scheduleNextTask', 'label' => 'Schedule next task', 'event' => 'scheduleNextTask', 'data' => ['task' => $task->id], 'close' => true],
        ]);

    $page->dispatch('scheduleNextTask', task: $task->id)->assertActionMounted('scheduleNextTask');

    expect($page->instance()->getMountedAction()->getModalHeading())->toBe('Schedule next task')
        ->and($page->instance()->getMountedAction()->getModalSubmitActionLabel())->toBe('Create Task')
        ->and(continuationFieldValue($page, 'title'))->toBeNull()
        ->and(continuationFieldValue($page, 'type'))->toBe(TaskType::Call->value)
        ->and(continuationFieldValue($page, 'contact_name'))->toBe('Ana');

    $page->fillForm(['title' => 'Send offer'])->callMountedAction()->assertHasNoFormErrors();

    $next = Task::query()->where('title', 'Send offer')->sole();

    expect($next->status)->toBe(TaskStatus::Pending)
        ->and($next->type)->toBe(TaskType::Call)
        ->and($next->contact_id)->toBe($this->ana->id)
        ->and($next->deal_id)->toBe($this->deal->id)
        ->and($next->owner_id)->toBe($this->me->id)
        ->and($next->due_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-31 12:00:00');
})->with('mark done places');

test('what is offered depends on the contact and the deal', function (string $links, array $buttons) {
    $task = ($this->continuationTask)(match ($links) {
        'no contact and no deal' => ['contact_id' => null, 'deal_id' => null],
        'no contact and a deal' => ['contact_id' => null],
        'a deleted contact and a deal' => [],
        'a deleted contact and no deal' => ['deal_id' => null],
        'a contact and no deal' => ['deal_id' => null],
    });

    if (str_starts_with($links, 'a deleted contact')) {
        $this->ana->delete();
    }

    ($this->markDoneFrom)('list', $task);

    $notification = sentFilamentNotifications()->sole();

    expect(array_column(continuationButtons($notification), 'label'))->toBe($buttons)
        ->and($notification->getDuration())->toBe($buttons === [] ? 6000 : 10000);
})->with([
    'no contact and no deal' => ['no contact and no deal', ['Schedule next task']],
    'no contact and a deal' => ['no contact and a deal', ['Log what happened', 'Schedule next task']],
    'a contact and no deal' => ['a contact and no deal', ['Log what happened', 'Schedule next task']],
    'a deleted contact and a deal' => ['a deleted contact and a deal', ['Log what happened']],
    'a deleted contact and no deal' => ['a deleted contact and no deal', []],
]);

test('a long title is cut in the notification', function () {
    $task = ($this->continuationTask)(['title' => str_repeat('a', 60).'-tail']);

    ($this->markDoneFrom)('list', $task);

    expect(sentFilamentNotifications()->sole()->getBody())->toBe(str_repeat('a', 60).'...');
});

test('a task without a contact is continued without one', function () {
    $task = ($this->continuationTask)(['contact_id' => null, 'deal_id' => null, 'type' => TaskType::Invoice]);
    $page = ($this->markDoneFrom)('list', $task);

    $page->dispatch('scheduleNextTask', task: $task->id)->assertActionMounted('scheduleNextTask');

    $fields = array_keys($page->instance()->getSchema($page->instance()->getMountedActionSchemaName())->getFlatFields(withHidden: true));

    expect($fields)->toBe(['title', 'due_at', 'type']);

    $page->fillForm(['title' => 'Send reminder'])->callMountedAction()->assertHasNoFormErrors();

    $next = Task::query()->where('title', 'Send reminder')->sole();

    expect($next->contact_id)->toBeNull()
        ->and($next->deal_id)->toBeNull()
        ->and($next->type)->toBe(TaskType::Invoice);
});

test('a task with a deal and no contact is logged on the deal only', function () {
    $task = ($this->continuationTask)(['contact_id' => null]);
    $page = ($this->markDoneFrom)('list', $task);

    $page->dispatch('logTaskActivity', task: $task->id);

    expect($page->instance()->getMountedAction()->getModalDescription())->toBe('No contact')
        ->and((int) continuationFieldValue($page, 'deal_id'))->toBe($this->deal->id);

    $page->callMountedAction()->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect($activity->contact_id)->toBeNull()
        ->and($activity->deal_id)->toBe($this->deal->id);
});

test('a deleted contact is never written to', function () {
    $task = ($this->continuationTask)();
    $this->ana->delete();
    $page = ($this->markDoneFrom)('list', $task);
    sentFilamentNotifications();

    $page->dispatch('logTaskActivity', task: $task->id);

    expect($page->instance()->getMountedAction()->getModalDescription())->toBe('No contact');

    $page->callMountedAction()->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect($activity->contact_id)->toBeNull()
        ->and($activity->deal_id)->toBe($this->deal->id)
        ->and($activity->deal->title)->toBe('Retainer')
        ->and(sentFilamentNotifications()->sole()->getActions())->toBe([]);
});

test('the suggested activity type follows the task type, else the last logged one', function (TaskType $taskType, ActivityType $suggested) {
    Activity::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ana->id,
        'user_id' => $this->me->id,
        'type' => ActivityType::Note,
    ]);
    $task = ($this->continuationTask)(['type' => $taskType]);
    $page = ($this->markDoneFrom)('list', $task);

    $page->dispatch('logTaskActivity', task: $task->id);

    expect(continuationFieldValue($page, 'type'))->toBe($suggested->value);
})->with([
    'call' => [TaskType::Call, ActivityType::Call],
    'email' => [TaskType::Email, ActivityType::Email],
    'meeting' => [TaskType::Meeting, ActivityType::Meeting],
    'follow-up' => [TaskType::FollowUp, ActivityType::Note],
    'invoice' => [TaskType::Invoice, ActivityType::Note],
    'other' => [TaskType::Other, ActivityType::Note],
]);

test('a deal moved to another contact is not prefilled in either window', function () {
    $task = ($this->continuationTask)();
    $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob', 'email' => 'bob@example.com']);
    $this->deal->update(['contact_id' => $bob->id]);
    $page = ($this->markDoneFrom)('list', $task);

    expect($task->fresh()->deal_id)->toBe($this->deal->id);

    $page->dispatch('logTaskActivity', task: $task->id);

    expect(continuationFieldValue($page, 'deal_id'))->toBeNull();

    $page->unmountAction()->dispatch('scheduleNextTask', task: $task->id)->assertActionMounted('scheduleNextTask');

    expect(continuationFieldValue($page, 'deal_id'))->toBeNull();
});

test('a normal Log Activity on a contact page still sends a notification without buttons', function () {
    Livewire::test(ViewContact::class, ['record' => $this->ana->id])
        ->callAction('logActivity', ['type' => ActivityType::Call, 'occurred_at' => '2026-12-28 11:00:00'])
        ->assertHasNoFormErrors();

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Activity logged')
        ->and($notification->getActions())->toBe([])
        ->and($notification->getDuration())->toBe(6000);
});
