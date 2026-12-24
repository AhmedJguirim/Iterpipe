<?php

use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BUG-130: the temporary command that empties the deal of the tasks whose deal is gone.
 */
beforeEach(function () {
    Schema::table('tasks', fn (Blueprint $table) => $table->dropForeign(['deal_id']));

    $organization = function (): array {
        $owner = User::factory()->withPersonalOrganization()->create();
        $organizationId = $owner->personalOrganization()->id;
        $contact = Contact::factory()->create(['organization_id' => $organizationId]);
        $deal = fn (): Deal => Deal::factory()->create(['organization_id' => $organizationId, 'contact_id' => $contact->id, 'created_by' => $owner->id]);
        $task = fn (?int $dealId): Task => Task::factory()->create(['organization_id' => $organizationId, 'contact_id' => $contact->id, 'deal_id' => $dealId, 'owner_id' => $owner->id, 'created_by' => $owner->id]);

        return [$deal, $task];
    };

    [$acmeDeal, $acmeTask] = $organization();
    [$globexDeal, $globexTask] = $organization();

    $gone = $acmeDeal();
    $globexGone = $globexDeal();

    $orphan = $acmeTask($gone->id);
    $trashedOrphan = $acmeTask($gone->id);
    $trashedOrphan->delete();
    $acmeTask($acmeDeal()->id);
    $acmeTask(null);
    $globexOrphan = $globexTask($globexGone->id);

    DB::table('deals')->whereIn('id', [$gone->id, $globexGone->id])->delete();
    DB::table('tasks')->update(['updated_at' => '2026-12-01 08:00:00']);

    $this->travelTo('2026-12-24 10:00:00');

    $this->orphanIds = [$orphan->id, $trashedOrphan->id, $globexOrphan->id];
    $this->rows = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
});

it('only counts the orphan tasks on a dry run', function () {
    $tasks = ($this->rows)('tasks');

    $this->artisan('tasks:clear-deleted-deals --dry-run')
        ->expectsOutput('3 tasks point to a deal that no longer exists and would lose it.')
        ->assertSuccessful();

    expect(($this->rows)('tasks'))->toBe($tasks);
});

it('empties only the deal of the orphan tasks of every organization', function () {
    $tasks = ($this->rows)('tasks');
    $deals = ($this->rows)('deals');

    $this->artisan('tasks:clear-deleted-deals')
        ->expectsOutput('Emptied the deal of 3 tasks.')
        ->assertSuccessful();

    $expected = array_map(
        fn (array $row): array => in_array($row['id'], $this->orphanIds, true) ? [...$row, 'deal_id' => null] : $row,
        $tasks,
    );

    expect($tasks)->toHaveCount(5)
        ->and(($this->rows)('tasks'))->toBe($expected)
        ->and(($this->rows)('deals'))->toBe($deals);
});

it('finds nothing on a second run', function () {
    $this->artisan('tasks:clear-deleted-deals')->assertSuccessful();

    $this->artisan('tasks:clear-deleted-deals')
        ->expectsOutput('Emptied the deal of 0 tasks.')
        ->assertSuccessful();
});
