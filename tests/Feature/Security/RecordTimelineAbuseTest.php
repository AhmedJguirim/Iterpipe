<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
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
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

beforeEach(function () {
    config(['app.debug' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-03-02 10:00:00', 'UTC'));

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olga Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->stage = fn (string $name, ?int $organizationId = null): PipelineStage => DefaultPipeline::stagesOf($organizationId ?? $this->org->id)->firstWhere('name', $name);

    $this->records = function (User $user, int $organizationId, string $prefix): array {
        $contact = Contact::factory()->create(['organization_id' => $organizationId, 'name' => "{$prefix} contact"]);
        $company = Company::factory()->create(['organization_id' => $organizationId, 'name' => "{$prefix} company"]);
        $company->contacts()->attach($contact);
        $deal = Deal::factory()->inStage('Lead')->create([
            'organization_id' => $organizationId,
            'contact_id' => $contact->id,
            'company_id' => $company->id,
            'created_by' => $user->id,
            'title' => "{$prefix} deal",
        ]);
        $change = DealStageChange::factory()->create([
            'deal_id' => $deal->id,
            'organization_id' => $organizationId,
            'from_pipeline_stage_id' => ($this->stage)('Lead', $organizationId)->id,
            'to_pipeline_stage_id' => ($this->stage)('Discovery', $organizationId)->id,
            'changed_by' => $user->id,
            'changed_at' => '2026-03-02 11:00:00',
        ]);
        $task = Task::factory()->create([
            'organization_id' => $organizationId,
            'contact_id' => $contact->id,
            'deal_id' => $deal->id,
            'created_by' => $user->id,
            'title' => "{$prefix} task",
            'status' => TaskStatus::Done,
            'completed_at' => '2026-03-02 12:00:00',
            'completed_by' => $user->id,
        ]);

        return compact('contact', 'company', 'deal', 'change', 'task');
    };

    $this->ours = ($this->records)($this->owner, $this->org->id, 'Acme');
    $this->eventKeys = ["task-completed-{$this->ours['task']->id}", "stage-changed-{$this->ours['change']->id}", "deal-created-{$this->ours['deal']->id}"];

    $this->globexOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Globex Gary']);
    $this->globex = $this->globexOwner->personalOrganization();

    $this->feed = fn (string $feed, mixed $record = null) => Livewire::test(match ($feed) {
        'contact' => ContactActivityFeed::class,
        'deal' => DealActivityFeed::class,
        'company' => CompanyActivityFeed::class,
    }, ['record' => $record ?? $this->ours[$feed]]);

    $this->keys = fn ($feed): array => collect($feed->viewData('activities')->items())
        ->map(fn (Activity|TimelineEvent $entry): string => $entry instanceof TimelineEvent ? $entry->key : "activity-{$entry->id}")
        ->all();
});

test('the records of another organization never show their events', function (string $feedName) {
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');

    $feed = ($this->feed)($feedName, $theirs[$feedName]);

    expect(($this->keys)($feed))->toBe([])
        ->and($feed->viewData('activities')->total())->toBe(0);
    $feed->assertDontSee('Globex');

    Filament::setTenant($this->globex);
    $this->actingAs($this->globexOwner);

    expect(($this->keys)(($this->feed)($feedName, $theirs[$feedName])))->toHaveCount(3);
})->with(['contact', 'deal', 'company']);

test('rows of another organization that point at our records stay out of every source', function (string $feedName) {
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');

    DB::table('deals')->where('id', $theirs['deal']->id)->update(['contact_id' => $this->ours['contact']->id, 'company_id' => $this->ours['company']->id]);
    DB::table('tasks')->where('id', $theirs['task']->id)->update(['contact_id' => $this->ours['contact']->id]);
    Task::factory()->create([
        'organization_id' => $this->globex->id,
        'contact_id' => $this->ours['contact']->id,
        'deal_id' => $this->ours['deal']->id,
        'created_by' => $this->globexOwner->id,
        'title' => 'Globex planted task',
        'status' => TaskStatus::Done,
        'completed_at' => '2026-03-02 13:00:00',
    ]);
    DealStageChange::factory()->create([
        'deal_id' => $this->ours['deal']->id,
        'organization_id' => $this->globex->id,
        'from_pipeline_stage_id' => ($this->stage)('Lead', $this->globex->id)->id,
        'to_pipeline_stage_id' => ($this->stage)('Won', $this->globex->id)->id,
        'changed_at' => '2026-03-02 13:00:00',
    ]);

    $feed = ($this->feed)($feedName);

    expect(($this->keys)($feed))->toBe($this->eventKeys)
        ->and($feed->viewData('activities')->total())->toBe(3);
    $feed->assertDontSee('Globex');
})->with(['contact', 'deal', 'company']);

test('every branch of the merged query names our organization', function (string $feedName) {
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        if (str_contains($query->sql, 'as "timeline"')) {
            $sql[] = [$query->sql, $query->bindings];
        }
    });

    ($this->feed)($feedName);

    expect($sql)->not->toBeEmpty();

    foreach ($sql as [$statement, $bindings]) {
        $branches = explode(' union all ', $statement);

        $tables = ['contact_activities', 'deals', 'deal_stage_changes', 'owner_changes', 'tasks', ...($feedName === 'deal' ? [] : ['owner_changes'])];

        expect($branches)->toHaveCount(count($tables));

        foreach ($tables as $index => $table) {
            expect($branches[$index])->toContain('"'.$table.'"."organization_id" = ?');
        }

        expect(array_keys($bindings, $this->globex->id, true))->toBe([]);
    }
})->with(['contact', 'deal', 'company']);

test('names of stages and deals of another organization are never read', function () {
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');
    $secretStage = ($this->stage)('Lead', $this->globex->id);
    $secretStage->update(['name' => 'Globex secret stage']);
    DB::table('deal_stage_changes')->where('id', $this->ours['change']->id)->update(['to_pipeline_stage_id' => $secretStage->id]);
    DB::table('tasks')->where('id', $this->ours['task']->id)->update(['deal_id' => $theirs['deal']->id]);

    $feed = ($this->feed)('contact');

    expect(($this->keys)($feed))->toBe($this->eventKeys);
    $feed->assertSee('Deal moved from Lead to a deleted stage')->assertDontSee('Globex');
});

test('an id sent for the record of the feed is ignored', function (string $feedName) {
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');

    $feed = ($this->feed)($feedName)->set('record', $theirs[$feedName]->id)->assertOk()->assertDontSee('Globex');

    expect($feed->instance()->record->getKey())->toBe($this->ours[$feedName]->id)
        ->and(($this->keys)($feed))->toBe($this->eventKeys);
})->with(['contact', 'deal', 'company']);

test('a sub-key of the record of the feed is refused', function (string $feedName, string $property) {
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');

    ($this->feed)($feedName)->set($property, $theirs[$feedName]->id)->assertStatus(419);
})->with(['contact', 'deal', 'company'])->with(['record.id', 'record.key']);

test('forged values of hideSystemEvents show the events', function (string $feedName, mixed $value) {
    $feed = ($this->feed)($feedName)->set('hideSystemEvents', $value)->assertOk();

    expect(($this->keys)($feed))->toBe($this->eventKeys);
})->with(['contact', 'deal', 'company'])->with([
    'text' => ['x'],
    'number' => [1],
    'text true' => ['true'],
    'null' => [null],
    'array' => [['x']],
    'nested array' => [[[true]]],
]);

test('a sub-key of hideSystemEvents is refused', function (string $feedName) {
    ($this->feed)($feedName)->set('hideSystemEvents.0', true)->assertStatus(419);
})->with(['contact', 'deal', 'company']);

test('an event cannot be edited or deleted', function (string $feedName, string $action, string $event) {
    $record = $this->ours[$event];

    if ($event === 'deal') {
        $record = Deal::factory()->inStage('Lead')->create([
            'id' => 900500,
            'organization_id' => $this->org->id,
            'contact_id' => $this->ours['contact']->id,
            'company_id' => $this->ours['company']->id,
            'created_by' => $this->owner->id,
        ]);
    } else {
        DB::table($record->getTable())->where('id', $record->id)->update(['id' => 900500]);
    }

    $before = (array) DB::table($record->getTable())->find(900500);

    $feed = ($this->feed)($feedName);
    $feed->assertDontSeeHtml("mountAction('editActivity'")->assertDontSeeHtml("mountAction('deleteActivity'");

    $feed->call('mountAction', $action, ['activity' => 900500])->assertActionNotMounted()->call('callMountedAction');

    expect(collect(sentFilamentNotifications())->map->getTitle()->all())->toContain('This activity can no longer be changed')
        ->and((array) DB::table($record->getTable())->find(900500))->toBe($before);
})->with(['contact', 'deal', 'company'])->with(['editActivity', 'deleteActivity'])->with(['change', 'task', 'deal']);

test('the name of an event never opens the activity with the same number', function (string $feedName, string $action, string $prefix) {
    $activity = Activity::factory()->type(ActivityType::Call)->create([
        'id' => 900600,
        'organization_id' => $this->org->id,
        'contact_id' => $this->ours['contact']->id,
        'deal_id' => $this->ours['deal']->id,
        'company_id' => $this->ours['company']->id,
        'user_id' => $this->owner->id,
        'subject' => 'Same number',
    ]);
    $before = (array) DB::table('contact_activities')->find($activity->id);

    ($this->feed)($feedName)
        ->call('mountAction', $action, ['activity' => "{$prefix}-900600"])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect((array) DB::table('contact_activities')->find($activity->id))->toBe($before);
})->with(['contact', 'deal', 'company'])->with(['editActivity', 'deleteActivity'])->with(['deal-created', 'stage-changed', 'task-completed']);

test('markup in a title or a name is shown as text', function (string $feedName, string $payload) {
    $this->owner->update(['name' => $payload]);
    ($this->stage)('Lead')->update(['name' => $payload]);
    ($this->stage)('Discovery')->update(['name' => $payload]);
    $this->ours['deal']->update(['title' => $payload]);
    $this->ours['task']->update(['title' => $payload]);

    $feed = ($this->feed)($feedName);

    expect(($this->keys)($feed))->toBe($this->eventKeys);
    SecurityPayloads::assertHtmlIsInert($feed->html(), $payload);
    expect(html_entity_decode(strip_tags($feed->html()), ENT_QUOTES | ENT_HTML5))
        ->toContain("Deal moved from {$payload} to {$payload}")
        ->toContain("Task completed: {$payload}")
        ->toContain("By {$payload}");

    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$feed->html(), LIBXML_NOERROR);
    $completed = (new DOMXPath($document))->query("//*[@data-timeline-event='task-completed-{$this->ours['task']->id}']")->item(0);

    expect($completed->textContent)->toContain("By {$payload}");

    $this->org->members()->detach($this->owner);
    $this->org->members()->attach($this->globexOwner, ['role' => 'admin']);
    $this->actingAs($this->globexOwner);
    $former = ($this->feed)($feedName);

    SecurityPayloads::assertHtmlIsInert($former->html(), $payload);
})->with(['contact', 'deal', 'company'])->with(SecurityPayloads::xss());

test('every role sees the events', function (OrganizationRole $role, string $feedName) {
    $user = $this->owner;

    if ($role !== OrganizationRole::Owner) {
        $user = User::factory()->onboardingCompleted()->create();
        $this->org->members()->attach($user, ['role' => $role->value]);
    }

    $this->actingAs($user);

    expect(($this->keys)(($this->feed)($feedName)))->toBe($this->eventKeys);
})->with(OrganizationRole::cases())->with(['contact', 'deal', 'company']);

test('a move made by the app under another organization context is not listed here', function () {
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');
    DealStageMover::move($theirs['deal'], ($this->stage)('Won', $this->globex->id));

    expect(($this->keys)(($this->feed)('contact')))->toBe($this->eventKeys);
});
