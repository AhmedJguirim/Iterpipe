<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskType;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\PipelineStages\Pages\ManagePipelineStages;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\StageTasks;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->engine = Deal::factory()->inStage('Lead')->create(['organization_id' => $this->org->id, 'title' => 'Engine', 'owner_id' => $this->owner->id]);
    $this->stage = fn (string $name, ?Organization $org = null): PipelineStage => pipelineStageNamed(($org ?? $this->org)->id, $name)->refresh();
    ($this->stage)('Proposal Sent')->update(['task_title' => 'Acme task']);

    /**
     * Runs the test on committed rows, so a second connection can see and lock them, then asks for a fresh schema so
     * nothing committed reaches the next test.
     */
    $this->withCommittedRows = function (Closure $run): void {
        DB::rollBack();

        try {
            $owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
            $org = $owner->personalOrganization();
            $this->actingAs($owner);
            Filament::setTenant($org);
            $contact = Contact::factory()->create(['organization_id' => $org->id]);
            $proposal = ($this->stage)('Proposal Sent', $org);
            $proposal->update(['task_title' => 'Call']);
            config(['database.connections.contact_lock_probe' => config('database.connections.pgsql')]);

            $run($org, $contact, $proposal, DB::connection('contact_lock_probe'));
        } finally {
            DB::purge('contact_lock_probe');
            DB::statement('RESET lock_timeout');
            RefreshDatabaseState::$migrated = false;
            DB::beginTransaction();
        }
    };
});

it('keeps the automatic task out of reach of members and viewers', function (OrganizationRole $role) {
    $user = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->org);
    $stage = ($this->stage)('Proposal Sent');

    Livewire::test(ManagePipelineStages::class)
        ->assertActionHidden(TestAction::make(EditAction::class)->table($stage))
        ->assertActionHidden(CreateAction::class)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $stage->id])
        ->assertActionNotMounted()
        ->set('mountedActions.0.data.task_title', 'Forged')
        ->call('callMountedAction');

    expect(($this->stage)('Proposal Sent')->task_title)->toBe('Acme task');
})->with([OrganizationRole::Member, OrganizationRole::Viewer]);

it('refuses a list sent to a field of the automatic task', function (string $field) {
    $stage = ($this->stage)('Proposal Sent');

    Livewire::test(ManagePipelineStages::class)
        ->mountAction(TestAction::make(EditAction::class)->table($stage))
        ->set("mountedActions.0.data.{$field}", ['call'])
        ->call('callMountedAction')
        ->assertOk()
        ->assertHasActionErrors([$field]);

    expect(($this->stage)('Proposal Sent')->only('task_title', 'task_type', 'task_due_in_days'))
        ->toBe(['task_title' => 'Acme task', 'task_type' => TaskType::FollowUp, 'task_due_in_days' => 3]);
})->with(['task_title', 'task_type', 'task_due_in_days']);

it('keeps the organizations apart', function () {
    $globex = Organization::factory()->create();
    $globexStage = ($this->stage)('Proposal Sent', $globex);
    $globexStage->update(['task_title' => 'Globex task']);

    $this->engine->update(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id]);

    $tasks = Task::withoutGlobalScopes()->get();

    expect($tasks->sole()->title)->toBe('Acme task')
        ->and($tasks->sole()->organization_id)->toBe($this->org->id);

    Livewire::test(DealPipeline::class)->call('moveCard', (string) $this->engine->id, (string) $globexStage->id);
    expect(fn () => $this->engine->update(['pipeline_stage_id' => $globexStage->id]))->toThrow(ModelNotFoundException::class)
        ->and(app(StageTasks::class)->createFor($this->engine))->toBeNull()
        ->and(Task::withoutGlobalScopes()->count())->toBe(1);
});

it('keeps the stage marker whatever the task form sends', function () {
    $this->engine->update(['contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id]);
    $this->engine->update(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id]);
    $task = Task::query()->sole();

    Livewire::test(EditTask::class, ['record' => $task->id])
        ->set('data.created_by_stage_id', ($this->stage)('Lead')->id)
        ->fillForm(['title' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($task->fresh()->title)->toBe('Renamed')
        ->and($task->fresh()->created_by_stage_id)->toBe(($this->stage)('Proposal Sent')->id)
        ->and($task->isFillable('created_by_stage_id'))->toBeFalse();
});

it('keeps the deal of an automatic task without a contact when it is edited', function () {
    $this->engine->update(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id]);
    $task = Task::query()->sole();

    Livewire::test(EditTask::class, ['record' => $task->id])
        ->fillForm(['title' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($task->fresh()->title)->toBe('Renamed')
        ->and($task->fresh()->contact_id)->toBeNull()
        ->and($task->fresh()->deal_id)->toBe($this->engine->id);
});

it('creates one task when two stale copies of a deal are moved one after the other', function () {
    $first = Deal::query()->findOrFail($this->engine->id);
    $second = Deal::query()->findOrFail($this->engine->id);
    $proposal = ($this->stage)('Proposal Sent')->id;

    $first->update(['pipeline_stage_id' => $proposal]);
    $second->update(['pipeline_stage_id' => $proposal]);

    expect(Task::query()->count())->toBe(1);
});

it('gives the task to the owner and contact the deal has now, not the ones a stale page holds', function () {
    $sam = User::factory()->create();
    $this->org->members()->attach($sam, ['role' => OrganizationRole::Member->value]);
    $ada = Contact::factory()->create(['organization_id' => $this->org->id]);
    $stale = Deal::query()->findOrFail($this->engine->id);
    Deal::query()->findOrFail($this->engine->id)->update(['owner_id' => $sam->id, 'contact_id' => $ada->id, 'title' => 'Engine v2']);

    $stale->update(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id]);

    $task = Task::query()->sole();

    expect($task->owner_id)->toBe($sam->id)
        ->and($task->contact_id)->toBe($ada->id)
        ->and($task->notes)->toContain('"Engine v2"');
});

it('shows markup in the automatic task as text', function (string $payload) {
    ($this->stage)('Proposal Sent')->update(['task_title' => $payload, 'name' => 'Proposal Sent']);
    $this->engine->update(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id]);

    $markup = ['<script>alert(1)', '<img src=x onerror', '<svg onload', 'href="https://evil.example"'];

    Livewire::test(ManagePipelineStages::class)->assertSee(Str::limit($payload, 40))->assertDontSeeHtml($markup);
    Livewire::test(ListTasks::class)->assertSee(Str::limit($payload, 50))->assertDontSeeHtml($markup);
})->with(fn () => SecurityPayloads::xss());

it('writes markup of the title and the assignee as text in the message about the task', function () {
    $sam = User::factory()->onboardingCompleted()->create(['name' => '<b>Sam</b>']);
    $this->org->members()->attach($sam, ['role' => OrganizationRole::Member->value]);
    $this->engine->update(['owner_id' => $sam->id]);
    ($this->stage)('Proposal Sent')->update(['task_title' => '<a href="https://evil.test">Click</a><script>alert(1)</script>']);
    sentFilamentNotificationData();

    Livewire::test(DealPipeline::class)->call('moveCard', (string) $this->engine->id, (string) ($this->stage)('Proposal Sent')->id);

    $body = sentFilamentNotificationData()[0]['body'];

    expect($body)->toContain('&lt;a href="https://evil.test"&gt;Click&lt;/a&gt;&lt;script&gt;')
        ->toContain('&lt;b&gt;Sam&lt;/b&gt;')
        ->not->toContain('<a')
        ->not->toContain('<script')
        ->not->toContain('<b>');
});

it('refuses a number of days outside 1 to 365 in the database', function (int $days) {
    expect(fn () => DB::transaction(fn () => ($this->stage)('Lead')->update(['task_due_in_days' => $days])))->toThrow(QueryException::class);
})->with([0, 366]);

it('does not wait for a contact that is locked for update, and leaves it off the task', function () {
    ($this->withCommittedRows)(function (Organization $org, Contact $contact, PipelineStage $proposal, Connection $probe): void {
        $deal = Deal::factory()->inStage('Lead')->create(['organization_id' => $org->id, 'contact_id' => $contact->id]);
        $probe->beginTransaction();
        $locked = $probe->select('select id from contacts where id = ? for update', [$contact->id]);
        DB::statement("SET lock_timeout = '2s'");

        $deal->update(['pipeline_stage_id' => $proposal->id]);

        $task = Task::forOrganization($org->id)->sole();

        expect($locked)->toHaveCount(1)
            ->and($deal->pipeline_stage_id)->toBe($proposal->id)
            ->and($task->contact_id)->toBeNull()
            ->and($task->deal_id)->toBe($deal->id);

        $probe->rollBack();
        $deal->update(['pipeline_stage_id' => ($this->stage)('Lead', $org)->id]);
        $task->delete();
        $deal->update(['pipeline_stage_id' => $proposal->id]);

        expect(Task::forOrganization($org->id)->sole()->contact_id)->toBe($contact->id);
    });
});

it('keeps the contact locked until the task of a new deal is saved', function () {
    ($this->withCommittedRows)(function (Organization $org, Contact $contact, PipelineStage $proposal, Connection $probe): void {
        $lockContact = fn (): array => $probe->select('select id from contacts where id = ? for update skip locked', [$contact->id]);
        $lockableBeforeTheInsert = null;
        Task::creating(function () use ($lockContact, &$lockableBeforeTheInsert): void {
            $lockableBeforeTheInsert = $lockContact();
        });

        expect(DB::transactionLevel())->toBe(0);

        Deal::factory()->create(['organization_id' => $org->id, 'contact_id' => $contact->id, 'pipeline_stage_id' => $proposal->id]);

        expect($lockableBeforeTheInsert)->toBe([])
            ->and(Task::forOrganization($org->id)->sole()->contact_id)->toBe($contact->id)
            ->and($lockContact())->toHaveCount(1);
    });
});
