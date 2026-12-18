<?php

use App\Enums\OrganizationRole;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\CalendarFeed;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * FEAT-246: forged keys, stale tabs, the hourly cap, the locked URL and markup in organization names.
 */

function cfpKey(Organization $organization): string
{
    return 'calendarFeedSection.calendarFeedOrganization'.$organization->id;
}

function cfpAction(string $name, Organization $organization): TestAction
{
    return TestAction::make($name)->schemaComponent(cfpKey($organization), 'content');
}

/**
 * Mounts and runs an action by name the way the browser does (no visibility or existence check from the test helpers).
 */
function cfpRun($page, string $name, Organization $organization)
{
    return $page->call('mountAction', $name, [], ['schemaComponent' => 'content.'.cfpKey($organization)])->call('callMountedAction');
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00:00', 'UTC'));

    $this->ann = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->bob = User::factory()->onboardingCompleted()->create();
    $this->owner = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->create(['name' => 'Acme', 'created_by' => $this->owner->id]);
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->bob->id, ['role' => OrganizationRole::Member->value]);
    $this->initech = Organization::factory()->create(['name' => 'Initech', 'created_by' => $this->owner->id]);

    $this->actingAs($this->ann);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('a forged component key for another organization creates nothing', function () {
    $log = fakeSecurityLog();

    $page = cfpRun(Livewire::test(EditProfile::class), 'issueCalendarFeed', $this->initech)->assertSuccessful();

    expect(CalendarFeed::query()->where('organization_id', $this->initech->id)->exists())->toBeFalse()
        ->and(CalendarFeed::query()->count())->toBe(0)
        ->and($page->get('calendarFeedUrl'))->toBeNull()
        ->and(securityLogEntries($log))->toBe([]);

    CalendarFeed::issueFor($this->ann, $this->acme);
    $before = CalendarFeed::query()->sole()->token_hash;

    cfpRun(Livewire::test(EditProfile::class), 'deleteCalendarFeed', $this->initech)->assertSuccessful();

    expect(CalendarFeed::query()->sole()->token_hash)->toBe($before);
});

test('a member removed while the profile page is open cannot create the feed', function () {
    $page = Livewire::test(EditProfile::class);
    $this->acme->members()->detach($this->ann->id);

    cfpRun($page, 'issueCalendarFeed', $this->acme)->assertSuccessful();

    expect(CalendarFeed::query()->where('organization_id', $this->acme->id)->exists())->toBeFalse()
        ->and($page->get('calendarFeedUrl'))->toBeNull();
});

test('the action itself refuses when the membership went away after the schema was built', function () {
    $log = fakeSecurityLog();
    $page = Livewire::test(EditProfile::class)->instance();
    $action = (new ReflectionMethod($page, 'getIssueCalendarFeedAction'))->invoke($page, $this->acme);
    $this->acme->members()->detach($this->ann->id);

    $action->getActionFunction()();

    $notification = sentFilamentNotifications()->sole();

    expect(CalendarFeed::query()->count())->toBe(0)
        ->and(securityLogEntries($log))->toBe([])
        ->and($notification->getTitle())->toBe('Feed URL not created')
        ->and($notification->getBody())->toBe('You are no longer a member of Acme.')
        ->and($page->calendarFeedUrl)->toBeNull();
});

test('the delete action only ever deletes the signed-in user row', function () {
    CalendarFeed::issueFor($this->ann, $this->acme);
    $bobToken = CalendarFeed::issueFor($this->bob, $this->acme);

    Livewire::test(EditProfile::class)->callAction(cfpAction('deleteCalendarFeed', $this->acme));

    expect(CalendarFeed::query()->where('user_id', $this->ann->id)->exists())->toBeFalse()
        ->and(CalendarFeed::query()->where('user_id', $this->bob->id)->where('organization_id', $this->acme->id)->exists())->toBeTrue()
        ->and($this->get('/calendar/'.$bobToken.'.ics')->status())->toBe(200);
});

test('a second delete from a stale tab says it is already gone', function () {
    CalendarFeed::issueFor($this->ann, $this->acme);
    $log = fakeSecurityLog();

    $second = Livewire::test(EditProfile::class)->call('mountAction', 'deleteCalendarFeed', [], ['schemaComponent' => 'content.'.cfpKey($this->acme)]);
    Livewire::test(EditProfile::class)->callAction(cfpAction('deleteCalendarFeed', $this->acme));

    $second->call('callMountedAction')->assertSuccessful();

    expect(CalendarFeed::query()->count())->toBe(0)
        ->and(collect(securityLogEntries($log))->where('event', 'calendar_feed.deleted')->count())->toBe(1);
});

test('the feed is written only after the organization row is locked', function () {
    $page = Livewire::test(EditProfile::class);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    cfpRun($page, 'issueCalendarFeed', $this->acme);

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "organizations"') && str_contains($sql, 'for update'));
    $write = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'insert into "calendar_feeds"'));

    expect($lock)->not->toBeFalse()
        ->and($write)->not->toBeFalse()
        ->and($lock)->toBeLessThan($write)
        ->and(CalendarFeed::query()->where('organization_id', $this->acme->id)->exists())->toBeTrue();
});

test('a removal that lands after the membership check but before the write leaves no feed', function () {
    $log = fakeSecurityLog();
    $page = Livewire::test(EditProfile::class);
    $removed = false;
    DB::listen(function ($query) use (&$removed): void {
        if ($removed || ! str_contains($query->sql, 'from "organizations"') || ! str_contains($query->sql, 'for update')) {
            return;
        }

        $removed = true;
        DB::table('organization_user')->where('organization_id', $this->acme->id)->where('user_id', $this->ann->id)->delete();
    });

    cfpRun($page, 'issueCalendarFeed', $this->acme)->assertSuccessful();

    $notification = sentFilamentNotifications()->first(fn ($notification): bool => $notification->getTitle() === 'Feed URL not created');

    expect($removed)->toBeTrue()
        ->and(CalendarFeed::query()->count())->toBe(0)
        ->and($page->get('calendarFeedUrl'))->toBeNull()
        ->and($notification?->getBody())->toBe('You are no longer a member of Acme.')
        ->and(securityLogEntries($log))->toBe([])
        ->and(RateLimiter::attempts('calendar-feed-issue:'.$this->ann->id))->toBe(0);
});

test('the delete action says so when the row is already gone and logs nothing', function () {
    $log = fakeSecurityLog();
    $page = Livewire::test(EditProfile::class)->instance();
    $action = (new ReflectionMethod($page, 'getDeleteCalendarFeedAction'))->invoke($page, $this->acme);

    $action->getActionFunction()();

    expect(sentFilamentNotifications()->sole()->getTitle())->toBe('This feed URL was already deleted.')
        ->and(securityLogEntries($log))->toBe([]);
});

test('an eleventh feed URL within the hour is refused', function () {
    $log = fakeSecurityLog();
    $other = Organization::factory()->create(['created_by' => $this->owner->id]);
    $other->members()->attach($this->ann->id, ['role' => OrganizationRole::Member->value]);

    $page = Livewire::test(EditProfile::class);

    foreach (range(1, 10) as $i) {
        cfpRun($page, 'issueCalendarFeed', $i % 2 === 0 ? $other : $this->acme);
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:10:00', 'UTC'));
    $hash = CalendarFeed::query()->where('organization_id', $this->acme->id)->sole()->token_hash;

    cfpRun(Livewire::test(EditProfile::class), 'issueCalendarFeed', $this->acme)
        ->assertNotified('Feed URL not created');

    $issued = collect(securityLogEntries($log))->filter(fn (array $entry): bool => in_array($entry['event'], ['calendar_feed.created', 'calendar_feed.regenerated'], true));

    expect(CalendarFeed::query()->where('organization_id', $this->acme->id)->sole()->token_hash)->toBe($hash)
        ->and($issued)->toHaveCount(10);

    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:01', 'UTC'));

    cfpRun(Livewire::test(EditProfile::class), 'issueCalendarFeed', $this->acme);

    expect(CalendarFeed::query()->where('organization_id', $this->acme->id)->sole()->token_hash)->not->toBe($hash);
});

test('the refusal tells how long to wait', function () {
    foreach (range(1, 10) as $i) {
        cfpRun(Livewire::test(EditProfile::class), 'issueCalendarFeed', $this->acme);
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:10:00', 'UTC'));

    cfpRun(Livewire::test(EditProfile::class), 'issueCalendarFeed', $this->acme);

    $notification = collect(sentFilamentNotificationData())->firstWhere('title', 'Feed URL not created');

    expect($notification['body'])->toBe('You created too many feed URLs in the last hour. Try again in 50 minutes.');
});

test('the locked URL property cannot be set from the browser', function () {
    $page = Livewire::test(EditProfile::class);

    expect(fn () => $page->set('calendarFeedUrl', 'https://evil.example/x.ics'))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => $page->set('calendarFeedUrlOrganizationId', $this->acme->id))->toThrow(CannotUpdateLockedPropertyException::class);

    $page->assertDontSee('evil.example');
});

test('an organization name with markup is shown as text', function () {
    $name = '<img src=x onerror=alert(1)>';
    $evil = Organization::factory()->create(['name' => $name, 'created_by' => $this->owner->id]);
    $evil->members()->attach($this->ann->id, ['role' => OrganizationRole::Member->value]);
    CalendarFeed::issueFor($this->ann, $evil);

    $html = $this->get(Filament::getProfileUrl())->assertOk()->getContent();

    expect($html)->toContain(e($name))->not->toContain($name);

    Livewire::test(EditProfile::class)
        ->mountAction(cfpAction('deleteCalendarFeed', $evil))
        ->assertMountedActionModalDontSeeHtml($name)
        ->assertMountedActionModalSeeHtml(e($name));
});
