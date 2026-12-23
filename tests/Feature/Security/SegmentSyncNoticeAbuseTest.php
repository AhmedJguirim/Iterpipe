<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ContactAttribute;
use App\Enums\ContactStatus;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Segments\SegmentResource;
use App\Jobs\SyncSegmentMembership;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Segment;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    [$this->olivia, $this->adam, $this->mia, $this->gina] = User::factory()->count(4)->create()->all();

    $this->acme = Organization::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'created_by' => $this->olivia->id]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $this->gina->id]);

    $this->acme->members()->attach($this->olivia, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->adam, ['role' => OrganizationRole::Admin->value]);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->globex->members()->attach($this->gina, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->adam, ['role' => OrganizationRole::Member->value]);

    Contact::factory()->for($this->acme)->create(['status' => ContactStatus::Lead]);

    $this->segment = Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'Leads', [
            SegmentConditionData::make(SegmentConditionType::Attribute, ContactAttribute::Status->value, SegmentOperator::Is, ['value' => ContactStatus::Lead->value]),
        ]),
    ])->create(['name' => 'Secret leads', 'is_syncing' => true, 'last_synced_at' => null]);

    $this->membership = fn (User $user) => DB::table('organization_user')
        ->where('organization_id', $this->acme->id)
        ->where('user_id', $user->id);

    $this->changed = false;

    $this->whileCounting = function (Closure $change): void {
        DB::listen(function (QueryExecuted $query) use ($change): void {
            $sql = strtolower($query->sql);

            if ($this->changed || ! str_contains($sql, 'count(*)') || ! str_contains($sql, 'contact_segment')) {
                return;
            }

            $this->changed = true;
            $change();
        });
    };

    $this->rowCounts = fn (): array => collect(['olivia', 'adam', 'mia', 'gina'])
        ->mapWithKeys(fn (string $name): array => [$name => DatabaseNotification::query()->where('notifiable_id', $this->{$name}->id)->count()])
        ->all();

    $this->expectSynced = function (): void {
        $segment = DB::table('segments')->where('id', $this->segment->id)->first();

        expect(DB::table('contact_segment')->where('segment_id', $this->segment->id)->count())->toBe(1)
            ->and((bool) $segment->is_syncing)->toBeFalse()
            ->and($segment->last_synced_at)->not->toBeNull();
    };
});

test('only a current member who asked for the sync is told', function (string $change, int $rows) {
    Exceptions::fake();

    match ($change) {
        'nothing changes' => null,
        'Adam becomes Viewer' => ($this->membership)($this->adam)->update(['role' => OrganizationRole::Viewer->value]),
        'Adam is detached' => $this->acme->members()->detach($this->adam),
    };

    SyncSegmentMembership::dispatchSync($this->segment->id, $this->adam->id);

    expect(($this->rowCounts)())->toBe(['olivia' => 0, 'adam' => $rows, 'mia' => 0, 'gina' => 0]);
    ($this->expectSynced)();
    Exceptions::assertNothingReported();
})->with([
    'nothing changes' => ['nothing changes', 1],
    'Adam becomes Viewer' => ['Adam becomes Viewer', 1],
    'Adam is detached from Acme' => ['Adam is detached', 0],
]);

test('the content is unchanged for a member', function () {
    SyncSegmentMembership::dispatchSync($this->segment->id, $this->adam->id);

    $data = DatabaseNotification::query()->where('notifiable_id', $this->adam->id)->sole()->data;

    expect($data['title'])->toBe('Segment setup complete')
        ->and($data['body'])->toBe("'Secret leads' now has 1 contact.")
        ->and($data['actions'][0]['label'])->toBe('View segment')
        ->and($data['actions'][0]['url'])->toBe(SegmentResource::getUrl('view', ['record' => $this->segment], panel: 'admin', tenant: $this->acme));
});

test('a user of another organization is never told', function () {
    Exceptions::fake();

    SyncSegmentMembership::dispatchSync($this->segment->id, $this->gina->id);

    expect(DatabaseNotification::query()->count())->toBe(0);
    ($this->expectSynced)();
    Exceptions::assertNothingReported();
});

test('a deleted account does not break the sync', function () {
    Exceptions::fake();
    $userId = User::query()->max('id') + 1000;

    SyncSegmentMembership::dispatchSync($this->segment->id, $userId);

    expect(DatabaseNotification::query()->count())->toBe(0);
    ($this->expectSynced)();
    Exceptions::assertNothingReported();
});

test('a change made while the contacts are counted is seen before telling', function (string $change) {
    Exceptions::fake();
    ($this->whileCounting)(fn () => match ($change) {
        'Adam is removed' => ($this->membership)($this->adam)->delete(),
        'Acme is deleted' => DB::table('organizations')->where('id', $this->acme->id)->update(['deleted_at' => now()]),
    });

    SyncSegmentMembership::dispatchSync($this->segment->id, $this->adam->id);

    expect($this->changed)->toBeTrue()
        ->and(DatabaseNotification::query()->count())->toBe(0);
    ($this->expectSynced)();
    Exceptions::assertNothingReported();
})->with(['Adam is removed', 'Acme is deleted']);

test('the row is written at once, not queued', function () {
    Queue::fake();

    app(TenantContext::class)->run($this->acme->id, fn () => (new SyncSegmentMembership($this->segment->id, $this->adam->id))->handle());

    expect(($this->rowCounts)()['adam'])->toBe(1);
    Queue::assertNothingPushed();
});

test('a failing notification does not fail the sync', function () {
    Exceptions::fake();
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('bell down'));

    SyncSegmentMembership::dispatchSync($this->segment->id, $this->adam->id);

    Exceptions::assertReported(RuntimeException::class);
    expect(DatabaseNotification::query()->count())->toBe(0);
    ($this->expectSynced)();
});

test('a failure of the sync itself is not swallowed', function () {
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'insert into segment_sync_matches')) {
            throw new RuntimeException('database down');
        }
    });

    expect(fn () => SyncSegmentMembership::dispatchSync($this->segment->id, $this->adam->id))
        ->toThrow(RuntimeException::class, 'database down')
        ->and(DatabaseNotification::query()->count())->toBe(0);
});
