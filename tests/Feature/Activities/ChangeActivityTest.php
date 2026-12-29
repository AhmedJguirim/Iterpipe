<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\MeetingResult;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactDetailsWidget;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Jobs\ResyncContactSegments;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Segment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Js;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-12 08:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'Europe/Paris']);

    $userWith = function (string $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role]);

        return $user;
    };

    $this->max = $userWith('member', 'Max');
    $this->ada = $userWith('admin', 'Ada');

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

    $this->travelTo('2026-12-14 08:00:00');

    $this->feed = fn (string $feed): Testable => match ($feed) {
        'contact' => Livewire::test(ContactActivityFeed::class, ['record' => $this->contact]),
        'deal' => Livewire::test(DealActivityFeed::class, ['record' => $this->deal]),
        'company' => Livewire::test(CompanyActivityFeed::class, ['record' => $this->company]),
    };

    $this->edit = fn (string $feed = 'contact', ?Activity $activity = null): Testable => ($this->feed)($feed)
        ->mountAction('editActivity', ['activity' => ($activity ?? $this->activity)->id]);

    $this->row = fn (): array => (array) DB::table('contact_activities')->find($this->activity->id);

    $this->titles = fn (): array => sentFilamentNotifications()->map->getTitle()->all();
});

it('keeps the row as it was when saved without a change', function (string $feed) {
    $before = ($this->row)();

    $window = ($this->edit)($feed)
        ->assertMountedActionModalSee('Contact: Jane Doe · Deal: Retainer · Company: Initech');

    expect($window->get('mountedActions.0.data.occurred_at'))->toBe('2026-12-10 10:30:15');

    $window->callMountedAction()->assertHasNoErrors()->assertActionNotMounted();

    expect(($this->titles)())->toBe(['Activity updated'])
        ->and(($this->row)())->toBe($before);
})->with(['contact', 'deal', 'company']);

it('corrects every field and keeps the author and the links', function () {
    ($this->edit)()
        ->fillForm([
            'type' => ActivityType::Meeting->value,
            'occurred_at' => '2026-12-11 15:00:00',
            'duration_minutes' => 45,
            'subject' => 'Kickoff 2',
            'notes' => 'Moved',
            'outcome' => ActivityOutcome::Neutral->value,
        ])
        ->callMountedAction()
        ->assertHasNoErrors();

    $row = Activity::query()->findOrFail($this->activity->id);

    expect($row->type)->toBe(ActivityType::Meeting)
        ->and($row->occurred_at->toDateTimeString())->toBe('2026-12-11 14:00:00')
        ->and($row->duration_minutes)->toBe(45)
        ->and($row->subject)->toBe('Kickoff 2')
        ->and($row->notes)->toBe('Moved')
        ->and($row->outcome)->toBe(ActivityOutcome::Neutral)
        ->and($row->call_result)->toBeNull()
        ->and($row->user_id)->toBe($this->max->id)
        ->and([$row->contact_id, $row->deal_id, $row->company_id])->toBe([$this->contact->id, $this->deal->id, $this->company->id]);
});

it('clears what no longer applies when the type changes', function () {
    ($this->edit)()->fillForm(['type' => ActivityType::Note->value])->callMountedAction()->assertHasNoErrors();

    $row = $this->activity->refresh();

    expect($row->type)->toBe(ActivityType::Note)
        ->and($row->duration_minutes)->toBeNull()
        ->and($row->call_result)->toBeNull()
        ->and($row->outcome)->toBe(ActivityOutcome::Positive);
});

it('keeps no outcome for a call that reached nobody', function () {
    ($this->edit)()->fillForm(['call_result' => CallResult::NoAnswer->value])->callMountedAction()->assertHasNoErrors();

    expect($this->activity->refresh()->outcome)->toBeNull()
        ->and($this->activity->call_result)->toBe(CallResult::NoAnswer);
});

it('lets an admin edit a colleague\'s activity without taking it over', function () {
    $this->actingAs($this->ada);

    ($this->edit)()->fillForm(['subject' => 'Fixed'])->callMountedAction()->assertHasNoErrors();

    expect($this->activity->refresh()->subject)->toBe('Fixed')
        ->and($this->activity->user_id)->toBe($this->max->id);
});

it('deletes the activity, announces it and writes one security line without its text', function (string $feed) {
    $log = fakeSecurityLog();

    ($this->feed)($feed)
        ->mountAction('deleteActivity', ['activity' => $this->activity->id])
        ->assertMountedActionModalSee(['Delete activity', 'It disappears from every page and report that shows it. This cannot be undone.', 'Yes, delete activity'])
        ->callMountedAction()
        ->assertDispatched('activityDeleted')
        ->assertDontSee('Kickoff');

    expect(($this->titles)())->toBe(['Activity deleted'])
        ->and(DB::table('contact_activities')->where('id', $this->activity->id)->exists())->toBeFalse();

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('activity.deleted')
        ->and($entries[0]['level'])->toBe('info')
        ->and($entries[0]['context'])->toMatchArray([
            'activity_id' => $this->activity->id,
            'type' => 'call',
            'author_id' => $this->max->id,
            'contact_id' => $this->contact->id,
            'deal_id' => $this->deal->id,
            'company_id' => $this->company->id,
        ])
        ->and(json_encode($entries[0]))->not->toContain('Kickoff')->not->toContain('Went well');
})->with(['contact', 'deal', 'company']);

it('shows Edit and Delete on the call and none on an email, on the three feeds', function (string $feed) {
    ($this->linked)(['type' => ActivityType::Email, 'call_result' => null, 'subject' => 'Sent quote']);

    $this->actingAs($this->owner);

    $page = ($this->feed)($feed)->assertSee('Sent quote');
    $html = $page->html();

    expect(substr_count($html, "mountAction('editActivity'"))->toBe(1)
        ->and(substr_count($html, "mountAction('deleteActivity'"))->toBe(1);

    $page->assertSeeHtml("mountAction('editActivity', ".Js::from(['activity' => $this->activity->id]))
        ->assertSeeHtml("mountAction('deleteActivity', ".Js::from(['activity' => $this->activity->id]));
})->with(['contact', 'deal', 'company']);

it('shows a member buttons on their own activities only', function () {
    $theirs = ($this->linked)(['user_id' => $this->ada->id, 'subject' => 'Of Ada']);

    $page = ($this->feed)('contact')->assertSee('Of Ada');

    $page->assertSeeHtml("mountAction('editActivity', ".Js::from(['activity' => $this->activity->id]))
        ->assertDontSeeHtml("mountAction('editActivity', ".Js::from(['activity' => $theirs->id]))
        ->assertDontSeeHtml("mountAction('deleteActivity', ".Js::from(['activity' => $theirs->id]));
});

it('does not offer Email when editing, and still offers it when logging', function () {
    $options = fn (Testable $window): array => array_values($window->instance()
        ->getSchema($window->instance()->getMountedActionSchemaName())
        ->getFlatFields()['type']
        ->getOptions());

    expect($options(($this->edit)()))->toBe(['Call', 'Meeting', 'WhatsApp', 'Message', 'Note', 'In-Person', 'Other']);

    $logging = Livewire::test(ViewContact::class, ['record' => $this->contact->id])->mountAction('logActivity');

    expect($options($logging))->toContain('Email');

    $logging->fillForm(['type' => ActivityType::Email->value, 'occurred_at' => '2026-12-13 10:00:00', 'subject' => 'Typed email'])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(Activity::query()->where('subject', 'Typed email')->sole()->type)->toBe(ActivityType::Email);
});

it('goes to the last page that still has rows after a delete', function (string $feed, string $pageName) {
    foreach (range(1, 15) as $day) {
        ($this->linked)(['occurred_at' => '2026-12-11 10:00:00', 'subject' => "Newer {$day}"]);
    }

    ($this->feed)($feed)
        ->set('hideSystemEvents', true)
        ->call('gotoPage', 2, $pageName)
        ->assertSee('Kickoff')
        ->mountAction('deleteActivity', ['activity' => $this->activity->id])
        ->callMountedAction()
        ->assertViewHas('activities', fn ($activities): bool => $activities->currentPage() === 1 && $activities->count() === 15);
})->with([
    'contact' => ['contact', 'page'],
    'deal' => ['deal', 'page'],
    'company' => ['company', 'activitiesPage'],
]);

it('stays on a page that still has rows after a delete', function (string $feed, string $pageName) {
    foreach (range(1, 16) as $day) {
        ($this->linked)(['occurred_at' => '2026-12-11 10:00:00', 'subject' => "Newer {$day}"]);
    }

    ($this->feed)($feed)
        ->set('hideSystemEvents', true)
        ->call('gotoPage', 2, $pageName)
        ->assertViewHas('activities', fn ($activities): bool => $activities->count() === 2)
        ->mountAction('deleteActivity', ['activity' => $this->activity->id])
        ->callMountedAction()
        ->assertViewHas('activities', fn ($activities): bool => $activities->currentPage() === 2 && $activities->count() === 1);
})->with([
    'contact' => ['contact', 'page'],
    'company' => ['company', 'activitiesPage'],
]);

it('counts the pages with the filters in place', function () {
    foreach (range(1, 15) as $day) {
        ($this->linked)(['occurred_at' => '2026-12-11 10:00:00', 'subject' => "Newer {$day}"]);
        ($this->linked)(['type' => ActivityType::Note, 'call_result' => null, 'occurred_at' => '2026-12-11 11:00:00', 'subject' => "Note {$day}"]);
    }

    ($this->feed)('contact')
        ->set('activityTypes', ['call'])
        ->call('gotoPage', 2, 'page')
        ->assertSee('Kickoff')
        ->mountAction('deleteActivity', ['activity' => $this->activity->id])
        ->callMountedAction()
        ->assertSet('activityTypes', ['call'])
        ->assertViewHas('activities', fn ($activities): bool => $activities->currentPage() === 1 && $activities->count() === 15);
});

it('queues the segment resync after an edit and after a delete', function () {
    Segment::factory()->published()->create(['organization_id' => $this->org->id]);
    Queue::fake();

    ($this->edit)()->fillForm(['subject' => 'Changed'])->callMountedAction()->assertHasNoErrors();

    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $this->contact->id);

    Queue::fake();

    ($this->feed)('contact')->mountAction('deleteActivity', ['activity' => $this->activity->id])->callMountedAction();

    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $this->contact->id);
});

it('keeps the activity of a deleted contact editable', function () {
    $this->contact->delete();

    ($this->edit)('deal')
        ->assertMountedActionModalSee('Contact: Jane Doe (deleted)')
        ->fillForm(['subject' => 'Z'])
        ->callMountedAction()
        ->assertHasNoErrors();

    expect($this->activity->refresh()->subject)->toBe('Z')
        ->and($this->activity->contact_id)->toBe($this->contact->id);
});

it('refreshes the number on the contact card after a delete and after logging', function (string $event) {
    $count = fn (int $number): string => '/>Activities<\/dt>\s*<dd[^>]*>\s*'.$number.'\s*<\/dd>/';

    $card = Livewire::test(ContactDetailsWidget::class, ['record' => $this->contact]);

    expect($card->html())->toMatch($count(1));

    $this->activity->delete();

    $card->dispatch($event);

    expect($card->html())->toMatch($count(0));
})->with(['activityDeleted', 'activityLogged']);

it('keeps a change a colleague made while the window was open', function (string $column, mixed $value) {
    $window = ($this->edit)()->set('mountedActions.0.data.subject', 'Mine');

    DB::table('contact_activities')->where('id', $this->activity->id)->update([$column => $value]);
    $before = ($this->row)();

    $window->call('callMountedAction')->assertOk()->assertActionNotMounted();

    expect(($this->row)())->toBe($before)
        ->and(($this->row)()['subject'])->not->toBe('Mine')
        ->and(($this->titles)())->toBe(['This activity can no longer be changed']);
})->with([
    'type' => ['type', ActivityType::Meeting->value],
    'date' => ['occurred_at', '2026-12-11 09:00:00'],
    'duration' => ['duration_minutes', 30],
    'subject' => ['subject', 'Theirs'],
    'notes' => ['notes', 'Theirs'],
    'outcome' => ['outcome', ActivityOutcome::Neutral->value],
    'call result' => ['call_result', CallResult::NoAnswer->value],
    'meeting result' => ['meeting_result', MeetingResult::Held->value],
]);

it('saves when only something that is not content changed', function () {
    $window = ($this->edit)()->set('mountedActions.0.data.subject', 'Mine');

    DB::table('contact_activities')->where('id', $this->activity->id)->update(['updated_at' => '2030-01-01 00:00:00']);

    $window->call('callMountedAction')->assertHasNoErrors();

    expect($this->activity->fresh()->subject)->toBe('Mine')
        ->and(($this->titles)())->toBe(['Activity updated']);
});

it('saves two edits in a row', function () {
    foreach (['First', 'Second'] as $subject) {
        ($this->edit)()->set('mountedActions.0.data.subject', $subject)->callMountedAction()->assertHasNoErrors();
    }

    expect($this->activity->fresh()->subject)->toBe('Second')
        ->and(($this->titles)())->toBe(['Activity updated', 'Activity updated']);
});

it('keeps the message of a refused delete', function () {
    $window = ($this->feed)('contact')->call('mountAction', 'deleteActivity', ['activity' => $this->activity->id])->assertActionMounted('deleteActivity');
    $deleted = false;

    DB::listen(function (QueryExecuted $query) use (&$deleted): void {
        if (! $deleted && str_contains($query->sql, 'for update') && str_contains($query->sql, 'from "contacts"')) {
            $deleted = true;
            DB::table('contact_activities')->where('id', $this->activity->id)->delete();
        }
    });

    $window->call('callMountedAction')->assertOk();

    $sent = sentFilamentNotifications();

    expect($deleted)->toBeTrue()
        ->and($sent->map->getTitle()->all())->toBe(['This activity can no longer be changed'])
        ->and($sent->first()->getBody())->toBeNull();
});
