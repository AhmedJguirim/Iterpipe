<?php

use App\Enums\MailPriority;
use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Mail\QuoteMail;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\BillingMailLimits;
use App\Support\Mail\MailBudget;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-242: the daily quote email limits (free 3 / 3, paid 50 / 30, per UTC day) and what the Send window shows.
 */
function quoteLimitsOrg(string $name, bool $paid, User ...$owners): Organization
{
    $organization = ($paid ? Organization::factory()->paid() : Organization::factory())->timezone('UTC')->create(['name' => $name]);

    foreach ($owners as $owner) {
        $organization->members()->attach($owner->id, ['role' => OrganizationRole::Owner->value]);
    }

    return $organization;
}

function quoteLimitsOrgKey(Organization $organization, string $kind = 'quote', string $day = '2026-12-18'): string
{
    return "{$kind}-mails:{$day}:organization:{$organization->id}";
}

function quoteLimitsUserKey(User $user, string $plan, string $kind = 'quote', string $day = '2026-12-18'): string
{
    return "{$kind}-mails:{$day}:user:{$user->id}:{$plan}";
}

function quoteLimitsAttempts(string $key): int
{
    return (int) RateLimiter::attempts($key);
}

function quoteLimitsPreset(string $key, int $count): void
{
    RateLimiter::increment($key, 172800, $count);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 12:00:00');
    Cache::flush();
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga']);
    $this->adam = User::factory()->onboardingCompleted()->create(['name' => 'Adam']);
    $this->acme = quoteLimitsOrg('Acme Studio', false, $this->olga, $this->adam);
    $this->globex = quoteLimitsOrg('Globex', true, $this->olga);
    $this->setPlan = fn (Organization $organization, OrganizationPlan $plan) => Organization::query()->whereKey($organization->id)->update(['plan' => $plan->value]);
});

it('has its own limits for every plan and counter', function (string $kind, bool $paid, string $counter, int $limit) {
    $organization = quoteLimitsOrg('Plan org', $paid, $this->olga);
    $plan = $paid ? 'paid' : 'free';
    $keys = [
        'organization' => quoteLimitsOrgKey($organization, $kind),
        'user' => quoteLimitsUserKey($this->olga, $plan, $kind),
    ];
    $make = fn (): BillingMailLimits => $kind === 'quote'
        ? BillingMailLimits::quotes($organization, $this->olga)
        : BillingMailLimits::invoices($organization, $this->olga);

    quoteLimitsPreset($keys[$counter], $limit - 1);

    expect($make()->claim())->toBeNull();

    $before = [quoteLimitsAttempts($keys['organization']), quoteLimitsAttempts($keys['user'])];

    expect($make()->claim())->not->toBeNull()
        ->and([quoteLimitsAttempts($keys['organization']), quoteLimitsAttempts($keys['user'])])->toBe($before);
})->with([
    'quote free organization' => ['quote', false, 'organization', 3],
    'quote free user' => ['quote', false, 'user', 3],
    'invoice free organization' => ['invoice', false, 'organization', 20],
    'invoice free user' => ['invoice', false, 'user', 20],
    'quote paid organization' => ['quote', true, 'organization', 50],
    'quote paid user' => ['quote', true, 'user', 30],
    'invoice paid organization' => ['invoice', true, 'organization', 50],
    'invoice paid user' => ['invoice', true, 'user', 30],
]);

it('does not share a count between quotes and invoices', function () {
    foreach (range(1, 3) as $ignored) {
        expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->toBeNull();
    }

    expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->not->toBeNull()
        ->and(BillingMailLimits::invoices($this->acme, $this->olga)->claim())->toBeNull()
        ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme, 'invoice')))->toBe(1)
        ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free', 'invoice')))->toBe(1)
        ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(3);
});

it('counts the UTC day, whatever the timezone of the organization', function () {
    $this->acme->update(['timezone' => 'Pacific/Auckland']);
    Carbon::setTestNow('2026-12-18 23:59:00');

    foreach (range(1, 3) as $ignored) {
        BillingMailLimits::quotes($this->acme, $this->olga)->claim();
    }

    Carbon::setTestNow('2026-12-18 23:59:59');
    expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->toBe('Your organization has used its quote emails for today. You can send more after midnight UTC.');

    Carbon::setTestNow('2026-12-19 00:00:00');
    expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->toBeNull()
        ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme, 'quote', '2026-12-19')))->toBe(1)
        ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme, 'quote', '2026-12-18')))->toBe(3);
});

it('keeps the user count per plan across the organizations of one user', function () {
    quoteLimitsPreset(quoteLimitsUserKey($this->olga, 'paid'), 30);

    expect(BillingMailLimits::quotes($this->globex, $this->olga)->claim())
        ->toBe('You have used your 30 quote emails for today across your paid organizations. You can send more after midnight UTC.');

    foreach (range(1, 3) as $ignored) {
        expect(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->toBeNull();
    }

    $secondFree = quoteLimitsOrg('Second free', false, $this->olga);

    expect(BillingMailLimits::quotes($secondFree, $this->olga)->claim())
        ->toBe('You have used your 3 quote emails for today across your free organizations. You can send more after midnight UTC.');
});

it('reads the plan from the database, so a stale organization object does not keep the old limits', function () {
    foreach (range(1, 3) as $ignored) {
        BillingMailLimits::quotes($this->acme, $this->olga)->claim();
    }

    ($this->setPlan)($this->acme, OrganizationPlan::Paid);

    expect($this->acme->plan)->toBe(OrganizationPlan::Free)
        ->and(BillingMailLimits::quotes($this->acme, $this->olga)->claim())->toBeNull()
        ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(4)
        ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'paid')))->toBe(1);

    ($this->setPlan)($this->acme, OrganizationPlan::Free);

    expect(BillingMailLimits::quotes($this->acme, $this->adam)->claim())
        ->toBe('Your organization has used its quote emails for today. You can send more after midnight UTC.');
});

it('counts an organization that no longer exists as free', function () {
    $this->acme->forceDelete();

    expect(BillingMailLimits::quotes($this->acme, $this->olga)->leftText())
        ->toBe('Your organization has 3 of 3 quote emails left today (resets at midnight UTC).');
});

describe('release', function () {
    it('gives back both counters, once', function () {
        $limits = BillingMailLimits::quotes($this->acme, $this->olga);
        $limits->claim();
        BillingMailLimits::quotes($this->acme, $this->adam)->claim();

        $limits->release();
        $limits->release();

        expect(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(1)
            ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free')))->toBe(0)
            ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->adam, 'free')))->toBe(1);
    });

    it('does nothing without an accepted claim', function () {
        quoteLimitsPreset(quoteLimitsOrgKey($this->acme), 3);
        $limits = BillingMailLimits::quotes($this->acme, $this->olga);

        $limits->release();
        expect(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(3);

        $limits->claim();
        $limits->release();

        expect(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(3)
            ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free')))->toBe(0);
    });

    it('restores the day of its claim when midnight passed', function () {
        Carbon::setTestNow('2026-12-18 23:59:59');
        $limits = BillingMailLimits::quotes($this->acme, $this->olga);
        $limits->claim();

        Carbon::setTestNow('2026-12-19 00:00:01');
        $limits->release();

        expect(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme, 'quote', '2026-12-18')))->toBe(0)
            ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme, 'quote', '2026-12-19')))->toBe(0);
    });

    it('restores the user counter of the plan it was claimed under after a plan switch', function () {
        $limits = BillingMailLimits::quotes($this->acme, $this->olga);
        $limits->claim();

        ($this->setPlan)($this->acme, OrganizationPlan::Paid);
        $limits->release();

        expect(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free')))->toBe(0)
            ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'paid')))->toBe(0)
            ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(0);
    });
});

it('keeps the count of an email that is cancelled at delivery', function () {
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);
    $contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => 'zoe@client.test']);
    $quote = Quote::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $contact->id, 'created_by' => $this->olga->id, 'status' => QuoteStatus::Draft]);
    app(QuoteLines::class)->replace($quote, [invoiceLineState('Design', '2', '150.00')]);
    $quote->forceFill(['status' => QuoteStatus::Sent])->save();
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->olga->id,
        'quote_id' => $quote->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Quote,
        'contact_id' => $contact->id,
        'recipient_email' => 'zoe@client.test',
    ]);
    BillingMailLimits::quotes($this->acme, $this->olga)->claim();
    $before = [quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)), quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free'))];

    config(['mail.budget.daily' => 1]);
    MailBudget::claim(MailPriority::Standard);
    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and([quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)), quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free'))])->toBe($before);
});

describe('the Send window', function () {
    beforeEach(function () {
        $this->actingAs($this->olga);
        Filament::setTenant($this->acme);
        $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Client', 'email' => 'zoe@client.test']);
        $this->makeQuote = function (QuoteStatus $status = QuoteStatus::Draft, ?Organization $organization = null): Quote {
            $organization ??= $this->acme;
            Filament::setTenant($organization);
            $contact = $organization->is($this->acme) ? $this->zoe : Contact::factory()->create(['organization_id' => $organization->id, 'email' => 'x@client.test']);
            $quote = Quote::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id, 'created_by' => $this->olga->id, 'quote_number' => 'Q-0001', 'valid_until' => '2027-01-09']);
            app(QuoteLines::class)->replace($quote, [invoiceLineState('Design', '2', '150.00')]);
            $quote->forceFill(['status' => $status])->save();

            return $quote->refresh();
        };
        $this->open = function (Quote $quote, ?Organization $organization = null) {
            $this->actingAs($this->olga);
            Filament::setTenant($organization ?? $this->acme);

            return Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('sendQuote');
        };
        $this->description = fn ($page): string => $page->instance()->getMountedAction()->getModalDescription();
    });

    it('shows how many are left, with the limit it belongs to', function (int $organizationCount, int $userCount, string $text) {
        $quote = ($this->makeQuote)();
        quoteLimitsPreset(quoteLimitsOrgKey($this->acme), $organizationCount);
        quoteLimitsPreset(quoteLimitsUserKey($this->olga, 'free'), $userCount);

        $page = ($this->open)($quote);
        $action = $page->instance()->getMountedAction();

        expect(($this->description)($page))->toEndWith($text)
            ->and($action->getModalSubmitAction())->not->toBeNull()
            ->and($action->getModalCancelActionLabel())->toBe('Cancel')
            ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe($organizationCount)
            ->and(quoteLimitsAttempts(quoteLimitsUserKey($this->olga, 'free')))->toBe($userCount);
    })->with([
        'fresh' => [0, 0, 'Your organization has 3 of 3 quote emails left today (resets at midnight UTC).'],
        'one sent' => [1, 1, 'Your organization has 2 of 3 quote emails left today (resets at midnight UTC).'],
        'the user used more elsewhere' => [0, 2, 'You have 1 of 3 quote emails left today across your free organizations (resets at midnight UTC).'],
    ]);

    it('shows the paid numbers on a paid organization', function () {
        $quote = ($this->makeQuote)(QuoteStatus::Draft, $this->globex);
        $page = ($this->open)($quote, $this->globex);

        expect(($this->description)($page))->toEndWith('You have 30 of 30 quote emails left today across your paid organizations (resets at midnight UTC).');
    });

    it('replaces the description, removes the submit button and keeps the fields when nothing is left', function (QuoteStatus $status, string $advice) {
        $quote = ($this->makeQuote)($status);
        quoteLimitsPreset(quoteLimitsOrgKey($this->acme), 3);

        $page = ($this->open)($quote)->assertActionDataSet(['recipient' => 'zoe@client.test']);
        $action = $page->instance()->getMountedAction();

        expect(($this->description)($page))->toBe('Your organization has used its quote emails for today. You can send more after midnight UTC. '.$advice)
            ->and($action->getModalSubmitAction())->toBeNull()
            ->and($action->getModalCancelActionLabel())->toBe('Close');

        $page->assertActionDataSet(['subject' => 'Quote Q-0001 from Acme Studio'])->assertFormFieldExists('recipient', 'mountedActionSchema0')->assertFormFieldExists('subject', 'mountedActionSchema0')->assertFormFieldExists('message', 'mountedActionSchema0');
    })->with([
        'draft' => [QuoteStatus::Draft, 'To send it now, use Download PDF, email it yourself, then click Mark as Sent.'],
        'sent' => [QuoteStatus::Sent, 'To send it now, use Download PDF and email it yourself.'],
    ]);

    it('says the user used their quotes, and removes the submit button, when only the user count is spent', function () {
        $quote = ($this->makeQuote)();
        quoteLimitsPreset(quoteLimitsUserKey($this->olga, 'free'), 3);

        $page = ($this->open)($quote);

        expect(($this->description)($page))->toBe('You have used your 3 quote emails for today across your free organizations. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.')
            ->and($page->instance()->getMountedAction()->getModalSubmitAction())->toBeNull()
            ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(0);
    });

    it('shows the budget text when the global budget is spent while sends are left', function () {
        $quote = ($this->makeQuote)();
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);

        $page = ($this->open)($quote);

        expect(($this->description)($page))->toBe('The app has reached its email limit for today. Try again after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.')
            ->and($page->instance()->getMountedAction()->getModalSubmitAction())->toBeNull()
            ->and(quoteLimitsAttempts(quoteLimitsOrgKey($this->acme)))->toBe(0);
    });

    it('does not show the count of another organization', function () {
        $stranger = User::factory()->onboardingCompleted()->create();
        $other = quoteLimitsOrg('Other', false, $stranger);
        quoteLimitsPreset(quoteLimitsOrgKey($other), 3);

        $page = ($this->open)(($this->makeQuote)());

        expect(($this->description)($page))->toEndWith('Your organization has 3 of 3 quote emails left today (resets at midnight UTC).');
    });
});

it('gives the advice text for both statuses', function () {
    expect(BillingMailLimits::sendItYourself(true))->toBe('To send it now, use Download PDF, email it yourself, then click Mark as Sent.')
        ->and(BillingMailLimits::sendItYourself(false))->toBe('To send it now, use Download PDF and email it yourself.');
});
