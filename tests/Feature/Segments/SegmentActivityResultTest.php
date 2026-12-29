<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\MeetingResult;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Enums\SegmentRefreshFrequency;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Segments\Pages\SegmentRuleEngine;
use App\Jobs\SyncSegmentMembership;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Segment;
use App\Models\User;
use App\Services\Activities\ActivityChanges;
use App\Services\Segments\SegmentConditionDescriber;
use App\Services\Segments\SegmentFieldCatalog;
use App\Services\Segments\SegmentQueryBuilder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 6, 15)->setTime(12, 0));

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);
});

function activityResultContact(string $name): Contact
{
    return Contact::factory()->create(['organization_id' => test()->org->id, 'name' => $name, 'email' => strtolower($name).'@example.com']);
}

function activityResultLog(Contact $contact, ActivityType $type, CallResult|MeetingResult|null $result, int $daysAgo = 5, ?ActivityOutcome $outcome = null): Activity
{
    return Activity::factory()->type($type)->create([
        'organization_id' => $contact->organization_id,
        'contact_id' => $contact->id,
        'occurred_at' => now()->subDays($daysAgo),
        'outcome' => $outcome,
        'call_result' => $result instanceof CallResult ? $result : null,
        'meeting_result' => $result instanceof MeetingResult ? $result : null,
    ]);
}

function activityResultBackground(): void
{
    activityResultLog(activityResultContact('A'), ActivityType::Call, CallResult::NoAnswer);
    activityResultLog(activityResultContact('B'), ActivityType::Call, CallResult::Connected);
    activityResultLog(activityResultContact('C'), ActivityType::Call, CallResult::NoAnswer, 60);
    activityResultLog(activityResultContact('D'), ActivityType::Call, null);
    activityResultContact('E');
    activityResultLog(activityResultContact('F'), ActivityType::Meeting, MeetingResult::NoShow);
}

/** @param  array<string, mixed>  $value */
function activityResultCondition(SegmentOperator $operator, array $value): SegmentConditionData
{
    return new SegmentConditionData('condition-1', SegmentConditionType::Activity, null, $operator, $value);
}

/** @return array<int, string> */
function activityResultMatches(SegmentConditionData $condition): array
{
    return SegmentQueryBuilder::forOrganization(test()->org->id)
        ->matching([new SegmentRuleData('rule-1', 'Rule', [$condition])])
        ->orderBy('name')
        ->pluck('name')
        ->all();
}

function activityResultSentence(SegmentConditionData $condition): string
{
    return strip_tags((new SegmentConditionDescriber(SegmentFieldCatalog::forOrganization(test()->org->id)))->describe($condition)->toHtml());
}

/** @param  array<int, SegmentConditionData>  $conditions */
function activityResultSegment(array $conditions = [], bool $published = false): Segment
{
    $factory = Segment::factory()->for(test()->org)->withRules([new SegmentRuleData('rule-1', 'Rule', $conditions)]);

    return ($published ? $factory->published() : $factory)->create();
}

function activityResultEngine(Segment $segment): Testable
{
    return Livewire::test(SegmentRuleEngine::class, ['record' => $segment->getRouteKey()]);
}

function activityResultAddWindow(Segment $segment): Testable
{
    return activityResultEngine($segment)->mountAction(TestAction::make('addCondition')->arguments(['rule' => 'rule-1']));
}

function activityResultEditWindow(Segment $segment): Testable
{
    return activityResultEngine($segment)->mountAction(TestAction::make('editCondition')->arguments(['rule' => 'rule-1', 'condition' => $segment->fresh()->workingRules()->sole()->conditions[0]->id]));
}

/**
 * @param  array<int, string>  $types
 */
function activityResultFill(Testable $page, string $operator, array $types): Testable
{
    return $page->fillForm(['type' => 'activity'])
        ->fillForm(['operator' => $operator])
        ->fillForm(['activity_types' => $types]);
}

/** @return array{rules: string, draft_rules: ?string} */
function activityResultStoredJson(Segment $segment): array
{
    return (array) DB::table('segments')->where('id', $segment->id)->selectRaw('rules::text as rules, draft_rules::text as draft_rules')->first();
}

it('matches the picked results', function (SegmentOperator $operator, ActivityType $type, array $results, ?int $days, array $expected) {
    activityResultBackground();

    $condition = activityResultCondition($operator, array_filter([
        'activity_types' => [$type->value],
        $type === ActivityType::Call ? 'call_results' : 'meeting_results' => array_column($results, 'value'),
        'days' => $days,
    ]));

    expect(activityResultMatches($condition))->toBe($expected);
})->with([
    'no answer ever' => [SegmentOperator::HasHadActivity, ActivityType::Call, [CallResult::NoAnswer], null, ['A', 'C']],
    'no answer in 30 days' => [SegmentOperator::HasHadActivity, ActivityType::Call, [CallResult::NoAnswer], 30, ['A']],
    'connected or no answer' => [SegmentOperator::HasHadActivity, ActivityType::Call, [CallResult::Connected, CallResult::NoAnswer], null, ['A', 'B', 'C']],
    'any result' => [SegmentOperator::HasHadActivity, ActivityType::Call, [], null, ['A', 'B', 'C', 'D']],
    'never connected' => [SegmentOperator::HasNotHadActivity, ActivityType::Call, [CallResult::Connected], null, ['A', 'C', 'D', 'E', 'F']],
    'no unanswered call in 30 days' => [SegmentOperator::HasNotHadActivity, ActivityType::Call, [CallResult::NoAnswer], 30, ['B', 'C', 'D', 'E', 'F']],
    'no-show meeting' => [SegmentOperator::HasHadActivity, ActivityType::Meeting, [MeetingResult::NoShow], null, ['F']],
    'never a no-show' => [SegmentOperator::HasNotHadActivity, ActivityType::Meeting, [MeetingResult::NoShow], null, ['A', 'B', 'C', 'D', 'E']],
]);

it('applies the result and the outcome to the same call', function () {
    $contact = activityResultContact('G');
    activityResultLog($contact, ActivityType::Call, CallResult::Connected);
    activityResultLog($contact, ActivityType::Call, null, outcome: ActivityOutcome::Positive);

    $value = ['activity_types' => ['call'], 'call_results' => ['connected']];

    expect(activityResultMatches(activityResultCondition(SegmentOperator::HasHadActivity, [...$value, 'outcome' => 'positive'])))->toBe([])
        ->and(activityResultMatches(activityResultCondition(SegmentOperator::HasHadActivity, $value)))->toBe(['G']);
});

it('counts only the calls linked to the contact', function () {
    $contact = activityResultContact('H');
    $deal = Deal::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $contact->id]);
    Activity::factory()->withCallResult(CallResult::NoAnswer)->create(['organization_id' => $this->org->id, 'contact_id' => null, 'deal_id' => $deal->id]);

    expect(activityResultMatches(activityResultCondition(SegmentOperator::HasHadActivity, ['activity_types' => ['call'], 'call_results' => ['no_answer']])))->toBe([]);
});

it('shows a result field only for a single call or meeting type', function (string $operator, array $types, ?string $shown) {
    $page = activityResultFill(activityResultAddWindow(activityResultSegment()), $operator, $types);

    foreach (['call_results', 'meeting_results'] as $field) {
        $field === $shown ? $page->assertFormFieldVisible($field) : $page->assertFormFieldHidden($field);
    }
})->with([
    'any type' => ['has_had_activity', [], null],
    'call' => ['has_had_activity', ['call'], 'call_results'],
    'call, has not had' => ['has_not_had_activity', ['call'], 'call_results'],
    'meeting' => ['has_not_had_activity', ['meeting'], 'meeting_results'],
    'meeting, has had' => ['has_had_activity', ['meeting'], 'meeting_results'],
    'two types' => ['has_had_activity', ['call', 'email'], null],
    'last activity' => ['last_activity_more_than_days_ago', ['call'], null],
]);

it('clears the picked result when the types change', function (string $type, string $field, string $result, array $newTypes) {
    activityResultFill(activityResultAddWindow(activityResultSegment()), 'has_had_activity', [$type])
        ->fillForm([$field => [$result]])
        ->fillForm(['activity_types' => $newTypes])
        ->assertSchemaStateSet([$field => []])
        ->fillForm(['activity_types' => [$type]])
        ->assertSchemaStateSet([$field => []]);
})->with([
    'call to call and email' => ['call', 'call_results', 'busy', ['call', 'email']],
    'meeting to note' => ['meeting', 'meeting_results', 'held', ['note']],
]);

it('clears the picked result when the operator changes', function (string $type, string $field, string $result) {
    activityResultFill(activityResultAddWindow(activityResultSegment()), 'has_had_activity', [$type])
        ->fillForm([$field => [$result]])
        ->fillForm(['operator' => 'has_not_had_activity'])
        ->assertSchemaStateSet([$field => []]);
})->with([
    'call' => ['call', 'call_results', 'busy'],
    'meeting' => ['meeting', 'meeting_results', 'held'],
]);

it('previews the count with the picked result', function (ActivityType $type, string $field, string $result) {
    activityResultBackground();

    activityResultFill(activityResultAddWindow(activityResultSegment()), 'has_had_activity', [$type->value])
        ->fillForm([$field => [$result]])
        ->assertMountedActionModalSee('This condition matches 1 contact.');
})->with([
    'call' => [ActivityType::Call, 'call_results', 'connected'],
    'meeting' => [ActivityType::Meeting, 'meeting_results', 'no_show'],
]);

it('stores the results, shows them again and keeps them when saved unchanged', function (string $type, string $field, array $results, string $sentence) {
    $segment = activityResultSegment();

    activityResultFill(activityResultAddWindow($segment), 'has_had_activity', [$type])
        ->fillForm([$field => array_column($results, 'value'), 'days' => 14])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $condition = $segment->fresh()->workingRules()->sole()->conditions[0];
    $stored = activityResultStoredJson($segment);

    expect($condition->value)->toEqual(['activity_types' => [$type], $field => array_column($results, 'value'), 'days' => 14])
        ->and(activityResultSentence($condition))->toBe($sentence);

    activityResultEditWindow($segment)
        ->assertSchemaStateSet([$field => $results])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(activityResultStoredJson($segment))->toBe($stored);
})->with([
    'call' => ['call', 'call_results', [CallResult::NoAnswer, CallResult::Busy], 'If the contact has had an activity of type Call with call result No answer, Busy in the last 14 days'],
    'meeting' => ['meeting', 'meeting_results', [MeetingResult::NoShow], 'If the contact has had an activity of type Meeting with meeting result No-show in the last 14 days'],
]);

it('reads a meeting result without a period', function () {
    expect(activityResultSentence(activityResultCondition(SegmentOperator::HasNotHadActivity, ['activity_types' => ['meeting'], 'meeting_results' => ['no_show']])))
        ->toBe('If the contact has not had an activity of type Meeting with meeting result No-show ever');
});

it('stores nothing new without a result', function (string $type) {
    $segment = activityResultSegment();

    activityResultFill(activityResultAddWindow($segment), 'has_had_activity', [$type])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($segment->fresh()->workingRules()->sole()->conditions[0]->value)->toBe(['activity_types' => [$type]]);
})->with(['call', 'meeting']);

it('keeps a published segment saved before this change as it was when opened and saved unchanged', function (SegmentOperator $operator, array $value) {
    activityResultBackground();
    activityResultLog(activityResultContact('I'), ActivityType::Call, null, 45, ActivityOutcome::Positive);
    $segment = activityResultSegment([activityResultCondition($operator, $value)], published: true);
    SyncSegmentMembership::dispatchSync($segment->id);
    $members = $segment->contacts()->orderBy('contacts.id')->pluck('contacts.id')->all();
    $rules = activityResultStoredJson($segment)['rules'];
    $version = $segment->fresh()->rules_version;

    activityResultEditWindow($segment)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    SyncSegmentMembership::dispatchSync($segment->id);

    expect($members)->not->toBe([])
        ->and(activityResultStoredJson($segment))->toBe(['rules' => $rules, 'draft_rules' => $rules])
        ->and($segment->fresh()->hasPendingChanges())->toBeFalse()
        ->and($segment->fresh()->rules_version)->toBe($version)
        ->and($segment->contacts()->orderBy('contacts.id')->pluck('contacts.id')->all())->toBe($members);
})->with('activity conditions saved before results');

it('keeps an unpublished segment saved before this change byte for byte when opened and saved unchanged', function (SegmentOperator $operator, array $value) {
    $segment = activityResultSegment([activityResultCondition($operator, $value)]);
    $stored = activityResultStoredJson($segment);

    activityResultEditWindow($segment)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(activityResultStoredJson($segment))->toBe($stored);
})->with('activity conditions saved before results');

dataset('activity conditions saved before results', [
    'call with outcome and days' => [SegmentOperator::HasHadActivity, ['activity_types' => ['call'], 'outcome' => 'positive', 'days' => 60]],
    'call ever' => [SegmentOperator::HasHadActivity, ['activity_types' => ['call']]],
    'never anything' => [SegmentOperator::HasNotHadActivity, []],
    'no recent meeting' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['meeting'], 'days' => 30]],
    'last call' => [SegmentOperator::LastActivityMoreThanDaysAgo, ['activity_types' => ['call'], 'days' => 30]],
    'two types' => [SegmentOperator::HasHadActivity, ['activity_types' => ['call', 'email']]],
]);

it('adds and removes a member of a published segment as the activity changes', function (ActivityType $type, CallResult|MeetingResult $wanted, CallResult|MeetingResult $other) {
    $contact = activityResultContact('J');
    $field = $type === ActivityType::Call ? 'call_result' : 'meeting_result';
    $segment = activityResultSegment();

    activityResultFill(activityResultAddWindow($segment), 'has_had_activity', [$type->value])
        ->fillForm([$field.'s' => [$wanted->value]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    activityResultEngine($segment)->callAction('publish');

    $count = fn (): int => $segment->contacts()->count();

    expect($segment->fresh()->is_published)->toBeTrue()->and($count())->toBe(0);

    Livewire::test(ViewContact::class, ['record' => $contact->id])
        ->callAction('logActivity', data: ['type' => $type, 'occurred_at' => '2026-06-10 10:00:00', $field => $wanted])
        ->assertHasNoActionErrors();

    expect($count())->toBe(1);

    $activity = Activity::query()->sole();
    $change = function (ActivityType $newType, CallResult|MeetingResult|null $result) use ($activity, $field, $count): int {
        $data = ['type' => $newType, 'occurred_at' => $activity->occurred_at, 'subject' => $activity->subject, $field => $newType === ActivityType::Note ? null : $result];

        expect(app(ActivityChanges::class)->update($activity->fresh(), $data, auth()->user()))->toBeTrue();

        return $count();
    };

    expect($change($type, $other))->toBe(0)
        ->and($change($type, $wanted))->toBe(1)
        ->and($change(ActivityType::Note, null))->toBe(0)
        ->and($change($type, $wanted))->toBe(1)
        ->and(app(ActivityChanges::class)->delete($activity->fresh(), $this->user))->toBeTrue()
        ->and($count())->toBe(0);
})->with([
    'call' => [ActivityType::Call, CallResult::NoAnswer, CallResult::Connected],
    'meeting' => [ActivityType::Meeting, MeetingResult::NoShow, MeetingResult::Held],
]);

it('keeps the published rules and members while the result is only in the draft', function () {
    activityResultBackground();
    $segment = activityResultSegment([activityResultCondition(SegmentOperator::HasHadActivity, ['activity_types' => ['call']])], published: true);
    SyncSegmentMembership::dispatchSync($segment->id);
    $members = $segment->contacts()->orderBy('name')->pluck('name')->all();
    $rules = activityResultStoredJson($segment)['rules'];

    activityResultEditWindow($segment)
        ->fillForm(['call_results' => ['no_answer']])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($members)->toBe(['A', 'B', 'C', 'D'])
        ->and(activityResultStoredJson($segment)['rules'])->toBe($rules)
        ->and($segment->contacts()->orderBy('name')->pluck('name')->all())->toBe($members)
        ->and($segment->fresh()->workingRules()->sole()->conditions[0]->value['call_results'])->toBe(['no_answer']);
});

it('refreshes a result condition hourly only when it has a period', function () {
    $value = ['activity_types' => ['call'], 'call_results' => ['busy']];

    expect(activityResultCondition(SegmentOperator::HasHadActivity, [...$value, 'days' => 30])->refreshFrequency())->toBe(SegmentRefreshFrequency::Hourly)
        ->and(activityResultCondition(SegmentOperator::HasHadActivity, $value)->refreshFrequency())->toBeNull();
});
