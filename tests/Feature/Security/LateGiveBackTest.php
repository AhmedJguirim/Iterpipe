<?php

use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\VerificationMails;
use App\Support\Mail\ContactMailLimits;
use App\Support\Security\ClaimedCount;
use App\Support\Tenancy\InvitationLimits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * BUG-125: a count given back after its window ended must leave the new window alone.
 */
const LATE_GIVE_BACK_HOUR_REFUSAL = 'You have sent 20 emails to contacts in the last hour. Try again later.';

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 12:00:00');
    config(['mail.budget.daily' => 0, 'mail.budget.hourly' => 0]);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme']);
    $this->mia = User::factory()->create();
});

/**
 * @return array{organization: int, user: int, hour: int}
 */
function lateGiveBackContactCounts(Organization $organization, User $user): array
{
    return [
        'organization' => RateLimiter::attempts("contact-mails:organization:{$organization->id}"),
        'user' => RateLimiter::attempts("contact-mails:user:{$user->id}"),
        'hour' => RateLimiter::attempts("contact-mails:user-hour:{$user->id}"),
    ];
}

test('a late give-back does not open the new hour', function () {
    $a = ContactMailLimits::for($this->acme, $this->mia);
    $b = ContactMailLimits::for($this->acme, $this->mia);

    expect($a->claim(20))->toBeNull();

    Carbon::setTestNow('2026-12-18 13:00:01');

    expect($b->claim(20))->toBeNull();

    $a->release();

    expect(lateGiveBackContactCounts($this->acme, $this->mia))->toBe(['organization' => 20, 'user' => 20, 'hour' => 20])
        ->and(ContactMailLimits::for($this->acme, $this->mia)->claim())->toBe(LATE_GIVE_BACK_HOUR_REFUSAL);
});

test('a give-back in its own window still works', function () {
    $a = ContactMailLimits::for($this->acme, $this->mia);
    $b = ContactMailLimits::for($this->acme, $this->mia);

    $a->claim(4);

    Carbon::setTestNow('2026-12-18 12:10:00');
    $b->claim(3);

    Carbon::setTestNow('2026-12-18 12:30:00');
    $a->release();

    expect(lateGiveBackContactCounts($this->acme, $this->mia))->toBe(['organization' => 3, 'user' => 3, 'hour' => 3]);
});

test('releasing twice gives back once', function () {
    $a = ContactMailLimits::for($this->acme, $this->mia);
    $b = ContactMailLimits::for($this->acme, $this->mia);
    $a->claim(2);
    $b->claim(2);

    $a->release();
    $a->release();

    expect(lateGiveBackContactCounts($this->acme, $this->mia))->toBe(['organization' => 2, 'user' => 2, 'hour' => 2]);
});

test('releasing without a claim gives nothing back', function () {
    ContactMailLimits::for($this->acme, $this->mia)->claim(3);

    ContactMailLimits::for($this->acme, $this->mia)->release();

    expect(lateGiveBackContactCounts($this->acme, $this->mia))->toBe(['organization' => 3, 'user' => 3, 'hour' => 3]);
});

test('releasing after a refused claim gives nothing back', function () {
    RateLimiter::increment("contact-mails:user-hour:{$this->mia->id}", ContactMailLimits::HOUR_SECONDS, 20);
    $a = ContactMailLimits::for($this->acme, $this->mia);

    expect($a->claim())->toBe(LATE_GIVE_BACK_HOUR_REFUSAL);

    $a->release();

    expect(lateGiveBackContactCounts($this->acme, $this->mia))->toBe(['organization' => 0, 'user' => 0, 'hour' => 20]);
});

test('a late invitation give-back does not lower the new day', function () {
    $organizationKey = "invitations:organization:{$this->acme->id}";
    $userKey = "invitations:user:{$this->mia->id}";
    $a = InvitationLimits::for($this->acme, $this->mia);
    $b = InvitationLimits::for($this->acme, $this->mia);

    expect($a->claim())->toBeNull();

    Carbon::setTestNow('2026-12-19 12:00:01');

    expect($b->claim())->toBeNull();

    $a->release();

    expect(RateLimiter::attempts($organizationKey))->toBe(1)
        ->and(RateLimiter::attempts($userKey))->toBe(1);
});

test('an invitation give-back in its own window still works', function () {
    $a = InvitationLimits::for($this->acme, $this->mia);
    $a->claim();
    InvitationLimits::for($this->acme, $this->mia)->claim();

    Carbon::setTestNow('2026-12-18 20:00:00');
    $a->release();

    expect(RateLimiter::attempts("invitations:organization:{$this->acme->id}"))->toBe(1)
        ->and(RateLimiter::attempts("invitations:user:{$this->mia->id}"))->toBe(1);
});

test('a refused verification mail claim gives its count back and a late one leaves the new day alone', function () {
    $key = "verification-mails:user:{$this->mia->id}";

    foreach (range(1, 5) as $ignored) {
        expect(VerificationMails::claim($this->mia))->toBeNull();
    }

    expect(VerificationMails::claim($this->mia))->toBe('You have asked for 5 verification emails in the last 24 hours. Try again later.')
        ->and(RateLimiter::attempts($key))->toBe(5);

    Carbon::setTestNow('2026-12-19 12:00:01');

    expect(VerificationMails::claim($this->mia))->toBeNull()
        ->and(RateLimiter::attempts($key))->toBe(1);
});

test('releasing an invitation twice gives back once', function () {
    $a = InvitationLimits::for($this->acme, $this->mia);
    $b = InvitationLimits::for($this->acme, $this->mia);
    $a->claim();
    $b->claim();

    $a->release();
    $a->release();

    expect(RateLimiter::attempts("invitations:organization:{$this->acme->id}"))->toBe(1)
        ->and(RateLimiter::attempts("invitations:user:{$this->mia->id}"))->toBe(1);
});

describe('ClaimedCount', function () {
    it('gives back until the last 5 seconds of the window', function (string $time, int $count) {
        $claim = ClaimedCount::take('edge', 3600, 3);

        Carbon::setTestNow("2026-12-18 {$time}");
        $claim->giveBack();

        expect(RateLimiter::attempts('edge'))->toBe($count);
    })->with([
        'at 12:59:54' => ['12:59:54', 0],
        'at 12:59:55' => ['12:59:55', 3],
    ]);

    it('ends a window restarted after a give-back when its counter ends', function () {
        ClaimedCount::take('restart', 3600)->giveBack();

        Carbon::setTestNow('2026-12-18 12:50:00');
        ClaimedCount::take('restart', 3600, 5);

        Carbon::setTestNow('2026-12-18 13:10:00');
        $b = ClaimedCount::take('restart', 3600, 4);

        Carbon::setTestNow('2026-12-18 13:50:01');
        $c = ClaimedCount::take('restart', 3600, 6);

        $b->giveBack();

        expect(RateLimiter::attempts('restart'))->toBe(6);

        Carbon::setTestNow('2026-12-18 13:55:00');
        $c->giveBack();

        expect(RateLimiter::attempts('restart'))->toBe(0);
    });

    it('gives back a claim of a restarted window after the first window ended', function () {
        ClaimedCount::take('restart-2', 3600)->giveBack();

        Carbon::setTestNow('2026-12-18 12:50:00');
        $claim = ClaimedCount::take('restart-2', 3600, 5);

        Carbon::setTestNow('2026-12-18 13:10:00');
        $claim->giveBack();

        expect(RateLimiter::attempts('restart-2'))->toBe(0);
    });

    it('handles a counter that already existed without an end key', function () {
        RateLimiter::increment('old', 3600, 19);

        Carbon::setTestNow('2026-12-18 12:10:00');
        $first = ClaimedCount::take('old', 3600);

        Carbon::setTestNow('2026-12-18 12:20:00');
        $first->giveBack();

        expect(RateLimiter::attempts('old'))->toBe(19);

        $second = ClaimedCount::take('old', 3600);

        Carbon::setTestNow('2026-12-18 13:00:01');
        ClaimedCount::take('old', 3600, 7);
        $second->giveBack();

        expect(RateLimiter::attempts('old'))->toBe(7);
    });

    it('does not write a counter or an end key when nothing is counted', function () {
        $claim = ClaimedCount::take('unused', 3600);
        $claim->giveBack();
        $claim->giveBack();

        expect(RateLimiter::attempts('unused'))->toBe(0);
    });
});
