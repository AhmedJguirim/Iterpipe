<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\OwnerChange;
use App\Models\User;
use App\Services\Activities\TimelineEvent;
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

    $this->records = function (User $user, int $organizationId, string $prefix): array {
        $contact = Contact::factory()->create(['organization_id' => $organizationId, 'name' => "{$prefix} contact", 'owner_id' => $user->id]);
        $company = Company::factory()->create(['organization_id' => $organizationId, 'name' => "{$prefix} company", 'owner_id' => $user->id]);
        $company->contacts()->attach($contact);
        $deal = Deal::factory()->inStage('Lead')->create([
            'organization_id' => $organizationId,
            'contact_id' => $contact->id,
            'company_id' => $company->id,
            'created_by' => $user->id,
            'owner_id' => $user->id,
            'title' => "{$prefix} deal",
        ]);

        return compact('contact', 'company', 'deal');
    };

    $this->change = fn (Contact|Company|Deal $record, User $user, array $attributes = []): OwnerChange => OwnerChange::factory()->create([
        'organization_id' => $record->organization_id,
        'contact_id' => $record instanceof Contact ? $record->id : null,
        'company_id' => $record instanceof Company ? $record->id : null,
        'deal_id' => $record instanceof Deal ? $record->id : null,
        'type' => 'changed',
        'from_user_id' => $user->id,
        'to_user_id' => $user->id,
        'changed_by' => $user->id,
        'changed_at' => '2026-03-02 11:00:00',
        ...$attributes,
    ]);

    $this->ours = ($this->records)($this->owner, $this->org->id, 'Acme');

    $this->globexOwner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Globex Gary']);
    $this->globex = $this->globexOwner->personalOrganization();

    $this->ourKeys = function (string $feed): array {
        $deal = ($this->change)($this->ours['deal'], $this->owner, ['changed_at' => '2026-03-02 12:00:00']);
        $keys = ["owner-changed-{$deal->id}"];

        if ($feed !== 'deal') {
            $keys[] = 'owner-changed-'.($this->change)($this->ours[$feed], $this->owner)->id;
        }

        return [...$keys, "deal-created-{$this->ours['deal']->id}"];
    };

    $this->feed = fn (string $feed, mixed $record = null) => Livewire::test(match ($feed) {
        'contact' => ContactActivityFeed::class,
        'deal' => DealActivityFeed::class,
        'company' => CompanyActivityFeed::class,
    }, ['record' => $record ?? $this->ours[$feed]]);

    $this->keys = fn ($feed): array => collect($feed->viewData('activities')->items())
        ->map(fn (Activity|TimelineEvent $entry): string => $entry instanceof TimelineEvent ? $entry->key : "activity-{$entry->id}")
        ->all();

    $this->owners = fn (): array => [
        DB::table('contacts')->where('id', $this->ours['contact']->id)->value('owner_id'),
        DB::table('companies')->where('id', $this->ours['company']->id)->value('owner_id'),
        DB::table('deals')->where('id', $this->ours['deal']->id)->value('owner_id'),
    ];

    $this->member = function (OrganizationRole $role, string $name = 'Mia Member'): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->org->members()->attach($user, ['role' => $role->value]);

        return $user;
    };
});

test('the changes of another organization never show', function (string $feedName) {
    $keys = ($this->ourKeys)($feedName);
    $theirs = ($this->records)($this->globexOwner, $this->globex->id, 'Globex');
    ($this->change)($theirs['contact'], $this->globexOwner);
    ($this->change)($theirs['company'], $this->globexOwner);
    ($this->change)($theirs['deal'], $this->globexOwner);

    foreach (['contact', 'company', 'deal'] as $kind) {
        ($this->change)($this->ours[$kind], $this->globexOwner, ['organization_id' => $this->globex->id, 'changed_at' => '2026-03-02 13:00:00']);
    }

    $feed = ($this->feed)($feedName);

    expect(($this->keys)($feed))->toBe($keys)
        ->and($feed->viewData('activities')->total())->toBe(count($keys));
    $feed->assertDontSee('Globex');

    $foreign = ($this->feed)($feedName, $theirs[$feedName]);

    expect(($this->keys)($foreign))->toBe([])
        ->and($foreign->viewData('activities')->total())->toBe(0);
    $foreign->assertDontSee('Globex');
})->with(['contact', 'deal', 'company']);

test('a refused bulk assign writes no history', function (string $list, string $kind) {
    $viewer = ($this->member)(OrganizationRole::Viewer, 'Vera Viewer');
    $this->actingAs($viewer);
    Filament::setTenant($this->org);
    $before = ($this->owners)();

    Livewire::test($list)
        ->call('mountTableBulkAction', 'assignOwner', [(string) $this->ours[$kind]->id])
        ->assertActionNotMounted()
        ->call('callMountedTableBulkAction', ['owner_id' => $viewer->id]);

    expect(($this->owners)())->toBe($before)
        ->and(DB::table('owner_changes')->count())->toBe(0);

    $this->actingAs(($this->member)(OrganizationRole::Member));

    Livewire::test($list)
        ->callTableBulkAction('assignOwner', [$this->ours[$kind]], ['owner_id' => $this->globexOwner->id])
        ->assertHasTableBulkActionErrors(['owner_id' => 'in']);

    expect(($this->owners)())->toBe($before)
        ->and(DB::table('owner_changes')->count())->toBe(0);
})->with([
    'contacts' => [ListContacts::class, 'contact'],
    'companies' => [ListCompanies::class, 'company'],
    'deals' => [ListDeals::class, 'deal'],
]);

test('a refused edit writes no history', function (string $page, string $kind) {
    $before = ($this->owners)();

    Livewire::test($page, ['record' => $this->ours[$kind]->getRouteKey()])
        ->fillForm(['owner_id' => $this->globexOwner->id])
        ->call('save')
        ->assertHasFormErrors(['owner_id']);

    expect(($this->owners)())->toBe($before)
        ->and(DB::table('owner_changes')->count())->toBe(0);
})->with([
    'contact' => [EditContact::class, 'contact'],
    'company' => [EditCompany::class, 'company'],
    'deal' => [EditDeal::class, 'deal'],
]);

test('an author sent by the browser is ignored', function (string $page, string $kind) {
    $mia = ($this->member)(OrganizationRole::Member);

    Livewire::test($page, ['record' => $this->ours[$kind]->getRouteKey()])
        ->fillForm(['owner_id' => $mia->id])
        ->set('data.changed_by', $mia->id)
        ->set('data.from_user_id', $mia->id)
        ->call('save')
        ->assertHasNoFormErrors();

    $change = OwnerChange::query()->sole();

    expect($change->changed_by)->toBe($this->owner->id)
        ->and($change->from_user_id)->toBe($this->owner->id)
        ->and($change->to_user_id)->toBe($mia->id);
})->with([
    'contact' => [EditContact::class, 'contact'],
    'company' => [EditCompany::class, 'company'],
    'deal' => [EditDeal::class, 'deal'],
]);

test('markup in a name or a deal title is shown as text', function (string $feedName, string $payload) {
    $from = ($this->member)(OrganizationRole::Member, "From {$payload}");
    $to = ($this->member)(OrganizationRole::Member, "To {$payload}");
    $actor = ($this->member)(OrganizationRole::Member, "By {$payload}");
    $who = ['from_user_id' => $from->id, 'to_user_id' => $to->id, 'changed_by' => $actor->id];
    $this->ours['deal']->update(['title' => "Deal {$payload}"]);
    ($this->change)($this->ours['deal'], $this->owner, $who);

    if ($feedName !== 'deal') {
        ($this->change)($this->ours[$feedName], $this->owner, $who);
    }

    $feed = ($this->feed)($feedName);
    $text = fn ($feed): string => html_entity_decode(strip_tags($feed->html()), ENT_QUOTES | ENT_HTML5);
    $record = ucfirst($feedName);

    SecurityPayloads::assertHtmlIsInert($feed->html(), $payload);
    expect($text($feed))
        ->toContain("{$record} owner changed from From {$payload} to To {$payload}")
        ->toContain("By By {$payload}");

    if ($feedName !== 'deal') {
        expect($text($feed))->toContain("Deal: Deal {$payload}");
    }

    $this->org->members()->detach([$from->id, $to->id, $actor->id]);
    $former = ($this->feed)($feedName);

    SecurityPayloads::assertHtmlIsInert($former->html(), $payload);
    expect($text($former))->toContain("to To {$payload} (no longer a member)");
})->with(['contact', 'deal', 'company'])->with(SecurityPayloads::xss());

test('every role sees the changes', function (OrganizationRole $role, string $feedName) {
    $keys = ($this->ourKeys)($feedName);

    if ($role !== OrganizationRole::Owner) {
        $this->actingAs(($this->member)($role));
    }

    expect(($this->keys)(($this->feed)($feedName)))->toBe($keys);
})->with(OrganizationRole::cases())->with(['contact', 'deal', 'company']);

test('a change cannot be edited or deleted', function (string $feedName, string $action) {
    ($this->change)($feedName === 'deal' ? $this->ours['deal'] : $this->ours[$feedName], $this->owner, ['id' => 900500]);
    $before = (array) DB::table('owner_changes')->find(900500);

    $feed = ($this->feed)($feedName);

    expect(($this->keys)($feed))->toContain('owner-changed-900500');
    $feed->assertDontSeeHtml("mountAction('editActivity'")->assertDontSeeHtml("mountAction('deleteActivity'");

    $feed->call('mountAction', $action, ['activity' => 900500])->assertActionNotMounted()->call('callMountedAction');

    expect(collect(sentFilamentNotifications())->map->getTitle()->all())->toContain('This activity can no longer be changed')
        ->and((array) DB::table('owner_changes')->find(900500))->toBe($before);
})->with(['contact', 'deal', 'company'])->with(['editActivity', 'deleteActivity']);

test('the key of a change never opens the activity with the same number', function (string $feedName, string $action) {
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
        ->call('mountAction', $action, ['activity' => 'owner-changed-900600'])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    expect((array) DB::table('contact_activities')->find($activity->id))->toBe($before);
})->with(['contact', 'deal', 'company'])->with(['editActivity', 'deleteActivity']);

test('the current owner sent padded or as junk records nothing', function (string $page, string $kind, string $shape) {
    $value = match ($shape) {
        'space before' => " {$this->owner->id}",
        'space after' => "{$this->owner->id} ",
        'leading zero' => "0{$this->owner->id}",
        'array' => [$this->owner->id],
        'letters' => 'abc',
    };
    $before = ($this->owners)();

    Livewire::test($page, ['record' => $this->ours[$kind]->getRouteKey()])
        ->set('data.owner_id', $value)
        ->call('save')
        ->assertOk();

    expect(($this->owners)())->toBe($before)
        ->and(DB::table('owner_changes')->count())->toBe(0);
})->with([
    'contact' => [EditContact::class, 'contact'],
    'company' => [EditCompany::class, 'company'],
    'deal' => [EditDeal::class, 'deal'],
])->with(['space before', 'space after', 'leading zero', 'array', 'letters']);
