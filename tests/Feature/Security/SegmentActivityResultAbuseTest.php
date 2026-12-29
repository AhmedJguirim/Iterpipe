<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\MeetingResult;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Segments\Pages\SegmentRuleEngine;
use App\Jobs\SyncSegmentMembership;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\User;
use App\Services\Segments\SegmentConditionDescriber;
use App\Services\Segments\SegmentFieldCatalog;
use App\Services\Segments\SegmentQueryBuilder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.debug' => true]);

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Caller']);
    Activity::factory()->withCallResult(CallResult::Busy)->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id]);
    Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Silent']);
});

/** @param  array<int, SegmentConditionData>  $conditions */
function resultAbuseSegment(array $conditions = [], bool $published = false): Segment
{
    $factory = Segment::factory()->for(test()->org)->withRules([new SegmentRuleData('rule-1', 'Rule', $conditions)]);

    return ($published ? $factory->published() : $factory)->create();
}

function resultAbuseWindow(Segment $segment, ActivityType $type): Testable
{
    return Livewire::test(SegmentRuleEngine::class, ['record' => $segment->getRouteKey()])
        ->mountAction(TestAction::make('addCondition')->arguments(['rule' => 'rule-1']))
        ->fillForm(['type' => 'activity'])
        ->fillForm(['operator' => 'has_not_had_activity'])
        ->fillForm(['activity_types' => [$type->value]]);
}

test('a forged result is refused and no condition is stored', function (ActivityType $type, mixed $value, string $message) {
    $field = $type === ActivityType::Call ? 'call_results' : 'meeting_results';
    $label = $type === ActivityType::Call ? 'call result' : 'meeting result';
    $segment = resultAbuseSegment();

    $page = resultAbuseWindow($segment, $type)
        ->set("mountedActions.0.data.{$field}", $value)
        ->assertOk()
        ->callMountedAction()
        ->assertOk();

    $errors = collect($page->errors()->get("mountedActions.0.data.{$field}*"))->flatten()->all();

    expect($errors)->toContain(str_replace(':label', $label, $message))
        ->and($segment->fresh()->workingRules()->sole()->conditions)->toBe([]);
})->with([
    'unknown call result' => [ActivityType::Call, ['hacked'], 'The selected :label is invalid.'],
    'valid then unknown' => [ActivityType::Call, ['busy', 'hacked'], 'The selected :label is invalid.'],
    'a meeting result on calls' => [ActivityType::Call, ['held'], 'The selected :label is invalid.'],
    'nested array' => [ActivityType::Call, [['busy']], 'The selected :label is invalid.'],
    'scalar' => [ActivityType::Call, 'hacked', 'The :label field must be an array.'],
    'number' => [ActivityType::Call, 7, 'The :label field must be an array.'],
    'unknown meeting result' => [ActivityType::Meeting, ['hacked'], 'The selected :label is invalid.'],
    'a call result on meetings' => [ActivityType::Meeting, ['busy'], 'The selected :label is invalid.'],
]);

test('a result forged on the hidden field is not stored', function (ActivityType $type, string $hidden, string $value) {
    $segment = resultAbuseSegment();

    resultAbuseWindow($segment, $type)
        ->set("mountedActions.0.data.{$hidden}", [$value])
        ->callMountedAction()
        ->assertOk()
        ->assertHasNoFormErrors();

    expect($segment->fresh()->workingRules()->sole()->conditions[0]->value)->toBe(['activity_types' => [$type->value]]);
})->with([
    'meeting result on calls' => [ActivityType::Call, 'meeting_results', MeetingResult::Held->value],
    'call result on meetings' => [ActivityType::Meeting, 'call_results', CallResult::Busy->value],
    'call result on emails' => [ActivityType::Email, 'call_results', CallResult::Busy->value],
]);

test('a malformed stored result matches nobody and cannot be published', function (SegmentOperator $operator, array $value) {
    $condition = new SegmentConditionData('condition-1', SegmentConditionType::Activity, null, $operator, $value);
    $catalog = SegmentFieldCatalog::forOrganization($this->org->id);
    $segment = resultAbuseSegment([$condition]);

    expect($catalog->isConditionComplete($condition))->toBeFalse()
        ->and(SegmentQueryBuilder::forOrganization($this->org->id)->matching($segment->workingRules())->count())->toBe(0)
        ->and(SegmentQueryBuilder::forOrganization($this->org->id)->countConditions([$condition]))->toBe(0)
        ->and($segment->canBePublished())->toBeFalse()
        ->and((new SegmentConditionDescriber($catalog))->describe($condition)->toHtml())->toContain('If the contact');

    Livewire::test(SegmentRuleEngine::class, ['record' => $segment->getRouteKey()])
        ->assertOk()
        ->assertActionDisabled('publish')
        ->mountAction(TestAction::make('editCondition')->arguments(['rule' => 'rule-1', 'condition' => 'condition-1']))
        ->assertOk();

    $published = resultAbuseSegment([$condition], published: true);
    SyncSegmentMembership::dispatchSync($published->id);

    expect($published->contacts()->count())->toBe(0);
})->with([
    'unknown value' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call'], 'call_results' => ['x']]],
    'valid and unknown' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call'], 'call_results' => ['busy', 'x']]],
    'not a list' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call'], 'call_results' => 'busy']],
    'null item' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call'], 'call_results' => [null]]],
    'nested array' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call'], 'call_results' => [['busy']]]],
    'no types' => [SegmentOperator::HasNotHadActivity, ['call_results' => ['busy']]],
    'two types' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call', 'email'], 'call_results' => ['busy']]],
    'meeting result on calls' => [SegmentOperator::HasNotHadActivity, ['activity_types' => ['call'], 'meeting_results' => ['held']]],
    'call result on meetings' => [SegmentOperator::HasHadActivity, ['activity_types' => ['meeting'], 'call_results' => ['busy']]],
    'last activity' => [SegmentOperator::LastActivityMoreThanDaysAgo, ['activity_types' => ['call'], 'call_results' => ['busy'], 'days' => 1]],
]);

test('markup in a stored result is never printed', function (string $type, string $field, string $label) {
    $condition = new SegmentConditionData('condition-1', SegmentConditionType::Activity, null, SegmentOperator::HasHadActivity, ['activity_types' => [$type], $field => ['<b>x</b>']]);

    $sentence = (new SegmentConditionDescriber(SegmentFieldCatalog::forOrganization($this->org->id)))->describe($condition)->toHtml();

    expect($sentence)->not->toContain('<b>')
        ->and(strip_tags($sentence))->toContain("with {$label} Unknown");
})->with([
    'call' => ['call', 'call_results', 'call result'],
    'meeting' => ['meeting', 'meeting_results', 'meeting result'],
]);

test('a result condition never matches another organization', function () {
    $other = Contact::factory()->create(['name' => 'Elsewhere']);
    Activity::factory()->withCallResult(CallResult::Busy)->create(['organization_id' => $other->organization_id, 'contact_id' => $other->id]);
    $condition = new SegmentConditionData('condition-1', SegmentConditionType::Activity, null, SegmentOperator::HasHadActivity, ['activity_types' => ['call'], 'call_results' => ['busy']]);
    $segment = resultAbuseSegment([$condition], published: true);

    SyncSegmentMembership::dispatchSync($segment->id);

    expect($segment->contacts()->pluck('contacts.id')->all())->toBe([$this->contact->id])
        ->and(SegmentQueryBuilder::forOrganization($this->org->id)->countConditions([$condition]))->toBe(1);
});
