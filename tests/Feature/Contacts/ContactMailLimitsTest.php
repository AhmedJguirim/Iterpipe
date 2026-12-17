<?php

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use App\Support\Mail\BillingMailLimits;
use App\Support\Mail\ContactMailLimits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * FEAT-176: the contact mail caps (100 per organization and 50 per user in 24 hours, 20 per user per hour).
 */
function contactLimitsOrganization(User $owner, string $name): Organization
{
    $organization = Organization::factory()->paid()->create(['name' => $name, 'created_by' => $owner->id]);
    $organization->members()->attach($owner->id, ['role' => OrganizationRole::Owner->value]);

    return $organization;
}

function contactLimitsCounts(Organization $organization, User $user): array
{
    return [
        (int) RateLimiter::attempts('contact-mails:organization:'.$organization->id),
        (int) RateLimiter::attempts('contact-mails:user:'.$user->id),
        (int) RateLimiter::attempts('contact-mails:user-hour:'.$user->id),
    ];
}

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->olga = User::factory()->onboardingCompleted()->create();
    $this->ada = User::factory()->onboardingCompleted()->create();
    $this->acme = contactLimitsOrganization($this->olga, 'Acme');
    $this->globex = contactLimitsOrganization($this->olga, 'Globex');
});

test('a claim counts one mail for the organization, the user and the user hour', function () {
    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())->toBeNull()
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([1, 1, 1])
        ->and(contactLimitsCounts($this->globex, $this->ada))->toBe([0, 0, 0]);
});

test('the 101st mail of an organization is refused and the user counters are untouched', function () {
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 100);
    RateLimiter::increment('contact-mails:user:'.$this->ada->id, ContactMailLimits::DAY_SECONDS, 3);
    RateLimiter::increment('contact-mails:user-hour:'.$this->ada->id, ContactMailLimits::HOUR_SECONDS, 2);

    expect(ContactMailLimits::for($this->acme, $this->ada)->claim())
        ->toBe('This organization has sent 100 emails to contacts in the last 24 hours. Try again later.')
        ->and(contactLimitsCounts($this->acme, $this->ada))->toBe([100, 3, 2]);
});

test('the 100th mail of an organization still goes', function () {
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 99);

    expect(ContactMailLimits::for($this->acme, $this->ada)->claim())->toBeNull()
        ->and(contactLimitsCounts($this->acme, $this->ada)[0])->toBe(100);
});

test('the 51st mail of a user across organizations is refused and the other counters are given back', function () {
    RateLimiter::increment('contact-mails:user:'.$this->olga->id, ContactMailLimits::DAY_SECONDS, 50);
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 20);
    RateLimiter::increment('contact-mails:user-hour:'.$this->olga->id, ContactMailLimits::HOUR_SECONDS, 5);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())
        ->toBe('You have sent 50 emails to contacts in the last 24 hours. Try again later.')
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([20, 50, 5]);
});

test('the user counters are shared by every organization of the user', function () {
    foreach (range(1, 10) as $ignored) {
        ContactMailLimits::for($this->acme, $this->olga)->claim();
    }

    foreach (range(1, 10) as $ignored) {
        ContactMailLimits::for($this->globex, $this->olga)->claim();
    }

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())
        ->toBe('You have sent 20 emails to contacts in the last hour. Try again later.')
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([10, 20, 20])
        ->and(contactLimitsCounts($this->globex, $this->olga)[0])->toBe(10);
});

test('the 21st mail of a user in one hour is refused and every counter is given back, then it passes after an hour', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->olga->id, ContactMailLimits::HOUR_SECONDS, 20);
    RateLimiter::increment('contact-mails:user:'.$this->olga->id, ContactMailLimits::DAY_SECONDS, 20);
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 20);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())
        ->toBe('You have sent 20 emails to contacts in the last hour. Try again later.')
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([20, 20, 20]);

    Carbon::setTestNow('2026-02-21 13:00:01');

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())->toBeNull();
});

test('the 20th mail of a user in one hour still goes', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->olga->id, ContactMailLimits::HOUR_SECONDS, 19);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())->toBeNull();
});

test('a claim works again after 24 hours', function () {
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 100);
    expect(ContactMailLimits::for($this->acme, $this->ada)->claim())->not->toBeNull();

    Carbon::setTestNow('2026-02-22 12:00:01');

    expect(ContactMailLimits::for($this->acme, $this->ada)->claim())->toBeNull();
});

test('release gives every counter back', function () {
    $limits = ContactMailLimits::for($this->acme, $this->olga);
    $limits->claim();
    ContactMailLimits::for($this->acme, $this->olga)->claim();

    $limits->release();

    expect(contactLimitsCounts($this->acme, $this->olga))->toBe([1, 1, 1]);
});

test('invoice claims never consume a contact mail slot', function () {
    foreach (range(1, 30) as $ignored) {
        BillingMailLimits::invoices($this->acme, $this->olga)->claim();
    }

    expect(contactLimitsCounts($this->acme, $this->olga))->toBe([0, 0, 0])
        ->and(ContactMailLimits::for($this->acme, $this->olga)->claim())->toBeNull();
});

test('a spent global budget refuses before counting anything', function () {
    config(['mail.budget.daily' => 1]);
    RateLimiter::increment('mail-budget:daily:2026-02-21', 172800);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())
        ->toBe('The app has reached its email limit for today. Try again after midnight UTC.')
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([0, 0, 0]);
});

test('a claim for several recipients counts each person on every counter', function () {
    expect(ContactMailLimits::for($this->acme, $this->olga)->claim(3))->toBeNull()
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([3, 3, 3]);
});

test('a hourly refusal for several recipients gives back every count and names the rule', function () {
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 10);
    RateLimiter::increment('contact-mails:user:'.$this->olga->id, ContactMailLimits::DAY_SECONDS, 10);
    RateLimiter::increment('contact-mails:user-hour:'.$this->olga->id, ContactMailLimits::HOUR_SECONDS, 18);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim(3))
        ->toBe('You have sent 20 emails to contacts in the last hour. Try again later. Each person in To or Cc counts as one email.')
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([10, 10, 18])
        ->and(ContactMailLimits::for($this->acme, $this->olga)->claim(2))->toBeNull()
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([12, 12, 20]);
});

test('the organization and daily refusals for several recipients give back what they counted and carry the suffix', function () {
    RateLimiter::increment('contact-mails:organization:'.$this->acme->id, ContactMailLimits::DAY_SECONDS, 99);

    expect(ContactMailLimits::for($this->acme, $this->ada)->claim(2))
        ->toBe('This organization has sent 100 emails to contacts in the last 24 hours. Try again later. Each person in To or Cc counts as one email.')
        ->and(contactLimitsCounts($this->acme, $this->ada))->toBe([99, 0, 0]);

    RateLimiter::increment('contact-mails:user:'.$this->ada->id, ContactMailLimits::DAY_SECONDS, 49);

    expect(ContactMailLimits::for($this->globex, $this->ada)->claim(2))
        ->toBe('You have sent 50 emails to contacts in the last 24 hours. Try again later. Each person in To or Cc counts as one email.')
        ->and(contactLimitsCounts($this->globex, $this->ada))->toBe([0, 49, 0]);
});

test('a single recipient refusal has no suffix', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->olga->id, ContactMailLimits::HOUR_SECONDS, 20);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim())
        ->toBe('You have sent 20 emails to contacts in the last hour. Try again later.');
});

test('release gives back the same number of recipients', function () {
    $limits = ContactMailLimits::for($this->acme, $this->olga);
    $limits->claim(4);
    $limits->release();

    expect(contactLimitsCounts($this->acme, $this->olga))->toBe([0, 0, 0]);
});

test('the global budget is peeked for every recipient before anything is counted', function () {
    config(['mail.budget.daily' => 3]);
    RateLimiter::increment('mail-budget:daily:2026-02-21', 172800, 2);

    expect(ContactMailLimits::for($this->acme, $this->olga)->claim(2))
        ->toBe('The app has reached its email limit for today. Try again after midnight UTC.')
        ->and(contactLimitsCounts($this->acme, $this->olga))->toBe([0, 0, 0])
        ->and(ContactMailLimits::for($this->acme, $this->olga)->claim(1))->toBeNull();
});
