<?php

use App\Enums\OrganizationRole;
use App\Enums\TaskStatus;
use App\Models\CalendarFeed;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

function tcfTask(Organization $organization, ?User $owner, array $attributes = []): Task
{
    return Task::factory()->create(array_merge([
        'organization_id' => $organization->id,
        'created_by' => $owner?->id,
        'owner_id' => $owner?->id,
        'status' => TaskStatus::Pending,
        'due_at' => '2026-12-19 10:00:00',
        'notes' => null,
    ], $attributes));
}

/** @return list<string> */
function tcfSummaries(string $body): array
{
    preg_match_all('/^SUMMARY:(.*)\r$/m', $body, $matches);

    return $matches[0] === [] ? [] : array_map(fn (string $line): string => rtrim($line, "\r"), $matches[0]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00:00', 'UTC'));
    config(['app.name' => 'Iterpipe', 'app.url' => 'https://crm.example.com']);

    $this->ann = User::factory()->onboardingCompleted()->create();
    $this->bob = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->timezone('Europe/Paris')->create(['name' => 'Acme', 'slug' => 'acme', 'created_by' => $this->ann->id]);
    $this->globex = Organization::factory()->create(['name' => 'Globex', 'slug' => 'globex', 'created_by' => $this->ann->id]);
    $this->acme->members()->attach($this->ann, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->globex->members()->attach($this->ann, ['role' => OrganizationRole::Member->value]);
    $this->token = CalendarFeed::issueFor($this->ann, $this->acme);
    $this->feed = fn (?string $token = null) => $this->get('/calendar/'.($token ?? $this->token).'.ics');
});

test('the feed lists exactly the owner open, dated tasks of the organization in the window, by due date', function () {
    $callBack = tcfTask($this->acme, $this->ann, ['title' => 'Call back', 'due_at' => '2026-12-20 14:30:00']);
    tcfTask($this->acme, $this->ann, ['title' => 'Sent already', 'due_at' => '2026-12-19 10:00:00'])->forceFill(['status' => TaskStatus::Done, 'completed_at' => now()])->save();
    tcfTask($this->acme, $this->bob, ['title' => "Bob's call", 'created_by' => $this->ann->id]);
    tcfTask($this->acme, $this->ann, ['title' => 'No date', 'due_at' => null]);
    tcfTask($this->acme, $this->ann, ['title' => 'Deleted one'])->delete();
    tcfTask($this->acme, null, ['title' => 'Unowned', 'created_by' => $this->ann->id]);
    tcfTask($this->acme, $this->ann, ['title' => 'Too old', 'due_at' => '2026-09-19 08:59:59']);
    tcfTask($this->acme, $this->ann, ['title' => 'Oldest kept', 'due_at' => '2026-09-19 09:00:00']);
    tcfTask($this->acme, $this->ann, ['title' => 'Too far', 'due_at' => '2027-12-18 09:00:01']);
    tcfTask($this->globex, $this->ann, ['title' => 'Globex call', 'due_at' => '2026-12-21 08:00:00']);

    $response = ($this->feed)()->assertOk();
    $body = $response->getContent();

    expect($response->headers->get('Content-Type'))->toBe('text/calendar; charset=utf-8')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and(tcfSummaries($body))->toBe(['SUMMARY:Oldest kept', 'SUMMARY:Call back'])
        ->and($body)->toContain("DTSTART:20261220T143000Z\r\n", "DTEND:20261220T150000Z\r\n", "DTSTAMP:20261218T090000Z\r\n", 'UID:task-'.$callBack->id."@crm.example.com\r\n")
        ->and($body)->toMatch('#\r\nURL:\S+/admin/acme/tasks/'.$callBack->id.'/edit\r\n#')
        ->and($body)->toMatch('#\r\nDESCRIPTION:Open the task: \S+/admin/acme/tasks/'.$callBack->id."/edit\r\n#")
        ->and($body)->toStartWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n")
        ->and($body)->toContain("X-WR-CALNAME:Iterpipe tasks – Acme\r\n")
        ->and($body)->toEndWith("END:VCALENDAR\r\n")
        ->and(preg_match('/(?<!\r)\n/', $body))->toBe(0)
        ->and($body)->not->toContain('Globex call')->not->toContain("Bob's call")->not->toContain('Sent already');
});

test('the Globex feed shows only Globex tasks', function () {
    tcfTask($this->acme, $this->ann, ['title' => 'Acme call']);
    tcfTask($this->globex, $this->ann, ['title' => 'Globex call', 'due_at' => '2026-12-21 08:00:00']);
    $globexToken = CalendarFeed::issueFor($this->ann, $this->globex);

    $body = ($this->feed)($globexToken)->assertOk()->getContent();

    expect(tcfSummaries($body))->toBe(['SUMMARY:Globex call']);
});

test('a contact name, a deal and notes never reach the file', function () {
    $contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Jane Doe']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'title' => 'Big Deal']);
    tcfTask($this->acme, $this->ann, ['title' => 'Call back', 'contact_id' => $contact->id, 'deal_id' => $deal->id, 'notes' => 'Door code 4521']);

    $body = ($this->feed)()->assertOk()->getContent();

    expect($body)->toContain('SUMMARY:Call back')
        ->and($body)->not->toContain('Jane')->not->toContain('Doe')->not->toContain('Big Deal')->not->toContain('Door code');
});

test('no tasks gives an empty but valid calendar', function () {
    $body = ($this->feed)()->assertOk()->getContent();

    expect($body)->toContain('BEGIN:VCALENDAR')->toContain('END:VCALENDAR')->not->toContain('BEGIN:VEVENT');
});

test('a very long title is folded to 75 octets per physical line', function () {
    tcfTask($this->acme, $this->ann, ['title' => str_repeat('é', 120)]);

    $body = ($this->feed)()->assertOk()->getContent();

    foreach (explode("\r\n", $body) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }
    expect(str_replace("\r\n ", '', $body))->toContain('SUMMARY:'.str_repeat('é', 120));
});

test('the feed is capped at 1000 events', function () {
    $rows = [];
    for ($i = 0; $i < 1001; $i++) {
        $rows[] = [
            'organization_id' => $this->acme->id,
            'title' => 'Task '.$i,
            'type' => 'todo',
            'priority' => 'medium',
            'status' => TaskStatus::Pending->value,
            'due_at' => '2026-12-19 10:00:00',
            'created_by' => $this->ann->id,
            'owner_id' => $this->ann->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('tasks')->insert($chunk);
    }

    $body = ($this->feed)()->assertOk()->getContent();

    expect(substr_count($body, "BEGIN:VEVENT\r\n"))->toBe(1000);
});

test('last_used_at is written at most once an hour', function () {
    ($this->feed)()->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-12-18 09:30:00', 'UTC'));
    ($this->feed)()->assertOk();

    expect(CalendarFeed::query()->sole()->last_used_at->toDateTimeString())->toBe('2026-12-18 09:00:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:01', 'UTC'));
    ($this->feed)()->assertOk();

    expect(CalendarFeed::query()->sole()->last_used_at->toDateTimeString())->toBe('2026-12-18 10:00:01');
});

test('issuing again replaces the token and stores only its hash', function () {
    $old = CalendarFeed::issueFor($this->ann, $this->acme);
    $new = CalendarFeed::issueFor($this->ann, $this->acme);

    ($this->feed)($old)->assertNotFound();
    ($this->feed)($new)->assertOk();

    $rows = CalendarFeed::query()->where('user_id', $this->ann->id)->where('organization_id', $this->acme->id)->get();
    expect($rows)->toHaveCount(1)
        ->and($rows->first()->getRawOriginal('token_hash'))->toBe(hash('sha256', $new))->not->toBe($new)
        ->and($rows->first()->last_used_at)->not->toBeNull()
        ->and(CalendarFeed::feedUrl($new))->toEndWith('/calendar/'.$new.'.ics')
        ->and($rows->first()->toArray())->not->toHaveKey('token_hash');
});
