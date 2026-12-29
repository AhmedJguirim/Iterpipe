<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use App\Services\Activities\ActivityChanges;
use App\Services\Contacts\ContactEraser;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

beforeEach(function () {
    config(['app.debug' => true]);

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();

    $userWith = function (string $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role]);

        return $user;
    };

    $this->max = $userWith('member');
    $this->mia = $userWith('member');
    $this->vera = $userWith('viewer');
    $this->ada = $userWith('admin');

    $this->actingAs($this->max);
    Filament::setTenant($this->org->refresh());

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);
    $this->deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->owner->id,
        'title' => 'Retainer',
    ]);

    $this->linked = fn (array $attributes = []): Activity => Activity::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'deal_id' => $this->deal->id,
        'company_id' => $this->company->id,
        'user_id' => $this->max->id,
        'type' => ActivityType::Call,
        'occurred_at' => '2026-12-10 09:30:15',
        'duration_minutes' => 20,
        'subject' => 'Kickoff',
        'notes' => 'Went well',
        'outcome' => ActivityOutcome::Positive,
        'call_result' => CallResult::Connected,
        ...$attributes,
    ]);

    $this->activity = ($this->linked)();

    $this->feed = fn (): Testable => Livewire::test(ContactActivityFeed::class, ['record' => $this->contact]);

    $this->mount = fn (string $action, mixed $arguments = null, array $context = []): Testable => ($this->feed)()
        ->call('mountAction', $action, $arguments ?? ['activity' => $this->activity->id], $context);

    $this->row = fn (?Activity $activity = null): array => (array) DB::table('contact_activities')->find(($activity ?? $this->activity)->id);

    $this->titles = fn (): array => sentFilamentNotifications()->map->getTitle()->all();

    $this->refused = 'This activity can no longer be changed';

    $this->signIn = function (User $user): void {
        $this->actingAs($user);
    };

    $this->refusedBody = 'It was changed or deleted after you opened this window, or your access changed. Reload the page to see the current version.';

    $this->dealNote = fn (): Activity => ($this->linked)([
        'contact_id' => null,
        'company_id' => null,
        'type' => ActivityType::Note,
        'duration_minutes' => null,
        'subject' => 'old text',
        'notes' => 'old notes',
        'outcome' => null,
        'call_result' => null,
    ]);

    $this->dealWindow = fn (Activity $note): Testable => Livewire::test(DealActivityFeed::class, ['record' => $this->deal])
        ->call('mountAction', 'editActivity', ['activity' => $note->id])
        ->assertActionMounted('editActivity');

    $this->erase = function (): void {
        expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->contact->id), $this->owner))->toBeTrue();
    };
});

it('gives no buttons and refuses a forged window to someone who may not change it', function (string $who, string $action) {
    $user = $who === 'mia' ? $this->mia : $this->vera;

    if ($who === 'vera the author') {
        $this->activity->update(['user_id' => $this->vera->id]);
    }

    ($this->signIn)($user);
    $before = ($this->row)();

    ($this->feed)()
        ->assertSee('Kickoff')
        ->assertDontSeeHtml("mountAction('editActivity'")
        ->assertDontSeeHtml("mountAction('deleteActivity'");

    ($this->mount)($action)->assertOk()->assertActionNotMounted()->call('callMountedAction')->assertOk();

    expect(($this->titles)())->toContain($this->refused)
        ->and(($this->row)())->toBe($before);
})->with(['mia', 'vera', 'vera the author'])->with(['editActivity', 'deleteActivity']);

it('locks a stored email for everyone', function (string $who, string $action) {
    $this->activity->update(['type' => ActivityType::Email]);
    $user = $this->{$who};

    ($this->signIn)($user);
    $before = ($this->row)();

    ($this->mount)($action)->assertOk()->assertActionNotMounted()->call('callMountedAction')->assertOk();

    expect(($this->titles)())->toContain($this->refused)
        ->and(($this->row)())->toBe($before)
        ->and(Gate::forUser($user)->allows('update', $this->activity))->toBeFalse()
        ->and(Gate::forUser($user)->allows('delete', $this->activity))->toBeFalse();

    $this->activity->type = ActivityType::Note;

    expect(Gate::forUser($user)->allows('update', $this->activity))->toBeFalse()
        ->and(Gate::forUser($user)->allows('delete', $this->activity))->toBeFalse()
        ->and(app(ActivityChanges::class)->update($this->activity->fresh(), ['type' => ActivityType::Note, 'occurred_at' => now(), 'subject' => 'Over'], $user))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($this->activity->fresh(), $user))->toBeFalse()
        ->and(($this->row)())->toBe($before);
})->with(['max', 'ada', 'owner'])->with(['editActivity', 'deleteActivity']);

it('refuses to turn an activity into an email', function () {
    $before = ($this->row)();

    $window = ($this->mount)('editActivity')
        ->set('mountedActions.0.data.type', ActivityType::Email->value)
        ->call('callMountedAction')
        ->assertOk();

    expect($window->errors()->get('mountedActions.0.data.type'))->toContain('The selected type is invalid.')
        ->and(($this->row)())->toBe($before);

    foreach ([ActivityType::Email, ActivityType::Email->value] as $type) {
        expect(app(ActivityChanges::class)->update($this->activity, ['type' => $type, 'occurred_at' => now()], $this->max))->toBeFalse();
    }

    expect(($this->row)())->toBe($before);
});

it('changes nothing when the activity became an email while the window was open', function (string $action) {
    $window = ($this->mount)($action)->assertActionMounted($action);

    DB::table('contact_activities')->where('id', $this->activity->id)->update(['type' => 'email']);
    $before = ($this->row)();

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect(($this->row)())->toBe($before);
})->with(['editActivity', 'deleteActivity']);

it('leaves an activity without an author to admins and the owner', function () {
    $this->activity->update(['user_id' => null]);

    foreach (['update', 'delete'] as $ability) {
        expect(Gate::forUser($this->max)->allows($ability, $this->activity))->toBeFalse()
            ->and(Gate::forUser($this->ada)->allows($ability, $this->activity))->toBeTrue()
            ->and(Gate::forUser($this->owner)->allows($ability, $this->activity))->toBeTrue();
    }
});

it('gives nothing to an author who left the organization', function () {
    $this->org->members()->detach($this->max);
    $this->max->forgetRoles();

    expect(Gate::forUser($this->max)->allows('update', $this->activity))->toBeFalse()
        ->and(Gate::forUser($this->max)->allows('delete', $this->activity))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($this->activity, $this->max))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($this->activity, $this->ada))->toBeTrue();
});

it('gives nothing to a member of another organization', function () {
    $outsider = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $before = ($this->row)();

    expect(Gate::forUser($outsider)->allows('update', $this->activity))->toBeFalse()
        ->and(app(ActivityChanges::class)->update($this->activity, ['type' => ActivityType::Note, 'occurred_at' => now()], $outsider))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($this->activity, $outsider))->toBeFalse()
        ->and(($this->row)())->toBe($before);
});

it('refuses a forged id', function (string $action, Closure $arguments) {
    $foreignOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $foreign = Activity::factory()->create(['organization_id' => $foreignOwner->personalOrganization()->id, 'user_id' => $this->max->id, 'type' => ActivityType::Note]);
    $elsewhere = ($this->linked)([
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'deal_id' => null,
        'company_id' => null,
    ]);
    $count = DB::table('contact_activities')->count();
    $before = [($this->row)(), ($this->row)($foreign), ($this->row)($elsewhere)];

    ($this->mount)($action, $arguments($this->activity, $foreign, $elsewhere))
        ->assertOk()
        ->assertActionNotMounted()
        ->call('callMountedAction')
        ->assertOk();

    expect(($this->titles)())->toContain($this->refused)
        ->and(DB::table('contact_activities')->count())->toBe($count)
        ->and([($this->row)(), ($this->row)($foreign), ($this->row)($elsewhere)])->toBe($before);
})->with(['editActivity', 'deleteActivity'])->with([
    'no argument' => [fn (): array => []],
    'array' => [fn (): array => ['activity' => ['x']]],
    'word' => [fn (): array => ['activity' => 'abc']],
    'negative' => [fn (): array => ['activity' => -1]],
    'overflow' => [fn (): array => ['activity' => '99999999999999999999']],
    'unknown' => [fn (): array => ['activity' => 999999999]],
    'padded' => [fn (Activity $own): array => ['activity' => " {$own->id}"]],
    'another organization' => [fn (Activity $own, Activity $foreign): array => ['activity' => $foreign->id]],
    'another contact' => [fn (Activity $own, Activity $foreign, Activity $elsewhere): array => ['activity' => $elsewhere->id]],
]);

it('refuses an activity the deal or company feed does not list', function (string $widget, string $action) {
    $unlinked = ($this->linked)(['deal_id' => null, 'company_id' => null, 'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id]);
    $record = $widget === DealActivityFeed::class ? $this->deal : $this->company;
    $before = ($this->row)($unlinked);

    Livewire::test($widget, ['record' => $record])
        ->call('mountAction', $action, ['activity' => $unlinked->id])
        ->assertOk()
        ->assertActionNotMounted();

    expect(($this->titles)())->toContain($this->refused)
        ->and(($this->row)($unlinked))->toBe($before);
})->with(['deal feed' => [DealActivityFeed::class], 'company feed' => [CompanyActivityFeed::class]])->with(['editActivity', 'deleteActivity']);

it('survives a forged action context', function (string $action, array $context) {
    ($this->signIn)($this->mia);
    $before = ($this->row)();

    ($this->mount)($action, null, $context)->assertOk()->call('callMountedAction')->assertOk();

    expect(($this->row)())->toBe($before);
})->with(['editActivity', 'deleteActivity'])->with([
    'table' => [['table' => true]],
    'bulk' => [['table' => true, 'bulk' => true]],
    'record key' => [['recordKey' => '1']],
    'schema component' => [['schemaComponent' => 'content.nothing']],
]);

it('checks the activity again when the open window is pointed at another one', function (string $action) {
    $theirs = ($this->linked)(['user_id' => $this->mia->id]);
    $window = ($this->mount)($action)->assertActionMounted($action);
    $before = [($this->row)(), ($this->row)($theirs)];

    $window->set('mountedActions.0.arguments.activity', $theirs->id)
        ->call('callMountedAction')
        ->assertOk();

    expect([($this->row)(), ($this->row)($theirs)])->toBe($before);
})->with(['editActivity', 'deleteActivity']);

it('writes only the editable columns', function () {
    ($this->mount)('editActivity')
        ->set('mountedActions.0.data.user_id', $this->mia->id)
        ->set('mountedActions.0.data.contact_id', Contact::factory()->create(['organization_id' => $this->org->id])->id)
        ->set('mountedActions.0.data.deal_id', null)
        ->set('mountedActions.0.data.company_id', null)
        ->set('mountedActions.0.data.subject', 'Edited')
        ->call('callMountedAction')
        ->assertOk();

    $links = [$this->max->id, $this->contact->id, $this->deal->id, $this->company->id, $this->org->id];
    $read = fn (): array => array_values($this->activity->fresh()->only(['user_id', 'contact_id', 'deal_id', 'company_id', 'organization_id']));

    expect($this->activity->fresh()->subject)->toBe('Edited')
        ->and($read())->toBe($links);

    $saved = app(ActivityChanges::class)->update($this->activity, [
        'type' => ActivityType::Note,
        'occurred_at' => now(),
        'subject' => 'Direct',
        'user_id' => $this->mia->id,
        'contact_id' => null,
        'deal_id' => null,
        'company_id' => null,
        'organization_id' => 999999,
    ], $this->max);

    expect($saved)->toBeTrue()
        ->and($this->activity->fresh()->subject)->toBe('Direct')
        ->and($read())->toBe($links);
});

it('refuses forged and oversized values without writing', function (string $field, mixed $value) {
    $before = ($this->row)();

    $window = ($this->mount)('editActivity')
        ->set("mountedActions.0.data.{$field}", $value)
        ->call('callMountedAction')
        ->assertOk();

    expect($window->errors()->keys())->toContain("mountedActions.0.data.{$field}")
        ->and(($this->row)())->toBe($before);
})->with([
    'unknown type' => ['type', 'hacked'],
    'array type' => ['type', ['call']],
    'no type' => ['type', null],
    'junk date' => ['occurred_at', 'yesterday-ish'],
    'array date' => ['occurred_at', ['x']],
    'subject of 256' => ['subject', str_repeat('a', 256)],
    'array subject' => ['subject', ['x']],
    'duration 1441' => ['duration_minutes', 1441],
    'duration word' => ['duration_minutes', 'abc'],
    'unknown outcome' => ['outcome', 'hacked'],
    'unknown call result' => ['call_result', 'hacked'],
]);

it('refuses a value the activity cannot store, with its message', function (string $timezone, string $field, string $value, string $message) {
    $this->org->update(['timezone' => $timezone]);
    Filament::setTenant($this->org->refresh());
    $before = ($this->row)();

    $window = ($this->mount)('editActivity')
        ->set("mountedActions.0.data.{$field}", $value)
        ->call('callMountedAction')
        ->assertOk();

    expect($window->errors()->get("mountedActions.0.data.{$field}"))->toBe([$message])
        ->and(($this->row)())->toBe($before);
})->with([
    'decimal duration' => ['UTC', 'duration_minutes', '1.5', 'The duration (minutes) field must be an integer.'],
    'duration with a zero decimal' => ['UTC', 'duration_minutes', '1.0', 'The duration (minutes) field must be an integer.'],
    'duration in exponent form' => ['UTC', 'duration_minutes', '1e2', 'The duration (minutes) field must be an integer.'],
    'duration 0' => ['UTC', 'duration_minutes', '0', 'The duration (minutes) field must be at least 1.'],
    'negative duration' => ['UTC', 'duration_minutes', '-5', 'The duration (minutes) field must be at least 1.'],
    'duration 32768' => ['UTC', 'duration_minutes', '32768', 'The duration (minutes) field must not be greater than 1440.'],
    'year 9999 behind UTC' => ['America/New_York', 'occurred_at', '9999-12-31 23:59:00', 'Choose an earlier date.'],
    'year 1 ahead of UTC' => ['Asia/Tokyo', 'occurred_at', '0001-01-01 00:00:00', 'Choose a later date.'],
    'first day too late' => ['UTC', 'occurred_at', '2101-01-01 00:00:00', 'Choose an earlier date.'],
    'last second too early' => ['UTC', 'occurred_at', '1899-12-31 23:59:59', 'Choose a later date.'],
]);

it('saves the first and last allowed moments of the organization timezone', function (string $local, string $utc) {
    $this->org->update(['timezone' => 'America/New_York']);
    Filament::setTenant($this->org->refresh());

    ($this->mount)('editActivity')
        ->set('mountedActions.0.data.occurred_at', $local)
        ->call('callMountedAction')
        ->assertOk()
        ->assertHasNoErrors();

    expect(($this->row)()['occurred_at'])->toBe($utc);
})->with([
    'first' => ['1900-01-01 00:00:00', '1900-01-01 05:00:00'],
    'last' => ['2100-12-31 23:59:59', '2101-01-01 04:59:59'],
]);

it('saves a subject of 255 characters and a duration of 1440', function () {
    ($this->mount)('editActivity')
        ->set('mountedActions.0.data.subject', str_repeat('a', 255))
        ->set('mountedActions.0.data.duration_minutes', 1440)
        ->call('callMountedAction')
        ->assertOk();

    expect($this->activity->fresh()->subject)->toBe(str_repeat('a', 255))
        ->and($this->activity->fresh()->duration_minutes)->toBe(1440);
});

it('writes nothing and says nothing when the member is demoted while the window is open', function (string $action) {
    $window = ($this->mount)($action)->assertActionMounted($action);
    $before = ($this->row)();

    $this->org->members()->updateExistingPivot($this->max->id, ['role' => 'viewer']);
    $this->max->forgetRoles();

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect(($this->titles)())->toBe([])
        ->and(($this->row)())->toBe($before);
})->with(['editActivity', 'deleteActivity']);

it('writes no text back on a contact erased while an admin edits', function () {
    ($this->signIn)($this->owner);

    $window = ($this->mount)('editActivity')->set('mountedActions.0.data.notes', 'back');

    expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->contact->id), $this->owner))->toBeTrue();

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect($this->activity->fresh()->notes)->toBeNull()
        ->and(app(ActivityChanges::class)->update($this->activity, ['type' => ActivityType::Call, 'occurred_at' => now(), 'notes' => 'back'], $this->owner))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($this->activity, $this->owner))->toBeFalse()
        ->and($this->activity->fresh()->notes)->toBeNull();
});

it('locks the activity of a merged contact', function () {
    $survivor = Contact::factory()->create(['organization_id' => $this->org->id]);
    DB::table('contacts')->where('id', $this->contact->id)->update(['merged_into_id' => $survivor->id]);

    expect(Gate::forUser($this->owner)->allows('update', $this->activity))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('delete', $this->activity))->toBeFalse();
});

it('stays closed when the contact cannot be read from the current organization', function () {
    $elsewhere = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $other = $elsewhere->personalOrganization();
    $other->members()->attach($this->owner, ['role' => 'admin']);

    ($this->signIn)($this->owner);
    Filament::setTenant($other);

    expect(Gate::forUser($this->owner)->allows('update', $this->activity->withoutRelations()))->toBeFalse()
        ->and(Gate::forUser($this->owner)->allows('delete', $this->activity->withoutRelations()))->toBeFalse();
});

it('lets an activity without a contact be changed', function () {
    $this->activity->update(['contact_id' => null]);

    expect(Gate::forUser($this->max)->allows('update', $this->activity->fresh()))->toBeTrue()
        ->and(app(ActivityChanges::class)->delete($this->activity->fresh(), $this->max))->toBeTrue();
});

it('reads the role again under the lock', function (string $method) {
    expect(Gate::forUser($this->max)->allows('update', $this->activity))->toBeTrue();

    $this->org->members()->updateExistingPivot($this->max->id, ['role' => 'viewer']);
    $before = ($this->row)();

    $arguments = $method === 'update'
        ? [$this->activity, ['type' => ActivityType::Note, 'occurred_at' => now()], $this->max]
        : [$this->activity, $this->max];

    expect(app(ActivityChanges::class)->{$method}(...$arguments))->toBeFalse()
        ->and(($this->row)())->toBe($before);
})->with(['update', 'delete']);

it('refuses when the author changes between opening and the lock', function (string $action) {
    $window = ($this->mount)($action)->assertActionMounted($action);
    $changed = false;

    DB::listen(function (QueryExecuted $query) use (&$changed): void {
        if (! $changed && str_contains($query->sql, 'for update') && str_contains($query->sql, 'from "contacts"')) {
            $changed = true;
            DB::table('contact_activities')->where('id', $this->activity->id)->update(['user_id' => $this->mia->id]);
        }
    });

    $window->call('callMountedAction')->assertOk();

    expect($changed)->toBeTrue()
        ->and(($this->titles)())->toBe([$this->refused])
        ->and(($this->row)()['subject'])->toBe('Kickoff')
        ->and(($this->row)()['user_id'])->toBe($this->mia->id);
})->with(['editActivity', 'deleteActivity']);

it('refuses when the activity moved to another contact or is already gone', function () {
    $stale = $this->activity->fresh();
    $other = Contact::factory()->create(['organization_id' => $this->org->id]);
    DB::table('contact_activities')->where('id', $stale->id)->update(['contact_id' => $other->id]);
    $before = ($this->row)();
    $log = fakeSecurityLog();

    expect(app(ActivityChanges::class)->update($stale, ['type' => ActivityType::Note, 'occurred_at' => now()], $this->ada))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($stale, $this->ada))->toBeFalse()
        ->and(($this->row)())->toBe($before);

    DB::table('contact_activities')->where('id', $stale->id)->delete();

    expect(app(ActivityChanges::class)->update($stale, ['type' => ActivityType::Note, 'occurred_at' => now()], $this->ada))->toBeFalse()
        ->and(app(ActivityChanges::class)->delete($stale, $this->ada))->toBeFalse()
        ->and(securityLogEntries($log))->toBe([]);
});

it('locks the contact before the activity', function (string $method) {
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'for update')) {
            $queries[] = [$query->sql, $query->bindings];
        }
    });

    $arguments = $method === 'update'
        ? [$this->activity, ['type' => ActivityType::Note, 'occurred_at' => now()], $this->max]
        : [$this->activity, $this->max];

    expect(app(ActivityChanges::class)->{$method}(...$arguments))->toBeTrue()
        ->and($queries)->toHaveCount(2)
        ->and($queries[0][0])->toContain('from "contacts"')
        ->and($queries[0][1])->toContain($this->contact->id)
        ->and($queries[1][0])->toContain('from "contact_activities"')
        ->and($queries[1][1])->toContain($this->activity->id);
})->with(['update', 'delete']);

it('shows hostile names as text in the edit window and on the feed', function (string $payload) {
    $this->contact->update(['name' => $payload]);
    $this->deal->update(['title' => $payload]);
    $this->company->update(['name' => $payload]);
    $this->activity->update(['subject' => $payload]);

    $window = Livewire::test(DealActivityFeed::class, ['record' => $this->deal]);

    SecurityPayloads::assertHtmlIsInert($window->html(), $payload);

    $window->mountAction('editActivity', ['activity' => $this->activity->id]);

    SecurityPayloads::assertHtmlIsInert($window->getMountedActionModalHtml(), $payload);
})->with(SecurityPayloads::xss());

it('writes no erased text back on a deal activity without a contact', function (?string $typed) {
    $note = ($this->dealNote)();
    $window = ($this->dealWindow)($note);

    ($this->erase)();
    sentFilamentNotifications();

    if ($typed !== null) {
        $window->set('mountedActions.0.data.subject', $typed);
    }

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    $sent = sentFilamentNotifications();

    expect(($this->row)($note)['subject'])->toBeNull()
        ->and(($this->row)($note)['notes'])->toBeNull()
        ->and($sent->map->getTitle()->all())->toBe([$this->refused])
        ->and($sent->first()->getBody())->toBe($this->refusedBody);
})->with(['submitted unchanged' => [null], 'with a new subject' => ['new text']]);

it('saves a window opened after the erasure', function () {
    $note = ($this->dealNote)();
    ($this->erase)();

    expect(($this->row)($note)['subject'])->toBeNull();

    $window = ($this->dealWindow)($note)->set('mountedActions.0.data.subject', 'Called the clinic');
    sentFilamentNotifications();

    $window->call('callMountedAction')->assertOk()->assertHasNoErrors()->assertActionNotMounted();

    expect(($this->row)($note)['subject'])->toBe('Called the clinic')
        ->and(($this->titles)())->toBe(['Activity updated']);
});

it('refuses when the content changes between opening and the lock', function () {
    $note = ($this->dealNote)();
    $window = ($this->dealWindow)($note);
    $changed = false;

    DB::connection()->beforeExecuting(function (string $sql) use (&$changed, $note): void {
        if (! $changed && str_contains($sql, 'from "contact_activities"') && str_contains($sql, 'for update')) {
            $changed = true;
            DB::table('contact_activities')->where('id', $note->id)->update(['subject' => null, 'notes' => null]);
        }
    });

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect($changed)->toBeTrue()
        ->and(($this->titles)())->toBe([$this->refused])
        ->and(($this->row)($note)['subject'])->toBeNull()
        ->and(($this->row)($note)['notes'])->toBeNull();
});

it('refuses a forged opened version', function (Closure $value) {
    $other = ($this->linked)(['subject' => 'Other call']);
    $window = ($this->mount)('editActivity')->assertActionMounted('editActivity');
    $before = ($this->row)();

    $window->set('mountedActions.0.data.opened_version', $value($other))
        ->set('mountedActions.0.data.subject', 'Forged')
        ->call('callMountedAction')
        ->assertOk()
        ->assertActionNotMounted();

    expect(($this->row)())->toBe($before)
        ->and(($this->titles)())->toBe([$this->refused]);
})->with([
    'null' => [fn (): mixed => null],
    'empty' => [fn (): string => ''],
    'word' => [fn (): string => 'abc'],
    'array' => [fn (): array => ['x']],
    'zero' => [fn (): int => 0],
    'true' => [fn (): bool => true],
    'another activity' => [fn (Activity $other): string => ActivityChanges::version($other->fresh())],
]);

it('refuses a window pointed at another activity with the same content', function () {
    $twin = ($this->linked)();
    $window = ($this->mount)('editActivity')->assertActionMounted('editActivity');
    $before = [($this->row)(), ($this->row)($twin)];

    $window->set('mountedActions.0.arguments.activity', $twin->id)
        ->set('mountedActions.0.data.subject', 'Moved')
        ->call('callMountedAction')
        ->assertOk();

    expect([($this->row)(), ($this->row)($twin)])->toBe($before)
        ->and(($this->titles)())->toBe([$this->refused]);
});

it('refuses a window whose whole form state was replaced without the opened version', function () {
    $window = ($this->mount)('editActivity')->assertActionMounted('editActivity');
    $before = ($this->row)();
    $data = $window->get('mountedActions.0.data');
    unset($data['opened_version']);

    $window->set('mountedActions.0.data', [...$data, 'subject' => 'Forged'])
        ->call('callMountedAction')
        ->assertOk()
        ->assertActionNotMounted();

    expect(($this->row)())->toBe($before)
        ->and(($this->titles)())->toBe([$this->refused]);
});
