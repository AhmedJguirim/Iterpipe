<?php

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Mail\BillingMailLimits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * FEAT-114, FEAT-242: the invoice mail limits of the free and paid plans, per UTC day.
 */
function limitsMailOrganization(User $owner, string $name, bool $paid = true): Organization
{
    $factory = $paid ? Organization::factory()->paid() : Organization::factory();
    $organization = $factory->create(['name' => $name, 'created_by' => $owner->id]);
    $organization->members()->attach($owner->id, ['role' => OrganizationRole::Owner->value]);

    return $organization;
}

function limitsMailOrganizationCount(Organization $organization, string $kind = 'invoice', string $day = '2026-12-18'): int
{
    return (int) RateLimiter::attempts("{$kind}-mails:{$day}:organization:".$organization->id);
}

function limitsMailUserCount(User $user, string $plan = 'paid', string $kind = 'invoice', string $day = '2026-12-18'): int
{
    return (int) RateLimiter::attempts("{$kind}-mails:{$day}:user:{$user->id}:{$plan}");
}

function limitsMailSet(string $key, int $count): void
{
    RateLimiter::increment($key, 172800, $count);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->create();
    $this->ada = User::factory()->onboardingCompleted()->create();
    $this->acme = limitsMailOrganization($this->olga, 'Acme');
    $this->globex = limitsMailOrganization($this->olga, 'Globex');
});

test('a claim counts one invoice mail for the organization and the user, not for the other kind', function () {
    expect(BillingMailLimits::invoices($this->acme, $this->olga)->claim())->toBeNull()
        ->and(limitsMailOrganizationCount($this->acme))->toBe(1)
        ->and(limitsMailUserCount($this->olga))->toBe(1)
        ->and(limitsMailOrganizationCount($this->globex))->toBe(0)
        ->and(limitsMailOrganizationCount($this->acme, 'quote'))->toBe(0)
        ->and(limitsMailUserCount($this->olga, 'paid', 'quote'))->toBe(0);
});

test('the 51st invoice mail of a paid organization is refused and the user counter is untouched', function () {
    limitsMailSet('invoice-mails:2026-12-18:organization:'.$this->acme->id, 50);
    limitsMailSet('invoice-mails:2026-12-18:user:'.$this->ada->id.':paid', 3);

    expect(BillingMailLimits::invoices($this->acme, $this->ada)->claim())
        ->toBe('Your organization has used its invoice emails for today. You can send more after midnight UTC.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(50)
        ->and(limitsMailUserCount($this->ada))->toBe(3);
});

test('the 50th invoice mail of a paid organization still goes', function () {
    limitsMailSet('invoice-mails:2026-12-18:organization:'.$this->acme->id, 49);

    expect(BillingMailLimits::invoices($this->acme, $this->ada)->claim())->toBeNull()
        ->and(limitsMailOrganizationCount($this->acme))->toBe(50);
});

test('the 31st invoice mail of a user across paid organizations is refused and the organization counter is untouched', function () {
    limitsMailSet('invoice-mails:2026-12-18:user:'.$this->olga->id.':paid', 30);
    limitsMailSet('invoice-mails:2026-12-18:organization:'.$this->acme->id, 20);

    expect(BillingMailLimits::invoices($this->acme, $this->olga)->claim())
        ->toBe('You have used your 30 invoice emails for today across your paid organizations. You can send more after midnight UTC.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(20)
        ->and(limitsMailUserCount($this->olga))->toBe(30);
});

test('the user counter is shared by every paid organization of the user', function () {
    foreach (range(1, 20) as $ignored) {
        BillingMailLimits::invoices($this->acme, $this->olga)->claim();
    }

    foreach (range(1, 10) as $ignored) {
        BillingMailLimits::invoices($this->globex, $this->olga)->claim();
    }

    expect(BillingMailLimits::invoices($this->acme, $this->olga)->claim())
        ->toBe('You have used your 30 invoice emails for today across your paid organizations. You can send more after midnight UTC.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(20)
        ->and(limitsMailOrganizationCount($this->globex))->toBe(10);
});

test('a claim works again after midnight UTC', function () {
    limitsMailSet('invoice-mails:2026-12-18:organization:'.$this->acme->id, 50);
    expect(BillingMailLimits::invoices($this->acme, $this->ada)->claim())->not->toBeNull();

    Carbon::setTestNow('2026-12-18 23:59:59');
    expect(BillingMailLimits::invoices($this->acme, $this->ada)->claim())->not->toBeNull();

    Carbon::setTestNow('2026-12-19 00:00:00');
    expect(BillingMailLimits::invoices($this->acme, $this->ada)->claim())->toBeNull()
        ->and(limitsMailOrganizationCount($this->acme, 'invoice', '2026-12-19'))->toBe(1);
});

test('release gives both counters back', function () {
    $limits = BillingMailLimits::invoices($this->acme, $this->olga);
    $limits->claim();
    $limits->claim();

    $limits->release();

    expect(limitsMailOrganizationCount($this->acme))->toBe(1)
        ->and(limitsMailUserCount($this->olga))->toBe(1);
});

test('a spent global budget refuses before counting anything', function () {
    config(['mail.budget.daily' => 1]);
    RateLimiter::increment('mail-budget:daily:2026-12-18', 172800);

    expect(BillingMailLimits::invoices($this->acme, $this->olga)->claim())
        ->toBe('The app has reached its email limit for today. Try again after midnight UTC.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(0)
        ->and(limitsMailUserCount($this->olga))->toBe(0);
});

test('a spent hourly budget refuses with the hourly text', function () {
    config(['mail.budget.hourly' => 1]);
    RateLimiter::increment('mail-budget:hourly:2026-12-18T12', 7200);

    expect(BillingMailLimits::invoices($this->acme, $this->olga)->claim())
        ->toBe('The app has reached its email limit for this hour. Try again in an hour.');
});

test('the free plan allows 20 invoice emails a day to an organization and to a user', function (string $counter) {
    $acme = limitsMailOrganization($this->olga, 'Free Acme', false);
    $keys = [
        'organization' => 'invoice-mails:2026-12-18:organization:'.$acme->id,
        'user' => 'invoice-mails:2026-12-18:user:'.$this->olga->id.':free',
    ];
    limitsMailSet($keys[$counter], 19);

    expect(BillingMailLimits::invoices($acme, $this->olga)->claim())->toBeNull();

    $before = [limitsMailOrganizationCount($acme), limitsMailUserCount($this->olga, 'free')];

    expect(BillingMailLimits::invoices($acme, $this->olga)->claim())->not->toBeNull()
        ->and([limitsMailOrganizationCount($acme), limitsMailUserCount($this->olga, 'free')])->toBe($before);
})->with(['organization', 'user']);
