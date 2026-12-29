<?php

use App\Enums\ActivityType;
use App\Enums\DealStatus;
use App\Enums\TaskStatus;
use App\Filament\Resources\Activities\Pages\ListActivities;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\PipelineStage;
use App\Models\Task;
use App\Models\User;
use App\Services\Activities\TimelineEvent;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00:00', 'UTC'));

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olga Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->actingAs($this->owner);
    Filament::setTenant($this->org->refresh());

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);
    $this->company->contacts()->attach($this->contact);

    $this->dealOf = fn (array $attributes = []): Deal => Deal::factory()->inStage($attributes['stage'] ?? 'Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'company_id' => $this->company->id,
        'created_by' => $this->owner->id,
        ...collect($attributes)->except('stage')->all(),
    ]);

    $this->deal = ($this->dealOf)(['title' => 'Retainer']);

    $this->stage = fn (string $name): PipelineStage => DefaultPipeline::stagesOf($this->org->id)->firstWhere('name', $name);

    $this->at = function (string $utc): void {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    };

    $this->done = fn (string $title, string $utc, array $attributes = []): Task => Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->owner->id,
        'title' => $title,
        'status' => TaskStatus::Done,
        'completed_at' => $utc,
        ...$attributes,
    ]);

    $this->call = fn (string $subject, string $utc, array $attributes = []): Activity => Activity::factory()->type(ActivityType::Call)->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'deal_id' => $this->deal->id,
        'company_id' => $this->company->id,
        'user_id' => $this->owner->id,
        'subject' => $subject,
        'occurred_at' => $utc,
        ...$attributes,
    ]);

    $this->change = fn (Deal $deal, ?string $from, ?string $to, string $utc, array $attributes = []): DealStageChange => DealStageChange::factory()->create([
        'deal_id' => $deal->id,
        'from_pipeline_stage_id' => $from === null ? null : ($this->stage)($from)->id,
        'to_pipeline_stage_id' => $to === null ? null : ($this->stage)($to)->id,
        'changed_by' => $this->owner->id,
        'changed_at' => $utc,
        ...$attributes,
    ]);

    $this->creationRow = fn (Deal $deal): DealStageChange => $deal->stageChanges()->whereNull('from_pipeline_stage_id')->sole();

    $this->feed = fn (string $feed, mixed $record = null) => Livewire::test(match ($feed) {
        'contact' => ContactActivityFeed::class,
        'deal' => DealActivityFeed::class,
        'company' => CompanyActivityFeed::class,
    }, [
        'record' => $record ?? match ($feed) {
            'contact' => $this->contact,
            'deal' => $this->deal,
            'company' => $this->company,
        },
    ]);

    $this->keys = fn ($feed): array => collect($feed->viewData('activities')->items())
        ->map(fn (Activity|TimelineEvent $entry): string => $entry instanceof TimelineEvent ? $entry->key : "activity-{$entry->id}")
        ->all();

    $this->row = function ($feed, string $key): ?string {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$feed->html(), LIBXML_NOERROR);
        $node = (new DOMXPath($document))->query("//*[@data-timeline-event='{$key}']")->item(0);

        return $node === null ? null : trim(preg_replace('/\s+/', ' ', $node->textContent));
    };

    $this->pageName = fn (string $feed): string => $feed === 'company' ? 'activitiesPage' : 'page';
});

test('a deal created has one entry, without its creation stage row', function (string $feedName) {
    $feed = ($this->feed)($feedName);
    $key = "deal-created-{$this->deal->id}";
    $line = $feedName === 'deal' ? 'By Olga Owner' : 'Deal: Retainer · By Olga Owner';
    $href = 'href="'.DealResource::getUrl('view', ['record' => $this->deal]).'"';

    expect(($this->keys)($feed))->toBe([$key])
        ->and(($this->row)($feed, $key))->toBe("Deal created Mar 2, 2026 at 10:00 AM {$line}")
        ->and($feed->html())->toContain('wire:key="'.$key.'"');

    $feedName === 'deal' ? $feed->assertDontSeeHtml($href) : $feed->assertSeeHtml($href);
})->with(['contact', 'deal', 'company']);

test('a stage change and a completed task are merged with the activities by time', function (string $feedName) {
    ($this->at)('2026-03-02 11:00:00');
    DealStageMover::move($this->deal, ($this->stage)('Discovery'));
    $change = $this->deal->stageChanges()->whereNotNull('from_pipeline_stage_id')->sole();
    $call = ($this->call)('Intro', '2026-03-02 11:30:00');
    $task = ($this->done)('Send proposal', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id]);

    $feed = ($this->feed)($feedName);
    $line = $feedName === 'deal' ? 'By Olga Owner' : 'Deal: Retainer · By Olga Owner';

    expect(($this->keys)($feed))->toBe(["task-completed-{$task->id}", "activity-{$call->id}", "stage-changed-{$change->id}", "deal-created-{$this->deal->id}"])
        ->and($feed->viewData('activities')->total())->toBe(4)
        ->and(($this->row)($feed, "task-completed-{$task->id}"))->toBe("Task completed: Send proposal Mar 2, 2026 at 12:00 PM {$line}")
        ->and(($this->row)($feed, "stage-changed-{$change->id}"))->toStartWith('Deal moved from Lead to Discovery Mar 2, 2026 at 11:00 AM')
        ->and(($this->row)($feed, "stage-changed-{$change->id}"))->toEndWith('By Olga Owner');
})->with(['contact', 'deal', 'company']);

test('each page lists the events of its own records', function () {
    ($this->at)('2026-03-02 11:00:00');
    $private = ($this->dealOf)(['title' => 'Private', 'company_id' => null]);
    DealStageMover::move($private, ($this->stage)('Discovery'));
    $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Stone']);
    $bobOnDeal = ($this->done)('Bob task', '2026-03-02 12:00:00', ['contact_id' => $bob->id, 'deal_id' => $this->deal->id]);
    $bobAlone = ($this->done)('Bob alone', '2026-03-02 12:01:00', ['contact_id' => $bob->id]);
    $janeAlone = ($this->done)('Jane alone', '2026-03-02 12:02:00');
    $janeOnDeal = ($this->done)('Jane on deal', '2026-03-02 12:03:00', ['deal_id' => $this->deal->id]);
    $privateMove = $private->stageChanges()->whereNotNull('from_pipeline_stage_id')->sole();

    expect(($this->keys)(($this->feed)('contact')))->toBe([
        "task-completed-{$janeOnDeal->id}",
        "task-completed-{$janeAlone->id}",
        "stage-changed-{$privateMove->id}",
        "deal-created-{$private->id}",
        "deal-created-{$this->deal->id}",
    ])
        ->and(($this->keys)(($this->feed)('deal')))->toBe([
            "task-completed-{$janeOnDeal->id}",
            "task-completed-{$bobOnDeal->id}",
            "deal-created-{$this->deal->id}",
        ])
        ->and(($this->keys)(($this->feed)('company')))->toBe([
            "task-completed-{$janeOnDeal->id}",
            "task-completed-{$janeAlone->id}",
            "task-completed-{$bobOnDeal->id}",
            "deal-created-{$this->deal->id}",
        ])
        ->and(($this->keys)(($this->feed)('contact', $bob)))->toBe(["task-completed-{$bobAlone->id}", "task-completed-{$bobOnDeal->id}"]);

    $this->company->contacts()->detach($this->contact);

    expect(($this->keys)(($this->feed)('company')))->toBe([
        "task-completed-{$janeOnDeal->id}",
        "task-completed-{$bobOnDeal->id}",
        "deal-created-{$this->deal->id}",
    ]);

    $this->company->contacts()->attach($this->contact);
    expect(($this->keys)(($this->feed)('company')))->toContain("task-completed-{$janeAlone->id}");

    $this->contact->delete();

    expect(($this->keys)(($this->feed)('company')))->toBe([
        "task-completed-{$janeOnDeal->id}",
        "task-completed-{$bobOnDeal->id}",
        "deal-created-{$this->deal->id}",
    ]);
});

test('a soft-deleted company keeps its events', function () {
    $task = ($this->done)('Jane alone', '2026-03-02 12:00:00');
    $this->company->delete();

    expect(($this->keys)(($this->feed)('company')))->toBe(["task-completed-{$task->id}", "deal-created-{$this->deal->id}"]);
});

test('a move out of a stage that was deleted later stays', function () {
    ($this->at)('2026-03-02 11:00:00');
    DealStageMover::move($this->deal, ($this->stage)('Discovery'));
    $change = $this->deal->stageChanges()->whereNotNull('from_pipeline_stage_id')->sole();
    PipelineStage::query()->whereKey(($this->stage)('Lead')->id)->delete();

    $feed = ($this->feed)('deal');

    expect($change->refresh()->from_pipeline_stage_id)->toBeNull()
        ->and(($this->keys)($feed))->toBe(["stage-changed-{$change->id}", "deal-created-{$this->deal->id}"])
        ->and(($this->row)($feed, "stage-changed-{$change->id}"))->toStartWith('Deal moved to Discovery Mar 2');
});

test('a move into a stage that is gone says so', function () {
    $change = ($this->change)($this->deal, 'Lead', null, '2026-03-02 11:00:00');

    $feed = ($this->feed)('deal');

    expect(($this->row)($feed, "stage-changed-{$change->id}"))->toStartWith('Deal moved from Lead to a deleted stage Mar 2');
});

test('an imported won deal keeps its won date', function () {
    ($this->at)('2026-01-10 09:00:00');
    $deal = ($this->dealOf)(['title' => 'Imported', 'stage' => 'Won', 'status' => DealStatus::Won]);
    DealStageMover::backdateCreation($deal, CarbonImmutable::parse('2026-02-01 09:00:00', 'UTC'));
    $row = ($this->creationRow)($deal);

    $feed = ($this->feed)('deal', $deal);

    expect(($this->keys)($feed))->toBe(["stage-changed-{$row->id}", "deal-created-{$deal->id}"])
        ->and(($this->row)($feed, "stage-changed-{$row->id}"))->toStartWith('Deal moved to Won Feb 1, 2026 at 9:00 AM')
        ->and(($this->row)($feed, "deal-created-{$deal->id}"))->toStartWith('Deal created Jan 10, 2026 at 9:00 AM');
});

test('a deal without a creation date has no creation entry and breaks nothing', function (string $feedName) {
    ($this->at)('2026-03-02 11:00:00');
    DealStageMover::move($this->deal, ($this->stage)('Discovery'));
    $change = $this->deal->stageChanges()->whereNotNull('from_pipeline_stage_id')->sole();
    DB::table('deals')->where('id', $this->deal->id)->update(['created_at' => null]);

    expect(($this->keys)(($this->feed)($feedName)))->toBe(["stage-changed-{$change->id}"]);

    $this->get(DealResource::getUrl('view', ['record' => $this->deal]))->assertOk()->assertDontSee('Deal created');
})->with(['contact', 'deal', 'company']);

test('only a task that is done and not deleted has an entry, dated on its last completion', function (string $feedName) {
    $onDeal = ['deal_id' => $this->deal->id];
    Task::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->contact->id, 'title' => 'Waiting', ...$onDeal]);
    $reopened = ($this->done)('Reopened', '2026-03-02 11:00:00', $onDeal);
    $reopened->update(['status' => TaskStatus::Pending]);
    $deleted = ($this->done)('Binned', '2026-03-02 11:30:00', $onDeal);
    $deleted->delete();
    $restored = ($this->done)('Restored', '2026-03-02 11:45:00', $onDeal);
    $restored->delete();
    $restored->restore();
    $again = ($this->done)('Again', '2026-03-02 12:00:00', $onDeal);
    $again->update(['status' => TaskStatus::Pending]);
    ($this->at)('2026-03-02 14:00:00');
    $again->update(['status' => TaskStatus::Done]);

    $feed = ($this->feed)($feedName);

    expect(($this->keys)($feed))->toBe(["task-completed-{$again->id}", "task-completed-{$restored->id}", "deal-created-{$this->deal->id}"])
        ->and(($this->row)($feed, "task-completed-{$again->id}"))->toStartWith('Task completed: Again Mar 2, 2026 at 2:00 PM');
})->with(['contact', 'deal', 'company']);

test('a former member is named as one, and a deleted user is not named', function () {
    $fred = User::factory()->onboardingCompleted()->create(['name' => 'Fred Former']);
    $this->org->members()->attach($fred, ['role' => 'member']);
    ($this->at)('2026-03-02 11:00:00');
    $this->actingAs($fred);
    DealStageMover::move($this->deal, ($this->stage)('Discovery'));
    $this->actingAs($this->owner);
    $key = 'stage-changed-'.$this->deal->stageChanges()->whereNotNull('from_pipeline_stage_id')->sole()->id;

    expect(($this->row)(($this->feed)('deal'), $key))->toEndWith('11:00 AM By Fred Former');

    $this->org->members()->detach($fred);

    expect(($this->row)(($this->feed)('deal'), $key))->toEndWith('By Fred Former (no longer a member)');

    $fred->delete();
    $feed = ($this->feed)('deal');

    expect(($this->row)($feed, $key))->toBe('Deal moved from Lead to Discovery Mar 2, 2026 at 11:00 AM');
    $feed->assertDontSee('Deleted user')->assertDontSee('Fred Former');

    DB::table('deals')->where('id', $this->deal->id)->update(['created_by' => null]);

    expect(($this->row)(($this->feed)('deal'), "deal-created-{$this->deal->id}"))->toBe('Deal created Mar 2, 2026 at 10:00 AM');
});

test('the completer of a task is named, then named as a former member, then not at all once the account is deleted', function (string $feedName) {
    $fred = User::factory()->onboardingCompleted()->create(['name' => 'Fred Former']);
    $this->org->members()->attach($fred, ['role' => 'member']);
    $this->actingAs($fred);
    $task = ($this->done)('Send proposal', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id]);
    $this->actingAs($this->owner);
    $key = "task-completed-{$task->id}";
    $entry = 'Task completed: Send proposal Mar 2, 2026 at 12:00 PM';
    $deal = $feedName === 'deal' ? '' : ' Deal: Retainer';
    $by = $feedName === 'deal' ? ' By' : "{$deal} · By";

    expect(($this->row)(($this->feed)($feedName), $key))->toBe("{$entry}{$by} Fred Former");

    $this->org->members()->detach($fred);

    expect(($this->row)(($this->feed)($feedName), $key))->toBe("{$entry}{$by} Fred Former (no longer a member)");

    $fred->delete();
    $feed = ($this->feed)($feedName);

    expect(($this->row)($feed, $key))->toBe("{$entry}{$deal}");
    $feed->assertDontSee('Fred Former');
})->with(['contact', 'deal', 'company']);

test('a task without a completer names nobody, not even its owner or creator', function () {
    $task = ($this->done)('Old task', '2026-03-02 12:00:00', ['completed_by' => null, 'owner_id' => $this->owner->id]);

    expect(($this->row)(($this->feed)('contact'), "task-completed-{$task->id}"))->toBe('Task completed: Old task Mar 2, 2026 at 12:00 PM');
});

test('a merged contact keeps who completed its tasks', function () {
    $fred = User::factory()->onboardingCompleted()->create(['name' => 'Fred Former']);
    $this->org->members()->attach($fred, ['role' => 'member']);
    $this->actingAs($fred);
    $task = ($this->done)('Send proposal', '2026-03-02 12:00:00');
    $this->actingAs($this->owner);
    $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Stone']);

    app(ContactMerger::class)->merge($bob, Contact::findOrFail($this->contact->id), [], $this->owner);

    expect(DB::table('tasks')->where('id', $task->id)->value('completed_by'))->toBe($fred->id)
        ->and(($this->row)(($this->feed)('contact', $bob), "task-completed-{$task->id}"))->toEndWith('By Fred Former');
});

test('entries of equal time are ordered by kind, then by id', function (string $feedName) {
    $tie = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tie']);
    $tieCompany = Company::factory()->create(['organization_id' => $this->org->id]);
    $deal = ($this->dealOf)(['id' => 900700, 'contact_id' => $tie->id, 'company_id' => $tieCompany->id]);

    foreach ([900102, 900101, 900103] as $id) {
        ($this->call)("Call {$id}", '2026-03-02 10:00:00', ['id' => $id, 'contact_id' => $tie->id, 'deal_id' => $deal->id, 'company_id' => $tieCompany->id]);
    }

    ($this->done)('Tied', '2026-03-02 10:00:00', ['id' => 900900, 'contact_id' => $tie->id, 'deal_id' => $deal->id]);
    ($this->change)($deal, 'Lead', 'Discovery', '2026-03-02 10:00:00', ['id' => 900800]);

    DB::statement('SET LOCAL enable_indexscan = off');
    DB::statement('SET LOCAL enable_bitmapscan = off');

    $record = ['contact' => $tie, 'deal' => $deal, 'company' => $tieCompany][$feedName];

    expect(($this->keys)(($this->feed)($feedName, $record)))->toBe([
        'activity-900103',
        'activity-900102',
        'activity-900101',
        'task-completed-900900',
        'stage-changed-900800',
        'deal-created-900700',
    ]);
})->with(['contact', 'deal', 'company']);

test('every entry is on exactly one page', function (string $feedName) {
    $busy = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Busy']);
    $busyCompany = Company::factory()->create(['organization_id' => $this->org->id]);
    $busyCompany->contacts()->attach($busy);

    foreach ([900003, 900001, 900004, 900002] as $id) {
        ($this->dealOf)(['id' => $id, 'contact_id' => $busy->id, 'company_id' => $busyCompany->id]);
    }

    foreach ([7, 2, 11, 4, 9, 1, 12, 6, 3, 10, 5, 8] as $number) {
        $id = 900000 + $number;
        $deal = Deal::query()->findOrFail(900001 + $number % 4);

        ($this->call)("Call {$number}", '2026-03-02 10:00:00', ['id' => $id, 'contact_id' => $busy->id, 'deal_id' => null, 'company_id' => $busyCompany->id]);
        ($this->done)("Task {$number}", '2026-03-02 10:00:00', ['id' => $id, 'contact_id' => $busy->id]);
        ($this->change)($deal, 'Lead', 'Discovery', '2026-03-02 10:00:00', ['id' => $id]);
    }

    DB::statement('SET LOCAL enable_indexscan = off');
    DB::statement('SET LOCAL enable_bitmapscan = off');

    $expected = [
        ...array_map(fn (int $id): string => "activity-{$id}", range(900012, 900001)),
        ...array_map(fn (int $id): string => "task-completed-{$id}", range(900012, 900001)),
        ...array_map(fn (int $id): string => "stage-changed-{$id}", range(900012, 900001)),
        ...array_map(fn (int $id): string => "deal-created-{$id}", range(900004, 900001)),
    ];

    $feed = ($this->feed)($feedName, $feedName === 'contact' ? $busy : $busyCompany);
    $pages = [($this->keys)($feed)];

    foreach ([2, 3] as $page) {
        $feed->call('gotoPage', $page, ($this->pageName)($feedName));
        $pages[] = ($this->keys)($feed);
    }

    expect($feed->viewData('activities')->total())->toBe(40)
        ->and(array_map(count(...), $pages))->toBe([15, 15, 10])
        ->and(array_merge(...$pages))->toBe($expected);
})->with(['contact', 'company']);

test('the system events can be hidden and Clear brings them back', function (string $feedName) {
    ($this->done)('Send proposal', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id]);
    $call = ($this->call)('Intro', '2026-03-02 11:30:00');

    $feed = ($this->feed)($feedName)->assertDontSee('Clear')->assertSee('Hide system events');

    expect(($this->keys)($feed))->toHaveCount(3);

    $feed->set('hideSystemEvents', true)->assertSee('Clear');

    expect(($this->keys)($feed))->toBe(["activity-{$call->id}"])
        ->and($feed->viewData('activities')->total())->toBe(1);

    $feed->call('clearFilters')->assertSet('hideSystemEvents', false)->assertDontSee('Clear');

    expect(($this->keys)($feed))->toHaveCount(3);
})->with(['contact', 'deal', 'company']);

test('hiding the system events goes back to the first page', function (string $feedName) {
    foreach (range(1, 16) as $number) {
        ($this->call)("Call {$number}", '2026-03-02 11:00:00');
    }

    ($this->feed)($feedName)
        ->call('gotoPage', 2, ($this->pageName)($feedName))
        ->assertViewHas('activities', fn ($entries): bool => $entries->currentPage() === 2)
        ->set('hideSystemEvents', true)
        ->assertViewHas('activities', fn ($entries): bool => $entries->currentPage() === 1);
})->with(['contact', 'deal', 'company']);

test('a chosen type lists only those activities, and forged types choose nothing', function (string $feedName) {
    $task = ($this->done)('Send proposal', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id]);
    $call = ($this->call)('Intro', '2026-03-02 11:30:00');
    $all = ["task-completed-{$task->id}", "activity-{$call->id}", "deal-created-{$this->deal->id}"];

    $feed = ($this->feed)($feedName)->set('activityTypes', [ActivityType::Call->value]);

    expect(($this->keys)($feed))->toBe(["activity-{$call->id}"])
        ->and($feed->viewData('activities')->total())->toBe(1);

    $feed->set('activityTypes', ['nope']);

    expect(($this->keys)($feed))->toBe($all);
})->with(['contact', 'deal', 'company']);

test('the dates of the events are local days', function (string $kind, string $utc, bool $listed) {
    $this->org->update(['timezone' => 'Asia/Tokyo']);
    Filament::setTenant($this->org->refresh());
    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Tokyo']);

    $deal = function (string $createdAt) use ($contact): Deal {
        ($this->at)($createdAt);

        return ($this->dealOf)(['contact_id' => $contact->id]);
    };

    $key = match ($kind) {
        'activity' => 'activity-'.($this->call)('Edge', $utc, ['contact_id' => $contact->id, 'deal_id' => null, 'company_id' => null])->id,
        'deal created' => 'deal-created-'.$deal($utc)->id,
        'stage change' => 'stage-changed-'.($this->change)($deal('2026-01-01 00:00:00'), 'Lead', 'Discovery', $utc)->id,
        'task completed' => 'task-completed-'.($this->done)('Edge', $utc, ['contact_id' => $contact->id])->id,
    };

    $feed = ($this->feed)('contact', $contact);

    expect(($this->keys)($feed))->toContain($key);

    $feed->set('dateFrom', '2026-03-02')->set('dateTo', '2026-03-02');

    expect(($this->keys)($feed))->toBe($listed ? [$key] : [])
        ->and($feed->viewData('activities')->total())->toBe($listed ? 1 : 0);

    if ($kind !== 'activity' && $utc === '2026-03-01 15:00:00') {
        expect(($this->row)($feed, $key))->toContain('Mar 2, 2026 at 12:00 AM');
    }
})->with(['activity', 'deal created', 'stage change', 'task completed'])->with([
    'before the day' => ['2026-03-01 14:59:59', false],
    'first second' => ['2026-03-01 15:00:00', true],
    'last second' => ['2026-03-02 14:59:59', true],
    'after the day' => ['2026-03-02 15:00:00', false],
]);

test('deleting an activity stays on a page that still has an event', function () {
    $kickoff = ($this->call)('Kickoff', '2026-03-02 10:30:00');

    foreach (range(1, 15) as $number) {
        ($this->call)("Newer {$number}", '2026-03-02 11:00:00');
    }

    $feed = ($this->feed)('deal')
        ->call('gotoPage', 2, 'page')
        ->assertSee('Kickoff')
        ->mountAction('deleteActivity', ['activity' => $kickoff->id])
        ->callMountedAction()
        ->assertViewHas('activities', fn ($entries): bool => $entries->currentPage() === 2);

    expect(Activity::query()->find($kickoff->id))->toBeNull()
        ->and(($this->keys)($feed))->toBe(["deal-created-{$this->deal->id}"]);
});

test('a move of the deal shows on its open feed at once, on the first page', function () {
    foreach (range(1, 16) as $number) {
        ($this->call)("Call {$number}", '2026-03-02 09:00:00');
    }

    $feed = ($this->feed)('deal')->call('gotoPage', 2, 'page')->assertViewHas('activities', fn ($entries): bool => $entries->currentPage() === 2);

    ($this->at)('2026-03-02 11:00:00');
    DealStageMover::move($this->deal, ($this->stage)('Won'));

    $feed->dispatch('dealUpdated')
        ->assertViewHas('activities', fn ($entries): bool => $entries->currentPage() === 1)
        ->assertSee('Deal moved from Lead to Won');
});

test('a task that changes between the two queries is left out', function (string $change) {
    $gone = ($this->done)('Gone soon', '2026-03-02 12:00:00');
    $stays = ($this->done)('Stays', '2026-03-02 11:00:00');
    $changed = false;

    DB::listen(function (QueryExecuted $query) use (&$changed, $gone, $change): void {
        if ($changed || ! str_contains($query->sql, 'as "timeline"') || ! str_contains($query->sql, 'limit')) {
            return;
        }

        $changed = true;

        match ($change) {
            'deleted' => DB::table('tasks')->where('id', $gone->id)->delete(),
            'reopened' => DB::table('tasks')->where('id', $gone->id)->update(['status' => TaskStatus::Pending->value, 'completed_at' => null]),
            'binned' => DB::table('tasks')->where('id', $gone->id)->update(['deleted_at' => now()]),
        };
    });

    $feed = ($this->feed)('contact')->assertOk();

    expect($changed)->toBeTrue()
        ->and(($this->keys)($feed))->toBe(["task-completed-{$stays->id}", "deal-created-{$this->deal->id}"]);
})->with(['deleted', 'reopened', 'binned']);

test('a merged contact hands its events to the survivor', function () {
    $task = ($this->done)('Send proposal', '2026-03-02 12:00:00');
    $bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Stone']);
    $expected = ["task-completed-{$task->id}", "deal-created-{$this->deal->id}"];

    expect(($this->keys)(($this->feed)('contact')))->toBe($expected)
        ->and(($this->keys)(($this->feed)('contact', $bob)))->toBe([]);

    app(ContactMerger::class)->merge($bob, Contact::findOrFail($this->contact->id), [], $this->owner);

    expect(($this->keys)(($this->feed)('contact', $bob)))->toBe($expected)
        ->and(($this->keys)(($this->feed)('contact', Contact::withTrashed()->findOrFail($this->contact->id))))->toBe([]);
});

test('text blanked by an erasure does not come back through an event', function (bool $mergedFirst) {
    $onDeal = ($this->done)('Call Jane about surgery', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id, 'notes' => 'surgery notes']);
    $binned = ($this->done)('Binned surgery note', '2026-03-02 11:00:00', ['deal_id' => $this->deal->id]);
    $binned->delete();
    ($this->call)('About the surgery', '2026-03-02 11:30:00');

    ($this->feed)('contact')->assertSee('Call Jane about surgery');

    $subject = $this->contact;

    if ($mergedFirst) {
        $subject = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Stone']);
        app(ContactMerger::class)->merge($subject, Contact::findOrFail($this->contact->id), [], $this->owner);
    }

    expect(app(ContactEraser::class)->erase(Contact::findOrFail($subject->id), $this->owner))->toBeTrue();

    Task::withTrashed()->findOrFail($binned->id)->restore();

    $erased = Contact::withTrashed()->findOrFail($subject->id);

    foreach (['contact' => $erased, 'deal' => $this->deal->refresh(), 'company' => $this->company] as $feedName => $record) {
        $feed = ($this->feed)($feedName, $record);

        expect(($this->row)($feed, "task-completed-{$onDeal->id}"))->toStartWith('Task completed: Task of an erased contact')
            ->and(($this->row)($feed, "task-completed-{$binned->id}"))->toStartWith('Task completed: Task of an erased contact');

        $feed->assertDontSee('surgery')->assertDontSee('Jane Doe');
    }
})->with(['erased' => false, 'merged, then the survivor erased' => true]);

test('the events of a deleted deal are gone and its tasks stay on the contact', function () {
    ($this->at)('2026-03-02 11:00:00');
    DealStageMover::move($this->deal, ($this->stage)('Discovery'));
    $task = ($this->done)('Send proposal', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id]);

    expect(($this->keys)(($this->feed)('contact')))->toHaveCount(3);

    $this->deal->delete();
    $feed = ($this->feed)('contact');

    expect(($this->keys)($feed))->toBe(["task-completed-{$task->id}"])
        ->and(($this->row)($feed, "task-completed-{$task->id}"))->toBe('Task completed: Send proposal Mar 2, 2026 at 12:00 PM By Olga Owner');
});

test('the number of queries does not grow with the number of events', function (string $feedName) {
    $round = function (int $number): User {
        ($this->at)(sprintf('2026-03-03 %02d:00:00', $number));
        $user = User::factory()->onboardingCompleted()->create(['name' => "Round {$number} user"]);
        $this->org->members()->attach($user, ['role' => 'member']);
        $this->actingAs($user);
        $stage = PipelineStage::factory()->create([
            'organization_id' => $this->org->id,
            'pipeline_id' => ($this->stage)('Lead')->pipeline_id,
            'name' => "Round {$number}",
        ]);
        $deal = ($this->dealOf)(['title' => "Deal {$number}", 'created_by' => $user->id]);
        DealStageMover::move($this->deal, $stage);
        ($this->done)("Task {$number}", now()->toDateTimeString(), ['deal_id' => $this->deal->id]);
        ($this->done)("Other task {$number}", now()->toDateTimeString(), ['deal_id' => $deal->id]);
        ($this->call)("Call {$number}", now()->toDateTimeString(), ['user_id' => $user->id]);
        $this->actingAs($this->owner);

        return $user;
    };

    DB::table('deals')->where('id', $this->deal->id)->update(['created_at' => '2026-03-04 00:00:00']);
    DB::table('deal_stage_changes')->where('deal_id', $this->deal->id)->update(['changed_at' => '2026-03-04 00:00:00']);

    $onOnePage = match ($feedName) {
        'contact' => new class extends ContactActivityFeed
        {
            protected int $perPage = 100;
        },
        'deal' => new class extends DealActivityFeed
        {
            protected int $perPage = 100;
        },
        'company' => new class extends CompanyActivityFeed
        {
            protected int $perPage = 100;
        },
    };
    $record = ['contact' => $this->contact, 'deal' => $this->deal, 'company' => $this->company][$feedName];
    $render = fn () => Livewire::test($onOnePage::class, ['record' => $record]);

    $round(1);
    $round(2);
    $render();
    $small = queryCountOf($render);

    foreach (range(3, 9) as $number) {
        $last = $round($number);
    }

    $feed = null;
    $large = queryCountOf(function () use (&$feed, $render): void {
        $feed = $render();
    });

    expect($feed->viewData('activities')->hasPages())->toBeFalse()
        ->and($feed->viewData('activities')->total())->toBe($feedName === 'deal' ? 28 : 46)
        ->and($large)->toBe($small);
    $feed->assertSee("By {$last->name}");
})->with(['contact', 'deal', 'company']);

test('with the events shown, a company-only activity still has no context line of its own', function () {
    ($this->call)('Company note', '2026-03-02 11:00:00', ['contact_id' => null, 'deal_id' => null]);

    $feed = ($this->feed)('company');
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$feed->html(), LIBXML_NOERROR);
    $activities = (new DOMXPath($document))->query("//div[contains(@class, 'space-y-0')]/div[not(@data-timeline-event)]");

    expect($activities)->toHaveCount(1)
        ->and($activities->item(0)->textContent)->toContain('Company note')->not->toContain('Deal:')->not->toContain('Contact:')
        ->and(($this->row)($feed, "deal-created-{$this->deal->id}"))->toContain('Deal: Retainer');
});

test('rendering the feeds writes nothing and the Activities page lists only the logged activities', function () {
    ($this->done)('Send proposal', '2026-03-02 12:00:00', ['deal_id' => $this->deal->id]);
    $call = ($this->call)('Intro', '2026-03-02 11:30:00');

    foreach (['contact', 'deal', 'company'] as $feedName) {
        expect(($this->keys)(($this->feed)($feedName)))->toHaveCount(3);
    }

    expect(Activity::query()->count())->toBe(1);

    Livewire::test(ListActivities::class)->assertCanSeeTableRecords([$call])->assertCountTableRecords(1);
});
