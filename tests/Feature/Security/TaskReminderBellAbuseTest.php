<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Illuminate\Support\Facades\Artisan;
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

    $this->hrefOfTab = function (Testable $bell, string $tab): string {
        preg_match('/href="([^"]*tab='.$tab.')"/', $bell->html(), $matches);

        return html_entity_decode($matches[1] ?? '');
    };
});

afterEach(function () {
    Filament::setTenant(null);
});

test('a task title cannot put HTML in the bell of a colleague', function (string $dueAt) {
    ($this->taskFor)('<a href="https://evil.example" style="position:fixed;inset:0">Log in again</a>', $this->bob, $dueAt);

    ($this->remind)();

    ($this->bellOf)($this->bob)
        ->assertSeeHtml('&lt;a href')
        ->assertDontSeeHtml('<a href="https://evil.example"')
        ->assertDontSeeHtml('style="position:fixed');
})->with(['due tomorrow' => ['2026-02-22 10:00:00'], 'overdue' => ['2026-02-20 15:30:00']]);

test('an organization name cannot put HTML in the bell', function () {
    $this->acme->update(['name' => '<a href="https://evil.example">Acme</a>']);
    ($this->taskFor)('Call back', $this->bob, '2026-02-20 15:30:00');

    ($this->remind)();

    ($this->bellOf)($this->bob)
        ->assertSee('Task overdue')
        ->assertSeeHtml('&lt;a href')
        ->assertDontSeeHtml('<a href="https://evil.example"');
});

test('a viewer is not sent to a page that refuses them', function (string $dueAt) {
    $task = ($this->taskFor)('Call back', $this->vera, $dueAt);

    ($this->remind)();

    $bell = ($this->bellOf)($this->vera);
    $bell->assertSee('See my tasks')->assertDontSee('Open task')->assertDontSee('See all tasks');
    $href = ($this->hrefOfTab)($bell, 'mine');
    expect($href)->toBe(url('/admin/'.$this->acme->slug.'/tasks?tab=mine'));
    $this->get($href)->assertOk();
    $this->get(url('/admin/'.$this->acme->slug.'/tasks/'.$task->id.'/edit'))->assertForbidden();
})->with(['due tomorrow' => ['2026-02-22 10:00:00'], 'overdue' => ['2026-02-20 15:30:00']]);

test('a viewer reminded of the task of a member who left gets the list of all tasks', function () {
    $formerMember = User::factory()->onboardingCompleted()->create();
    ($this->taskFor)('Call back', $formerMember, '2026-02-20 15:30:00');

    ($this->remind)();

    $bell = ($this->bellOf)($this->vera);
    $bell->assertSee('See all tasks')->assertDontSee('See my tasks')->assertDontSee('Open task');
    expect(($this->hrefOfTab)($bell, 'all'))->toBe(url('/admin/'.$this->acme->slug.'/tasks?tab=all'));
});

test('the button follows the role in the organization of the task, not the one in the open organization', function () {
    $globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $globex->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $globex->members()->attach($this->bob, ['role' => OrganizationRole::Viewer->value]);
    $task = ($this->taskFor)('Ship order', $this->bob, '2026-02-20 15:30:00', $globex);

    ($this->remind)();

    ($this->bellOf)($this->bob)
        ->assertSee('See my tasks')
        ->assertSeeHtml('href="'.e(url('/admin/'.$globex->slug.'/tasks?tab=mine')).'"')
        ->assertDontSee('Open task')
        ->assertDontSeeHtml('/tasks/'.$task->id.'/edit');
});
