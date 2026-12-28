<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\ExportFormat;
use App\Enums\TaskType;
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

    $this->visibleFields = fn (Testable $component): array => array_keys($component->instance()
        ->getSchema($component->instance()->getMountedActionSchemaName())
        ->getFlatFields());
});

it('keeps the fixed list of results with their labels, colors and icons', function () {
    $list = array_map(
        fn (CallResult $result): array => [$result->value, $result->getLabel(), $result->getColor(), $result->getIcon()],
        CallResult::cases(),
    );

    expect($list)->toBe([
        ['connected', 'Connected', 'success', Heroicon::OutlinedCheckCircle],
        ['no_answer', 'No answer', 'gray', Heroicon::OutlinedPhoneXMark],
        ['left_voicemail', 'Left voicemail', 'info', Heroicon::OutlinedMicrophone],
        ['busy', 'Busy', 'warning', Heroicon::OutlinedClock],
        ['wrong_number', 'Wrong number', 'danger', Heroicon::OutlinedExclamationTriangle],
    ]);
});

it('asks for the call result only when the type is a call', function () {
    $component = ($this->contactWindow)();

    expect(($this->visibleFields)($component))->not->toContain('call_result')->toContain('outcome');

    $component->fillForm(['type' => ActivityType::Call->value]);

    expect(($this->visibleFields)($component))->toContain('call_result', 'outcome')
        ->and(array_slice(($this->visibleFields)($component), 0, 3))->toBe(['type', 'occurred_at', 'call_result']);

    $callResult = $component->instance()->getSchema($component->instance()->getMountedActionSchemaName())->getFlatFields()['call_result'];

    expect($callResult->getLabel())->toBe('Call result')
        ->and($callResult->isLive())->toBeTrue();

    $component->fillForm(['type' => ActivityType::Email->value]);

    expect(($this->visibleFields)($component))->not->toContain('call_result')->toContain('outcome');
});

it('preselects no call result and does not require one', function () {
    $component = ($this->contactWindow)()
        ->fillForm(['type' => ActivityType::Call->value]);

    expect(data_get($component->instance()->mountedActions, '0.data.call_result'))->toBeNull();

    $component->callMountedAction()->assertHasNoFormErrors();

    expect(Activity::query()->sole()->call_result)->toBeNull();
});

it('asks for the outcome only when there may have been a conversation', function (?CallResult $result, bool $asked) {
    $component = ($this->contactWindow)()
        ->fillForm(['type' => ActivityType::Call->value, 'call_result' => $result?->value]);

    expect(in_array('outcome', ($this->visibleFields)($component), true))->toBe($asked);
})->with([
    'no result' => [null, true],
    'connected' => [CallResult::Connected, true],
    'no answer' => [CallResult::NoAnswer, false],
    'left voicemail' => [CallResult::LeftVoicemail, false],
    'busy' => [CallResult::Busy, false],
    'wrong number' => [CallResult::WrongNumber, false],
]);

it('keeps the compact window to the call result, without an outcome', function () {
    $component = ($this->rowWindow)();

    expect(($this->visibleFields)($component))->not->toContain('call_result', 'outcome');

    $component->fillForm(['type' => ActivityType::Call->value]);

    expect(($this->visibleFields)($component))->toBe(['type', 'occurred_at', 'call_result', 'notes', 'deal_id']);
});

it('stores the result and the outcome that apply', function (ActivityType $type, ?CallResult $result, ?CallResult $storedResult, ?ActivityOutcome $storedOutcome) {
    ($this->contactWindow)()
        ->fillForm(['type' => $type->value, 'call_result' => $result?->value, 'outcome' => ActivityOutcome::Positive->value])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $activity = Activity::query()->sole();

    expect($activity->call_result)->toBe($storedResult)
        ->and($activity->outcome)->toBe($storedOutcome);
})->with([
    'connected call' => [ActivityType::Call, CallResult::Connected, CallResult::Connected, ActivityOutcome::Positive],
    'unanswered call' => [ActivityType::Call, CallResult::NoAnswer, CallResult::NoAnswer, null],
    'call without a result' => [ActivityType::Call, null, null, ActivityOutcome::Positive],
    'email with a leftover result' => [ActivityType::Email, CallResult::NoAnswer, null, ActivityOutcome::Positive],
]);

it('stores the result from every window', function (Closure $log) {
    $log->call($this)->assertNotified('Activity logged');

    expect(Activity::query()->sole()->call_result)->toBe(CallResult::Busy);
})->with([
    'deal page' => [fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->id])
        ->callAction('logActivity', data: ['type' => ActivityType::Call, 'occurred_at' => '2026-11-10 10:00:00', 'call_result' => CallResult::Busy, 'deal_id' => $this->deal->id])],
    'company page' => [fn () => Livewire::test(EditCompany::class, ['record' => $this->company->id])
        ->callAction('logActivity', data: ['type' => ActivityType::Call, 'occurred_at' => '2026-11-10 10:00:00', 'call_result' => CallResult::Busy])],
    'contact page' => [fn () => Livewire::test(ViewContact::class, ['record' => $this->contact->id])
        ->callAction('logActivity', data: ['type' => ActivityType::Call, 'occurred_at' => '2026-11-10 10:00:00', 'call_result' => CallResult::Busy])],
    'contacts list row' => [fn () => Livewire::test(ListContacts::class)
        ->callAction(TestAction::make('logActivity')->table($this->contact), data: ['type' => ActivityType::Call, 'occurred_at' => '2026-11-10 10:00:00', 'call_result' => CallResult::Busy])],
    'completed task' => [function () {
        $task = Task::factory()->create([
            'organization_id' => $this->org->id,
            'created_by' => $this->user->id,
            'owner_id' => $this->user->id,
            'contact_id' => $this->contact->id,
            'deal_id' => $this->deal->id,
            'type' => TaskType::Call,
        ]);

        $page = Livewire::test(ListTasks::class)->callAction(TestAction::make('markDone')->table($task));
        sentFilamentNotifications();

        return $page->dispatch('logTaskActivity', task: $task->id)
            ->fillForm(['call_result' => CallResult::Busy->value])
            ->callMountedAction();
    }],
]);

it('shows the result badge between the type and the outcome on the feed', function (string $feed) {
    [$widget, $record, $factory] = match ($feed) {
        'contact' => [ContactActivityFeed::class, $this->contact, Activity::factory()->state(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id])],
        'deal' => [DealActivityFeed::class, $this->deal, Activity::factory()->onlyOnDeal($this->deal)],
        'company' => [CompanyActivityFeed::class, $this->company, Activity::factory()->onlyOnCompany($this->company)],
    };

    $factory->withCallResult(CallResult::LeftVoicemail)
        ->withOutcome(ActivityOutcome::Positive)
        ->create(['user_id' => $this->user->id, 'subject' => 'Ring', 'notes' => null]);

    expect(Livewire::test($widget, ['record' => $record])->html())
        ->toMatch('/fi-badge-label">\s*Call\s*<.*fi-badge-label">\s*Left voicemail\s*<.*fi-badge-label">\s*Positive\s*</s');
})->with(['contact', 'deal', 'company']);

it('shows no result badge for a call without a result', function (string $feed) {
    [$widget, $record, $factory] = match ($feed) {
        'contact' => [ContactActivityFeed::class, $this->contact, Activity::factory()->state(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id])],
        'deal' => [DealActivityFeed::class, $this->deal, Activity::factory()->onlyOnDeal($this->deal)],
        'company' => [CompanyActivityFeed::class, $this->company, Activity::factory()->onlyOnCompany($this->company)],
    };

    $factory->type(ActivityType::Call)->create(['user_id' => $this->user->id, 'subject' => 'Ring', 'notes' => null, 'outcome' => null]);

    $html = Livewire::test($widget, ['record' => $record])->assertSee('Ring')->html();

    foreach (CallResult::cases() as $result) {
        expect($html)->not->toMatch('/fi-badge-label">\s*'.$result->getLabel().'\s*</');
    }
})->with(['contact', 'deal', 'company']);

it('exports the result label right after the outcome', function () {
    $call = Activity::factory()->withCallResult(CallResult::NoAnswer)->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id]);
    $email = Activity::factory()->type(ActivityType::Email)->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id]);
    $writer = new ActivityExportWriter('UTC');
    $cells = fn (Activity $activity): array => array_combine(
        $writer->headers(ExportFormat::Csv),
        $writer->row(Activity::query()->with(['user', 'contact' => fn (BelongsTo $query) => $query->withTrashed(), 'deal', 'company'])->findOrFail($activity->id), ExportFormat::Csv),
    );
    $headers = $writer->headers(ExportFormat::Csv);

    expect($headers[array_search('outcome', $headers, true) + 1])->toBe('call result')
        ->and($cells($call)['call result'])->toBe('No answer')
        ->and($cells($email)['call result'])->toBe('');
});
