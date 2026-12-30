<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskDueSoonNotification;
use App\Notifications\TaskOverdueNotification;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    config(['tasks.notifications.send_email' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-02-21 08:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->create();
    $this->bob = User::factory()->onboardingCompleted()->create();
    $this->vera = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->vera, ['role' => OrganizationRole::Viewer->value]);

    $this->taskFor = fn (string $title, ?User $assignee, string $dueAtUtc, ?Organization $organization = null): Task => Task::factory()->create([
        'organization_id' => ($organization ?? $this->acme)->id,
        'created_by' => $this->olga->id,
        'owner_id' => $assignee?->id,
        'title' => $title,
        'status' => TaskStatus::Pending,
        'due_at' => $dueAtUtc,
    ]);

    $this->remind = fn () => Artisan::call('tasks:send-reminders', ['--all' => true]);

    $this->bellOf = function (User $user): Testable {
        $this->actingAs($user);
        Filament::setTenant($this->acme);

        return Livewire::test(DatabaseNotifications::class)->set('isOpen', true);
    };

    $this->textOf = fn (Testable $bell): string => html_entity_decode($bell->html(), ENT_QUOTES | ENT_HTML5);

    $this->editUrl = fn (Task $task, ?Organization $organization = null): string => url('/admin/'.($organization ?? $this->acme)->slug.'/tasks/'.$task->id.'/edit');

    $this->rowsOf = fn (User $user) => DatabaseNotification::query()->where('notifiable_id', $user->id)->get();
});

afterEach(function () {
    Filament::setTenant(null);
});

test('the assignee sees the reminder in the bell', function (string $dueAt, string $title, string $body, string $status, string $icon, string $class, string $key) {
    $task = ($this->taskFor)('Call back', $this->bob, $dueAt);

    ($this->remind)();

    $bell = ($this->bellOf)($this->bob);
    $bell->assertSee($title)
        ->assertSee('Open task')
        ->assertSeeHtml('href="'.e(($this->editUrl)($task)).'"');
    expect(($this->textOf)($bell))->toContain($body)
        ->and($bell->instance()->getUnreadNotificationsCount())->toBe(1);

    $row = ($this->rowsOf)($this->bob)->sole();
    expect($row->type)->toBe($class)
        ->and($row->data['format'])->toBe('filament')
        ->and($row->data['status'])->toBe($status)
        ->and($row->data['icon'])->toBe($icon)
        ->and($row->data['task_id'])->toBe($task->id)
        ->and($row->data['organization_id'])->toBe($this->acme->id)
        ->and($row->data['notification_key'])->toBe(Str::replace('{id}', (string) $task->id, $key));

    ($this->bellOf)($this->olga)->assertDontSee($title);
})->with([
    'due tomorrow' => ['2026-02-22 10:00:00', 'Task due tomorrow', 'The task "Call back" in Acme is due on Feb 22, 2026 10:00 AM.', 'warning', 'heroicon-o-clock', TaskDueSoonNotification::class, 'due-soon:{id}:2026-02-22'],
    'overdue' => ['2026-02-20 15:30:00', 'Task overdue', 'The task "Call back" in Acme is overdue since Feb 20, 2026 3:30 PM.', 'danger', 'heroicon-o-exclamation-triangle', TaskOverdueNotification::class, 'overdue:{id}:2026-02-20T15:30Z'],
]);

test('a user who turned the reminder mails off still sees the reminder', function () {
    config(['tasks.notifications.send_email' => true]);
    $this->bob->forceFill(['task_reminder_mails' => false])->save();
    ($this->taskFor)('Call back', $this->bob, '2026-02-20 15:30:00');
    ($this->taskFor)('Send quote', $this->olga, '2026-02-20 15:30:00');

    ($this->remind)();

    ($this->bellOf)($this->bob)->assertSee('Task overdue');
    $recipients = app('mailer')->getSymfonyTransport()->messages()
        ->map(fn ($message): string => $message->getOriginalMessage()->getTo()[0]->getAddress())
        ->all();
    expect($recipients)->toBe([$this->olga->email]);
});

test('a second run sends nothing more', function () {
    ($this->taskFor)('Send quote', $this->bob, '2026-02-22 10:00:00');
    ($this->taskFor)('Call back', $this->bob, '2026-02-20 15:30:00');

    ($this->remind)();
    ($this->remind)();

    expect(($this->rowsOf)($this->bob))->toHaveCount(2);
});

test('an unassigned task reminds every member, with a button for their role', function () {
    $task = ($this->taskFor)('Renew contract', null, '2026-02-20 15:30:00');

    ($this->remind)();

    foreach ([$this->olga, $this->bob] as $editor) {
        ($this->bellOf)($editor)
            ->assertSee('Open task')
            ->assertSeeHtml('href="'.e(($this->editUrl)($task)).'"')
            ->assertDontSee('See all tasks');
    }
    ($this->bellOf)($this->vera)
        ->assertSee('See all tasks')
        ->assertSeeHtml('href="'.e(url('/admin/'.$this->acme->slug.'/tasks?tab=all')).'"')
        ->assertDontSee('Open task')
        ->assertDontSee('See my tasks');
});

test('reminders of two organizations show in one bell, each naming its organization', function () {
    $globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->bob->id]);
    $globex->members()->attach($this->bob, ['role' => OrganizationRole::Owner->value]);
    ($this->taskFor)('Call back', $this->bob, '2026-02-20 15:30:00');
    $globexTask = ($this->taskFor)('Ship order', $this->bob, '2026-02-20 16:00:00', $globex);

    ($this->remind)();

    $bell = ($this->bellOf)($this->bob);
    expect(($this->textOf)($bell))
        ->toContain('The task "Call back" in Acme is overdue since Feb 20, 2026 3:30 PM.')
        ->toContain('The task "Ship order" in Globex is overdue since Feb 20, 2026 4:00 PM.')
        ->and($bell->instance()->getUnreadNotificationsCount())->toBe(2);
    $bell->assertSeeHtml('href="'.e(($this->editUrl)($globexTask, $globex)).'"');
});

test('a row stored before the fix stays hidden and harmless', function () {
    $task = ($this->taskFor)('Call back', $this->bob, '2026-02-20 15:30:00');
    DatabaseNotification::query()->create([
        'id' => Str::uuid()->toString(),
        'type' => TaskOverdueNotification::class,
        'notifiable_type' => User::class,
        'notifiable_id' => $this->bob->id,
        'data' => [
            'title' => 'Task overdue',
            'body' => 'Call back is overdue since Feb 20, 2026 3:30 PM.',
            'task_id' => $task->id,
            'organization_id' => $this->acme->id,
            'notification_key' => 'overdue:'.$task->id.':2026-02-20T15:30Z',
            'status' => 'danger',
            'actions' => [['label' => 'Open task', 'url' => ($this->editUrl)($task)]],
        ],
    ]);

    $bell = ($this->bellOf)($this->bob);

    $bell->assertDontSee('Task overdue')->assertDontSee('Open task');
    expect($bell->instance()->getUnreadNotificationsCount())->toBe(0);
});
