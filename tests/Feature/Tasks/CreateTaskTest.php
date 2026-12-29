<?php

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

test('user can create task with all form fields filled', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    Livewire::test(CreateTask::class)
        ->fillForm([
            'title' => 'Follow up with ACME',
            'due_at' => now()->addDays(2)->setTime(10, 30)->toDateTimeString(),
            'contact_id' => $contact->id,
            'type' => TaskType::Call,
            'priority' => TaskPriority::High,
            'notes' => 'Call regarding proposal revision.',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(TaskResource::getUrl('index'));

    $task = Task::query()->latest('id')->first();

    expect($task)->not->toBeNull()
        ->and($task->title)->toBe('Follow up with ACME')
        ->and($task->contact_id)->toBe($contact->id)
        ->and($task->type)->toBe(TaskType::Call)
        ->and($task->priority)->toBe(TaskPriority::High)
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and($task->organization_id)->toBe($this->org->id)
        ->and($task->created_by)->toBe($this->user->id);
});

test('minimal task creation applies smart defaults', function () {
    Livewire::test(CreateTask::class)
        ->fillForm([
            'title' => 'Default values task',
            'contact_id' => null,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $task = Task::query()->latest('id')->first();

    expect($task->title)->toBe('Default values task')
        ->and($task->type)->toBe(TaskType::FollowUp)
        ->and($task->priority)->toBe(TaskPriority::Medium)
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and($task->contact_id)->toBeNull()
        ->and($task->due_at?->isSameDay(now()->addDays(3)))->toBeTrue();
});

test('title is required', function () {
    Livewire::test(CreateTask::class)
        ->fillForm([
            'title' => '',
        ])
        ->call('create')
        ->assertHasFormErrors(['title' => 'required']);
});

test('contact from another organization is rejected', function () {
    $otherUser = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $otherOrg = $otherUser->personalOrganization();
    $otherContact = Contact::factory()->create(['organization_id' => $otherOrg->id]);

    Livewire::test(CreateTask::class)
        ->fillForm([
            'title' => 'Invalid contact assignment',
            'contact_id' => $otherContact->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['contact_id']);
});

test('deal must belong to selected contact', function () {
    $selectedContact = Contact::factory()->create(['organization_id' => $this->org->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $otherContactDeal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $otherContact->id,
        'created_by' => $this->user->id,
    ]);

    Livewire::test(CreateTask::class)
        ->fillForm([
            'title' => 'Invalid deal for selected contact',
            'contact_id' => $selectedContact->id,
            'deal_id' => $otherContactDeal->id,
        ])
        ->call('create')
        ->assertHasFormErrors(['deal_id']);
});

test('newly created task appears in pending list', function () {
    Livewire::test(CreateTask::class)
        ->fillForm([
            'title' => 'Appears in list',
            'type' => TaskType::Email,
            'priority' => TaskPriority::Low,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Task::query()->where('title', 'Appears in list')->exists())->toBeTrue();
});

test('an impossible due date keeps the label as shown in the validation message', function () {
    $page = Livewire::test(CreateTask::class)
        ->fillForm(['title' => 'Impossible date', 'due_at' => '2026-04-31 10:00:00'])
        ->call('create');

    expect($page->errors()->get('data.due_at'))->toBe(['The Due Date & Time field must be a valid date.'])
        ->and(Task::query()->where('title', 'Impossible date')->exists())->toBeFalse();
});

test('the create page refuses a due date it cannot store and writes nothing', function (string $timezone, string $value, string $message) {
    $this->org->update(['timezone' => $timezone]);
    Filament::setTenant($this->org->refresh());

    $page = Livewire::test(CreateTask::class)
        ->set('data.title', 'Out of range')
        ->set('data.due_at', $value)
        ->call('create')
        ->assertOk();

    expect($page->errors()->get('data.due_at'))->toBe([$message])
        ->and(Task::query()->count())->toBe(0);
})->with('due dates the task forms cannot store');

test('the create page saves the first and last allowed moments', function (string $local, string $utc) {
    $this->org->update(['timezone' => 'America/New_York']);
    Filament::setTenant($this->org->refresh());

    Livewire::test(CreateTask::class)
        ->set('data.title', 'At the edge')
        ->set('data.due_at', $local)
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Task::query()->where('title', 'At the edge')->sole()->due_at->toDateTimeString())->toBe($utc);
})->with([
    'first moment' => ['1900-01-01 00:00:00', '1900-01-01 05:00:00'],
    'last moment' => ['2100-12-31 23:59:59', '2101-01-01 04:59:59'],
]);

test('the create page saves a task with an empty due date', function () {
    Livewire::test(CreateTask::class)
        ->set('data.title', 'Someday')
        ->set('data.due_at', null)
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Task::query()->where('title', 'Someday')->sole()->due_at)->toBeNull();
});
