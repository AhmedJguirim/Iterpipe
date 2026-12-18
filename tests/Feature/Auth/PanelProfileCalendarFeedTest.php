<?php

use App\Enums\OrganizationRole;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\CalendarFeed;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * FEAT-246: the "Calendar feed" section of the panel profile (one block per organization).
 */

function pcfAction(string $name, Organization $organization): TestAction
{
    return TestAction::make($name)->schemaComponent('calendarFeedSection.calendarFeedOrganization'.$organization->id, 'content');
}

function pcfPath(string $url): string
{
    return parse_url($url, PHP_URL_PATH);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00:00', 'UTC'));

    $this->ann = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Ann', 'email' => 'ann@example.com']);
    $this->personal = $this->ann->personalOrganization();
    $this->personal->update(['name' => "Ann's Workspace"]);
    $this->owner = User::factory()->onboardingCompleted()->create();

    $this->acme = Organization::factory()->timezone('Europe/Paris')->create(['name' => 'Acme', 'created_by' => $this->owner->id]);
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Member->value]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'created_by' => $this->owner->id]);
    $this->globex->members()->attach($this->ann->id, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($this->ann);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->feedRows = fn (Organization $organization, ?User $user = null) => CalendarFeed::query()->where('user_id', ($user ?? $this->ann)->id)->where('organization_id', $organization->id);
    $this->get = fn (string $url) => $this->get(pcfPath($url));
});

test('one block per organization, by name, none for an organization Ann is not in or a soft-deleted one', function () {
    Organization::factory()->create(['name' => 'Initech', 'created_by' => $this->owner->id]);
    $umbrella = Organization::factory()->create(['name' => 'Umbrella', 'created_by' => $this->owner->id]);
    $umbrella->members()->attach($this->ann->id, ['role' => OrganizationRole::Member->value]);
    $umbrella->delete();

    $html = $this->get(Filament::getProfileUrl())
        ->assertOk()
        ->assertSee('Calendar feed')
        ->assertDontSee('Initech')
        ->assertDontSee('Umbrella')
        ->getContent();

    $positions = collect(['Acme', e("Ann's Workspace"), 'Globex'])->map(fn (string $name): int|false => strpos($html, $name, strpos($html, 'Calendar feed')));

    expect($positions->every(fn ($position) => $position !== false))->toBeTrue()
        ->and($positions->all())->toBe($positions->sort()->all())
        ->and(substr_count($html, 'No feed URL yet.'))->toBe(3)
        ->and(strpos($html, 'Calendar feed'))->toBeGreaterThan(strpos($html, 'Change password'))
        ->and(strpos($html, 'Calendar feed'))->toBeLessThan(strpos($html, 'Delete your account and your personal workspace'));
});

test('an unverified user has no calendar section', function () {
    $this->ann->forceFill(['email_verified_at' => null])->save();

    $this->get(Filament::getProfileUrl())->assertOk()->assertDontSee('Calendar feed');
});

test('creating the Acme feed shows the URL once and logs it', function () {
    $log = fakeSecurityLog();

    $page = Livewire::test(EditProfile::class)
        ->assertActionHasLabel(pcfAction('issueCalendarFeed', $this->acme), 'Create feed URL')
        ->callAction(pcfAction('issueCalendarFeed', $this->acme))
        ->assertNotified('Feed URL created. Copy it now: it is shown only once.');

    $row = ($this->feedRows)($this->acme)->sole();
    $url = $page->get('calendarFeedUrl');

    expect($url)->toContain('/calendar/')
        ->and(CalendarFeed::hashToken(substr(pcfPath($url), strlen('/calendar/'), -4)))->toBe($row->token_hash)
        ->and($page->get('calendarFeedUrlOrganizationId'))->toBe($this->acme->id);

    $page->assertSee('Your feed URL')
        ->assertSee($url)
        ->assertSee('It is shown only once: we keep no copy of it.')
        ->assertActionHasLabel(pcfAction('issueCalendarFeed', $this->acme), 'Regenerate URL')
        ->assertActionHasLabel(pcfAction('issueCalendarFeed', $this->globex), 'Create feed URL')
        ->assertActionVisible(pcfAction('deleteCalendarFeed', $this->acme))
        ->assertSee('Delete feed URL');

    $entries = securityLogEntries($log);
    $token = substr(pcfPath($url), strlen('/calendar/'), -4);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('calendar_feed.created')
        ->and($entries[0]['level'])->toBe('info')
        ->and($entries[0]['context']['user_id'])->toBe($this->ann->id)
        ->and($entries[0]['context']['feed_organization_id'])->toBe($this->acme->id)
        ->and(json_encode($entries))->not->toContain($token)
        ->and(($this->feedRows)($this->globex)->exists())->toBeFalse()
        ->and(substr_count($page->html(), 'Your feed URL'))->toBe(1);
});

test('a first create is logged and notified as a create although another member already has a feed', function () {
    CalendarFeed::issueFor($this->owner, $this->acme);
    $log = fakeSecurityLog();

    Livewire::test(EditProfile::class)
        ->mountAction(pcfAction('issueCalendarFeed', $this->acme))
        ->assertActionNotMounted()
        ->assertNotified('Feed URL created. Copy it now: it is shown only once.');

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('calendar_feed.created')
        ->and(CalendarFeed::query()->where('organization_id', $this->acme->id)->count())->toBe(2);
});

test('another user feed never shows as active for Ann', function () {
    CalendarFeed::issueFor($this->owner, $this->acme);

    Livewire::test(EditProfile::class)
        ->assertActionHasLabel(pcfAction('issueCalendarFeed', $this->acme), 'Create feed URL')
        ->assertDontSee('A feed URL is active');
});

test('the URL is not shown again after a reload', function () {
    $first = Livewire::test(EditProfile::class)->callAction(pcfAction('issueCalendarFeed', $this->acme));
    $url = $first->get('calendarFeedUrl');

    Livewire::test(EditProfile::class)
        ->assertSet('calendarFeedUrl', null)
        ->assertDontSee('Your feed URL')
        ->assertDontSee($url)
        ->assertSee('A feed URL is active. Last read by a calendar app: never.');
});

test('last read in the organization timezone', function () {
    CalendarFeed::factory()->create(['user_id' => $this->ann->id, 'organization_id' => $this->acme->id, 'last_used_at' => '2026-12-18 09:00:00']);

    Livewire::test(EditProfile::class)
        ->assertSee('A feed URL is active. Last read by a calendar app: Dec 18, 2026 10:00 AM.');
});

test('regenerating replaces the URL and kills the old one', function () {
    $log = fakeSecurityLog();
    $page = Livewire::test(EditProfile::class)->callAction(pcfAction('issueCalendarFeed', $this->acme));
    $old = $page->get('calendarFeedUrl');

    $page->mountAction(pcfAction('issueCalendarFeed', $this->acme))
        ->assertActionMounted(pcfAction('issueCalendarFeed', $this->acme))
        ->assertMountedActionModalSee('Regenerate the feed URL?')
        ->callMountedAction()
        ->assertNotified('New feed URL created. The old URL no longer works.');

    $new = $page->get('calendarFeedUrl');

    expect($new)->not->toBe($old)
        ->and(($this->get)($old)->status())->toBe(404)
        ->and(($this->get)($new)->status())->toBe(200)
        ->and(($this->feedRows)($this->acme)->count())->toBe(1)
        ->and(collect(securityLogEntries($log))->last())->toMatchArray(['event' => 'calendar_feed.regenerated'])
        ->and(collect(securityLogEntries($log))->last()['context']['feed_organization_id'])->toBe($this->acme->id);
});

test('creating a first feed needs no confirmation modal', function () {
    Livewire::test(EditProfile::class)
        ->mountAction(pcfAction('issueCalendarFeed', $this->acme))
        ->assertActionNotMounted();

    expect(($this->feedRows)($this->acme)->exists())->toBeTrue();
});

test('deleting the feed', function () {
    $log = fakeSecurityLog();
    $page = Livewire::test(EditProfile::class)->callAction(pcfAction('issueCalendarFeed', $this->acme));
    $url = $page->get('calendarFeedUrl');

    $page->callAction(pcfAction('deleteCalendarFeed', $this->acme))
        ->assertNotified('Feed URL deleted. Your calendar app gets no more tasks from Acme.')
        ->assertSet('calendarFeedUrl', null)
        ->assertSet('calendarFeedUrlOrganizationId', null)
        ->assertSee('No feed URL yet.')
        ->assertDontSee('Delete feed URL')
        ->assertActionHasLabel(pcfAction('issueCalendarFeed', $this->acme), 'Create feed URL');

    $last = collect(securityLogEntries($log))->last();

    expect(($this->feedRows)($this->acme)->exists())->toBeFalse()
        ->and(($this->get)($url)->status())->toBe(404)
        ->and($last['event'])->toBe('calendar_feed.deleted')
        ->and($last['context']['feed_organization_id'])->toBe($this->acme->id);
});

test('deleting one organization feed keeps the other', function () {
    $acmeToken = CalendarFeed::issueFor($this->ann, $this->acme);
    CalendarFeed::issueFor($this->ann, $this->globex);

    Livewire::test(EditProfile::class)->callAction(pcfAction('deleteCalendarFeed', $this->globex));

    expect(($this->feedRows)($this->globex)->exists())->toBeFalse()
        ->and(($this->feedRows)($this->acme)->exists())->toBeTrue()
        ->and($this->get('/calendar/'.$acmeToken.'.ics')->status())->toBe(200);
});

test('any role can have a feed', function (OrganizationRole $role) {
    $this->acme->members()->updateExistingPivot($this->ann->id, ['role' => $role->value]);

    Livewire::test(EditProfile::class)->callAction(pcfAction('issueCalendarFeed', $this->acme));

    expect(($this->feedRows)($this->acme)->exists())->toBeTrue();
})->with([OrganizationRole::Owner, OrganizationRole::Admin, OrganizationRole::Member, OrganizationRole::Viewer]);
