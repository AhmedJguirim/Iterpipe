<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Support\CompletedTask;
use App\Filament\Widgets\MyTasksWidget;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->max = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->max, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($this->max);
    Filament::setTenant($this->org->refresh());
    $this->travelTo(CarbonImmutable::parse('2026-12-29 12:00:00', 'UTC'));

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe', 'email' => 'jane@example.com']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->jane->id, 'title' => 'Retainer']);

    $this->doneTask = fn (array $attributes = []): Task => Task::factory()->done()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->max->id,
        'owner_id' => $this->max->id,
        'contact_id' => $this->jane->id,
        'deal_id' => $this->deal->id,
        'title' => 'Jane surgery',
        'type' => TaskType::Call,
        ...$attributes,
    ]);
    $this->task = ($this->doneTask)();

    $this->openFrom = function (string $place = 'the tasks list'): Testable {
        $page = match ($place) {
            'the tasks list' => Livewire::test(ListTasks::class),
            'the task page' => Livewire::test(EditTask::class, ['record' => $this->task->id]),
            'the dashboard widget' => Livewire::test(MyTasksWidget::class),
        };

        $page->dispatch('logTaskActivity', task: $this->task->id)->assertActionMounted('logTaskActivity');
        sentFilamentNotifications();

        return $page;
    };

    $this->erase = function (): void {
        expect(app(ContactEraser::class)->erase(Contact::withTrashed()->findOrFail($this->jane->id), $this->owner))->toBeTrue();
    };

    $this->submitAndExpectRefusal = function (Testable $page): void {
        $page->call('callMountedAction')->assertOk();

        expect(staleLoggedSubjects())->toBe([]);

        $page->assertActionMounted('logTaskActivity')
            ->assertNotDispatched('activityLogged');

        $warning = sentFilamentNotifications()->sole();

        expect($warning->getTitle())->toBe('Activity not logged')
            ->and($warning->getBody())->toBe('The task or its contact was changed or deleted after you opened this window. To log it, use Log Activity on the page of the contact or the deal.')
            ->and($warning->getStatus())->toBe('warning');
    };
});

/**
 * The subjects of the activities of every organization.
 *
 * @return list<?string>
 */
function staleLoggedSubjects(): array
{
    return Activity::query()->withoutGlobalScopes()->pluck('subject')->all();
}

it('refuses a window that was open during an erasure', function (string $place) {
    $page = ($this->openFrom)($place);

    ($this->erase)();

    ($this->submitAndExpectRefusal)($page);
})->with(['the tasks list', 'the task page', 'the dashboard widget']);

it('refuses again when submitted twice and keeps what was typed', function () {
    $page = ($this->openFrom)()->set('mountedActions.0.data.notes', 'Spoke');

    ($this->erase)();

    ($this->submitAndExpectRefusal)($page);
    ($this->submitAndExpectRefusal)($page);

    $page->assertSet('mountedActions.0.data.notes', 'Spoke');
});

it('refuses after another change to what the window shows', function (string $change) {
    $page = ($this->openFrom)();

    match ($change) {
        'a new title' => $this->task->update(['title' => 'Theirs']),
        'another contact' => $this->task->update([
            'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob'])->id,
            'deal_id' => null,
        ]),
        'a deleted contact' => $this->jane->delete(),
        'a merged contact' => app(ContactMerger::class)->merge(
            Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Janet Doe']),
            Contact::findOrFail($this->jane->id),
            [],
            $this->owner,
        ),
    };
    sentFilamentNotifications();

    if ($change === 'another contact') {
        $page->set('mountedActions.0.data.deal_id', null);
    }

    ($this->submitAndExpectRefusal)($page);
})->with(['a new title', 'another contact', 'a deleted contact', 'a merged contact']);

it('keeps the field error for a deal that is no longer offered', function () {
    $page = ($this->openFrom)();
    $this->task->update([
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'deal_id' => null,
    ]);

    $page->call('callMountedAction')->assertHasFormErrors(['deal_id']);

    expect(staleLoggedSubjects())->toBe([]);
});

it('refuses a deal-only window when the deleted contact was restored', function () {
    $this->jane->delete();
    $page = ($this->openFrom)();

    $this->jane->restore();

    ($this->submitAndExpectRefusal)($page);
});

it('refuses when a contact deleted before the window opened is erased', function () {
    $this->jane->delete();
    $page = ($this->openFrom)();

    ($this->erase)();

    ($this->submitAndExpectRefusal)($page);
});

it('refuses when the deleted contact is taken off the task while the window is open', function () {
    $this->jane->delete();
    $page = ($this->openFrom)();

    $this->task->update(['contact_id' => null]);

    ($this->submitAndExpectRefusal)($page);
});

it('logs from a window opened after the erasure', function () {
    ($this->erase)();
    $page = ($this->openFrom)();

    $page->assertSet('mountedActions.0.data.subject', 'Task of an erased contact')
        ->call('callMountedAction')
        ->assertOk()
        ->assertHasNoFormErrors()
        ->assertActionNotMounted()
        ->assertDispatched('activityLogged');

    $activity = Activity::query()->sole();

    expect($activity->subject)->toBe('Task of an erased contact')
        ->and($activity->contact_id)->toBeNull()
        ->and($activity->deal_id)->toBe($this->deal->id)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Activity logged');
});

it('logs when only things the window does not copy changed', function () {
    $page = ($this->openFrom)();

    $this->task->update([
        'notes' => 'New notes',
        'priority' => TaskPriority::High,
        'due_at' => now()->addWeek(),
        'type' => TaskType::Meeting,
        'owner_id' => $this->owner->id,
    ]);
    $this->jane->update(['name' => 'Jane Roe']);

    $page->call('callMountedAction')->assertHasNoFormErrors()->assertActionNotMounted();

    $activity = Activity::query()->sole();

    expect($activity->subject)->toBe('Jane surgery')
        ->and($activity->type)->toBe(ActivityType::Call)
        ->and($activity->contact_id)->toBe($this->jane->id)
        ->and($activity->deal_id)->toBe($this->deal->id)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Activity logged');
});

it('refuses when the change lands just before the row is locked', function (string $change, string $table) {
    $page = ($this->openFrom)();
    $changed = false;

    DB::connection()->beforeExecuting(function (string $sql) use (&$changed, $change, $table): void {
        if ($changed || ! str_contains($sql, "from \"{$table}\"") || ! str_contains($sql, 'for update')) {
            return;
        }

        $changed = true;

        if ($change === 'erasure') {
            ($this->erase)();

            return;
        }

        DB::table('tasks')->where('id', $this->task->id)->update(['title' => 'Theirs']);
    });

    ($this->submitAndExpectRefusal)($page);

    expect($changed)->toBeTrue();
})->with([
    'the owner erases the contact' => ['erasure', 'contacts'],
    'the title changes' => ['title', 'tasks'],
]);

it('writes nothing when the task is reopened just before it is locked', function () {
    $page = ($this->openFrom)();
    $changed = false;

    DB::connection()->beforeExecuting(function (string $sql) use (&$changed): void {
        if ($changed || ! str_contains($sql, 'from "tasks"') || ! str_contains($sql, 'for update')) {
            return;
        }

        $changed = true;
        DB::table('tasks')->where('id', $this->task->id)->update(['status' => TaskStatus::Pending]);
    });

    $page->call('callMountedAction')->assertOk()->assertActionNotMounted()->assertNotDispatched('activityLogged');

    expect($changed)->toBeTrue()
        ->and(staleLoggedSubjects())->toBe([])
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Activity not logged');
});

it('refuses when the task moves back to its contact between the read and the lock', function () {
    $this->task->update(['deal_id' => null]);
    $page = ($this->openFrom)();
    $this->task->update(['contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id]);
    $changed = false;

    DB::connection()->beforeExecuting(function (string $sql) use (&$changed): void {
        if ($changed || ! str_contains($sql, 'from "contacts"') || ! str_contains($sql, 'for update')) {
            return;
        }

        $changed = true;
        DB::table('tasks')->where('id', $this->task->id)->update(['contact_id' => $this->jane->id]);
    });

    ($this->submitAndExpectRefusal)($page);

    expect($changed)->toBeTrue();
});

it('locks the contact, then the task, in the transaction of the insert', function () {
    $page = ($this->openFrom)();
    $outside = DB::transactionLevel();
    $queries = [];

    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$queries): void {
        $queries[] = ['sql' => $sql, 'bindings' => $bindings, 'level' => DB::transactionLevel()];
    });

    $page->call('callMountedAction')->assertHasNoFormErrors()->assertActionNotMounted();

    $locks = collect($queries)->filter(fn (array $query): bool => str_contains($query['sql'], 'for update'))->values();
    $insert = collect($queries)->first(fn (array $query): bool => str_starts_with($query['sql'], 'insert into "contact_activities"'));

    expect($locks->count())->toBeGreaterThanOrEqual(2);

    expect($locks[0]['sql'])->toContain('from "contacts"')
        ->and($locks[0]['bindings'])->toContain($this->jane->id)
        ->and($locks[1]['sql'])->toContain('from "tasks"')
        ->and($locks[1]['bindings'])->toContain($this->task->id)
        ->and($locks[0]['level'])->toBe($outside + 1)
        ->and($locks[1]['level'])->toBe($outside + 1)
        ->and($insert['level'])->toBe($outside + 1);
});

it('refuses a forged opened version', function (mixed $value) {
    config(['app.debug' => true]);
    $page = ($this->openFrom)()->set('mountedActions.0.data.opened_version', $value);

    ($this->submitAndExpectRefusal)($page);
})->with([
    'null' => [null],
    'empty' => [''],
    'word' => ['abc'],
    'array' => [['x']],
]);

it('refuses the version of another task', function () {
    $other = ($this->doneTask)(['title' => 'Other']);
    $page = ($this->openFrom)()->set('mountedActions.0.data.opened_version', CompletedTask::version($other));

    ($this->submitAndExpectRefusal)($page);
});

it('refuses a window pointed at another task with the same title, contact and deal', function () {
    $twin = ($this->doneTask)();
    $page = ($this->openFrom)()->set('mountedActions.0.arguments.task', $twin->id);

    ($this->submitAndExpectRefusal)($page);
});
