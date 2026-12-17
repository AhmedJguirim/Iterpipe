<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Mail\InvoiceMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-114: hostile uses of the Send action on View invoice.
 */
function abuseSentMessages(): int
{
    return Mail::mailer()->getSymfonyTransport()->messages()->count();
}

/**
 * @return array{recipient: string, subject: string, message: string}
 */
function abuseData(string $recipient = 'zoe@client.test'): array
{
    return ['recipient' => $recipient, 'subject' => 'Invoice INV-2026-001', 'message' => 'Hello'];
}

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');
    Cache::flush();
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

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->makeInvoice = function (?Organization $organization = null): Invoice {
        $organization ??= $this->acme;
        $invoice = Invoice::factory()->create([
            'organization_id' => $organization->id,
            'contact_id' => $organization->is($this->acme) ? $this->zoe->id : Contact::factory()->create(['organization_id' => $organization->id])->id,
            'created_by' => $this->carl->id,
            'invoice_number' => 'INV-2026-001',
            'status' => InvoiceStatus::Draft,
            'amount' => '3600.00',
            'amount_paid' => '0.00',
            'paid_at' => null,
        ]);
        InvoiceLine::factory()->create(['invoice_id' => $invoice->id, 'quantity' => '3.00', 'unit_price' => '1200.00', 'line_total' => '3600.00']);

        return $invoice;
    };

    $this->as = function (User $user, ?Organization $tenant = null): void {
        $this->actingAs($user);
        Filament::setTenant($tenant ?? $this->acme);
    };

    $this->nothingWritten = function (Invoice $invoice): void {
        expect($invoice->fresh()->status)->toBe(InvoiceStatus::Draft)
            ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(abuseSentMessages())->toBe(0);
    };
});

it('refuses a forged send from a member who did not create the invoice and from a viewer', function (string $who) {
    $invoice = ($this->makeInvoice)();
    ($this->as)($this->{$who});
    $log = fakeSecurityLog();

    $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->call('mountAction', 'sendInvoice', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction');

    $page->assertNotNotified();
    ($this->nothingWritten)($invoice);
    expect(securityLogEntries($log))->toBe([])
        ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:organization:'.$this->acme->id))->toBe(0);
})->with(['mia', 'vic']);

it('refuses a creator who was demoted to viewer while the modal was open', function () {
    $invoice = ($this->makeInvoice)();
    ($this->as)($this->carl);
    $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->mountAction('sendInvoice');

    $this->acme->members()->updateExistingPivot($this->carl->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->carl->fresh());

    $page->setActionData(abuseData())->callMountedAction();

    ($this->nothingWritten)($invoice);
    expect((int) RateLimiter::attempts('invoice-mails:2026-02-21:user:'.$this->carl->id.':paid'))->toBe(0);
});

it('does not resolve the invoice of another organization', function () {
    $foreign = ($this->makeInvoice)($this->globex);
    ($this->as)($this->olga);

    $own = ($this->makeInvoice)();

    $this->get(InvoiceResource::getUrl('view', ['record' => $own->id], tenant: $this->acme))->assertOk();
    $this->get(InvoiceResource::getUrl('view', ['record' => $foreign->id], tenant: $this->acme))->assertNotFound();
    Livewire::test(ViewInvoice::class, ['record' => $foreign->id])->assertNotFound();
    Livewire::test(ViewInvoice::class, ['record' => $own->id])->assertOk();
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(abuseSentMessages())->toBe(0);
});

it('refuses a recipient or subject carrying a header injection', function (string $field, string $value, string $message) {
    $invoice = ($this->makeInvoice)();
    ($this->as)($this->olga);

    $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->callAction('sendInvoice', [$field => $value] + abuseData())
        ->assertHasActionErrors([$field]);

    expect($page->errors()->get("mountedActions.0.data.{$field}"))->toContain($message);
    ($this->nothingWritten)($invoice);
    expect((int) RateLimiter::attempts('invoice-mails:2026-02-21:user:'.$this->olga->id.':paid'))->toBe(0);
})->with([
    'recipient Bcc' => ['recipient', "zoe@client.test\r\nBcc: eve@evil.test", 'Enter one email address.'],
    'recipient newline' => ['recipient', "zoe@client.test\nBcc: eve@evil.test", 'Enter one email address.'],
    'subject Bcc' => ['subject', "Invoice\r\nBcc: eve@evil.test", 'The subject must be one line.'],
    'subject newline' => ['subject', "Invoice\nBcc: eve@evil.test", 'The subject must be one line.'],
]);

it('refuses a billing email that belongs to a "Do not email" contact', function () {
    Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Roux', 'email' => 'paul@globex.fr', 'do_not_email' => true]);
    $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex', 'billing_email' => 'paul@globex.fr']);
    $invoice = ($this->makeInvoice)();
    $invoice->forceFill(['company_id' => $globex->id, 'contact_id' => null])->save();
    ($this->as)($this->olga);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])
        ->mountAction('sendInvoice')
        ->assertActionDataSet(['recipient' => 'paul@globex.fr'])
        ->setActionData(abuseData('paul@globex.fr'))
        ->callMountedAction()
        ->assertNotified(Notification::make()->danger()->title('Invoice not sent')->body('paul@globex.fr is marked "Do not email" on the contact Paul Roux.'));

    ($this->nothingWritten)($invoice);
    expect((int) RateLimiter::attempts('invoice-mails:2026-02-21:organization:'.$this->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:user:'.$this->olga->id.':paid'))->toBe(0);
});

it('logs a refusal without the address, subject or message', function (string $reason, Closure $setup) {
    $invoice = ($this->makeInvoice)();
    ($this->as)($this->olga);
    $setup($this);
    $log = fakeSecurityLog();

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->callAction('sendInvoice', abuseData());

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('invoice_mail.refused')
        ->and($entries[0]['level'])->toBe('warning')
        ->and($entries[0]['context'])->toMatchArray(['invoice_id' => $invoice->id, 'reason' => $reason, 'user_id' => $this->olga->id, 'organization_id' => $this->acme->id])
        ->and(array_keys($entries[0]['context']))->toEqualCanonicalizing(['invoice_id', 'reason', 'user_id', 'organization_id', 'ip'])
        ->and(json_encode($entries))->not->toContain('zoe@client.test')->not->toContain('Hello')->not->toContain('Zoé');
    ($this->nothingWritten)($invoice);
})->with([
    'suppressed' => ['suppressed', fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'organization cap' => ['limit', fn ($t) => RateLimiter::increment('invoice-mails:2026-02-21:organization:'.$t->acme->id, 172800, 50)],
    'user cap' => ['limit', fn ($t) => RateLimiter::increment('invoice-mails:2026-02-21:user:'.$t->olga->id.':paid', 172800, 30)],
]);

it('writes no security line for a successful send', function () {
    $invoice = ($this->makeInvoice)();
    ($this->as)($this->olga);
    $log = fakeSecurityLog();

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->callAction('sendInvoice', abuseData())->assertHasNoActionErrors();

    expect(securityLogEntries($log))->toBe([])
        ->and(abuseSentMessages())->toBe(1);
});

it('stops repeated sends at the user cap', function () {
    $invoice = ($this->makeInvoice)();
    $invoice->update(['status' => InvoiceStatus::Sent]);
    ($this->as)($this->olga);
    $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id]);

    foreach (range(1, 30) as $ignored) {
        $page->callAction('sendInvoice', abuseData('billing@client.test'))->assertHasNoActionErrors();
    }

    $page->callAction('sendInvoice', abuseData('billing@client.test'))
        ->assertNotified(Notification::make()->danger()->title('Too many invoice emails')->body('You have used your 30 invoice emails for today across your paid organizations. You can send more after midnight UTC. To send it now, use Download PDF and email it yourself.'));

    expect(abuseSentMessages())->toBe(30)
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(30)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(30)
        ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:user:'.$this->olga->id.':paid'))->toBe(30)
        ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:organization:'.$this->acme->id))->toBe(30);
});

it('counts the cap of an organization per organization, not for the whole app', function () {
    $invoice = ($this->makeInvoice)();
    ($this->as)($this->olga);
    RateLimiter::increment('invoice-mails:2026-02-21:organization:'.$this->globex->id, 172800, 50);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->callAction('sendInvoice', abuseData())->assertHasNoActionErrors();

    expect(abuseSentMessages())->toBe(1);
});

/*
 * FEAT-188: the invoice's Emails list and the sender's bell notification.
 */
function abuseViewText(Invoice $invoice): string
{
    $html = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertSuccessful()->html();

    return html_entity_decode(strip_tags(preg_replace('#<(style|script)\b.*?</\1>#s', '', $html)), ENT_QUOTES | ENT_HTML5);
}

it('does not list the ledger row of another organization that points at our invoice', function () {
    $invoice = ($this->makeInvoice)();
    OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->globex->id,
        'invoice_id' => $invoice->id,
        'recipient_email' => 'spy@globex.test',
    ]);
    ($this->as)($this->olga);

    $text = abuseViewText($invoice);

    expect($text)->not->toContain('spy@globex.test')->not->toContain('Emails');
});

it('tells a sender removed after queueing nothing', function () {
    $invoice = ($this->makeInvoice)();
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $invoice->id,
        'recipient_email' => 'zoe@client.test',
    ]);
    $this->acme->members()->detach($this->mia->id);
    $invoice->update(['status' => InvoiceStatus::Cancelled]);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_INVOICE_CANCELLED)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(abuseSentMessages())->toBe(0);
});

it('notifies once when failed() runs twice or the delivery is retried after failed()', function () {
    $invoice = ($this->makeInvoice)();
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $invoice->id,
        'recipient_email' => 'zoe@client.test',
    ]);
    $mail = new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi');

    $mail->failed(new RuntimeException('boom'));
    $mail->failed(new RuntimeException('boom'));
    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect($this->mia->notifications()->count())->toBe(1)
        ->and($row->fresh()->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and(abuseSentMessages())->toBe(0);
});

it('shows a recipient written as markup as text in the Emails list', function () {
    $invoice = ($this->makeInvoice)();
    OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $invoice->id,
        'recipient_email' => '"<b>x</b>"@client.test',
    ]);
    ($this->as)($this->olga);

    $html = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertSuccessful()->html();

    expect($html)->toContain('&lt;b&gt;x&lt;/b&gt;')->not->toContain('<b>x</b>');
});

it('keeps the recipient address out of the bell even when the address is hostile', function () {
    $invoice = ($this->makeInvoice)();
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $invoice->id,
        'recipient_email' => '"<b>x</b>"@client.test',
    ]);

    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('550 "<b>x</b>"@client.test'));

    expect(json_encode($this->mia->notifications()->first()->data))->not->toContain('client.test')->not->toContain('<b>');
});
