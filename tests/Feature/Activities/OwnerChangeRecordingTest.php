<?php

use App\Enums\ImportMode;
use App\Enums\OrganizationRole;
use App\Filament\Pages\Tenancy\OrganizationMembers;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\ProcessContactImportJob;
use App\Jobs\ProcessDealImportJob;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\OrganizationUser;
use App\Models\OwnerChange;
use App\Models\Task;
use App\Models\User;
use App\Services\CompanyImportService;
use App\Services\ContactImportService;
use App\Services\Contacts\ContactEraser;
use App\Services\DealImportService;
use App\Services\Owners\OwnerChangeRecorder;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olga Owner', 'email' => 'olga@example.com']);
    $this->org = $this->olga->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member', 'email' => 'bob@example.com']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->org->refresh());

    $this->makeRecord = fn (string $kind, ?User $owner, string $name): Contact|Company|Deal => match ($kind) {
        'contact' => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => $name, 'owner_id' => $owner?->id]),
        'company' => Company::factory()->create(['organization_id' => $this->org->id, 'name' => $name, 'owner_id' => $owner?->id]),
        'deal' => Deal::factory()->inStage('Lead')->create(['organization_id' => $this->org->id, 'title' => $name, 'owner_id' => $owner?->id, 'created_by' => $this->olga->id]),
    };

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe', 'email' => 'jane@example.com', 'owner_id' => $this->olga->id]);
    $this->company = ($this->makeRecord)('company', $this->olga, 'Initech');
    $this->deal = ($this->makeRecord)('deal', $this->olga, 'Retainer');
    $this->records = ['contact' => $this->contact, 'company' => $this->company, 'deal' => $this->deal];

    $this->rows = fn (): array => DB::table('owner_changes')->orderBy('id')->get()
        ->map(fn (object $row): array => Arr::except((array) $row, 'id'))
        ->all();

    $this->expected = fn (string $kind, ?User $from, ?User $to, string $type, ?User $by, Contact|Company|Deal|null $record = null): array => [
        'organization_id' => $this->org->id,
        'contact_id' => $kind === 'contact' ? ($record ?? $this->contact)->id : null,
        'company_id' => $kind === 'company' ? ($record ?? $this->company)->id : null,
        'deal_id' => $kind === 'deal' ? ($record ?? $this->deal)->id : null,
        'type' => $type,
        'from_user_id' => $from?->id,
        'to_user_id' => $to?->id,
        'changed_by' => $by?->id,
        'changed_at' => now()->toDateTimeString(),
    ];

    $this->storedOwner = fn (Contact|Company|Deal $record): ?int => DB::table($record->getTable())->where('id', $record->id)->value('owner_id');

    $this->signOut = function (): void {
        Filament::setTenant(null, true);
        Auth::logout();
    };

    $this->import = fn (string $kind, array $cells, ?int $importerId = null): array => app(TenantContext::class)->run($this->org->id, fn (): array => match ($kind) {
        'contact' => (new ContactImportService($this->org->id, null, ImportMode::CreateAndUpdate, $importerId ?? $this->olga->id))
            ->processRow(['name' => 'Jane Doe', 'email' => 'jane@example.com', ...$cells], []),
        'company' => (new CompanyImportService($this->org->id, null, ImportMode::CreateAndUpdate, $importerId ?? $this->olga->id))
            ->processRow(['name' => 'Initech', ...$cells]),
        'deal' => (new DealImportService($this->org->id, $importerId ?? $this->olga->id, null, ImportMode::CreateAndUpdate))
            ->processRow(['id' => (string) $this->deal->id, ...$cells]),
    });

    $this->refuseType = fn (string $type): bool => DB::statement("ALTER TABLE owner_changes ADD CONSTRAINT owner_changes_test_refuses CHECK (type <> '{$type}')");
});

dataset('owned records', ['contact', 'company', 'deal']);

test('a creation records nothing', function (string $kind) {
    ($this->makeRecord)($kind, $this->bob, 'With an owner');
    ($this->makeRecord)($kind, null, 'Without an owner');

    expect(($this->rows)())->toBe([]);
})->with('owned records');

test('each kind of change is recorded once', function (string $kind, ?string $before, ?string $after, string $type) {
    $record = $this->records[$kind];
    DB::table($record->getTable())->where('id', $record->id)->update(['owner_id' => $before === null ? null : $this->{$before}->id]);
    $record->refresh();

    $record->update(['owner_id' => $after === null ? null : $this->{$after}->id]);

    expect(($this->rows)())->toBe([($this->expected)($kind, $before === null ? null : $this->{$before}, $after === null ? null : $this->{$after}, $type, $this->olga)]);
})->with('owned records')->with([
    'changed' => ['olga', 'bob', 'changed'],
    'assigned' => [null, 'bob', 'assigned'],
    'removed' => ['olga', null, 'removed'],
]);

test('nothing really changes', function (string $kind) {
    $record = $this->records[$kind];
    $attribute = $kind === 'deal' ? 'title' : 'name';

    $record->update(['owner_id' => (string) $this->olga->id]);
    $record->update([$attribute => 'Renamed']);
    $record->update(['owner_id' => (string) $this->olga->id, $attribute => 'Renamed again']);

    expect($record->fresh()->{$attribute})->toBe('Renamed again')
        ->and(($this->rows)())->toBe([]);
})->with('owned records');

test('two changes in a row on the same model object', function (string $kind) {
    $record = $this->records[$kind];

    $record->update(['owner_id' => $this->bob->id]);
    $record->update(['owner_id' => $this->olga->id]);
    $record->update([$kind === 'deal' ? 'title' : 'name' => 'Renamed']);

    expect(($this->rows)())->toBe([
        ($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga),
        ($this->expected)($kind, $this->bob, $this->olga, 'changed', $this->olga),
    ]);
})->with('owned records');

test('a save without model events is recorded', function (string $kind, string $how) {
    $record = $this->records[$kind];

    match ($how) {
        'updateQuietly' => $record->updateQuietly(['owner_id' => $this->bob->id]),
        'saveQuietly' => $record->forceFill(['owner_id' => $this->bob->id])->saveQuietly(),
        'withoutEvents' => $record::withoutEvents(fn (): bool => $record->update(['owner_id' => $this->bob->id])),
    };

    expect(($this->rows)())->toBe([($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga)]);
})->with('owned records')->with(['updateQuietly', 'saveQuietly', 'withoutEvents']);

test('the row takes the organization of the record, not the one of the context', function (string $kind) {
    $record = $this->records[$kind];
    $globex = User::factory()->onboardingCompleted()->withPersonalOrganization()->create()->personalOrganization();
    Filament::setTenant($globex);

    $record->updateQuietly(['owner_id' => $this->bob->id]);

    expect(($this->rows)())->toBe([($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga)]);
})->with('owned records');

test('the events and the state of the model stay as Eloquent leaves them', function (string $kind) {
    $record = $this->records[$kind];
    $events = [];
    $class = $record::class;

    foreach (['saving', 'updating', 'updated', 'saved'] as $event) {
        $class::{$event}(function () use (&$events, $event): void {
            $events[] = $event;
        });
    }

    $this->travelTo(CarbonImmutable::parse('2026-03-02 11:00:00', 'UTC'));

    expect($record->update(['owner_id' => $this->bob->id]))->toBeTrue()
        ->and($events)->toBe(['saving', 'updating', 'updated', 'saved'])
        ->and($record->wasChanged('owner_id'))->toBeTrue()
        ->and($record->isDirty())->toBeFalse()
        ->and($record->getOriginal('owner_id'))->toBe($this->bob->id)
        ->and($record->updated_at->toDateTimeString())->toBe('2026-03-02 11:00:00')
        ->and(($this->rows)())->toHaveCount(1);
})->with('owned records');

test('a cancelled update writes no row', function (string $kind) {
    $record = $this->records[$kind];
    $record::class::updating(fn (): bool => false);

    expect($record->update(['owner_id' => $this->bob->id]))->toBeFalse()
        ->and(($this->storedOwner)($record))->toBe($this->olga->id)
        ->and(($this->rows)())->toBe([]);
})->with('owned records');

test('a failed update writes no row', function (string $kind) {
    $record = $this->records[$kind];

    expect(fn () => $record->update(['owner_id' => 999999]))->toThrow(QueryException::class, $record->getTable())
        ->and(($this->storedOwner)($record))->toBe($this->olga->id)
        ->and(($this->rows)())->toBe([]);
})->with('owned records');

test('the update and its row succeed or fail together', function (string $kind) {
    $record = $this->records[$kind];
    ($this->refuseType)('changed');

    expect(fn () => $record->update(['owner_id' => $this->bob->id]))->toThrow(QueryException::class, 'owner_changes_test_refuses')
        ->and(($this->storedOwner)($record))->toBe($this->olga->id)
        ->and(($this->rows)())->toBe([]);
})->with('owned records');

test('a failed row leaves an outer transaction usable, without the change', function (string $kind) {
    $record = $this->records[$kind];
    ($this->refuseType)('changed');

    DB::transaction(function () use ($record, $kind): void {
        try {
            $record->update(['owner_id' => $this->bob->id]);
        } catch (QueryException) {
        }

        ($this->makeRecord)($kind, $this->bob, 'Written afterwards');
    });

    expect(($this->storedOwner)($record))->toBe($this->olga->id)
        ->and(($this->rows)())->toBe([])
        ->and(DB::table($record->getTable())->where('owner_id', $this->bob->id)->count())->toBe(1);
})->with('owned records');

test('a rolled back outer transaction takes the change and its row', function (string $kind) {
    $record = $this->records[$kind];

    DB::beginTransaction();
    $record->update(['owner_id' => $this->bob->id]);
    expect(($this->rows)())->toHaveCount(1);
    DB::rollBack();

    expect(($this->storedOwner)($record))->toBe($this->olga->id)
        ->and(($this->rows)())->toBe([]);
})->with('owned records');

test('only a save that changes the owner opens a transaction', function (string $kind) {
    $record = $this->records[$kind];
    $table = $record->getTable();
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$levels, $table): void {
        if (str_starts_with($query->sql, "update \"{$table}\"")) {
            $levels[] = DB::transactionLevel();
        }
    });
    $base = DB::transactionLevel();

    $record->update([$kind === 'deal' ? 'title' : 'name' => 'Renamed']);
    $record->update(['owner_id' => $this->bob->id]);

    expect($levels)->toBe([$base, $base + 1]);
})->with('owned records');

test('the edit page records a change once', function (string $kind) {
    $page = ['contact' => EditContact::class, 'company' => EditCompany::class, 'deal' => EditDeal::class][$kind];
    $record = $this->records[$kind];

    Livewire::test($page, ['record' => $record->getRouteKey()])
        ->fillForm(['owner_id' => $this->bob->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->rows)())->toBe([($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga)]);

    Livewire::test($page, ['record' => $record->getRouteKey()])->call('save')->assertHasNoFormErrors();

    expect(($this->rows)())->toHaveCount(1);
})->with('owned records');

test('the edit window of the pipeline board records a change', function () {
    Livewire::test(DealPipeline::class)
        ->call('mountAction', 'openDeal', [], ['recordKey' => (string) $this->deal->id])
        ->call('mountAction', 'editDeal', [], ['recordKey' => (string) $this->deal->id])
        ->fillForm(['owner_id' => $this->bob->id])
        ->call('callMountedAction')
        ->assertHasNoFormErrors();

    expect(($this->rows)())->toBe([($this->expected)('deal', $this->olga, $this->bob, 'changed', $this->olga)]);
});

test('the bulk assign records the records whose owner changes', function (string $kind) {
    $list = ['contact' => ListContacts::class, 'company' => ListCompanies::class, 'deal' => ListDeals::class][$kind];
    $first = $this->records[$kind];
    $his = ($this->makeRecord)($kind, $this->bob, 'Already his');
    $unowned = ($this->makeRecord)($kind, null, 'Nobody');

    Livewire::test($list)
        ->callTableBulkAction('assignOwner', [$first, $his, $unowned], ['owner_id' => $this->bob->id])
        ->assertHasNoTableBulkActionErrors();

    expect(collect(($this->rows)())->sortBy("{$kind}_id")->values()->all())->toBe([
        ($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga, $first),
        ($this->expected)($kind, null, $this->bob, 'assigned', $this->olga, $unowned),
    ]);
})->with('owned records');

test('an update import records the change by the importer', function (string $kind) {
    ($this->signOut)();

    expect(($this->import)($kind, ['owner' => 'bob@example.com'])['success'])->toBeTrue()
        ->and(($this->rows)())->toBe([($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga)]);
})->with('owned records');

test('an update import records nothing when the owner stays', function (string $kind, string $cell) {
    ($this->signOut)();

    expect(($this->import)($kind, ['owner' => $cell])['success'])->toBeTrue()
        ->and(($this->storedOwner)($this->records[$kind]))->toBe($this->olga->id)
        ->and(($this->rows)())->toBe([]);
})->with('owned records')->with(['blank' => [''], 'the current owner' => ['olga@example.com']]);

test('a dash in an update import records the removal', function (string $kind) {
    ($this->signOut)();

    expect(($this->import)($kind, ['owner' => '-'])['success'])->toBeTrue()
        ->and(($this->rows)())->toBe([($this->expected)($kind, $this->olga, null, 'removed', $this->olga)]);
})->with('owned records');

test('a row that creates a record records nothing', function (string $kind) {
    ($this->signOut)();
    $table = $this->records[$kind]->getTable();
    $before = DB::table($table)->count();

    $result = ($this->import)($kind, match ($kind) {
        'contact' => ['name' => 'New Person', 'email' => 'new@example.com', 'owner' => 'bob@example.com'],
        'company' => ['name' => 'New Company', 'owner' => 'bob@example.com'],
        'deal' => ['id' => '', 'title' => 'New deal', 'owner' => 'bob@example.com'],
    });

    expect($result['error'])->toBeNull()
        ->and(DB::table($table)->count())->toBe($before + 1)
        ->and(($this->rows)())->toBe([]);
})->with('owned records');

test('an importer whose account is gone leaves no author, and the row is imported', function (string $kind) {
    $ira = User::factory()->onboardingCompleted()->create(['name' => 'Ira Importer']);
    $this->org->members()->attach($ira, ['role' => OrganizationRole::Admin->value]);
    $iraId = $ira->id;
    $ira->delete();
    ($this->signOut)();

    expect(($this->import)($kind, ['owner' => 'bob@example.com'], $iraId)['success'])->toBeTrue()
        ->and(($this->storedOwner)($this->records[$kind]))->toBe($this->bob->id)
        ->and(($this->rows)())->toBe([($this->expected)($kind, $this->olga, $this->bob, 'changed', null)]);
})->with('owned records');

test('the importer is forgotten after the row', function (string $kind) {
    ($this->signOut)();
    ($this->import)($kind, ['owner' => 'bob@example.com']);

    $this->actingAs($this->bob);
    $record = $this->records[$kind];
    $record->newQueryWithoutScopes()->findOrFail($record->id)->update(['owner_id' => $this->olga->id]);

    expect(array_column(($this->rows)(), 'changed_by'))->toBe([$this->olga->id, $this->bob->id]);
})->with('owned records');

test('the importer is forgotten also when the row throws', function (string $kind) {
    ($this->signOut)();
    ($this->refuseType)('changed');

    expect(fn () => ($this->import)($kind, ['owner' => 'bob@example.com']))->toThrow(QueryException::class, 'owner_changes_test_refuses')
        ->and(($this->storedOwner)($this->records[$kind]))->toBe($this->olga->id);

    DB::statement('ALTER TABLE owner_changes DROP CONSTRAINT owner_changes_test_refuses');
    $this->actingAs($this->bob);
    $record = $this->records[$kind];
    $record->newQueryWithoutScopes()->findOrFail($record->id)->update(['owner_id' => $this->bob->id]);

    expect(array_column(($this->rows)(), 'changed_by'))->toBe([$this->bob->id]);
})->with('owned records');

test('a queued update import names the user who queued it', function (string $kind) {
    Storage::fake('local');
    $ada = User::factory()->onboardingCompleted()->create(['name' => 'Ada Admin']);
    $this->org->members()->attach($ada, ['role' => OrganizationRole::Admin->value]);
    [$job, $header, $line] = match ($kind) {
        'contact' => [ProcessContactImportJob::class, 'name,email,owner', 'Jane Doe,jane@example.com,bob@example.com'],
        'company' => [ProcessCompanyImportJob::class, 'name,owner', 'Initech,bob@example.com'],
        'deal' => [ProcessDealImportJob::class, 'id,owner', "{$this->deal->id},bob@example.com"],
    };
    Storage::disk('local')->put('imports/owners.csv', "{$header}\n{$line}\n");
    ($this->signOut)();

    $job::dispatchSync('imports/owners.csv', $this->org->id, $ada->id, ImportMode::UpdateOnly);

    expect(($this->rows)())->toBe([($this->expected)($kind, $this->olga, $this->bob, 'changed', $ada)]);
})->with('owned records');

test('the recorder is not kept from one job to the next', function () {
    $first = app(OwnerChangeRecorder::class);

    expect(app(OwnerChangeRecorder::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(OwnerChangeRecorder::class))->not->toBe($first);
});

test('a merge records the survivor when it takes the other owner', function (string $kind, string $kept) {
    $ada = User::factory()->onboardingCompleted()->create(['name' => 'Ada Admin']);
    $this->org->members()->attach($ada, ['role' => OrganizationRole::Admin->value]);
    $survivor = $this->records[$kind];
    $loser = ($this->makeRecord)($kind, $this->olga, 'Jim');
    $loser->update(['owner_id' => $this->bob->id]);
    $older = ($this->expected)($kind, $this->olga, $this->bob, 'changed', $this->olga, $loser);
    $this->actingAs($ada);
    $list = $kind === 'contact' ? ListContacts::class : ListCompanies::class;
    $side = $kept === 'the loser' ? $loser : $survivor;

    Livewire::test($list)
        ->callTableBulkAction('merge', [$survivor, $loser], ['survivor' => (string) $survivor->id, 'values' => ['owner_id' => (string) $side->id]])
        ->assertHasNoTableBulkActionErrors();

    expect(DB::table($survivor->getTable())->where('id', $loser->id)->value('merged_into_id'))->toBe($survivor->id)
        ->and(($this->rows)())->toBe($kept === 'the loser'
            ? [$older, ($this->expected)($kind, $this->olga, $this->bob, 'changed', $ada, $survivor)]
            : [$older]);
})->with(['contact', 'company'])->with(['the loser', 'the survivor']);

test('what changes no owner writes no row', function () {
    $this->contact->update(['owner_id' => $this->bob->id]);
    $this->company->update(['owner_id' => $this->bob->id]);
    $this->deal->update(['owner_id' => $this->bob->id]);
    DB::table('owner_changes')->delete();
    $member = OrganizationUser::query()->where('organization_id', $this->org->id)->where('user_id', $this->bob->id)->sole();

    $ada = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($ada, ['role' => OrganizationRole::Admin->value]);

    Livewire::test(OrganizationMembers::class)->callTableAction('removeMember', $member->getKey());
    Livewire::test(OrganizationMembers::class)->callTableAction('transferOwnership', null, ['new_owner_id' => $ada->id]);

    expect($this->org->members()->whereKey($this->bob->id)->exists())->toBeFalse()
        ->and(DB::table('organization_user')->where('organization_id', $this->org->id)->where('user_id', $ada->id)->value('role'))->toBe(OrganizationRole::Owner->value);
    $this->olga->forgetRoles();

    $this->contact->delete();
    $this->contact->restore();
    $this->company->delete();
    $this->company->restore();

    expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->contact->id), $this->olga))->toBeTrue()
        ->and(($this->rows)())->toBe([]);

    $this->bob->delete();

    expect(($this->storedOwner)($this->contact))->toBeNull()
        ->and(($this->storedOwner)($this->company))->toBeNull()
        ->and(($this->storedOwner)($this->deal))->toBeNull()
        ->and(($this->rows)())->toBe([]);
});

test('a reassigned task records nothing', function () {
    $task = Task::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'owner_id' => $this->olga->id, 'created_by' => $this->olga->id]);

    Livewire::test(ListTasks::class)
        ->callTableBulkAction('assignTasks', [$task], ['owner_id' => $this->bob->id])
        ->assertHasNoTableBulkActionErrors();

    expect($task->fresh()->owner_id)->toBe($this->bob->id)
        ->and(($this->rows)())->toBe([]);
});

test('erasing or deleting a record keeps its rows, and deleting a deal removes its own only', function () {
    $this->contact->update(['owner_id' => $this->bob->id]);
    $this->deal->updateQuietly(['contact_id' => $this->contact->id]);
    $this->deal->update(['owner_id' => $this->bob->id]);
    $this->company->update(['owner_id' => $this->bob->id]);

    expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->contact->id), $this->olga))->toBeTrue();
    $this->company->delete();

    expect(($this->rows)())->toHaveCount(3);

    $this->deal->delete();

    expect(($this->rows)())->toBe([
        ($this->expected)('contact', $this->olga, $this->bob, 'changed', $this->olga),
        ($this->expected)('company', $this->olga, $this->bob, 'changed', $this->olga),
    ]);
});

test('the purge of an organization removes its rows and keeps those of another one', function () {
    $this->contact->update(['owner_id' => $this->bob->id]);
    $gary = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $theirs = OwnerChange::factory()->create(['contact_id' => Contact::factory()->create(['organization_id' => $gary->personalOrganization()->id])->id]);
    $this->org->delete();
    $this->travelTo(CarbonImmutable::parse('2026-04-05 10:00:00', 'UTC'));

    $this->artisan('organizations:purge')->expectsOutputToContain('Purged 1 organization.')->assertSuccessful();

    expect(DB::table('owner_changes')->pluck('id')->all())->toBe([$theirs->id]);
});

test('deleting a user keeps the row and empties their three columns', function () {
    $sam = User::factory()->onboardingCompleted()->create(['name' => 'Sam Gone']);
    OwnerChange::factory()->forDeal($this->deal)->create(['type' => 'changed', 'from_user_id' => $sam->id, 'to_user_id' => $sam->id, 'changed_by' => $sam->id]);

    $sam->delete();

    expect(($this->rows)())->toBe([($this->expected)('deal', null, null, 'changed', null)]);
});

test('the database refuses a row without a record and a row with two', function (array $columns) {
    $row = [
        'organization_id' => $this->org->id,
        'type' => 'changed',
        'changed_at' => now(),
        ...array_map(fn (string $kind): int => $this->records[$kind]->id, $columns),
    ];

    expect(fn () => DB::table('owner_changes')->insert($row))->toThrow(QueryException::class, 'owner_changes_one_record_check');
})->with([
    'no record' => [[]],
    'contact and company' => [['contact_id' => 'contact', 'company_id' => 'company']],
    'contact and deal' => [['contact_id' => 'contact', 'deal_id' => 'deal']],
    'company and deal' => [['company_id' => 'company', 'deal_id' => 'deal']],
]);
