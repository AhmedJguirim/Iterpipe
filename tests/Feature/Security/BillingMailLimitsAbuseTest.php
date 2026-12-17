<?php

use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\BillingMailLimits;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-242: hostile uses of the daily quote email limit. Every refusal is a danger notification with the exact body,
 * one security line with reason "limit", and writes nothing: no email, no ledger row, no activity, quote still Draft,
 * counters unchanged.
 */
function billingAbuseMessages(): int
{
    return Mail::mailer()->getSymfonyTransport()->messages()->count();
}

/**
 * @return array{recipient: string, subject: string, message: string}
 */
function billingAbuseData(): array
{
    return ['recipient' => 'zoe@client.test', 'subject' => 'Quote Q-0001', 'message' => 'Hello'];
}

function billingAbuseCount(string $key): int
{
    return (int) RateLimiter::attempts($key);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 12:00:00');
    Cache::flush();
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex']);

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga']);
    $this->gus = User::factory()->onboardingCompleted()->create(['name' => 'Gus']);
    $this->acme->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->globex->members()->attach($this->gus, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);

    $this->makeQuote = function (Organization $organization, QuoteStatus $status = QuoteStatus::Draft): Quote {
        Filament::setTenant($organization);
        $contact = Contact::factory()->create(['organization_id' => $organization->id, 'email' => 'zoe@client.test']);
        $quote = Quote::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id, 'created_by' => $this->olga->id, 'quote_number' => 'Q-0001', 'valid_until' => '2027-01-09', 'status' => QuoteStatus::Draft]);
        app(QuoteLines::class)->replace($quote, [invoiceLineState('Design', '2', '150.00')]);
        $quote->forceFill(['status' => $status])->save();

        return $quote->refresh();
    };

    $this->as = function (User $user, Organization $organization): void {
        $this->actingAs($user);
        Filament::setTenant($organization);
    };

    $this->open = function (Quote $quote, User $user, Organization $organization) {
        ($this->as)($user, $organization);

        return Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('sendQuote');
    };

    $this->setPlan = fn (Organization $organization, OrganizationPlan $plan) => Organization::query()->whereKey($organization->id)->update(['plan' => $plan->value]);

    $this->orgKey = fn (Organization $organization): string => 'quote-mails:2026-12-18:organization:'.$organization->id;
    $this->userKey = fn (User $user, string $plan): string => "quote-mails:2026-12-18:user:{$user->id}:{$plan}";

    $this->assertRefusedAndNothingWritten = function (Quote $quote, string $body, array $counts): void {
        $notification = sentFilamentNotifications()->last();

        expect($notification->getTitle())->toBe('Too many quote emails')
            ->and($notification->getBody())->toBe($body)
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Draft)
            ->and(billingAbuseMessages())->toBe(0)
            ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0);

        foreach ($counts as $key => $expected) {
            expect(billingAbuseCount($key))->toBe($expected);
        }
    };
});

it('refuses the second of two windows opened with one quote email left, and logs it once', function () {
    $quote = ($this->makeQuote)($this->acme);
    RateLimiter::increment(($this->orgKey)($this->acme), 172800, 2);
    $first = ($this->open)($quote, $this->olga, $this->acme);
    $second = ($this->open)($quote, $this->olga, $this->acme);
    $log = fakeSecurityLog();

    $first->setActionData(billingAbuseData())->callMountedAction()->assertHasNoActionErrors();
    expect(billingAbuseMessages())->toBe(1);
    sentFilamentNotifications();

    $second->setActionData(billingAbuseData())->callMountedAction();

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('quote_mail.refused')
        ->and($entries[0]['context'])->toMatchArray(['quote_id' => $quote->id, 'reason' => 'limit'])
        ->and(billingAbuseMessages())->toBe(1)
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(1)
        ->and(billingAbuseCount(($this->orgKey)($this->acme)))->toBe(3)
        ->and(billingAbuseCount(($this->userKey)($this->olga, 'free')))->toBe(1)
        ->and(sentFilamentNotifications()->last()->getBody())->toBe('Your organization has used its quote emails for today. You can send more after midnight UTC. To send it now, use Download PDF and email it yourself.');
});

it('refuses callMountedAction on a window opened with nothing left, even though the button is gone', function () {
    $quote = ($this->makeQuote)($this->acme);
    RateLimiter::increment(($this->orgKey)($this->acme), 172800, 3);
    $page = ($this->open)($quote, $this->olga, $this->acme);

    expect($page->instance()->getMountedAction()->getModalSubmitAction())->toBeNull();

    $page->setActionData(billingAbuseData())->callMountedAction();

    ($this->assertRefusedAndNothingWritten)($quote, 'Your organization has used its quote emails for today. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', [
        ($this->orgKey)($this->acme) => 3,
        ($this->userKey)($this->olga, 'free') => 0,
    ]);
});

it('does not give more by using a second free organization of the same user', function () {
    ($this->setPlan)($this->globex, OrganizationPlan::Free);
    RateLimiter::increment(($this->userKey)($this->olga, 'free'), 172800, 3);
    $quote = ($this->makeQuote)($this->globex);

    ($this->open)($quote, $this->olga, $this->globex)->setActionData(billingAbuseData())->callMountedAction();

    ($this->assertRefusedAndNothingWritten)($quote, 'You have used your 3 quote emails for today across your free organizations. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', [
        ($this->orgKey)($this->globex) => 0,
        ($this->userKey)($this->olga, 'free') => 3,
    ]);

    ($this->open)($quote, $this->gus, $this->globex)->setActionData(billingAbuseData())->callMountedAction()->assertHasNoActionErrors();

    expect(billingAbuseMessages())->toBe(1)
        ->and(billingAbuseCount(($this->userKey)($this->gus, 'free')))->toBe(1);
});

it('refuses a window opened on a paid organization that became free in the meantime', function () {
    ($this->setPlan)($this->acme, OrganizationPlan::Paid);
    $quote = ($this->makeQuote)($this->acme);
    RateLimiter::increment(($this->orgKey)($this->acme), 172800, 10);
    $page = ($this->open)($quote, $this->olga, $this->acme);

    ($this->setPlan)($this->acme, OrganizationPlan::Free);
    $page->setActionData(billingAbuseData())->callMountedAction();

    ($this->assertRefusedAndNothingWritten)($quote, 'Your organization has used its quote emails for today. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', [
        ($this->orgKey)($this->acme) => 10,
        ($this->userKey)($this->olga, 'free') => 0,
        ($this->userKey)($this->olga, 'paid') => 0,
    ]);
});

it('gives back everything a refused claim counted, so refusals can be repeated without eating the allowance', function () {
    RateLimiter::increment(($this->userKey)($this->olga, 'free'), 172800, 3);

    foreach (range(1, 5) as $ignored) {
        expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->not->toBeNull();
    }

    expect(billingAbuseCount(($this->orgKey)($this->acme)))->toBe(0)
        ->and(billingAbuseCount(($this->userKey)($this->olga, 'free')))->toBe(3);

    RateLimiter::increment(($this->orgKey)($this->acme), 172800, 3);
    RateLimiter::clear(($this->userKey)($this->olga, 'free'));

    foreach (range(1, 5) as $ignored) {
        expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->not->toBeNull();
    }

    expect(billingAbuseCount(($this->orgKey)($this->acme)))->toBe(3)
        ->and(billingAbuseCount(($this->userKey)($this->olga, 'free')))->toBe(0);
});

it('lets two instances made before either claims pass only the allowance together', function () {
    RateLimiter::increment(($this->orgKey)($this->acme), 172800, 2);
    $first = BillingMailLimits::quotes($this->acme, $this->olga);
    $second = BillingMailLimits::quotes($this->acme, $this->olga);

    expect($first->refusal())->toBeNull()
        ->and($second->refusal())->toBeNull()
        ->and($first->claim())->toBeNull()
        ->and($second->claim())->not->toBeNull()
        ->and(billingAbuseCount(($this->orgKey)($this->acme)))->toBe(3);
});

it('does not let a plan key forged by the free organization object reach the paid counters', function () {
    $this->acme->plan = OrganizationPlan::Paid;

    foreach (range(1, 3) as $ignored) {
        BillingMailLimits::quotes($this->acme, $this->olga)->claim();
    }

    expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->not->toBeNull()
        ->and(billingAbuseCount(($this->userKey)($this->olga, 'paid')))->toBe(0)
        ->and(billingAbuseCount(($this->userKey)($this->olga, 'free')))->toBe(3);
});

it('keeps the refusal notification free of markup: it only holds fixed texts', function () {
    $quote = ($this->makeQuote)($this->acme);
    RateLimiter::increment(($this->orgKey)($this->acme), 172800, 3);

    ($this->open)($quote, $this->olga, $this->acme)->setActionData(billingAbuseData())->callMountedAction()
        ->assertNotified(Notification::make()->danger()->title('Too many quote emails')->body('Your organization has used its quote emails for today. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.'));
});
