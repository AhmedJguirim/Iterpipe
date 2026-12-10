<?php

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Mail\InvoiceMailLimits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * FEAT-114: the invoice mail caps (50 per organization, 30 per user, 24 hours).
 */
function limitsMailOrganization(User $owner, string $name): Organization
{
    $organization = Organization::factory()->create(['name' => $name, 'created_by' => $owner->id]);
    $organization->members()->attach($owner->id, ['role' => OrganizationRole::Owner->value]);

    return $organization;
}

function limitsMailOrganizationCount(Organization $organization): int
{
    return (int) RateLimiter::attempts('invoice-mails:organization:'.$organization->id);
}

function limitsMailUserCount(User $user): int
{
    return (int) RateLimiter::attempts('invoice-mails:user:'.$user->id);
}

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->create();
    $this->ada = User::factory()->onboardingCompleted()->create();
    $this->acme = limitsMailOrganization($this->olga, 'Acme');
    $this->globex = limitsMailOrganization($this->olga, 'Globex');
});

test('a claim counts one mail for the organization and the user', function () {
    expect(InvoiceMailLimits::claim($this->acme, $this->olga))->toBeNull()
        ->and(limitsMailOrganizationCount($this->acme))->toBe(1)
        ->and(limitsMailUserCount($this->olga))->toBe(1)
        ->and(limitsMailOrganizationCount($this->globex))->toBe(0);
});

test('the 51st mail of an organization is refused and the user counter is untouched', function () {
    RateLimiter::increment('invoice-mails:organization:'.$this->acme->id, InvoiceMailLimits::WINDOW_SECONDS, 50);
    RateLimiter::increment('invoice-mails:user:'.$this->ada->id, InvoiceMailLimits::WINDOW_SECONDS, 3);

    expect(InvoiceMailLimits::claim($this->acme, $this->ada))
        ->toBe('This organization has sent 50 invoice and quote emails in the last 24 hours. Try again later.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(50)
        ->and(limitsMailUserCount($this->ada))->toBe(3);
});

test('the 50th mail of an organization still goes', function () {
    RateLimiter::increment('invoice-mails:organization:'.$this->acme->id, InvoiceMailLimits::WINDOW_SECONDS, 49);

    expect(InvoiceMailLimits::claim($this->acme, $this->ada))->toBeNull()
        ->and(limitsMailOrganizationCount($this->acme))->toBe(50);
});

test('the 31st mail of a user across organizations is refused and the organization counter is untouched', function () {
    RateLimiter::increment('invoice-mails:user:'.$this->olga->id, InvoiceMailLimits::WINDOW_SECONDS, 30);
    RateLimiter::increment('invoice-mails:organization:'.$this->acme->id, InvoiceMailLimits::WINDOW_SECONDS, 20);

    expect(InvoiceMailLimits::claim($this->acme, $this->olga))
        ->toBe('You have sent 30 invoice and quote emails in the last 24 hours. Try again later.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(20)
        ->and(limitsMailUserCount($this->olga))->toBe(30);
});

test('the user counter is shared by every organization of the user', function () {
    foreach (range(1, 20) as $ignored) {
        InvoiceMailLimits::claim($this->acme, $this->olga);
    }

    foreach (range(1, 10) as $ignored) {
        InvoiceMailLimits::claim($this->globex, $this->olga);
    }

    expect(InvoiceMailLimits::claim($this->acme, $this->olga))
        ->toBe('You have sent 30 invoice and quote emails in the last 24 hours. Try again later.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(20)
        ->and(limitsMailOrganizationCount($this->globex))->toBe(10);
});

test('a claim works again after 24 hours', function () {
    RateLimiter::increment('invoice-mails:organization:'.$this->acme->id, InvoiceMailLimits::WINDOW_SECONDS, 50);
    expect(InvoiceMailLimits::claim($this->acme, $this->ada))->not->toBeNull();

    Carbon::setTestNow('2026-02-22 12:00:01');

    expect(InvoiceMailLimits::claim($this->acme, $this->ada))->toBeNull();
});

test('release gives both counters back', function () {
    InvoiceMailLimits::claim($this->acme, $this->olga);
    InvoiceMailLimits::claim($this->acme, $this->olga);

    InvoiceMailLimits::release($this->acme, $this->olga);

    expect(limitsMailOrganizationCount($this->acme))->toBe(1)
        ->and(limitsMailUserCount($this->olga))->toBe(1);
});

test('a spent global budget refuses before counting anything', function () {
    config(['mail.budget.daily' => 1]);
    RateLimiter::increment('mail-budget:daily:2026-02-21', 172800);

    expect(InvoiceMailLimits::claim($this->acme, $this->olga))
        ->toBe('The app has reached its email limit for today. Try again after midnight UTC.')
        ->and(limitsMailOrganizationCount($this->acme))->toBe(0)
        ->and(limitsMailUserCount($this->olga))->toBe(0);
});

test('a spent hourly budget refuses with the hourly text', function () {
    config(['mail.budget.hourly' => 1]);
    RateLimiter::increment('mail-budget:hourly:2026-02-21T12', 7200);

    expect(InvoiceMailLimits::claim($this->acme, $this->olga))
        ->toBe('The app has reached its email limit for this hour. Try again in an hour.');
});
