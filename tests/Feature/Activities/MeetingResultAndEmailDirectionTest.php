<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\EmailDirection;
use App\Enums\ExportFormat;
use App\Enums\MeetingResult;
use App\Enums\TaskType;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Models\User;
use App\Services\ActivityExportWriter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-11-10 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);
    $this->deal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->user->id,
        'title' => 'Retainer',
    ]);

    $this->contactWindow = fn (): Testable => Livewire::test(ViewContact::class, ['record' => $this->contact->id])
        ->mountAction('logActivity');

    $this->rowWindow = fn (): Testable => Livewire::test(ListContacts::class)
        ->mountAction(TestAction::make('logActivity')->table($this->contact));

    $this->fields = fn (Testable $component): array => $component->instance()
        ->getSchema($component->instance()->getMountedActionSchemaName())
        ->getFlatFields();

    $this->typeFields = fn (Testable $component): array => array_values(array_intersect(
        array_keys(($this->fields)($component)),
        ['call_result', 'meeting_result', 'email_direction', 'duration_minutes', 'outcome'],
    ));

    $this->taskWindow = function (TaskType $type): Testable {
        $task = Task::factory()->create([
            'organization_id' => $this->org->id,
            'created_by' => $this->user->id,
            'owner_id' => $this->user->id,
            'contact_id' => $this->contact->id,
            'deal_id' => $this->deal->id,
            'type' => $type,
        ]);

        $page = Livewire::test(ListTasks::class)->callAction(TestAction::make('markDone')->table($task));
        sentFilamentNotifications();

        return $page->dispatch('logTaskActivity', task: $task->id);
    };

    $this->feedOf = fn (string $feed): array => match ($feed) {
        'contact' => [ContactActivityFeed::class, $this->contact, Activity::factory()->state(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id])],
        'deal' => [DealActivityFeed::class, $this->deal, Activity::factory()->onlyOnDeal($this->deal)],
        'company' => [CompanyActivityFeed::class, $this->company, Activity::factory()->onlyOnCompany($this->company)],
    };

    $this->cells = function (Activity $activity): array {
        $writer = new ActivityExportWriter('UTC');

        return array_combine(
            $writer->headers(ExportFormat::Csv),
            $writer->row(Activity::query()->with(['user', 'contact' => fn (BelongsTo $query) => $query->withTrashed(), 'deal', 'company'])->findOrFail($activity->id), ExportFormat::Csv),
        );
    };
});

it('keeps the fixed lists with their labels, colors and icons', function () {
    $list = fn (array $cases): array => array_map(
        fn (MeetingResult|EmailDirection $case): array => [$case->value, $case->getLabel(), $case->getColor(), $case->getIcon()],
        $cases,
    );

    expect($list(MeetingResult::cases()))->toBe([
        ['held', 'Held', 'success', Heroicon::OutlinedCheckCircle],
        ['no_show', 'No-show', 'danger', Heroicon::OutlinedUserMinus],
        ['cancelled', 'Cancelled', 'gray', Heroicon::OutlinedXCircle],
        ['rescheduled', 'Rescheduled', 'warning', Heroicon::OutlinedCalendarDays],
    ])->and($list(EmailDirection::cases()))->toBe([
        ['sent', 'Sent', 'info', Heroicon::OutlinedPaperAirplane],
        ['received', 'Received', 'success', Heroicon::OutlinedInboxArrowDown],
    ]);
});

it('asks for the field of the type', function (string $window, ?ActivityType $type, array $fields) {
    $component = $window === 'contact page' ? ($this->contactWindow)() : ($this->rowWindow)();
    $component->fillForm(['type' => $type?->value]);

    expect(($this->typeFields)($component))->toBe($fields);
})->with([
    'contact page without type' => ['contact page', null, ['outcome']],
    'contact page meeting' => ['contact page', ActivityType::Meeting, ['meeting_result', 'duration_minutes', 'outcome']],
    'contact page email' => ['contact page', ActivityType::Email, ['email_direction', 'outcome']],
    'contact page in person' => ['contact page', ActivityType::InPerson, ['duration_minutes', 'outcome']],
    'contacts row meeting' => ['contacts row', ActivityType::Meeting, ['meeting_result']],
    'contacts row email' => ['contacts row', ActivityType::Email, ['email_direction']],
]);

it('places each field where the call result is, with its label and nothing preselected', function (ActivityType $type, string $name, string $label, bool $live) {
    $component = ($this->contactWindow)()->fillForm(['type' => $type->value]);
    $field = ($this->fields)($component)[$name];

    expect(array_slice(array_keys(($this->fields)($component)), 0, 3))->toBe(['type', 'occurred_at', $name])
        ->and($field->getLabel())->toBe($label)
        ->and($field->isLive())->toBe($live)
        ->and($field->isRequired())->toBeFalse()
        ->and(data_get($component->instance()->mountedActions, "0.data.{$name}"))->toBeNull();
})->with([
    'meeting' => [ActivityType::Meeting, 'meeting_result', 'Meeting result', true],
    'email' => [ActivityType::Email, 'email_direction', 'Direction', false],
]);

it('requires neither a meeting result nor a direction', function (ActivityType $type) {
    ($this->contactWindow)()
        ->fillForm(['type' => $type->value])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect($activity->meeting_result)->toBeNull()
        ->and($activity->email_direction)->toBeNull();
})->with([ActivityType::Meeting, ActivityType::Email]);

it('asks for the outcome of a meeting only when it may have taken place', function (?MeetingResult $result, bool $asked) {
    $component = ($this->contactWindow)()
        ->fillForm(['type' => ActivityType::Meeting->value, 'meeting_result' => $result?->value]);

    expect(in_array('outcome', ($this->typeFields)($component), true))->toBe($asked);
})->with([
    'no result' => [null, true],
    'held' => [MeetingResult::Held, true],
    'no show' => [MeetingResult::NoShow, false],
    'cancelled' => [MeetingResult::Cancelled, false],
    'rescheduled' => [MeetingResult::Rescheduled, false],
]);

it('asks for the outcome of an email whatever its direction', function (EmailDirection $direction) {
    $component = ($this->contactWindow)()
        ->fillForm(['type' => ActivityType::Email->value, 'email_direction' => $direction->value]);

    expect(($this->typeFields)($component))->toContain('outcome');
})->with(EmailDirection::cases());

it('stores what applies when an outcome is also submitted', function (ActivityType $type, array $submitted, ?MeetingResult $meeting, ?EmailDirection $direction, ?ActivityOutcome $outcome) {
    ($this->contactWindow)()
        ->fillForm(['type' => $type->value, ...$submitted, 'outcome' => ActivityOutcome::Positive->value])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect($activity->meeting_result)->toBe($meeting)
        ->and($activity->email_direction)->toBe($direction)
        ->and($activity->call_result)->toBeNull()
        ->and($activity->outcome)->toBe($outcome);
})->with([
    'held' => [ActivityType::Meeting, ['meeting_result' => 'held'], MeetingResult::Held, null, ActivityOutcome::Positive],
    'meeting without result' => [ActivityType::Meeting, [], null, null, ActivityOutcome::Positive],
    'no show' => [ActivityType::Meeting, ['meeting_result' => 'no_show'], MeetingResult::NoShow, null, null],
    'cancelled' => [ActivityType::Meeting, ['meeting_result' => 'cancelled'], MeetingResult::Cancelled, null, null],
    'rescheduled' => [ActivityType::Meeting, ['meeting_result' => 'rescheduled'], MeetingResult::Rescheduled, null, null],
    'sent' => [ActivityType::Email, ['email_direction' => 'sent'], null, EmailDirection::Sent, ActivityOutcome::Positive],
    'received' => [ActivityType::Email, ['email_direction' => 'received'], null, EmailDirection::Received, ActivityOutcome::Positive],
]);

it('stores them from every window', function (string $window) {
    $entries = [
        [ActivityType::Meeting, TaskType::Meeting, ['meeting_result' => MeetingResult::NoShow->value]],
        [ActivityType::Email, TaskType::Email, ['email_direction' => EmailDirection::Received->value]],
    ];

    foreach ($entries as [$type, $taskType, $values]) {
        $data = ['type' => $type->value, 'occurred_at' => '2026-11-10 10:00:00', ...$values];

        $page = match ($window) {
            'deal page' => Livewire::test(ViewDeal::class, ['record' => $this->deal->id])->callAction('logActivity', data: [...$data, 'deal_id' => $this->deal->id]),
            'company page' => Livewire::test(EditCompany::class, ['record' => $this->company->id])->callAction('logActivity', data: $data),
            'contact page' => Livewire::test(ViewContact::class, ['record' => $this->contact->id])->callAction('logActivity', data: $data),
            'contacts row' => Livewire::test(ListContacts::class)->callAction(TestAction::make('logActivity')->table($this->contact), data: $data),
            'completed task' => ($this->taskWindow)($taskType)->fillForm($values)->callMountedAction(),
        };

        $page->assertHasNoErrors()->assertNotified('Activity logged');
        sentFilamentNotifications();
    }

    $rows = Activity::query()->orderBy('id')->get();

    expect($rows->pluck('type')->all())->toBe([ActivityType::Meeting, ActivityType::Email])
        ->and($rows->pluck('meeting_result')->all())->toBe([MeetingResult::NoShow, null])
        ->and($rows->pluck('email_direction')->all())->toBe([null, EmailDirection::Received]);
})->with(['deal page', 'company page', 'contact page', 'contacts row', 'completed task']);

it('asks for the field of the task type in the Log what happened window', function (TaskType $type, array $fields) {
    expect(($this->typeFields)(($this->taskWindow)($type)))->toBe($fields);
})->with([
    'meeting' => [TaskType::Meeting, ['meeting_result', 'duration_minutes', 'outcome']],
    'email' => [TaskType::Email, ['email_direction', 'outcome']],
]);

it('shows the badge between the type and the outcome on the feed', function (string $feed, string $case) {
    [$widget, $record, $factory] = ($this->feedOf)($feed);

    [$factory, $pattern] = match ($case) {
        'no show meeting' => [
            $factory->withMeetingResult(MeetingResult::NoShow)->withOutcome(ActivityOutcome::Positive),
            '/fi-badge-label">\s*Meeting\s*<.*fi-badge-label">\s*No-show\s*<.*fi-badge-label">\s*Positive\s*</s',
        ],
        'received email' => [
            $factory->withEmailDirection(EmailDirection::Received)->withOutcome(ActivityOutcome::Positive),
            '/fi-badge-label">\s*Email\s*<.*fi-badge-label">\s*Received\s*<.*fi-badge-label">\s*Positive\s*</s',
        ],
    };

    $factory->create(['user_id' => $this->user->id, 'subject' => 'Ring', 'notes' => null]);

    expect(Livewire::test($widget, ['record' => $record])->html())->toMatch($pattern);
})->with(['contact', 'deal', 'company'])->with(['no show meeting', 'received email']);

it('shows no badge and exports empty cells for a meeting and an email without a value', function (string $feed) {
    [$widget, $record, $factory] = ($this->feedOf)($feed);

    $activities = [ActivityType::Meeting, ActivityType::Email];

    foreach ($activities as $index => $type) {
        $activities[$index] = $factory->type($type)->create(['user_id' => $this->user->id, 'subject' => 'Ring', 'notes' => null, 'outcome' => null]);
    }

    $html = Livewire::test($widget, ['record' => $record])->assertSee('Ring')->html();

    foreach ([...MeetingResult::cases(), ...EmailDirection::cases()] as $case) {
        expect($html)->not->toMatch('/fi-badge-label">\s*'.$case->getLabel().'\s*</');
    }

    foreach ($activities as $activity) {
        expect(($this->cells)($activity)['meeting result'])->toBe('')
            ->and(($this->cells)($activity)['email direction'])->toBe('');
    }
})->with(['contact', 'deal', 'company']);

it('shows what happened in one Result column on the Activities page', function () {
    $factory = Activity::factory()->state(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'user_id' => $this->user->id]);
    $busy = $factory->withCallResult(CallResult::Busy)->create();
    $noShow = $factory->withMeetingResult(MeetingResult::NoShow)->create();
    $received = $factory->withEmailDirection(EmailDirection::Received)->create();
    $note = $factory->type(ActivityType::Note)->create();

    $page = Livewire::test(ListActivities::class)
        ->assertTableColumnFormattedStateSet('type_detail', 'Busy', $busy)
        ->assertTableColumnFormattedStateSet('type_detail', 'No-show', $noShow)
        ->assertTableColumnFormattedStateSet('type_detail', 'Received', $received)
        ->assertTableColumnStateSet('type_detail', null, $note);

    $table = $page->instance()->getTable();
    $column = $table->getColumn('type_detail');
    $color = fn (Activity $activity): mixed => $column->record($activity)->getColor($activity->typeDetail());

    expect([$color($busy), $color($noShow), $color($received)])->toBe(['warning', 'danger', 'success'])
        ->and($column->getLabel())->toBe('Result')
        ->and($column->getPlaceholder())->toBe('—')
        ->and($column->isBadge())->toBeTrue()
        ->and($column->isToggleable())->toBeTrue()
        ->and($column->isSortable())->toBeFalse()
        ->and($column->isSearchable())->toBeFalse()
        ->and($table->getColumn('call_result'))->toBeNull();
});

it('edits a held meeting and clears what no longer applies', function () {
    $meeting = Activity::factory()
        ->withMeetingResult(MeetingResult::Held)
        ->withOutcome(ActivityOutcome::Positive)
        ->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'user_id' => $this->user->id, 'occurred_at' => '2026-11-09 09:30:15']);
    $row = fn (): array => (array) DB::table('contact_activities')->find($meeting->id);
    $edit = fn (): Testable => Livewire::test(ContactActivityFeed::class, ['record' => $this->contact])
        ->mountAction('editActivity', ['activity' => $meeting->id]);

    $this->travelTo('2026-11-12 08:00:00');
    $before = $row();

    $window = $edit();

    expect(($this->typeFields)($window))->toBe(['meeting_result', 'duration_minutes', 'outcome'])
        ->and(data_get($window->instance()->mountedActions, '0.data.meeting_result'))->toBe(MeetingResult::Held->value);

    $window->callMountedAction()->assertHasNoErrors()->assertActionNotMounted();

    expect($row())->toBe($before);

    $edit()->fillForm(['meeting_result' => MeetingResult::NoShow->value])->callMountedAction()->assertHasNoErrors();

    expect($meeting->refresh()->meeting_result)->toBe(MeetingResult::NoShow)
        ->and($meeting->outcome)->toBeNull();

    $edit()->fillForm(['type' => ActivityType::Call->value])->callMountedAction()->assertHasNoErrors();

    expect($meeting->refresh()->type)->toBe(ActivityType::Call)
        ->and($meeting->meeting_result)->toBeNull();
});

it('exports both labels after the call result', function () {
    $factory = Activity::factory()->state(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id]);
    $noShow = $factory->withMeetingResult(MeetingResult::NoShow)->create();
    $received = $factory->withEmailDirection(EmailDirection::Received)->create();

    $headers = (new ActivityExportWriter('UTC'))->headers(ExportFormat::Csv);

    expect(array_slice($headers, array_search('outcome', $headers, true), 5))->toBe(['outcome', 'call result', 'meeting result', 'email direction', 'notes'])
        ->and([($this->cells)($noShow)['meeting result'], ($this->cells)($noShow)['email direction']])->toBe(['No-show', ''])
        ->and([($this->cells)($received)['meeting result'], ($this->cells)($received)['email direction']])->toBe(['', 'Received']);
});
