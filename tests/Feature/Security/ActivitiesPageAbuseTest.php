<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Filament\Resources\Activities\ActivityResource;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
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

    $this->gina = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Globex Gina']);
    $this->globex = $this->gina->personalOrganization();
    $this->globexContact = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Secret Contact']);
    $this->globexCompany = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Secret Company']);
    $this->globexDeal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->globex->id,
        'contact_id' => $this->globexContact->id,
        'company_id' => $this->globexCompany->id,
        'created_by' => $this->gina->id,
        'title' => 'Globex Secret Deal',
    ]);
    $this->globexActivity = Activity::factory()->create([
        'organization_id' => $this->globex->id,
        'contact_id' => $this->globexContact->id,
        'deal_id' => $this->globexDeal->id,
        'company_id' => $this->globexCompany->id,
        'user_id' => $this->gina->id,
        'type' => ActivityType::Note,
        'subject' => 'Globex secret call',
    ]);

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
        'subject' => 'Our own call',
        'notes' => 'Went well',
        'outcome' => ActivityOutcome::Positive,
        'call_result' => CallResult::Connected,
        ...$attributes,
    ]);

    $this->activity = ($this->linked)();

    $this->page = fn (): Testable => Livewire::test(ListActivities::class);

    $this->mount = fn (string $action, Activity $activity): Testable => ($this->page)()
        ->call('mountAction', $action, [], ['table' => true, 'recordKey' => (string) $activity->id]);

    $this->row = fn (?Activity $activity = null): array => (array) DB::table('contact_activities')->find(($activity ?? $this->activity)->id);
});

it('never shows another organization\'s data', function () {
    expect($this->globexActivity->organization_id)->toBe($this->globex->id);
    $this->actingAs($this->owner);

    $this->get(ActivityResource::getUrl('index'))
        ->assertOk()
        ->assertSee('Our own call')
        ->assertDontSee('Globex');
});

it('lists nothing and names nothing for a filter forged with another organization\'s id', function (string $filter, Closure $own, Closure $foreign) {
    $url = ActivityResource::getUrl('index');

    $this->get("{$url}?filters[{$filter}][value]={$own($this)}")->assertOk()->assertSee('Our own call');

    $this->get("{$url}?filters[{$filter}][value]={$foreign($this)}")
        ->assertOk()
        ->assertSee('No activities match these filters')
        ->assertDontSee('Our own call')
        ->assertDontSee('Globex');
})->with([
    'author' => ['user_id', fn (object $test): int => $test->max->id, fn (object $test): int => $test->gina->id],
    'contact' => ['contact_id', fn (object $test): int => $test->contact->id, fn (object $test): int => $test->globexContact->id],
    'company' => ['company_id', fn (object $test): int => $test->company->id, fn (object $test): int => $test->globexCompany->id],
    'deal' => ['deal_id', fn (object $test): int => $test->deal->id, fn (object $test): int => $test->globexDeal->id],
]);

it('refuses a forged action on a record', function (string $case, string $action) {
    [$user, $activity] = match ($case) {
        'a viewer on a call' => [$this->vera, $this->activity],
        'a viewer on what she logged as a member' => [$this->vera, ($this->linked)(['user_id' => $this->vera->id])],
        'a member on a colleague\'s call' => [$this->mia, $this->activity],
        'an admin on a stored email' => [$this->ada, ($this->linked)(['type' => ActivityType::Email, 'call_result' => null])],
        'an admin on an erased contact' => [$this->ada, (function (): Activity {
            $erased = Contact::factory()->create(['organization_id' => $this->org->id]);
            $activity = ($this->linked)(['contact_id' => $erased->id]);
            expect(app(ContactEraser::class)->erase($erased, $this->owner))->toBeTrue();

            return $activity;
        })()],
        'an admin on another organization' => [$this->ada, $this->globexActivity],
    };

    $this->actingAs($user);
    $before = ($this->row)($activity);

    ($this->mount)($action, $activity)->assertOk()->assertActionNotMounted()->call('callMountedAction')->assertOk();

    expect(($this->row)($activity))->toBe($before);
})->with([
    'a viewer on a call',
    'a viewer on what she logged as a member',
    'a member on a colleague\'s call',
    'an admin on a stored email',
    'an admin on an erased contact',
    'an admin on another organization',
])->with(['editActivity', 'deleteActivity']);

it('runs the same forged calls for someone who may', function (string $action) {
    $this->actingAs($this->ada);

    $window = ($this->mount)($action, $this->activity)->assertOk()->assertActionMounted(TestAction::make($action)->table($this->activity));

    if ($action === 'editActivity') {
        $window->set('mountedActions.0.data.subject', 'Changed');
    }

    $window->call('callMountedAction')->assertOk();

    expect(($this->row)()['subject'] ?? null)->toBe($action === 'editActivity' ? 'Changed' : null);
})->with(['editActivity', 'deleteActivity']);

it('answers 419 to a junk record key', function (string $action) {
    $log = fakeSecurityLog();
    $before = ($this->row)();

    ($this->page)()->call('mountAction', $action, [], ['table' => true, 'recordKey' => 'abc'])->assertStatus(419);

    $lines = collect(securityLogEntries($log))->where('event', 'request.forged_payload')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['guard'])->toBe('table_record_key')
        ->and(($this->row)())->toBe($before);
})->with(['editActivity', 'deleteActivity']);

it('changes nothing when the member is demoted while the window is open', function (string $action, bool $rolesReread) {
    $window = ($this->mount)($action, $this->activity)->assertActionMounted(TestAction::make($action)->table($this->activity));
    $before = ($this->row)();

    $this->org->members()->updateExistingPivot($this->max->id, ['role' => 'viewer']);

    if ($rolesReread) {
        $this->max->forgetRoles();
    }

    if ($action === 'editActivity') {
        $window->set('mountedActions.0.data.subject', 'Too late');
    }

    $window->call('callMountedAction')->assertOk();

    expect(($this->row)())->toBe($before);
})->with(['editActivity', 'deleteActivity'])->with(['on a new request' => [true], 'with the roles still in memory' => [false]]);

it('changes nothing when the activity became an email while the window was open', function (string $action) {
    $window = ($this->mount)($action, $this->activity)->assertActionMounted(TestAction::make($action)->table($this->activity));

    DB::table('contact_activities')->where('id', $this->activity->id)->update(['type' => 'email']);
    $before = ($this->row)();

    $window->call('callMountedAction')->assertOk();

    expect(($this->row)())->toBe($before);
})->with(['editActivity', 'deleteActivity']);

it('checks the activity again when the open window is pointed at another one', function (string $action) {
    $theirs = ($this->linked)(['user_id' => $this->mia->id, 'subject' => 'Theirs']);
    $window = ($this->mount)($action, $this->activity)->assertActionMounted(TestAction::make($action)->table($this->activity));
    $before = [($this->row)(), ($this->row)($theirs)];

    $window->set('mountedActions.0.context.recordKey', (string) $theirs->id)
        ->call('callMountedAction')
        ->assertOk();

    expect([($this->row)(), ($this->row)($theirs)])->toBe($before);
})->with(['editActivity', 'deleteActivity']);

it('writes no erased text back from the Activities page', function () {
    $note = ($this->linked)([
        'contact_id' => null,
        'company_id' => null,
        'type' => ActivityType::Note,
        'duration_minutes' => null,
        'subject' => 'old text',
        'notes' => 'old notes',
        'outcome' => null,
        'call_result' => null,
    ]);
    $window = ($this->mount)('editActivity', $note)->assertActionMounted(TestAction::make('editActivity')->table($note));

    expect(app(ContactEraser::class)->erase(Contact::findOrFail($this->contact->id), $this->owner))->toBeTrue();
    sentFilamentNotifications();

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect(($this->row)($note)['subject'])->toBeNull()
        ->and(($this->row)($note)['notes'])->toBeNull()
        ->and(sentFilamentNotifications()->map->getTitle()->all())->toBe(['This activity can no longer be changed']);
});

it('renders hostile text as text everywhere on the page', function (string $payload) {
    $author = User::factory()->onboardingCompleted()->create(['name' => $payload]);
    $this->org->members()->attach($author, ['role' => 'member']);
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
    $company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
    $deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $contact->id,
        'created_by' => $this->owner->id,
        'title' => $payload,
    ]);
    $hostile = ($this->linked)([
        'contact_id' => $contact->id,
        'company_id' => $company->id,
        'deal_id' => $deal->id,
        'user_id' => $author->id,
        'subject' => $payload,
        'notes' => $payload,
    ]);
    $this->actingAs($this->owner);

    $page = ($this->page)();

    SecurityPayloads::assertHtmlIsInert($page->html(), $payload);

    foreach (['contact_id' => $contact->id, 'company_id' => $company->id, 'deal_id' => $deal->id, 'user_id' => $author->id] as $filter => $value) {
        SecurityPayloads::assertHtmlIsInert($page->resetTableFilters()->filterTable($filter, $value)->html(), $payload);
    }

    $window = ($this->mount)('editActivity', $hostile)->assertActionMounted(TestAction::make('editActivity')->table($hostile));

    SecurityPayloads::assertHtmlIsInert($window->html(), $payload);
})->with(SecurityPayloads::xss());

it('sends a guest to the login page', function () {
    auth()->logout();

    $this->get(ActivityResource::getUrl('index'))->assertRedirect(Filament::getPanel('admin')->getLoginUrl());
});

it('answers 404 to a signed-in user of another organization, like the tasks list', function () {
    $this->actingAs($this->gina);

    $this->get(TaskResource::getUrl('index', tenant: $this->org))->assertNotFound();
    $this->get(ActivityResource::getUrl('index', tenant: $this->org))->assertNotFound();
});
