<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * BUG-155: an edit page opened before a change (an erasure, above all) never writes its old text back.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-10-12 08:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'Asia/Tokyo']);
    $this->max = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->max, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->max);
    Filament::setTenant($this->org->fresh());

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->jane->id,
        'created_by' => $this->owner->id,
        'title' => 'Retainer',
    ]);
    $this->task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->jane->id,
        'deal_id' => $this->deal->id,
        'owner_id' => $this->max->id,
        'created_by' => $this->max->id,
        'title' => 'Jane surgery',
        'notes' => 'private',
        'type' => TaskType::FollowUp,
        'priority' => TaskPriority::Medium,
        'status' => TaskStatus::Pending,
        'due_at' => '2026-10-15 00:00:00',
    ]);

    $this->openPage = fn () => Livewire::test(EditTask::class, ['record' => $this->task->id]);
    $this->erase = function (): void {
        expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->jane->id), $this->owner))->toBeTrue();
    };
    $this->row = fn (): object => DB::table('tasks')->where('id', $this->task->id)->first();
    $this->titles = fn (): array => sentFilamentNotifications()->map(fn (Notification $notification): ?string => $notification->getTitle())->all();
    $this->beforeTheLock = function (Closure $change): Closure {
        $seen = (object) ['level' => null];

        DB::connection()->beforeExecuting(function (string $sql) use ($seen, $change): void {
            if ($seen->level === null && str_contains($sql, 'from "tasks"') && str_contains($sql, 'for update')) {
                $seen->level = DB::transactionLevel();
                $change();
            }
        });

        return fn (): ?int => $seen->level;
    };
});

afterEach(function () {
    Filament::setTenant(null);
    Carbon::setTestNow();
});

it('refuses to write the old text back after an erasure', function (array $change) {
    $page = ($this->openPage)();
    ($this->erase)();
    sentFilamentNotifications();

    foreach ($change as $field => $value) {
        $page->set("data.{$field}", $value instanceof TaskPriority ? $value->value : $value);
    }

    $page->call('save')->assertOk()->assertHasNoFormErrors()->assertNoRedirect();

    $sent = sentFilamentNotifications();

    expect(($this->row)())
        ->title->toBe(ContactEraser::TASK_TITLE)
        ->notes->toBeNull()
        ->priority->toBe(TaskPriority::Medium->value)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->getTitle())->toBe('Task not saved')
        ->and($sent[0]->getStatus())->toBe('warning')
        ->and($sent[0]->getBody())->toBe('It was changed or deleted after you opened this page. Reload the page to see the current version, then make your change again.');

    $page->assertSet('data.title', $change['title'] ?? 'Jane surgery');
})->with([
    'nothing changed' => [[]],
    'the priority set to High' => [['priority' => TaskPriority::High]],
    'a new title' => [['title' => 'New text']],
]);

it('refuses again when the refused page is saved twice', function () {
    $page = ($this->openPage)();
    ($this->erase)();
    sentFilamentNotifications();

    $page->call('save')->call('save');

    expect(($this->titles)())->toBe(['Task not saved', 'Task not saved'])
        ->and(($this->row)()->title)->toBe(ContactEraser::TASK_TITLE)
        ->and(($this->row)()->notes)->toBeNull();
});

it('does not accept the old text after a header action', function (string $action, array $data, string $column, string $stored) {
    $page = ($this->openPage)();
    ($this->erase)();

    $page->callAction($action, $data)->assertHasNoActionErrors();

    expect(($this->row)()->{$column})->toBe($stored);
    sentFilamentNotifications();

    $page->assertSet('data.title', 'Jane surgery')->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(['Task not saved'])
        ->and(($this->row)())
        ->title->toBe(ContactEraser::TASK_TITLE)
        ->notes->toBeNull()
        ->{$column}->toBe($stored);
})->with([
    'snooze one day' => ['snooze1Day', [], 'due_at', '2026-10-16 00:00:00'],
    'custom snooze' => ['snoozeCustom', ['due_at' => '2026-10-20 10:00:00'], 'due_at', '2026-10-20 01:00:00'],
    'mark done' => ['markDone', [], 'status', TaskStatus::Done->value],
]);

it('saves from a page opened after the erasure', function () {
    ($this->erase)();
    $page = ($this->openPage)();
    sentFilamentNotifications();

    $page->fillForm(['notes' => 'Closed'])->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(['Task updated successfully'])
        ->and(($this->row)()->notes)->toBe('Closed');
});

it('compares the row it has locked, inside a transaction', function () {
    $page = ($this->openPage)()->fillForm(['priority' => TaskPriority::High]);
    $outerLevel = DB::transactionLevel();
    $lockedAt = ($this->beforeTheLock)(fn () => DB::table('tasks')->where('id', $this->task->id)->update(['title' => 'Theirs', 'notes' => null]));

    $page->call('save')->assertOk();

    expect($lockedAt())->toBe($outerLevel + 1)
        ->and(($this->titles)())->toBe(['Task not saved'])
        ->and(($this->row)())
        ->title->toBe('Theirs')
        ->notes->toBeNull()
        ->priority->toBe(TaskPriority::Medium->value);
});

it('refuses quietly when the task is deleted just before the lock', function () {
    $page = ($this->openPage)()->fillForm(['title' => 'Mine']);
    $lockedAt = ($this->beforeTheLock)(fn () => DB::table('tasks')->where('id', $this->task->id)->update(['deleted_at' => now()]));

    $page->call('save')->assertOk();

    expect($lockedAt())->not->toBeNull()
        ->and(($this->titles)())->toBe(['Task not saved'])
        ->and(($this->row)()->title)->toBe('Jane surgery');
});

it('does not take a change made right after its own save as its baseline', function () {
    $page = ($this->openPage)()->fillForm(['priority' => TaskPriority::High]);
    $changed = false;
    $lockedAt = ($this->beforeTheLock)(fn () => null);
    Event::listen(TransactionCommitted::class, function () use (&$changed, $lockedAt): void {
        if (! $changed && $lockedAt() !== null) {
            $changed = true;
            DB::table('tasks')->where('id', $this->task->id)->update(['title' => 'Theirs']);
        }
    });

    $page->call('save')->assertHasNoFormErrors();
    $page->call('save');

    expect($changed)->toBeTrue()
        ->and(($this->titles)())->toBe(['Task updated successfully', 'Task not saved'])
        ->and(($this->row)()->title)->toBe('Theirs');
});

it('refuses the save after the user corrects the field a deleted deal made invalid', function () {
    $page = ($this->openPage)();
    Deal::findOrFail($this->deal->id)->delete();
    sentFilamentNotifications();

    $page->fillForm(['title' => 'Mine'])->call('save')->assertHasFormErrors(['deal_id']);

    expect(($this->titles)())->toBe([]);

    $page->set('data.deal_id', null)->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(['Task not saved'])
        ->and(($this->row)()->title)->toBe('Jane surgery');
});

it('does not let the browser send the baseline', function (string $property, mixed $value) {
    $page = ($this->openPage)();
    $baseline = $page->get('contentWhenOpened');

    expect(fn () => $page->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and($baseline)->not->toBeEmpty()
        ->and(($this->row)()->title)->toBe('Jane surgery');
})->with([
    'the whole baseline' => ['contentWhenOpened', []],
    'one hash' => ['contentWhenOpened.title', 'abc'],
]);
