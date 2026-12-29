<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\EmailDirection;
use App\Enums\MeetingResult;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\User;
use App\Services\Activities\ActivityChanges;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.debug' => true]);

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($this->member, ['role' => 'member']);
    $this->actingAs($this->member);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);

    $this->window = fn (string $place, ActivityType $type): Testable => (match ($place) {
        'contact page' => Livewire::test(ViewContact::class, ['record' => $this->contact->id])->mountAction('logActivity'),
        'contacts row' => Livewire::test(ListContacts::class)->mountAction(TestAction::make('logActivity')->table($this->contact)),
    })->fillForm(['type' => $type->value, 'occurred_at' => '2026-11-10 10:00:00']);

    $this->own = fn (array $state): Activity => Activity::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'user_id' => $this->member->id,
        'subject' => 'Mine',
        ...$state,
    ]);

    $this->edit = fn (Activity $activity): Testable => Livewire::test(ContactActivityFeed::class, ['record' => $this->contact])
        ->mountAction('editActivity', ['activity' => $activity->id]);

    $this->row = fn (Activity $activity): array => (array) DB::table('contact_activities')->find($activity->id);
});

test('a forged value is refused and nothing is stored', function (string $place, array $case, mixed $value) {
    [$type, $field, $message] = $case;

    $page = ($this->window)($place, $type)
        ->set("mountedActions.0.data.{$field}", $value === 'valid array' ? [$type === ActivityType::Meeting ? 'held' : 'sent'] : $value)
        ->callMountedAction()
        ->assertOk();

    expect($page->errors()->get("mountedActions.0.data.{$field}"))->toContain($message)
        ->and(Activity::query()->count())->toBe(0);
})->with(['contact page', 'contacts row'])->with([
    'meeting result' => [[ActivityType::Meeting, 'meeting_result', 'The selected meeting result is invalid.']],
    'email direction' => [[ActivityType::Email, 'email_direction', 'The selected direction is invalid.']],
])->with([
    'unknown value' => ['hacked'],
    'number' => [7],
    'array' => ['valid array'],
]);

test('a value forged on another type is not stored', function (ActivityType $type, array $forged) {
    $page = ($this->window)('contact page', $type)
        ->set('mountedActions.0.data.outcome', ActivityOutcome::Positive->value);

    foreach ($forged as $field => $value) {
        $page->set("mountedActions.0.data.{$field}", $value);
    }

    $page->callMountedAction()->assertOk()->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect($activity->outcome)->toBe(ActivityOutcome::Positive)
        ->and([$activity->call_result, $activity->meeting_result, $activity->email_direction])->toBe([null, null, null]);
})->with([
    'call' => [ActivityType::Call, ['meeting_result' => 'no_show', 'email_direction' => 'sent']],
    'email' => [ActivityType::Email, ['meeting_result' => 'no_show', 'call_result' => 'busy']],
    'meeting' => [ActivityType::Meeting, ['call_result' => 'busy', 'email_direction' => 'sent']],
]);

test('each type stores only its own field when all three are forged', function (string $place, ActivityType $type) {
    ($this->window)($place, $type)
        ->set('mountedActions.0.data.call_result', CallResult::Connected->value)
        ->set('mountedActions.0.data.meeting_result', MeetingResult::Held->value)
        ->set('mountedActions.0.data.email_direction', EmailDirection::Sent->value)
        ->callMountedAction()
        ->assertOk()
        ->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect([$activity->call_result, $activity->meeting_result, $activity->email_direction])->toBe([
        $type === ActivityType::Call ? CallResult::Connected : null,
        $type === ActivityType::Meeting ? MeetingResult::Held : null,
        $type === ActivityType::Email ? EmailDirection::Sent : null,
    ]);
})->with(['contact page', 'contacts row'])->with(ActivityType::cases());

test('a value chosen before a type switch is not stored', function (ActivityType $from, string $field, string $value) {
    foreach (ActivityType::cases() as $to) {
        if ($to === $from) {
            continue;
        }

        ($this->window)('contact page', $from)
            ->set("mountedActions.0.data.{$field}", $value)
            ->set('mountedActions.0.data.type', $to->value)
            ->callMountedAction()
            ->assertOk()
            ->assertHasNoFormErrors();

        $activity = Activity::query()->latest('id')->firstOrFail();

        expect($activity->type)->toBe($to)
            ->and([$activity->call_result, $activity->meeting_result, $activity->email_direction])->toBe([null, null, null]);
    }

    expect(Activity::query()->count())->toBe(count(ActivityType::cases()) - 1);
})->with([
    'call' => [ActivityType::Call, 'call_result', 'busy'],
    'meeting' => [ActivityType::Meeting, 'meeting_result', 'no_show'],
    'email' => [ActivityType::Email, 'email_direction', 'received'],
]);

test('a direction forged in the edit window is not stored', function () {
    $meeting = ($this->own)(['type' => ActivityType::Meeting]);

    ($this->edit)($meeting)
        ->set('mountedActions.0.data.email_direction', EmailDirection::Sent->value)
        ->callMountedAction()
        ->assertOk()
        ->assertHasNoErrors();

    expect($meeting->refresh()->email_direction)->toBeNull();
});

test('a meeting result forged in the edit window of another type is not stored', function () {
    $note = ($this->own)(['type' => ActivityType::Note]);

    ($this->edit)($note)
        ->set('mountedActions.0.data.meeting_result', MeetingResult::NoShow->value)
        ->callMountedAction()
        ->assertOk()
        ->assertHasNoErrors();

    expect($note->refresh()->meeting_result)->toBeNull();
});

test('an unknown meeting result in the edit window is refused and the row is unchanged', function () {
    $meeting = ($this->own)(['type' => ActivityType::Meeting, 'meeting_result' => MeetingResult::Held]);
    $before = ($this->row)($meeting);

    $page = ($this->edit)($meeting)
        ->set('mountedActions.0.data.meeting_result', 'hacked')
        ->callMountedAction()
        ->assertOk();

    expect($page->errors()->get('mountedActions.0.data.meeting_result'))->toContain('The selected meeting result is invalid.')
        ->and(($this->row)($meeting))->toBe($before);
});

test('the direction unlocks nothing on a stored email', function (string $who, EmailDirection $direction) {
    $email = ($this->own)(['type' => ActivityType::Email, 'email_direction' => $direction]);
    $before = ($this->row)($email);
    $user = $this->{$who};
    $this->actingAs($user);
    $changes = app(ActivityChanges::class);

    expect(Gate::forUser($user)->allows('update', $email))->toBeFalse()
        ->and(Gate::forUser($user)->allows('delete', $email))->toBeFalse()
        ->and($changes->update($email, ['type' => ActivityType::Note, 'occurred_at' => now()], $user))->toBeFalse()
        ->and($changes->delete($email, $user))->toBeFalse();

    $feed = Livewire::test(ContactActivityFeed::class, ['record' => $this->contact])->assertSee('Mine');

    expect($feed->html())->not->toContain("mountAction('editActivity'")->not->toContain("mountAction('deleteActivity'");

    $feed->call('mountAction', 'editActivity', ['activity' => $email->id])->assertActionNotMounted()
        ->call('mountAction', 'deleteActivity', ['activity' => $email->id])->assertActionNotMounted();

    expect(($this->row)($email))->toBe($before);
})->with(['member', 'owner'])->with(EmailDirection::cases());
