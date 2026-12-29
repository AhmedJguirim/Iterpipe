<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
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
use App\Models\OwnerChange;
use App\Models\Task;
use App\Models\User;
use App\Services\Activities\TimelineEvent;
use App\Services\Contacts\ContactMerger;
use App\Services\Deals\DefaultPipeline;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olga Owner']);
    $this->org = $this->olga->personalOrganization();
    $this->org->update(['timezone' => 'UTC']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member']);
    $this->org->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->org->refresh());

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Doe']);
    $this->company = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Initech']);
    $this->company->contacts()->attach($this->contact);

    $this->dealOf = fn (string $title, array $attributes = []): Deal => Deal::factory()->inStage('Lead')->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'company_id' => $this->company->id,
        'created_by' => $this->olga->id,
        'title' => $title,
        ...$attributes,
    ]);
    $this->deal = ($this->dealOf)('Retainer');

    $this->changeOf = function (Contact|Company|Deal $record, string $utc, array $attributes = []): OwnerChange {
        $factory = OwnerChange::factory();
        $factory = match (true) {
            $record instanceof Company => $factory->forCompany($record),
            $record instanceof Deal => $factory->forDeal($record),
            default => $factory,
        };

        return $factory->create([
            ...($record instanceof Contact ? ['contact_id' => $record->id] : []),
            'type' => 'changed',
            'from_user_id' => $this->olga->id,
            'to_user_id' => $this->bob->id,
            'changed_by' => $this->olga->id,
            'changed_at' => $utc,
            ...$attributes,
        ]);
    };

    $this->feed = fn (string $feed, mixed $record = null) => Livewire::test(match ($feed) {
        'contact' => ContactActivityFeed::class,
        'deal' => DealActivityFeed::class,
        'company' => CompanyActivityFeed::class,
    }, ['record' => $record ?? ['contact' => $this->contact, 'deal' => $this->deal, 'company' => $this->company][$feed]]);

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

    $this->undate = function (): void {
        DB::table('deals')->update(['created_at' => '2026-01-01 00:00:00']);
        DB::table('deal_stage_changes')->update(['changed_at' => '2026-01-01 00:00:00']);
    };
});

test('each page lists the changes of its own records and of their deals, once', function () {
    $private = ($this->dealOf)('Private', ['company_id' => null]);
    $jane = ($this->changeOf)($this->contact, '2026-03-02 11:00:00');
    $initech = ($this->changeOf)($this->company, '2026-03-02 12:00:00');
    $retainer = ($this->changeOf)($this->deal, '2026-03-02 13:00:00');
    $privateChange = ($this->changeOf)($private, '2026-03-02 14:00:00');
    $key = fn (OwnerChange $change): string => "owner-changed-{$change->id}";

    $expected = [
        'contact' => [$key($privateChange), $key($retainer), $key($jane), "deal-created-{$private->id}", "deal-created-{$this->deal->id}"],
        'company' => [$key($retainer), $key($initech), "deal-created-{$this->deal->id}"],
        'deal' => [$key($retainer), "deal-created-{$this->deal->id}"],
    ];

    foreach ($expected as $feedName => $keys) {
        $feed = ($this->feed)($feedName);

        expect(($this->keys)($feed))->toBe($keys, $feedName)
            ->and($feed->viewData('activities')->total())->toBe(count($keys), $feedName);
    }
});

test('the text of a change', function (string $kind, ?string $from, ?string $to, string $after, string $expected) {
    $record = ['contact' => $this->contact, 'company' => $this->company, 'deal' => $this->deal][$kind];
    $change = ($this->changeOf)($record, '2026-03-02 11:00:00', [
        'type' => match (true) {
            $from === null => 'assigned',
            $to === null => 'removed',
            default => 'changed',
        },
        'from_user_id' => $from === null ? null : $this->{$from}->id,
        'to_user_id' => $to === null ? null : $this->{$to}->id,
    ]);

    match ($after) {
        'left' => $this->org->members()->detach($this->bob),
        'deleted' => $this->bob->delete(),
        'stays' => null,
    };

    $feeds = $kind === 'deal' ? ['contact', 'deal', 'company'] : [$kind];

    foreach ($feeds as $feedName) {
        $feed = ($this->feed)($feedName);
        $line = $kind === 'deal' && $feedName !== 'deal' ? 'Deal: Retainer · By Olga Owner' : 'By Olga Owner';
        $href = 'href="'.DealResource::getUrl('view', ['record' => $this->deal]).'"';

        expect(($this->row)($feed, "owner-changed-{$change->id}"))->toBe("{$expected} Mar 2, 2026 at 11:00 AM {$line}", $feedName)
            ->and($feed->html())->toContain('wire:key="owner-changed-'.$change->id.'"');
    }
})->with([
    'contact changed' => ['contact', 'olga', 'bob', 'stays', 'Contact owner changed from Olga Owner to Bob Member'],
    'company assigned' => ['company', null, 'bob', 'stays', 'Company owner set to Bob Member'],
    'deal removed' => ['deal', 'olga', null, 'stays', 'Deal owner removed, was Olga Owner'],
    'to a former member' => ['contact', 'olga', 'bob', 'left', 'Contact owner changed from Olga Owner to Bob Member (no longer a member)'],
    'from a former member' => ['contact', 'bob', 'olga', 'left', 'Contact owner changed from Bob Member (no longer a member) to Olga Owner'],
    'to a deleted user' => ['contact', 'olga', 'bob', 'deleted', 'Contact owner changed from Olga Owner to a deleted user'],
    'from a deleted user' => ['contact', 'bob', 'olga', 'deleted', 'Contact owner changed from a deleted user to Olga Owner'],
    'assigned to a deleted user' => ['company', null, 'bob', 'deleted', 'Company owner set to a deleted user'],
    'removed from a deleted user' => ['deal', 'bob', null, 'deleted', 'Deal owner removed, was a deleted user'],
]);

test('a change of the page record links no deal, a change of a deal links it', function (string $feedName) {
    $href = 'href="'.DealResource::getUrl('view', ['record' => $this->deal]).'"';
    DB::table('deals')->where('id', $this->deal->id)->update(['created_at' => null]);
    DB::table('deal_stage_changes')->delete();
    $own = ($this->changeOf)($feedName === 'contact' ? $this->contact : $this->company, '2026-03-02 11:00:00');

    ($this->feed)($feedName)->assertDontSeeHtml($href);

    ($this->changeOf)($this->deal, '2026-03-02 12:00:00');

    ($this->feed)($feedName)->assertSeeHtml($href);

    $entry = collect(($this->feed)($feedName)->viewData('activities')->items())
        ->firstWhere('key', "owner-changed-{$own->id}");

    expect($entry->deal)->toBeNull()
        ->and($entry->icon)->toBe(Heroicon::OutlinedUserCircle);
})->with(['contact', 'company']);

test('the author is named as the other events do', function () {
    $without = ($this->changeOf)($this->contact, '2026-03-02 11:00:00', ['changed_by' => null]);
    $former = ($this->changeOf)($this->contact, '2026-03-02 12:00:00', ['changed_by' => $this->bob->id, 'to_user_id' => $this->olga->id]);
    $this->org->members()->detach($this->bob);
    $feed = ($this->feed)('contact');

    expect(($this->row)($feed, "owner-changed-{$without->id}"))->toBe('Contact owner changed from Olga Owner to Bob Member (no longer a member) Mar 2, 2026 at 11:00 AM')
        ->and(($this->row)($feed, "owner-changed-{$former->id}"))->toEndWith('Mar 2, 2026 at 12:00 PM By Bob Member (no longer a member)');
});

test('entries of the same second are ordered by kind', function (string $feedName) {
    $stage = fn (string $name): int => DefaultPipeline::stagesOf($this->org->id)->firstWhere('name', $name)->id;
    $activity = Activity::factory()->type(ActivityType::Call)->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'deal_id' => $this->deal->id,
        'company_id' => $this->company->id,
        'user_id' => $this->olga->id,
        'occurred_at' => '2026-03-02 10:00:00',
    ]);
    $task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'deal_id' => $this->deal->id,
        'created_by' => $this->olga->id,
        'status' => TaskStatus::Done,
        'completed_at' => '2026-03-02 10:00:00',
    ]);
    $move = DealStageChange::factory()->create([
        'deal_id' => $this->deal->id,
        'from_pipeline_stage_id' => $stage('Lead'),
        'to_pipeline_stage_id' => $stage('Discovery'),
        'changed_at' => '2026-03-02 10:00:00',
    ]);
    $owner = ($this->changeOf)($this->deal, '2026-03-02 10:00:00');

    expect(($this->keys)(($this->feed)($feedName)))->toBe([
        "activity-{$activity->id}",
        "task-completed-{$task->id}",
        "stage-changed-{$move->id}",
        "owner-changed-{$owner->id}",
        "deal-created-{$this->deal->id}",
    ]);
})->with(['contact', 'deal', 'company']);

test('changes of one second are ordered by id, whatever record they are of', function (string $feedName, bool $ownIsNewer) {
    $record = $feedName === 'contact' ? $this->contact : $this->company;
    $own = ($this->changeOf)($record, '2026-03-02 11:00:00', ['id' => $ownIsNewer ? 900002 : 900001]);
    $deal = ($this->changeOf)($this->deal, '2026-03-02 11:00:00', ['id' => $ownIsNewer ? 900001 : 900002]);

    expect(($this->keys)(($this->feed)($feedName)))->toBe(['owner-changed-900002', 'owner-changed-900001', "deal-created-{$this->deal->id}"]);
})->with(['contact', 'company'])->with(['own newer' => true, 'deal newer' => false]);

test('the changes are hidden with the system events and by a chosen type', function (string $feedName) {
    $record = ['contact' => $this->contact, 'deal' => $this->deal, 'company' => $this->company][$feedName];
    $change = ($this->changeOf)($record, '2026-03-02 11:00:00');
    ($this->changeOf)($this->deal, '2026-03-02 12:00:00');
    $call = Activity::factory()->type(ActivityType::Call)->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'deal_id' => $this->deal->id,
        'company_id' => $this->company->id,
        'user_id' => $this->olga->id,
        'occurred_at' => '2026-03-02 09:00:00',
    ]);
    $feed = ($this->feed)($feedName);
    $all = ($this->keys)($feed);

    expect($all)->toContain("owner-changed-{$change->id}");

    $feed->set('hideSystemEvents', true);

    expect(($this->keys)($feed))->toBe(["activity-{$call->id}"])
        ->and($feed->viewData('activities')->total())->toBe(1);

    $feed->set('hideSystemEvents', false)->set('activityTypes', [ActivityType::Call->value]);

    expect(($this->keys)($feed))->toBe(["activity-{$call->id}"])
        ->and($feed->viewData('activities')->total())->toBe(1);

    $feed->set('activityTypes', []);

    expect(($this->keys)($feed))->toBe($all);
})->with(['contact', 'deal', 'company']);

test('the dates of the changes are local days', function (string $feedName, string $source, string $utc, bool $listed) {
    $this->org->update(['timezone' => 'Asia/Tokyo']);
    Filament::setTenant($this->org->refresh());
    ($this->undate)();
    $record = $source === 'deal' ? $this->deal : ($feedName === 'contact' ? $this->contact : $this->company);
    $key = 'owner-changed-'.($this->changeOf)($record, $utc)->id;
    $feed = ($this->feed)($feedName);

    expect(($this->keys)($feed))->toContain($key);

    $feed->set('dateFrom', '2026-03-02')->set('dateTo', '2026-03-02');

    expect(($this->keys)($feed))->toBe($listed ? [$key] : [])
        ->and($feed->viewData('activities')->total())->toBe($listed ? 1 : 0);
})->with([
    'contact, own' => ['contact', 'own'],
    'contact, deal' => ['contact', 'deal'],
    'company, own' => ['company', 'own'],
    'company, deal' => ['company', 'deal'],
    'deal' => ['deal', 'deal'],
])->with([
    'before the day' => ['2026-03-01 14:59:59', false],
    'first second' => ['2026-03-01 15:00:00', true],
    'last second' => ['2026-03-02 14:59:59', true],
    'after the day' => ['2026-03-02 15:00:00', false],
]);

test('changes of equal time are each on exactly one page', function (string $feedName) {
    $record = $feedName === 'contact' ? $this->contact : $this->company;
    $ownIds = [];
    $dealIds = [];

    foreach (range(900001, 900034) as $id) {
        $own = count($ownIds) < 20 && ($id % 2 === 0 || count($dealIds) >= 14);
        ($this->changeOf)($own ? $record : $this->deal, '2026-03-02 11:00:00', ['id' => $id]);
        $own ? $ownIds[] = $id : $dealIds[] = $id;
    }

    expect($ownIds)->toHaveCount(20)->and($dealIds)->toHaveCount(14);

    $feed = ($this->feed)($feedName);
    $pages = [($this->keys)($feed)];

    foreach ([2, 3] as $page) {
        $feed->call('gotoPage', $page, ($this->pageName)($feedName));
        $pages[] = ($this->keys)($feed);
    }

    expect($feed->viewData('activities')->total())->toBe(35)
        ->and(array_map(count(...), $pages))->toBe([15, 15, 5])
        ->and(array_merge(...$pages))->toBe([
            ...array_map(fn (int $id): string => "owner-changed-{$id}", range(900034, 900001)),
            "deal-created-{$this->deal->id}",
        ]);
})->with(['contact', 'company']);

test('after a contact merge the survivor lists its own changes and those of the moved deals', function () {
    $survivor = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Stone']);
    $losers = ($this->changeOf)($this->contact, '2026-03-02 11:00:00');
    $survivors = ($this->changeOf)($survivor, '2026-03-02 12:00:00');
    $dealChange = ($this->changeOf)($this->deal, '2026-03-02 13:00:00');
    $loser = Contact::findOrFail($this->contact->id);

    app(ContactMerger::class)->merge($survivor, $loser, [], $this->olga);

    expect(($this->keys)(($this->feed)('contact', $survivor)))->toBe(["owner-changed-{$dealChange->id}", "owner-changed-{$survivors->id}", "deal-created-{$this->deal->id}"])
        ->and(($this->keys)(($this->feed)('contact', Contact::withTrashed()->findOrFail($loser->id))))->toBe(["owner-changed-{$losers->id}"]);
});

test('the number of queries does not grow with the number of changes', function (string $feedName) {
    $record = $feedName === 'contact' ? $this->contact : $this->company;
    $round = function (int $number) use ($feedName, $record): void {
        $users = User::factory()->count(3)->onboardingCompleted()->create();

        foreach ($users as $user) {
            $this->org->members()->attach($user, ['role' => OrganizationRole::Member->value]);
        }

        $deal = $feedName === 'deal' ? $this->deal : ($this->dealOf)("Deal {$number}");
        $who = ['from_user_id' => $users[0]->id, 'to_user_id' => $users[1]->id, 'changed_by' => $users[2]->id];
        ($this->changeOf)($deal, sprintf('2026-03-03 %02d:00:00', $number), $who);

        if ($feedName !== 'deal' && $number === 1) {
            ($this->changeOf)($record, '2026-03-03 00:00:00', $who);
        }
    };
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
    $render = fn () => Livewire::test($onOnePage::class, ['record' => ['contact' => $this->contact, 'deal' => $this->deal, 'company' => $this->company][$feedName]]);

    $round(1);
    $round(2);
    $render();
    $small = queryCountOf($render);

    foreach (range(3, 9) as $number) {
        $round($number);
    }

    $feed = null;
    $large = queryCountOf(function () use (&$feed, $render): void {
        $feed = $render();
    });

    expect($feed->viewData('activities')->hasPages())->toBeFalse()
        ->and(collect(($this->keys)($feed))->filter(fn (string $key): bool => str_starts_with($key, 'owner-changed-')))->toHaveCount($feedName === 'deal' ? 9 : 10)
        ->and($large)->toBe($small);
})->with(['contact', 'deal', 'company']);

test('no other list shows the changes, and none becomes an activity', function () {
    $this->contact->update(['owner_id' => $this->bob->id]);
    $this->deal->update(['owner_id' => $this->bob->id]);

    expect(OwnerChange::query()->count())->toBe(2)
        ->and(Activity::query()->count())->toBe(0);

    Livewire::test(ListActivities::class)
        ->assertOk()
        ->assertCountTableRecords(0)
        ->assertDontSee('owner changed')
        ->assertDontSee('owner set');
});
