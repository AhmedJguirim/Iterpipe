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
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * BUG-155: the task edit page refuses to save over a change made after it was opened, and keeps working after its own writes.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-10-12 08:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->max = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->max, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->max);
    Filament::setTenant($this->org->fresh());

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->other = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'John Roe']);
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
    $this->row = fn (): array => (array) DB::table('tasks')->where('id', $this->task->id)->first();
    $this->titles = fn (): array => sentFilamentNotifications()->map(fn (Notification $notification): ?string => $notification->getTitle())->all();
});

afterEach(function () {
    Filament::setTenant(null);
    Carbon::setTestNow();
});

it('refuses the save when a field changed meanwhile', function (string $column, Closure $value, string $otherField, string $typed) {
    $page = ($this->openPage)();
    $changes = [$column => $value->call($this)];

    if ($column === 'status') {
        $changes['completed_at'] = '2026-10-11 09:00:00';
    }

    DB::table('tasks')->where('id', $this->task->id)->update($changes);
    $colleagueLeft = ($this->row)();
    expect($colleagueLeft[$column])->not->toBe($this->task->getRawOriginal($column));

    $page->fillForm([$otherField => $typed])->call('save')->assertHasNoFormErrors();

    expect(($this->row)())->toBe($colleagueLeft)
        ->and(($this->titles)())->toBe(['Task not saved']);
})->with([
    'title' => ['title', fn () => 'Theirs', 'notes', 'Mine'],
    'due date' => ['due_at', fn () => '2026-11-01 09:00:00', 'title', 'Mine'],
    'contact' => ['contact_id', fn () => $this->other->id, 'title', 'Mine'],
    'deal' => ['deal_id', fn () => null, 'title', 'Mine'],
    'owner' => ['owner_id', fn () => $this->owner->id, 'title', 'Mine'],
    'type' => ['type', fn () => TaskType::Call->value, 'title', 'Mine'],
    'priority' => ['priority', fn () => TaskPriority::High->value, 'title', 'Mine'],
    'notes' => ['notes', fn () => 'Theirs', 'title', 'Mine'],
    'status' => ['status', fn () => TaskStatus::Done->value, 'title', 'Mine'],
]);

it('saves when only a field outside the form changed', function () {
    $page = ($this->openPage)();
    DB::table('tasks')->where('id', $this->task->id)->update(['updated_at' => '2026-10-12 07:00:00']);

    $page->fillForm(['title' => 'Mine'])->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(['Task updated successfully'])
        ->and(($this->row)()['title'])->toBe('Mine');
});

it('saves three times in a row on the same page', function () {
    $page = ($this->openPage)();

    $page->fillForm(['title' => 'First'])->call('save')->assertHasNoFormErrors();
    $page->set('data.contact_id', (string) $this->other->id)->call('save')->assertHasNoFormErrors();
    $page->fillForm(['title' => 'Second'])->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(array_fill(0, 3, 'Task updated successfully'))
        ->and(($this->row)())
        ->title->toBe('Second')
        ->contact_id->toBe($this->other->id)
        ->deal_id->toBeNull();
});

it('saves an unchanged page twice without changing the task', function (bool $isFilled) {
    $this->task->update($isFilled
        ? ['notes' => "Zoé 😀\nsecond line"]
        : ['contact_id' => null, 'deal_id' => null, 'owner_id' => null, 'due_at' => null, 'notes' => null]);
    $withoutUpdatedAt = fn (): array => collect(($this->row)())->except('updated_at')->all();
    $before = $withoutUpdatedAt();
    $page = ($this->openPage)();

    $page->call('save')->assertHasNoFormErrors()->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(array_fill(0, 2, 'Task updated successfully'))
        ->and($withoutUpdatedAt())->toBe($before);
})->with([
    'every field filled' => [true],
    'only a title' => [false],
]);

it('saves between its own header actions', function () {
    $page = ($this->openPage)();

    $page->callAction('snooze1Day')
        ->fillForm(['title' => 'First'])->call('save')->assertHasNoFormErrors()
        ->callAction('snooze1Week')
        ->fillForm(['title' => 'Second'])->call('save')->assertHasNoFormErrors()
        ->callAction('markDone')
        ->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->not->toContain('Task not saved')
        ->and(($this->row)())
        ->title->toBe('Second')
        ->due_at->toBe('2026-10-23 00:00:00')
        ->status->toBe(TaskStatus::Done->value);
});

it('saves right after a header action on a page not saved yet', function (string $action, array $data) {
    $page = ($this->openPage)();

    $page->callAction($action, $data)->assertHasNoActionErrors()
        ->fillForm(['title' => 'Mine'])->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->not->toContain('Task not saved')
        ->and(($this->row)()['title'])->toBe('Mine');
})->with([
    'snooze one day' => ['snooze1Day', []],
    'custom snooze' => ['snoozeCustom', ['due_at' => '2026-10-20 10:00:00']],
    'mark done' => ['markDone', []],
]);

it('saves after a save that failed validation', function () {
    $page = ($this->openPage)();

    $page->fillForm(['title' => ''])->call('save')->assertHasFormErrors(['title' => 'required']);
    $page->fillForm(['title' => 'Mine'])->call('save')->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(['Task updated successfully'])
        ->and(($this->row)()['title'])->toBe('Mine');
});

it('compares every field of the form', function () {
    $page = ($this->openPage)();

    expect(array_keys($page->get('contentWhenOpened')))
        ->toEqualCanonicalizing(array_keys($page->instance()->form->getFlatFields(withHidden: true)));
});
