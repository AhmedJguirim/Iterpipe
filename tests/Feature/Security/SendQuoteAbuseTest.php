<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteEmails;
use App\Services\Quotes\QuoteLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-231: hostile uses of the Send action on View quote.
 */
function quoteAbuseSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

/**
 * @return array{recipient: string, subject: string, message: string}
 */
function quoteAbuseData(string $recipient = 'zoe@client.test'): array
{
    return ['recipient' => $recipient, 'subject' => 'Quote Q-0001', 'message' => 'Hello'];
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00');
    Cache::flush();
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->paid()->timezone('UTC')->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->paid()->timezone('UTC')->create(['name' => 'Globex']);

    $this->member = function (OrganizationRole $role, string $name, ?Organization $organization = null): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower($name).'@example.com']);
        ($organization ?? $this->acme)->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga');
    $this->globex->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->carl = ($this->member)(OrganizationRole::Member, 'Carl');
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->makeQuote = function (?Organization $organization = null, QuoteStatus $status = QuoteStatus::Draft): Quote {
        $organization ??= $this->acme;
        $quote = Quote::factory()->create([
            'organization_id' => $organization->id,
            'contact_id' => $organization->is($this->acme) ? $this->zoe->id : Contact::factory()->create(['organization_id' => $organization->id])->id,
            'created_by' => $this->carl->id,
            'quote_number' => 'Q-0001',
        ]);
        Filament::setTenant($organization);
        app(QuoteLines::class)->replace($quote, [invoiceLineState('Design', '2', '150.00')]);
        Filament::setTenant($this->acme);
        $quote->forceFill(['status' => $status])->save();

        return $quote->refresh();
    };

    $this->as = function (User $user, ?Organization $tenant = null): void {
        $this->actingAs($user);
        Filament::setTenant($tenant ?? $this->acme);
    };

    $this->nothingWritten = function (Quote $quote): void {
        expect($quote->fresh()->status)->toBe(QuoteStatus::Draft)
            ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(quoteAbuseSentMessages())->toBe([]);
    };
});

it('refuses a forged send from a member who did not create the quote and from a viewer', function (string $who) {
    $quote = ($this->makeQuote)();
    ($this->as)($this->{$who});
    $log = fakeSecurityLog();

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->assertActionHidden('sendQuote')
        ->call('mountAction', 'sendQuote', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    $page->assertNotNotified();
    ($this->nothingWritten)($quote);
    expect(securityLogEntries($log))->toBe([])
        ->and((int) RateLimiter::attempts('quote-mails:2026-12-10:organization:'.$this->acme->id))->toBe(0);
})->with(['member who did not create it' => 'mia', 'viewer' => 'vic']);

it('refuses a creator who was demoted to viewer while the modal was open', function () {
    $quote = ($this->makeQuote)();
    ($this->as)($this->carl);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('sendQuote');

    $this->acme->members()->updateExistingPivot($this->carl->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->carl->fresh());

    $page->setActionData(quoteAbuseData())->callMountedAction();

    ($this->nothingWritten)($quote);
    expect((int) RateLimiter::attempts('quote-mails:2026-12-10:user:'.$this->carl->id.':paid'))->toBe(0);
});

it('does not resolve the quote of another organization', function () {
    $foreign = ($this->makeQuote)($this->globex);
    ($this->as)($this->olga);
    $own = ($this->makeQuote)();

    $this->get(QuoteResource::getUrl('view', ['record' => $own->id], tenant: $this->acme))->assertOk();
    $this->get(QuoteResource::getUrl('view', ['record' => $foreign->id], tenant: $this->acme))->assertNotFound();
    Livewire::test(ViewQuote::class, ['record' => $foreign->id])->assertNotFound();
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(quoteAbuseSentMessages())->toBe([]);
});

it('refuses a recipient or subject carrying a header injection', function (string $field, string $value, string $message) {
    $quote = ($this->makeQuote)();
    ($this->as)($this->olga);

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->callAction('sendQuote', [$field => $value] + quoteAbuseData())
        ->assertHasActionErrors([$field]);

    expect($page->errors()->get("mountedActions.0.data.{$field}"))->toContain($message);
    ($this->nothingWritten)($quote);
    expect((int) RateLimiter::attempts('quote-mails:2026-12-10:user:'.$this->olga->id.':paid'))->toBe(0);
})->with([
    'recipient Bcc' => ['recipient', "zoe@client.test\r\nBcc: eve@evil.test", 'Enter one email address.'],
    'two addresses' => ['recipient', 'a@b.test, c@d.test', 'Enter one email address.'],
    'angle brackets' => ['recipient', '<x@y.test>', 'Enter one email address.'],
    'subject Bcc' => ['subject', "Quote\r\nBcc: eve@evil.test", 'The subject must be one line.'],
]);

it('refuses a forged recipient or subject when the service is called directly', function (string $recipient, string $subject) {
    $quote = ($this->makeQuote)(status: QuoteStatus::Sent);

    expect(fn () => app(QuoteEmails::class)->queue($quote, $this->olga, $recipient, $subject, 'Hi'))
        ->toThrow(InvalidArgumentException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(quoteAbuseSentMessages())->toBe([]);
})->with([
    'two addresses' => ['a@b.test, c@d.test', 'Quote'],
    'brackets' => ['<x@y.test>', 'Quote'],
    'subject Bcc' => ['zoe@client.test', "Quote\r\nBcc: eve@evil.test"],
    'quoted local part with a space' => ['"a b"@client.test', 'Quote'],
    'quoted local part with a comma' => ['"x,eve"@client.test', 'Quote'],
    'padded inner space' => ['zoe@client.test eve@evil.test', 'Quote'],
]);

it('sends a message written as markup as escaped text', function () {
    $quote = ($this->makeQuote)();
    ($this->as)($this->olga);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->callAction('sendQuote', ['message' => '<script>alert(1)</script>'] + quoteAbuseData())
        ->assertHasNoActionErrors();

    $html = quoteAbuseSentMessages()[0]->getHtmlBody();

    expect($html)->toContain('&lt;script&gt;')->not->toContain('<script>alert(1)</script>');
});

it('counts invoices and quotes separately: 15 invoices leave the quote count at 0 and the 31st quote is refused', function () {
    ($this->as)($this->olga);

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->globex->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id,
        'created_by' => $this->olga->id,
        'status' => InvoiceStatus::Sent,
        'amount' => '3600.00',
    ]);
    InvoiceLine::factory()->create(['invoice_id' => $invoice->id, 'quantity' => '3.00', 'unit_price' => '1200.00', 'line_total' => '3600.00']);

    ($this->as)($this->olga, $this->globex);
    $invoicePage = Livewire::test(ViewInvoice::class, ['record' => $invoice->id]);

    foreach (range(1, 15) as $ignored) {
        $invoicePage->callAction('sendInvoice', ['recipient' => 'billing@client.test', 'subject' => 'Invoice', 'message' => 'Hi'])->assertHasNoActionErrors();
    }

    $quote = ($this->makeQuote)(status: QuoteStatus::Sent);
    ($this->as)($this->olga);
    $quotePage = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    foreach (range(1, 30) as $ignored) {
        $quotePage->callAction('sendQuote', quoteAbuseData('billing@client.test'))->assertHasNoActionErrors();
    }

    $quotePage->callAction('sendQuote', quoteAbuseData('billing@client.test'))
        ->assertNotified(Notification::make()->danger()->title('Too many quote emails')->body('You have used your 30 quote emails for today across your paid organizations. You can send more after midnight UTC. To send it now, use Download PDF and email it yourself.'));

    expect(quoteAbuseSentMessages())->toHaveCount(45)
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(45)
        ->and((int) RateLimiter::attempts('quote-mails:2026-12-10:user:'.$this->olga->id.':paid'))->toBe(30)
        ->and((int) RateLimiter::attempts('invoice-mails:2026-12-10:user:'.$this->olga->id.':paid'))->toBe(15);
});

it('logs a refusal without the address, subject or message', function (string $reason, Closure $setup) {
    $quote = ($this->makeQuote)();
    ($this->as)($this->olga);
    $setup($this);
    $log = fakeSecurityLog();

    Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction('sendQuote', quoteAbuseData());

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('quote_mail.refused')
        ->and($entries[0]['context'])->toMatchArray(['quote_id' => $quote->id, 'reason' => $reason])
        ->and(json_encode($entries))->not->toContain('zoe@client.test')->not->toContain('Hello')->not->toContain('Zoé');
    ($this->nothingWritten)($quote);
})->with([
    'suppressed' => ['suppressed', fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'user cap' => ['limit', fn ($t) => RateLimiter::increment('quote-mails:2026-12-10:user:'.$t->olga->id.':paid', 172800, 30)],
]);

it('does not list the ledger row of another organization that points at our quote', function () {
    $quote = ($this->makeQuote)();
    OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->globex->id,
        'quote_id' => $quote->id,
        'recipient_email' => 'spy@globex.test',
    ]);
    ($this->as)($this->olga);

    $html = Livewire::test(ViewQuote::class, ['record' => $quote->id])->assertSuccessful()->html();

    expect($html)->not->toContain('spy@globex.test');
});

it('shows a recipient written as markup as text in the Emails list', function () {
    $quote = ($this->makeQuote)();
    OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'quote_id' => $quote->id,
        'recipient_email' => '"<b>x</b>"@client.test',
    ]);
    ($this->as)($this->olga);

    $html = Livewire::test(ViewQuote::class, ['record' => $quote->id])->assertSuccessful()->html();

    expect($html)->toContain('&lt;b&gt;x&lt;/b&gt;')->not->toContain('<b>x</b>');
});
