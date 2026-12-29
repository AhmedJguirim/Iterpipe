<?php

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Filament\Resources\Activities\ActivityResource;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Deals\DealResource;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\User;
use App\Services\Activities\ActivityChanges;
use App\Services\Contacts\ContactEraser;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-12-12 08:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'Europe/Paris']);

    $this->userWith = function (string $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role]);

        return $user;
    };

    $this->max = ($this->userWith)('member', 'Max');
    $this->ada = ($this->userWith)('admin', 'Ada');
    $this->vera = ($this->userWith)('viewer', 'Vera');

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

    $this->log = fn (array $attributes = []): Activity => Activity::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'deal_id' => null,
        'company_id' => null,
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

    $this->page = fn (): Testable => Livewire::test(ListActivities::class);

    $this->titles = fn (): array => sentFilamentNotifications()->map->getTitle()->all();
});

/**
 * The URL the cell of a column links to for one listed activity.
 */
function activityCellUrl(Testable $page, string $column, Activity $activity): ?string
{
    $record = $page->instance()->getTableRecords()->firstOrFail(fn (Activity $listed): bool => $listed->is($activity));

    return (clone $page->instance()->getTable()->getColumn($column))->record($record)->getUrl();
}

/**
 * @return list<int>
 */
function listedActivityIds(Testable $page): array
{
    return $page->instance()->getTableRecords()->pluck('id')->values()->all();
}

it('opens for every role with the menu item', function (string $role) {
    $this->actingAs($role === 'member' ? $this->max : match ($role) {
        'owner' => $this->owner,
        'admin' => $this->ada,
        'viewer' => $this->vera,
    });

    $this->get(ActivityResource::getUrl('index'))
        ->assertOk()
        ->assertSee('Activities')
        ->assertSeeHtml('href="'.ActivityResource::getUrl('index').'"');
})->with(['owner', 'admin', 'member', 'viewer']);

it('sits under Operations after Invoices and stays out of the global search', function () {
    expect(ActivityResource::getNavigationGroup())->toBe('Operations')
        ->and(ActivityResource::getNavigationSort())->toBe(9)
        ->and(ActivityResource::getNavigationLabel())->toBe('Activities')
        ->and(ActivityResource::canGloballySearch())->toBeFalse()
        ->and(array_keys(ActivityResource::getPages()))->toBe(['index'])
        ->and(($this->page)()->instance()->getCachedHeaderActions())->toBe([]);
});

it('lists every kind of activity newest first, the higher id first on equal times', function () {
    $a = ($this->log)(['occurred_at' => '2026-12-10 09:00:00']);
    $b = ($this->log)(['occurred_at' => '2026-12-11 09:00:00', 'contact_id' => null, 'deal_id' => $this->deal->id]);
    $c = ($this->log)(['occurred_at' => '2026-12-11 09:00:00', 'contact_id' => null, 'company_id' => $this->company->id]);

    ($this->page)()->assertCanSeeTableRecords([$c, $b, $a], inOrder: true);
});

it('shows what happened on a row, in the organization\'s time', function () {
    $call = ($this->log)(['occurred_at' => '2026-12-09 23:30:00', 'subject' => null, 'notes' => 'Asked for a quote']);

    ($this->page)()
        ->assertTableColumnStateSet('subject', 'Call', $call)
        ->assertTableColumnHasDescription('subject', 'Asked for a quote', $call)
        ->assertTableColumnFormattedStateSet('occurred_at', 'Dec 10, 2026 12:30 AM', $call)
        ->assertTableColumnStateSet('contact_id', 'Jane Doe', $call)
        ->assertTableColumnStateSet('user_id', 'Max', $call)
        ->assertTableColumnFormattedStateSet('type_detail', 'Connected', $call)
        ->assertSee(['Call', 'Asked for a quote', 'Dec 10, 2026 12:30 AM', 'Jane Doe', 'Max', 'Connected']);
});

it('shows the subject when there is one and shortens long notes', function () {
    $call = ($this->log)(['subject' => 'Budget', 'notes' => str_repeat('a', 130)]);

    ($this->page)()
        ->assertTableColumnStateSet('subject', 'Budget', $call)
        ->assertTableColumnHasDescription('subject', str_repeat('a', 120).'...', $call);
});

it('names the author', function (string $who, string $shown) {
    $paul = ($this->userWith)('member', 'Paul');
    $call = ($this->log)(['user_id' => match ($who) {
        'max' => $this->max->id,
        'paul' => $paul->id,
        'nobody' => null,
    }]);
    $this->org->members()->detach($paul);

    $page = ($this->page)()->assertSee($shown);

    expect($page->instance()->getTableRecords()->sole()->authorLabel())->toBe($who === 'nobody' ? null : $shown);

    if ($who !== 'nobody') {
        $page->assertTableColumnStateSet('user_id', $shown, $call);
    }
})->with([
    'a member' => ['max', 'Max'],
    'a former member' => ['paul', 'Paul (no longer a member)'],
    'no author' => ['nobody', 'No author'],
]);

it('keeps a deleted contact with a link that opens', function () {
    $call = ($this->log)();
    $this->contact->delete();

    $page = ($this->page)()->assertTableColumnStateSet('contact_id', 'Jane Doe (deleted)', $call);
    $url = activityCellUrl($page, 'contact_id', $call);

    expect($url)->toBe(ContactResource::getUrl('view', ['record' => $this->contact]));

    $this->get($url)->assertOk();
});

it('shows an erased contact by its stored name', function () {
    $other = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Rita Roe']);
    $call = ($this->log)(['contact_id' => $other->id, 'subject' => 'Private', 'notes' => 'Secret']);

    expect(app(ContactEraser::class)->erase($other, $this->owner))->toBeTrue();

    ($this->page)()
        ->assertTableColumnStateSet('contact_id', "Erased contact #{$other->id}", $call->refresh())
        ->assertTableColumnStateSet('subject', 'Call', $call)
        ->assertDontSee(['Rita Roe', 'Secret', "Erased contact #{$other->id} (deleted)"]);
});

it('keeps a deleted company with a link for who may edit it, and drops a deleted deal', function () {
    $onCompany = ($this->log)(['contact_id' => null, 'company_id' => $this->company->id]);
    $onBoth = ($this->log)(['deal_id' => $this->deal->id]);
    $this->company->delete();
    $this->deal->delete();

    $page = ($this->page)()
        ->assertTableColumnStateSet('company_id', 'Initech (deleted)', $onCompany)
        ->assertTableColumnStateSet('deal.title', null, $onBoth)
        ->assertCanSeeTableRecords([$onBoth]);

    $url = activityCellUrl($page, 'company_id', $onCompany);

    expect($url)->toBe(CompanyResource::getUrl('edit', ['record' => $this->company]));

    $this->get($url)->assertOk();
});

it('links the deal and the company for who may open them', function (string $who, bool $linksCompany) {
    $call = ($this->log)(['deal_id' => $this->deal->id, 'company_id' => $this->company->id]);
    $this->actingAs($this->{$who});

    $page = ($this->page)()->assertTableColumnStateSet('company_id', 'Initech', $call);

    expect(activityCellUrl($page, 'company_id', $call))->toBe($linksCompany ? CompanyResource::getUrl('edit', ['record' => $this->company]) : null)
        ->and(activityCellUrl($page, 'deal.title', $call))->toBe(DealResource::getUrl('view', ['record' => $this->deal]))
        ->and(activityCellUrl($page, 'contact_id', $call))->toBe(ContactResource::getUrl('view', ['record' => $this->contact]));
})->with([
    'a member' => ['max', true],
    'a viewer' => ['vera', false],
]);

it('opens nothing when a row is clicked', function () {
    $call = ($this->log)();
    $page = ($this->page)();

    expect($page->instance()->getTable()->getRecordUrl($call))->toBeNull()
        ->and($page->instance()->getTable()->getRecordAction($call))->toBeNull();
});

it('filters the list', function (string $filter) {
    $paul = ($this->userWith)('member', 'Paul');
    $other = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Other']);
    $note = ['type' => ActivityType::Note, 'call_result' => null, 'contact_id' => $other->id];

    [$matching, $missing, $value] = match ($filter) {
        'type' => [[[], ['type' => ActivityType::Meeting, 'call_result' => null]], [$note], [ActivityType::Call->value, ActivityType::Meeting->value]],
        'user_id' => [[[]], [['user_id' => $this->ada->id]], $this->max->id],
        'former author' => [[['user_id' => $paul->id]], [[]], $paul->id],
        'no_author' => [[['user_id' => null]], [[]], true],
        'contact_id', 'deleted contact_id' => [[[]], [$note], $this->contact->id],
        'deal_id' => [[['deal_id' => $this->deal->id]], [[]], $this->deal->id],
    };

    $expected = array_map($this->log, $matching);
    $others = array_map($this->log, $missing);
    $this->org->members()->detach($paul);

    if ($filter === 'deleted contact_id') {
        $this->contact->delete();
    }

    $page = ($this->page)()->assertCanSeeTableRecords([...$expected, ...$others]);

    match ($filter) {
        'former author' => $page->filterTable('user_id', $value),
        'deleted contact_id' => $page->filterTable('contact_id', $value),
        'no_author' => $page->filterTable('no_author'),
        default => $page->filterTable($filter, $value),
    };

    $page->assertCanSeeTableRecords($expected)->assertCanNotSeeTableRecords($others);
})->with(['type', 'user_id', 'former author', 'no_author', 'contact_id', 'deleted contact_id', 'deal_id']);

it('offers as author the members and the former members who logged something here', function () {
    $paul = ($this->userWith)('member', 'Paul');
    $silent = ($this->userWith)('member', 'Silent');
    $elsewhere = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Gina']);
    ($this->log)(['user_id' => $paul->id]);
    $this->org->members()->detach([$paul->id, $silent->id]);

    $options = ($this->page)()->instance()->getTable()->getFilter('user_id')->getOptions();

    expect($options[$this->max->id])->toBe('Max')
        ->and($options[$paul->id])->toBe('Paul (no longer a member)')
        ->and($options)->not->toHaveKey($silent->id)
        ->and($options)->not->toHaveKey($elsewhere->id);
});

it('offers deleted contacts and companies, not merged ones', function (string $filter, string $factory) {
    $model = ['contact_id' => Contact::class, 'company_id' => Company::class][$filter];
    $current = $filter === 'contact_id' ? $this->contact : $this->company;
    $gone = $model::factory()->create(['organization_id' => $this->org->id, 'name' => "Gone {$factory}"]);
    $merged = $model::factory()->create(['organization_id' => $this->org->id, 'name' => "Merged {$factory}"]);
    $merged->forceFill(['merged_into_id' => $current->id])->save();
    $merged->delete();
    $gone->delete();

    $page = ($this->page)();
    $options = $page->instance()->getTable()->getFiltersForm()->getComponentByStatePath("{$filter}.value", withHidden: true)->getOptions();

    expect($options[$current->id])->toBe($current->name)
        ->and($options[$gone->id])->toBe("Gone {$factory} (deleted)")
        ->and($options)->not->toHaveKey($merged->id);

    $page->filterTable($filter, $gone->id)
        ->assertSee(ucfirst($factory).": Gone {$factory} (deleted)");
})->with([
    'contacts' => ['contact_id', 'contact'],
    'companies' => ['company_id', 'company'],
]);

it('filters by company with the rule of the company feed', function () {
    $linked = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Linked']);
    $linked->companies()->attach($this->company);
    $gone = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Gone']);
    $gone->companies()->attach($this->company);
    $companyDeal = Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'company_id' => $this->company->id,
        'created_by' => $this->owner->id,
    ]);

    $onCompany = ($this->log)(['contact_id' => null, 'company_id' => $this->company->id]);
    $onDeal = ($this->log)(['contact_id' => null, 'deal_id' => $companyDeal->id]);
    $onContact = ($this->log)(['contact_id' => $linked->id]);
    $twice = ($this->log)(['contact_id' => $linked->id, 'company_id' => $this->company->id]);
    $unrelated = ($this->log)();
    $ofDeletedContact = ($this->log)(['contact_id' => $gone->id]);
    $gone->delete();

    $page = ($this->page)()
        ->filterTable('company_id', $this->company->id)
        ->assertCanSeeTableRecords([$onCompany, $onDeal, $onContact, $twice])
        ->assertCanNotSeeTableRecords([$unrelated, $ofDeletedContact])
        ->assertSee('Company: Initech');

    $feed = Livewire::test(CompanyActivityFeed::class, ['record' => $this->company])->set('hideSystemEvents', true)->viewData('activities');

    expect(listedActivityIds($page))->toBe(collect($feed->items())->pluck('id')->all())
        ->and(listedActivityIds($page))->toHaveCount(4);
});

it('explains under the company filter what it includes', function () {
    ($this->log)();

    ($this->page)()->assertSee('Includes the activities of its deals and contacts.');
});

it('counts days in the organization\'s timezone, both included', function () {
    $before = ($this->log)(['occurred_at' => '2026-12-09 22:59:59']);
    $first = ($this->log)(['occurred_at' => '2026-12-09 23:00:00']);
    $last = ($this->log)(['occurred_at' => '2026-12-10 22:59:59']);
    $after = ($this->log)(['occurred_at' => '2026-12-10 23:00:00']);

    $page = ($this->page)()
        ->filterTable('occurred_between', ['from' => '2026-12-10', 'until' => '2026-12-10'])
        ->assertCanSeeTableRecords([$first, $last])
        ->assertCanNotSeeTableRecords([$before, $after]);

    expect(collect($page->instance()->getTable()->getFilterIndicators())->map->getLabel()->all())
        ->toBe(['From Dec 10, 2026', 'Until Dec 10, 2026']);
});

it('warns when the dates are reversed', function () {
    ($this->log)();

    $page = ($this->page)()
        ->filterTable('occurred_between', ['from' => '2026-12-11', 'until' => '2026-12-10'])
        ->assertCountTableRecords(0);

    $warning = collect($page->instance()->getTable()->getFilterIndicators())->last();

    expect($warning->getLabel())->toBe('From is after Until — no activity can match')
        ->and($warning->getColor())->toBe('warning');
});

it('searches the subject and the notes', function () {
    $inSubject = ($this->log)(['subject' => 'Send quote', 'notes' => null]);
    $inNotes = ($this->log)(['subject' => 'Call back', 'notes' => 'Wants a quote']);
    $neither = ($this->log)(['subject' => 'Lunch', 'notes' => 'Nothing']);

    ($this->page)()
        ->searchTable('quote')
        ->assertCanSeeTableRecords([$inSubject, $inNotes])
        ->assertCanNotSeeTableRecords([$neither]);
});

it('edits an activity and writes only the editable columns', function () {
    $call = ($this->log)(['deal_id' => $this->deal->id, 'company_id' => $this->company->id]);
    ($this->log)(['subject' => 'Second']);
    $before = (array) DB::table('contact_activities')->find($call->id);

    ($this->page)()
        ->mountAction(TestAction::make('editActivity')->table($call))
        ->assertMountedActionModalSee(['Edit activity', 'Contact: Jane Doe · Deal: Retainer · Company: Initech', 'Save changes'])
        ->fillForm(['subject' => 'Kickoff call'])
        ->callMountedAction()
        ->assertHasNoErrors()
        ->assertActionNotMounted();

    $after = (array) DB::table('contact_activities')->find($call->id);
    $changed = array_keys(array_diff_assoc($after, $before));

    expect(($this->titles)())->toBe(['Activity updated'])
        ->and($after['subject'])->toBe('Kickoff call')
        ->and(array_diff($changed, ActivityChanges::EDITABLE))->toBe([])
        ->and($changed)->toBe(['subject']);
});

it('deletes an activity and writes one security line', function () {
    $call = ($this->log)();
    $log = fakeSecurityLog();

    ($this->page)()->callAction(TestAction::make('deleteActivity')->table($call))->assertCanNotSeeTableRecords([$call]);

    $entries = securityLogEntries($log);

    expect(($this->titles)())->toBe(['Activity deleted'])
        ->and(DB::table('contact_activities')->where('id', $call->id)->exists())->toBeFalse()
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('activity.deleted')
        ->and($entries[0]['context']['activity_id'])->toBe($call->id);
});

it('offers Edit and Delete to who may change the activity', function (string $who, array $allowed) {
    $activities = [
        'own call' => ($this->log)(),
        'note of Ada' => ($this->log)(['type' => ActivityType::Note, 'call_result' => null, 'user_id' => $this->ada->id]),
        'own email' => ($this->log)(['type' => ActivityType::Email, 'call_result' => null]),
    ];
    $this->actingAs($this->{$who});

    $page = ($this->page)();

    foreach ($activities as $name => $activity) {
        foreach (['editActivity', 'deleteActivity'] as $action) {
            in_array($name, $allowed, true)
                ? $page->assertActionVisible(TestAction::make($action)->table($activity))
                : $page->assertActionHidden(TestAction::make($action)->table($activity));
        }
    }
})->with([
    'the member' => ['max', ['own call']],
    'the admin' => ['ada', ['own call', 'note of Ada']],
    'the viewer' => ['vera', []],
]);

it('has no bulk action and no checkboxes', function () {
    ($this->log)();
    $this->actingAs($this->owner);

    $table = ($this->page)()->instance()->getTable();

    expect($table->getFlatBulkActions())->toBe([])
        ->and($table->isSelectionEnabled())->toBeFalse();
});

it('goes back a page when the only row of page 2 is deleted', function () {
    foreach (range(1, 10) as $hour) {
        ($this->log)(['occurred_at' => '2026-12-11 10:00:00', 'subject' => "Newer {$hour}"]);
    }
    $oldest = ($this->log)();
    $this->actingAs($this->ada);

    $page = ($this->page)()
        ->set('tableRecordsPerPage', 10)
        ->call('gotoPage', 2)
        ->assertCanSeeTableRecords([$oldest])
        ->callAction(TestAction::make('deleteActivity')->table($oldest));

    expect($page->instance()->getTablePage())->toBe(1)
        ->and(listedActivityIds($page))->toHaveCount(10);
});

it('goes back a page when an edit takes the only row of page 2 out of the filter', function () {
    foreach (range(1, 10) as $hour) {
        ($this->log)(['occurred_at' => '2026-12-11 10:00:00', 'subject' => "Newer {$hour}"]);
    }
    $oldest = ($this->log)();

    $page = ($this->page)()
        ->set('tableRecordsPerPage', 10)
        ->filterTable('type', [ActivityType::Call->value])
        ->call('gotoPage', 2)
        ->callAction(TestAction::make('editActivity')->table($oldest), ['type' => ActivityType::Meeting->value]);

    expect($oldest->refresh()->type)->toBe(ActivityType::Meeting)
        ->and($page->instance()->getTablePage())->toBe(1)
        ->and(listedActivityIds($page))->toHaveCount(10);
});

it('stays on page 2 while it still has a row', function () {
    foreach (range(1, 11) as $hour) {
        ($this->log)(['occurred_at' => '2026-12-11 10:00:00', 'subject' => "Newer {$hour}"]);
    }
    $oldest = ($this->log)();
    $this->actingAs($this->ada);

    $page = ($this->page)()
        ->set('tableRecordsPerPage', 10)
        ->call('gotoPage', 2)
        ->callAction(TestAction::make('deleteActivity')->table($oldest));

    expect($page->instance()->getTablePage())->toBe(2)
        ->and(listedActivityIds($page))->toHaveCount(1);
});

it('says an organization has no activity yet', function () {
    ($this->page)()->assertSee([
        'No activities yet',
        'Log a call, meeting or note from a contact, company or deal page.',
    ])->assertDontSee('No activities match these filters');
});

it('says nothing matches when a filter or a search leaves no row', function (string $narrowing) {
    ($this->log)();
    $page = ($this->page)();

    $narrowing === 'search'
        ? $page->searchTable('nothing like this')
        : $page->filterTable('type', [ActivityType::Meeting->value]);

    $page->assertSee(['No activities match these filters', 'Try adjusting or clearing the filters.'])
        ->assertDontSee('No activities yet');
})->with(['filter', 'search']);
