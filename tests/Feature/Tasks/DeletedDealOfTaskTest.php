<?php

use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

/**
 * BUG-130: deleting a deal empties the deal of its tasks, which can then be edited and saved again.
 */
beforeEach(function () {
    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->ada = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Ada Lovelace']);

    $deal = fn (string $title): Deal => Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'created_by' => $this->owner->id,
        'title' => $title,
    ]);
    $task = fn (string $title, Deal $deal): Task => Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->ada->id,
        'deal_id' => $deal->id,
        'owner_id' => $this->owner->id,
        'created_by' => $this->owner->id,
        'title' => $title,
    ]);

    $this->redesign = $deal('Website redesign');
    $this->migration = $deal('Data migration');
    $this->contract = $task('Send the contract', $this->redesign);
    $this->import = $task('Plan the import', $this->migration);

    $this->editContract = fn () => Livewire::test(EditTask::class, ['record' => $this->contract->id]);
    $this->deleteRedesign = fn () => Deal::findOrFail($this->redesign->id)->delete();
    $this->storedTask = fn (Task $task): object => DB::table('tasks')->where('id', $task->id)->sole();
});

it('lets the task be edited after its deal is deleted from Edit Deal', function () {
    Livewire::test(EditDeal::class, ['record' => $this->redesign->id])->callAction(DeleteAction::class);

    expect(DB::table('deals')->where('id', $this->redesign->id)->exists())->toBeFalse()
        ->and($this->contract->fresh())
        ->contact_id->toBe($this->ada->id)
        ->deal_id->toBeNull()
        ->and($this->import->fresh()->deal_id)->toBe($this->migration->id);

    ($this->editContract)()
        ->fillForm(['title' => 'Send the signed contract'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->contract->fresh())
        ->title->toBe('Send the signed contract')
        ->contact_id->toBe($this->ada->id)
        ->deal_id->toBeNull();
});

it('empties the deal of both tasks on a bulk delete of the deals', function () {
    Livewire::test(ListDeals::class)
        ->selectTableRecords([$this->redesign->id, $this->migration->id])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    expect(DB::table('deals')->count())->toBe(0)
        ->and(($this->storedTask)($this->contract)->deal_id)->toBeNull()
        ->and(($this->storedTask)($this->import)->deal_id)->toBeNull();
});

it('empties the deal of a soft-deleted task, which saves once restored', function () {
    $this->contract->delete();
    ($this->deleteRedesign)();

    Task::withTrashed()->findOrFail($this->contract->id)->restore();

    expect($this->contract->fresh()->deal_id)->toBeNull();

    ($this->editContract)()
        ->fillForm(['title' => 'Send the signed contract'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->contract->fresh()->title)->toBe('Send the signed contract');
});

it('keeps the deleted contact of a task whose deal is deleted too', function () {
    Contact::findOrFail($this->ada->id)->delete();
    ($this->deleteRedesign)();

    ($this->editContract)()
        ->fillForm(['title' => 'Send the signed contract'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->contract->fresh())
        ->title->toBe('Send the signed contract')
        ->contact_id->toBe($this->ada->id)
        ->deal_id->toBeNull();
});

it('purges an organization with its deals and tasks and leaves the other one alone', function () {
    $globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $this->owner->id]);
    $globexContact = Contact::factory()->create(['organization_id' => $globex->id]);
    $globexDeal = Deal::factory()->create(['organization_id' => $globex->id, 'contact_id' => $globexContact->id, 'created_by' => $this->owner->id]);
    $globexTask = Task::factory()->create(['organization_id' => $globex->id, 'contact_id' => $globexContact->id, 'deal_id' => $globexDeal->id, 'owner_id' => $this->owner->id, 'created_by' => $this->owner->id]);

    $this->org->delete();
    $this->travel(31)->days();

    $this->artisan('organizations:purge')->expectsOutputToContain('Purged 1 organization.')->assertSuccessful();

    expect(DB::table('deals')->where('organization_id', $this->org->id)->count())->toBe(0)
        ->and(DB::table('tasks')->where('organization_id', $this->org->id)->count())->toBe(0)
        ->and(($this->storedTask)($globexTask)->deal_id)->toBe($globexDeal->id);
});

it('refuses the stale deal id of a page that was open when the deal was deleted', function () {
    $page = ($this->editContract)();

    ($this->deleteRedesign)();

    $page->fillForm(['title' => 'New'])
        ->call('save')
        ->assertHasFormErrors(['deal_id']);

    expect($page->errors()->get('data.deal_id'))->toBe(['The selected deal is invalid.'])
        ->and($this->contract->fresh())
        ->title->toBe('Send the contract')
        ->deal_id->toBeNull();
});

it('does not let a member of another organization delete the deal', function () {
    $intruder = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($intruder);
    Filament::setTenant($intruder->personalOrganization());

    Livewire::test(EditDeal::class, ['record' => $this->redesign->id])->assertNotFound();

    expect(DB::table('deals')->where('id', $this->redesign->id)->exists())->toBeTrue()
        ->and(($this->storedTask)($this->contract)->deal_id)->toBe($this->redesign->id);
});

it('has a migration that refuses orphan ids without changing anything, then links the tasks', function () {
    $migration = require database_path('migrations/2026_12_24_004509_add_deal_foreign_key_to_tasks_table.php');
    $dealKeys = fn (): array => collect(Schema::getForeignKeys('tasks'))->where('columns', ['deal_id'])->pluck('on_delete')->all();

    Schema::table('tasks', function (Blueprint $table) {
        $table->dropForeign(['deal_id']);
        $table->dropIndex(['deal_id']);
    });
    ($this->deleteRedesign)();
    $before = DB::table('tasks')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

    expect(fn () => DB::transaction(fn () => $migration->up()))
        ->toThrow(fn (QueryException $exception) => expect($exception->getCode())->toBe('23503'))
        ->and(DB::table('tasks')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($before)
        ->and(($this->storedTask)($this->contract)->deal_id)->toBe($this->redesign->id)
        ->and($dealKeys())->toBe([])
        ->and(Schema::hasIndex('tasks', ['deal_id']))->toBeFalse();

    $this->artisan('tasks:clear-deleted-deals')->assertSuccessful();
    $migration->up();

    expect($dealKeys())->toBe(['set null'])
        ->and(Schema::hasIndex('tasks', 'tasks_deal_id_index'))->toBeTrue();

    Deal::findOrFail($this->migration->id)->delete();

    expect(($this->storedTask)($this->import)->deal_id)->toBeNull();
});
