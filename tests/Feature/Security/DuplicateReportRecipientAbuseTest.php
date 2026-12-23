<?php

use App\Actions\Organization\TransferOwnership;
use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    [$this->olivia, $this->adam, $this->mia, $this->gina] = User::factory()->count(4)->create()->all();

    $this->acme = Organization::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'created_by' => $this->olivia->id]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $this->gina->id]);

    $this->acme->members()->attach($this->adam, ['role' => OrganizationRole::Admin->value]);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->olivia, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->gina, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->olivia, ['role' => OrganizationRole::Member->value]);

    $salaryBand = CustomField::factory()->for($this->acme)->create(['name' => 'Salary band', 'type' => 'text', 'unique' => true]);

    foreach (range(1, 2) as $copy) {
        DB::table('contacts')->insert(storedRowOf(Contact::factory()->make([
            'organization_id' => $this->acme->id,
            'name' => 'Contact '.$copy,
            'phone' => null,
            'custom_field_values' => [$salaryBand->key => 'B2'],
        ])));
    }

    foreach (['Initech', 'initech'] as $name) {
        Company::factory()->create(['organization_id' => $this->acme->id, 'name' => $name]);
    }

    $this->membership = fn (User $user) => DB::table('organization_user')
        ->where('organization_id', $this->acme->id)
        ->where('user_id', $user->id);

    $this->transferToAdam = function (): void {
        expect(app(TransferOwnership::class)->handle($this->olivia, $this->acme, $this->adam->id))->toBeNull();
    };

    $this->changed = false;

    $this->whileCounting = function (Closure $change): void {
        DB::listen(function (QueryExecuted $query) use ($change): void {
            if ($this->changed || ! str_contains($query->sql, 'custom_field_values->>')) {
                return;
            }

            $this->changed = true;
            $change();
        });
    };

    $this->run = fn (): array => [Artisan::call('custom-fields:report-duplicates'), Artisan::output()];

    $this->rowCounts = fn (): array => collect(['olivia', 'adam', 'mia', 'gina'])
        ->mapWithKeys(fn (string $name): array => [$name => DatabaseNotification::query()->where('notifiable_id', $this->{$name}->id)->count()])
        ->filter()
        ->all();

    $this->titlesOf = fn (string $name): array => DatabaseNotification::query()
        ->where('notifiable_id', $this->{$name}->id)
        ->get()
        ->map(fn (DatabaseNotification $notification): string => $notification->data['title'])
        ->sort()
        ->values()
        ->all();
});

test('the recipient follows the Owner role', function (string $change, array $rows) {
    if ($change !== 'nothing changes') {
        ($this->transferToAdam)();
    }

    match ($change) {
        'ownership moves to Adam and Olivia leaves' => $this->acme->members()->detach($this->olivia->id),
        'ownership moves to Adam and created_by is null' => DB::table('organizations')->where('id', $this->acme->id)->update(['created_by' => null]),
        default => null,
    };

    [$code] = ($this->run)();

    expect($code)->toBe(0)
        ->and(($this->rowCounts)())->toBe($rows)
        ->and(($this->titlesOf)(array_key_first($rows)))->toBe(['Duplicate values in unique fields', 'Possible duplicate contacts and companies']);
})->with([
    'nothing changes' => ['nothing changes', ['olivia' => 2]],
    'ownership moves to Adam' => ['ownership moves to Adam', ['adam' => 2]],
    'ownership moves to Adam and Olivia leaves' => ['ownership moves to Adam and Olivia leaves', ['adam' => 2]],
    'ownership moves to Adam and created_by is null' => ['ownership moves to Adam and created_by is null', ['adam' => 2]],
]);

test('a founder who left gets nothing although created_by still names them', function () {
    ($this->transferToAdam)();
    $this->acme->members()->detach($this->olivia->id);

    ($this->run)();

    expect(Organization::query()->find($this->acme->id)->created_by)->toBe($this->olivia->id)
        ->and($this->globex->hasMember($this->olivia))->toBeTrue()
        ->and(($this->rowCounts)())->toBe(['adam' => 2]);
});

test('nobody is told when nobody has the Owner role, not even the creator or an admin', function () {
    ($this->membership)($this->olivia)->update(['role' => OrganizationRole::Admin->value]);

    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)
        ->and(DatabaseNotification::query()->count())->toBe(0)
        ->and($output)->toContain("Organization #{$this->acme->id} has no owner to tell.");
});

test('the recipient is read after the counts', function (string $change, array $rows) {
    ($this->whileCounting)(fn () => match ($change) {
        'Adam becomes owner and Olivia is removed' => [
            ($this->membership)($this->adam)->update(['role' => OrganizationRole::Owner->value]),
            ($this->membership)($this->olivia)->delete(),
        ],
        'Acme is deleted' => DB::table('organizations')->where('id', $this->acme->id)->update(['deleted_at' => now()]),
    });

    [$code, $output] = ($this->run)();

    expect($this->changed)->toBeTrue()
        ->and($code)->toBe(0)
        ->and(($this->rowCounts)())->toBe($rows)
        ->and(DatabaseNotification::query()->count())->toBe(array_sum($rows))
        ->and($output)->not->toContain('has no owner to tell.');
})->with([
    'ownership moves during the count' => ['Adam becomes owner and Olivia is removed', ['adam' => 2]],
    'organization deleted during the count' => ['Acme is deleted', []],
]);

test('the links use the slug the organization has when the report is sent', function () {
    ($this->whileCounting)(fn () => DB::table('organizations')->where('id', $this->acme->id)->update(['slug' => 'acme-renamed']));

    ($this->run)();

    $notification = DatabaseNotification::query()
        ->where('notifiable_id', $this->olivia->id)
        ->get()
        ->first(fn (DatabaseNotification $row): bool => $row->data['title'] === 'Possible duplicate contacts and companies');

    expect($this->changed)->toBeTrue()
        ->and($notification->data['actions'][0]['url'])->toContain('/admin/acme-renamed/companies');
});

test('the rows are written at once, not queued', function () {
    Queue::fake();

    ($this->run)();

    expect(($this->rowCounts)())->toBe(['olivia' => 2]);
    Queue::assertNothingPushed();
});

test('currentOwner answers from the database at each call', function () {
    expect($this->acme->currentOwner()?->id)->toBe($this->olivia->id);

    ($this->transferToAdam)();

    expect($this->acme->currentOwner()?->id)->toBe($this->adam->id);

    ($this->membership)($this->adam)->update(['role' => OrganizationRole::Admin->value]);

    expect($this->acme->currentOwner())->toBeNull()
        ->and($this->globex->currentOwner()?->id)->toBe($this->gina->id);
});
