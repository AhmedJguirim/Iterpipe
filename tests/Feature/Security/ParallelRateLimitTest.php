<?php

use App\Enums\MailPriority;
use App\Enums\MailSender;
use App\Models\Organization;
use App\Models\User;
use App\Support\Auth\VerificationMails;
use App\Support\Mail\BillingMailLimits;
use App\Support\Mail\ContactMailLimits;
use App\Support\Mail\MailBudget;
use App\Support\Security\AtomicRateLimiter;
use App\Support\Security\ClaimedCount;
use App\Support\Security\LoginLimits;
use App\Support\Tenancy\InvitationLimits;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as FrameworkRateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * BUG-124: an array store that runs "the other requests" right before or right after the next atomic increment, which
 * is exactly the gap in the framework limiter between its increment and its put().
 */
class InterleavingCacheStore extends ArrayStore
{
    public ?Closure $beforeNextIncrement = null;

    public ?Closure $afterNextIncrement = null;

    public ?string $afterOnlyForKey = null;

    public int $lowest = PHP_INT_MAX;

    public function increment($key, $value = 1)
    {
        $before = $this->beforeNextIncrement;
        $this->beforeNextIncrement = null;

        if ($before !== null) {
            $before();
        }

        $count = parent::increment($key, $value);
        $this->lowest = min($this->lowest, $count);

        if ($this->afterNextIncrement !== null && ($this->afterOnlyForKey === null || $this->afterOnlyForKey === $key)) {
            $after = $this->afterNextIncrement;
            $this->afterNextIncrement = null;
            $this->afterOnlyForKey = null;
            $after();
        }

        return $count;
    }
}

function parallelLimiterAtZero(string $key, int $seconds): void
{
    RateLimiter::increment($key, $seconds);
    RateLimiter::decrement($key, $seconds);
}

function parallelMailOrganization(string $name = 'Acme'): Organization
{
    return Organization::factory()->timezone('UTC')->create(['name' => $name]);
}

describe('parallel requests cannot pass a limit', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-12-18 12:00:00');

        $this->store = new InterleavingCacheStore;
        $store = $this->store;
        Cache::extend('interleaving', fn () => new Repository($store));

        config([
            'cache.stores.interleaving' => ['driver' => 'interleaving'],
            'cache.limiter' => 'interleaving',
            'mail.budget.daily' => 0,
            'mail.budget.hourly' => 0,
        ]);

        app()->forgetInstance(FrameworkRateLimiter::class);
        RateLimiter::clearResolvedInstance(FrameworkRateLimiter::class);
    });

    it('keeps every count made at the same instant', function () {
        parallelLimiterAtZero('parallel-test', 3600);

        $this->store->afterNextIncrement = function () {
            RateLimiter::increment('parallel-test', 3600);
            RateLimiter::increment('parallel-test', 3600);
        };

        expect(RateLimiter::increment('parallel-test', 3600))->toBe(1)
            ->and(RateLimiter::attempts('parallel-test'))->toBe(3);
    });

    it('keeps every count when the counter does not exist yet', function () {
        $this->store->afterNextIncrement = function () {
            RateLimiter::increment('fresh-test', 3600);
            RateLimiter::increment('fresh-test', 3600);
        };

        RateLimiter::increment('fresh-test', 3600);

        expect(RateLimiter::attempts('fresh-test'))->toBe(3);
    });

    it('does not let a free organization send more than 3 quotes by sending them together', function () {
        $organization = parallelMailOrganization();
        [$one, $two, $three, $four] = User::factory()->count(4)->create()->all();
        parallelLimiterAtZero("quote-mails:2026-12-18:organization:{$organization->id}", 172800);

        $others = [];
        $this->store->afterNextIncrement = function () use ($organization, $two, $three, &$others) {
            $others[] = BillingMailLimits::quotes($organization, $two)->claim();
            $others[] = BillingMailLimits::quotes($organization, $three)->claim();
        };

        $first = BillingMailLimits::quotes($organization, $one)->claim();

        expect($first)->toBeNull()
            ->and($others)->toBe([null, null])
            ->and(BillingMailLimits::quotes($organization, $four)->claim())
            ->toBe('Your organization has used its quote emails for today. You can send more after midnight UTC.')
            ->and(RateLimiter::attempts("quote-mails:2026-12-18:organization:{$organization->id}"))->toBe(3);
    });

    it('does not let contact mail to several people sent together pass 100 per organization', function () {
        $organization = parallelMailOrganization();
        $users = User::factory()->count(6)->create();
        parallelLimiterAtZero("contact-mails:organization:{$organization->id}", ContactMailLimits::DAY_SECONDS);

        $others = [];
        $this->store->afterNextIncrement = function () use ($organization, $users, &$others) {
            foreach ([1, 2, 3, 4] as $index) {
                $others[] = ContactMailLimits::for($organization, $users[$index])->claim(20);
            }
        };

        $first = ContactMailLimits::for($organization, $users[0])->claim(20);

        expect($first)->toBeNull()
            ->and($others)->toBe([null, null, null, null])
            ->and(ContactMailLimits::for($organization, $users[5])->claim())
            ->toBe('This organization has sent 100 emails to contacts in the last 24 hours. Try again later.')
            ->and(RateLimiter::attempts("contact-mails:organization:{$organization->id}"))->toBe(100);
    });

    it('does not let invitations sent together pass 20 per organization', function () {
        $organization = parallelMailOrganization();
        $user = User::factory()->create();
        parallelLimiterAtZero("invitations:organization:{$organization->id}", InvitationLimits::WINDOW_SECONDS);

        $others = [];
        $this->store->afterNextIncrement = function () use ($organization, $user, &$others) {
            foreach (range(1, 19) as $ignored) {
                $others[] = InvitationLimits::for($organization, $user)->claim();
            }
        };

        $first = InvitationLimits::for($organization, $user)->claim();

        expect($first)->toBeNull()
            ->and($others)->toBe(array_fill(0, 19, null))
            ->and(InvitationLimits::for($organization, $user)->claim())
            ->toBe('This organization has sent 20 invitations in the last 24 hours. Try again later.');
    });

    it('does not let verification mails asked for together pass 5 per user', function () {
        $user = User::factory()->create();
        parallelLimiterAtZero("verification-mails:user:{$user->id}", VerificationMails::WINDOW_SECONDS);

        $others = [];
        $this->store->afterNextIncrement = function () use ($user, &$others) {
            foreach (range(1, 4) as $ignored) {
                $others[] = VerificationMails::claim($user);
            }
        };

        $first = VerificationMails::claim($user);

        expect($first)->toBeNull()
            ->and($others)->toBe([null, null, null, null])
            ->and(VerificationMails::claim($user))
            ->toBe('You have asked for 5 verification emails in the last 24 hours. Try again later.');
    });

    it('does not let workers sending together pass the global mail budget', function () {
        config(['mail.budget.daily' => 3]);
        parallelLimiterAtZero('mail-budget:daily:2026-12-18', 172800);

        $others = [];
        $this->store->afterNextIncrement = function () use (&$others) {
            $others[] = MailBudget::claim(MailPriority::Standard);
            $others[] = MailBudget::claim(MailPriority::Standard);
        };

        expect(MailBudget::claim(MailPriority::Standard))->toBeNull()
            ->and($others)->toBe([null, null])
            ->and(MailBudget::claim(MailPriority::Standard))->toBe('daily');
    });

    it('does not let workers sending together pass the secondary monthly mail budget', function () {
        config([
            'mail.mailers.second' => ['transport' => 'array'],
            'mail.secondary.mailer' => 'second',
            'mail.secondary.budget' => ['daily' => 0, 'hourly' => 0, 'monthly' => 3],
        ]);
        $key = 'mail-budget:secondary:monthly:'.now()->utc()->format('Y-m');
        parallelLimiterAtZero($key, 5356800);

        $others = [];
        $this->store->afterNextIncrement = function () use (&$others) {
            $others[] = MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary);
            $others[] = MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary);
        };

        expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull()
            ->and($others)->toBe([null, null])
            ->and(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBe('monthly')
            ->and(RateLimiter::attempts($key))->toBe(3)
            ->and(RateLimiter::attempts('mail-budget:monthly:'.now()->utc()->format('Y-m')))->toBe(0);
    });

    it('gives a claim refused across the month end back on the keys it counted, not on the new month', function () {
        config([
            'mail.mailers.second' => ['transport' => 'array'],
            'mail.secondary.mailer' => 'second',
            'mail.secondary.budget' => ['daily' => 10, 'hourly' => 1, 'monthly' => 10],
        ]);
        Carbon::setTestNow('2026-12-31 23:59:59');

        $december = ['month' => 'mail-budget:secondary:monthly:2026-12', 'day' => 'mail-budget:secondary:daily:2026-12-31', 'hour' => 'mail-budget:secondary:hourly:2026-12-31T23'];
        $january = ['month' => 'mail-budget:secondary:monthly:2027-01', 'day' => 'mail-budget:secondary:daily:2027-01-01', 'hour' => 'mail-budget:secondary:hourly:2027-01-01T00'];

        expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull();

        $others = [];
        $this->store->afterOnlyForKey = $december['hour'];
        $this->store->afterNextIncrement = function () use (&$others) {
            Carbon::setTestNow('2027-01-01 00:00:00');
            $others[] = MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary);
        };

        expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBe('hourly')
            ->and($others)->toBe([null])
            ->and(array_map(fn (string $key): int => RateLimiter::attempts($key), $december))->toBe(['month' => 1, 'day' => 1, 'hour' => 1])
            ->and(array_map(fn (string $key): int => RateLimiter::attempts($key), $january))->toBe(['month' => 1, 'day' => 1, 'hour' => 1]);
    });

    it('gives back only what requests refused together counted', function () {
        $organization = parallelMailOrganization();
        [$one, $two] = User::factory()->count(2)->create()->all();
        $key = "invitations:organization:{$organization->id}";
        RateLimiter::increment($key, InvitationLimits::WINDOW_SECONDS, 20);

        $others = [];
        $this->store->afterNextIncrement = function () use ($organization, $two, &$others) {
            $others[] = InvitationLimits::for($organization, $two)->claim();
        };

        $refusal = 'This organization has sent 20 invitations in the last 24 hours. Try again later.';

        expect(InvitationLimits::for($organization, $one)->claim())->toBe($refusal)
            ->and($others)->toBe([$refusal])
            ->and(RateLimiter::attempts($key))->toBe(20);
    });

    it('still locks an email when wrong passwords arrive in parallel', function () {
        $key = 'login-account:'.sha1('ann@example.com');
        $repository = Cache::store('interleaving');
        $repository->add($key.':timer', now()->addSeconds(900)->getTimestamp(), 900);
        $repository->add($key, 0, 900);

        $this->store->afterNextIncrement = function () {
            foreach (range(1, 9) as $ignored) {
                LoginLimits::recordFailure('ann@example.com');
            }
        };

        LoginLimits::recordFailure('ann@example.com');

        expect(LoginLimits::isLocked('ann@example.com'))->toBeTrue()
            ->and(RateLimiter::attempts($key))->toBe(10);
    });

    it('does not buy extra emails with a give-back after the window ended', function () {
        $organization = parallelMailOrganization();
        $user = User::factory()->create();

        $limits = ContactMailLimits::for($organization, $user);

        expect($limits->claim(20))->toBeNull();

        Carbon::setTestNow('2026-12-18 13:00:01');
        $limits->release();

        expect(RateLimiter::attempts("contact-mails:user-hour:{$user->id}"))->toBe(0)
            ->and(ContactMailLimits::for($organization, $user)->claim(20))->toBeNull()
            ->and(ContactMailLimits::for($organization, $user)->claim())
            ->toBe('You have sent 20 emails to contacts in the last hour. Try again later.');
    });

    it('never lowers a new window when another request reads the old end of the window in its first instant', function () {
        $first = ClaimedCount::take('race', 3600, 2);

        Carbon::setTestNow('2026-12-18 13:00:01');

        $this->store->afterNextIncrement = function () {
            ClaimedCount::take('race', 3600, 5)->giveBack();
        };

        $new = ClaimedCount::take('race', 3600);

        expect($first->count)->toBe(2)
            ->and($new->count)->toBe(1)
            ->and(RateLimiter::attempts('race'))->toBe(6);
    });

    it('does not touch the count of the new window with a late give-back', function () {
        RateLimiter::increment('late-test', 60, 5);

        Carbon::setTestNow('2026-12-18 12:01:01');
        RateLimiter::increment('late-test', 60);
        RateLimiter::decrement('late-test', 60, 5);

        expect(RateLimiter::attempts('late-test'))->toBe(1);

        Carbon::setTestNow('2026-12-18 12:02:02');

        expect(RateLimiter::attempts('late-test'))->toBe(0);
    });

    it('never creates a counter by giving back', function () {
        expect(RateLimiter::decrement('never-counted', 60, 3))->toBe(0)
            ->and($this->store->get('never-counted'))->toBeNull();
    });

    it('never goes below zero when a count is given back twice', function () {
        RateLimiter::increment('twice-test', 60);
        RateLimiter::decrement('twice-test', 60);
        RateLimiter::decrement('twice-test', 60);

        expect(RateLimiter::attempts('twice-test'))->toBe(0);
    });

    it('lets a counter that expires while being counted still end', function () {
        $store = $this->store;
        RateLimiter::increment('expiry-test', 60);

        $this->store->beforeNextIncrement = fn () => $store->forget('expiry-test');

        expect(RateLimiter::increment('expiry-test', 60))->toBe(1);

        Carbon::setTestNow('2026-12-18 12:01:01');

        expect(RateLimiter::attempts('expiry-test'))->toBe(0);
    });

    it('keeps the lifetime of the first count, so later counts do not extend a cooldown', function () {
        RateLimiter::increment('cooldown-test', 60);

        Carbon::setTestNow('2026-12-18 12:00:30');
        RateLimiter::increment('cooldown-test', 60);

        expect(RateLimiter::availableIn('cooldown-test'))->toBe(30);

        Carbon::setTestNow('2026-12-18 12:01:10');

        expect(RateLimiter::attempts('cooldown-test'))->toBe(0);
    });

    it('ignores a late give-back larger than the count and keeps the window of the new count', function () {
        RateLimiter::increment('renewed-test', 60, 5);

        Carbon::setTestNow('2026-12-18 12:01:01');
        RateLimiter::increment('renewed-test', 60);

        Carbon::setTestNow('2026-12-18 12:01:31');

        expect(RateLimiter::decrement('renewed-test', 60, 5))->toBe(1)
            ->and($this->store->lowest)->toBe(1);

        Carbon::setTestNow('2026-12-18 12:02:10');

        expect(RateLimiter::attempts('renewed-test'))->toBe(0);
    });

    it('never lets claims between a late give-back and its repair pass the limit', function () {
        RateLimiter::increment('late-big', 60, 20);

        Carbon::setTestNow('2026-12-18 12:01:01');
        $accepted = 0;
        $claim = function () use (&$accepted): bool {
            if (RateLimiter::increment('late-big', 60, 10) > 20) {
                RateLimiter::decrement('late-big', 60, 10);

                return false;
            }

            $accepted += 10;

            return true;
        };
        $claim();
        $this->store->lowest = PHP_INT_MAX;

        $this->store->afterNextIncrement = function () use ($claim) {
            $claim();
            $claim();
        };

        RateLimiter::decrement('late-big', 60, 20);
        $claim();
        $claim();

        expect($accepted)->toBeLessThanOrEqual(20)
            ->and($this->store->lowest)->toBeGreaterThanOrEqual(0)
            ->and(RateLimiter::attempts('late-big'))->toBeLessThanOrEqual(20);
    });

    it('adds back what a second give-back at the same instant took below zero', function () {
        RateLimiter::increment('twice-race', 60);

        $this->store->beforeNextIncrement = fn () => RateLimiter::decrement('twice-race', 60);

        RateLimiter::decrement('twice-race', 60);

        expect(RateLimiter::attempts('twice-race'))->toBe(0);
    });

    it('gives a counter that expired during a give-back a lifetime again', function () {
        $store = $this->store;
        RateLimiter::increment('vanish-race', 60, 2);

        $this->store->beforeNextIncrement = fn () => $store->forget('vanish-race');

        expect(RateLimiter::decrement('vanish-race', 60, 2))->toBe(0)
            ->and(RateLimiter::attempts('vanish-race'))->toBe(0);

        Carbon::setTestNow('2026-12-18 12:01:01');

        expect($this->store->get('vanish-race'))->toBeNull();
    });

    it('gives back on the same counter when the key needs cleaning', function () {
        RateLimiter::increment('caf'."\u{e9}".'-test', 60);
        RateLimiter::decrement('caf'."\u{e9}".'-test', 60);

        expect(RateLimiter::attempts('caf'."\u{e9}".'-test'))->toBe(0);
    });
});

describe('the binding', function () {
    it('gives the whole app the safe limiter', function () {
        expect(app(FrameworkRateLimiter::class))->toBeInstanceOf(AtomicRateLimiter::class)
            ->and(RateLimiter::getFacadeRoot())->toBe(app(FrameworkRateLimiter::class));

        foreach (['invoice-pdf', 'livewire-uploads', 'csp-reports', 'task-mail-unsubscribe', 'password-reset'] as $name) {
            expect(RateLimiter::limiter($name))->not->toBeNull();
        }
    });
});
