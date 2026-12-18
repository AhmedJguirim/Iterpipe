<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Models\CalendarFeed;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;

function tcfaTask(Organization $organization, User $owner, array $attributes = []): Task
{
    return Task::factory()->create(array_merge([
        'organization_id' => $organization->id,
        'created_by' => $owner->id,
        'owner_id' => $owner->id,
        'status' => TaskStatus::Pending,
        'due_at' => '2026-12-19 10:00:00',
        'title' => 'Call back',
        'notes' => null,
    ], $attributes));
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00:00', 'UTC'));

    $this->ann = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->create(['name' => 'Acme', 'slug' => 'acme', 'created_by' => $this->ann->id]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'slug' => 'globex', 'created_by' => $this->ann->id]);
    $this->acme->members()->attach($this->ann, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->ann, ['role' => OrganizationRole::Member->value]);
    $this->token = CalendarFeed::issueFor($this->ann, $this->acme);
    tcfaTask($this->acme, $this->ann);
});

it('answers 404, never 500, for a junk or unknown token', function (string $path) {
    $this->get($path)->assertNotFound();
})->with([
    'unknown token' => [fn () => '/calendar/'.str_repeat('a', 64).'.ics'],
    'too short' => ['/calendar/abc.ics'],
    'too long' => [fn () => '/calendar/'.str_repeat('a', 65).'.ics'],
    'no extension' => [fn () => '/calendar/'.str_repeat('a', 64)],
    'encoded slash' => [fn () => '/calendar/'.str_repeat('a', 63).'%2F.ics'],
    'sql characters' => ["/calendar/'%20OR%201=1--.ics"],
]);

it('keeps a dead URL for a member who was removed from the organization', function () {
    $this->get('/calendar/'.$this->token.'.ics')->assertOk();

    $this->acme->members()->detach($this->ann);
    $this->ann->forgetRoles();

    $this->get('/calendar/'.$this->token.'.ics')->assertNotFound()->assertDontSee('Call back');
});

it('answers 404 for a soft-deleted organization', function () {
    $this->acme->delete();

    $this->get('/calendar/'.$this->token.'.ics')->assertNotFound();
});

it('answers 404 once the email of the user is no longer verified', function () {
    $this->ann->forceFill(['email_verified_at' => null])->save();

    $this->get('/calendar/'.$this->token.'.ics')->assertNotFound();
});

it('removes the feed row with the user', function () {
    $bob = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($bob, ['role' => OrganizationRole::Member->value]);
    $bobToken = CalendarFeed::issueFor($bob, $this->acme);
    $this->get('/calendar/'.$bobToken.'.ics')->assertOk();

    $bob->delete();

    expect(CalendarFeed::query()->where('token_hash', hash('sha256', $bobToken))->exists())->toBeFalse();
    $this->get('/calendar/'.$bobToken.'.ics')->assertNotFound();
});

it('removes the feed rows with the organization', function () {
    $this->acme->forceDelete();

    expect(CalendarFeed::query()->count())->toBe(0);
    $this->get('/calendar/'.$this->token.'.ics')->assertNotFound();
});

it('cannot be tricked into another organization by the request', function () {
    tcfaTask($this->globex, $this->ann, ['title' => 'Globex secret']);

    $this->get('/calendar/'.$this->token.'.ics?organization_id='.$this->globex->id)->assertOk()->assertDontSee('Globex secret');
});

it('never lets a task title start a new calendar line', function () {
    tcfaTask($this->acme, $this->ann, ['title' => "Lunch\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nSUMMARY:Injected"]);

    $body = $this->get('/calendar/'.$this->token.'.ics')->assertOk()->getContent();
    $lines = explode("\r\n", $body);

    expect(count(array_filter($lines, fn (string $line): bool => $line === 'BEGIN:VEVENT')))->toBe(2)
        ->and(count(array_filter($lines, fn (string $line): bool => $line === 'END:VEVENT')))->toBe(2)
        ->and($body)->toContain('SUMMARY:Lunch\nEND:VEVENT\nBEGIN:VEVENT\nSUMMARY:Injected');
});

it('sets no cookie and starts no session', function () {
    $response = $this->get('/calendar/'.$this->token.'.ics')->assertOk();

    expect($response->headers->getCookies())->toBe([]);
});

it('throttles a polling loop per token, not the other tokens on the same IP', function () {
    $globexToken = CalendarFeed::issueFor($this->ann, $this->globex);

    for ($i = 0; $i < 60; $i++) {
        $this->get('/calendar/'.$this->token.'.ics')->assertOk();
    }

    $response = $this->get('/calendar/'.$this->token.'.ics')->assertStatus(429);

    expect($response->headers->get('Retry-After'))->not->toBeNull()
        ->and($response->headers->get('Content-Type'))->toBe('text/plain; charset=utf-8')
        ->and($response->getContent())->toBe('Too many requests for this calendar feed. Try again in 60 minutes.');

    $this->get('/calendar/'.$globexToken.'.ics')->assertOk();
});
