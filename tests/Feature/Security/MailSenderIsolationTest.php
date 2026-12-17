<?php

use App\Enums\InvoiceStatus;
use App\Enums\MailPriority;
use App\Enums\MailSender;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Mail\OrganizationInvitationMail;
use App\Mail\QuoteMail;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use App\Notifications\QueuedResetPassword;
use App\Services\Invoices\InvoiceEmails;
use App\Services\Quotes\QuoteEmails;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\BillingMailLimits;
use App\Support\Mail\ContactMailLimits;
use App\Support\Mail\MailBudget;
use App\Support\Tenancy\InvitationLimits;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * FEAT-243: a spent budget of one sender never refuses a mail of the other, and nothing falls back to the other sender.
 */
const MSI_DAILY_REFUSAL = 'The app has reached its email limit for today. Try again after midnight UTC.';

function msiSecondSender(): void
{
    config([
        'mail.mailers.second' => ['transport' => 'array'],
        'mail.secondary.mailer' => 'second',
        'mail.secondary.from_address' => 'quotes@iterpipe.test',
        'mail.secondary.budget' => ['daily' => 1, 'hourly' => 0, 'monthly' => 0],
    ]);
    Mail::purge('second');
}

function msiFailingSecondSender(): void
{
    Mail::extend('msi_failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('451 4.3.0 the second service is down');
        }

        public function __toString(): string
        {
            return 'msi_failing';
        }
    });

    config(['mail.mailers.second' => ['transport' => 'msi_failing'], 'mail.secondary.mailer' => 'second', 'mail.secondary.budget' => ['daily' => 5, 'hourly' => 0, 'monthly' => 0]]);
    Mail::purge('second');
}

function msiMessageCount(string $mailer): int
{
    return Mail::mailer($mailer)->getSymfonyTransport()->messages()->count();
}

function msiSpendMain(): void
{
    RateLimiter::increment('mail-budget:daily:2026-12-18', 172800, 5);
}

function msiSpendSecondary(): void
{
    RateLimiter::increment('mail-budget:secondary:daily:2026-12-18', 172800, 1);
}

function msiQuoteRow(): OutboundEmail
{
    $t = test();

    return OutboundEmail::factory()->create([
        'organization_id' => $t->acme->id,
        'sender_id' => $t->mia->id,
        'quote_id' => $t->quote->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Quote,
        'contact_id' => $t->zoe->id,
        'recipient_email' => 'zoe@client.test',
    ]);
}

function msiMailRecords(string $message): array
{
    return array_values(array_filter(
        Log::channel('mail')->getLogger()->getHandlers()[0]->getRecords(),
        fn ($record): bool => $record->message === $message,
    ));
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test', 'mail.budget.daily' => 5]);
    msiSecondSender();

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com', 'name' => 'Olga Owner']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->quote = Quote::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'created_by' => $this->mia->id,
        'quote_number' => 'Q-0001',
        'valid_until' => '2027-01-09',
    ]);
    app(QuoteLines::class)->replace($this->quote, [invoiceLineState('Design', '2', '150.00')]);
    $this->quote->forceFill(['status' => QuoteStatus::Sent])->save();
    $this->quote->refresh();

    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'invoice_number' => 'INV-2026-001',
        'status' => InvoiceStatus::Draft,
        'amount' => '3600.00',
    ]);
    InvoiceLine::factory()->create(['invoice_id' => $this->invoice->id, 'description' => 'Hosting', 'quantity' => '3.00', 'unit_price' => '1200.00', 'line_total' => '3600.00']);
});

test('a spent secondary budget refuses contact and quote emails, and never a reset, an invitation or an invoice', function () {
    msiSpendSecondary();

    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->setActionData(['subject' => 'Hello', 'message' => '<p>Body</p>'])
        ->callMountedAction();

    $page->assertNotified(Notification::make()->danger()->title('Too many emails')->body(MSI_DAILY_REFUSAL));

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(msiMessageCount('second'))->toBe(0)
        ->and(msiMessageCount('array'))->toBe(0)
        ->and(RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(0)
        ->and(BillingMailLimits::quotes($this->acme, $this->mia)->refusal())->toBe(MSI_DAILY_REFUSAL)
        ->and(BillingMailLimits::quotes($this->acme, $this->mia)->claim())->toBe(MSI_DAILY_REFUSAL)
        ->and(ContactMailLimits::for($this->acme, $this->mia)->claim())->toBe(MSI_DAILY_REFUSAL)
        ->and(BillingMailLimits::invoices($this->acme, $this->mia)->refusal())->toBeNull()
        ->and(InvitationLimits::for($this->acme, $this->mia)->claim())->toBeNull();

    $this->mia->notify(new QueuedResetPassword('reset-token-abc123'));
    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice', 'Hi');
    $token = 'isolation-token';
    $invite = OrganizationInvite::factory()->withToken($token)->create(['email' => 'invitee@example.com']);
    Mail::to('invitee@example.com')->send(new OrganizationInvitationMail($invite, $token));

    expect(msiMessageCount('array'))->toBe(3)
        ->and(msiMessageCount('second'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(3);
});

test('a spent main budget refuses invitations and invoices, and never a reset or a quote email', function () {
    msiSpendMain();

    expect(InvitationLimits::for($this->acme, $this->mia)->claim())->toBe(MSI_DAILY_REFUSAL)
        ->and(BillingMailLimits::invoices($this->acme, $this->mia)->refusal())->toBe(MSI_DAILY_REFUSAL)
        ->and(BillingMailLimits::quotes($this->acme, $this->mia)->refusal())->toBeNull()
        ->and(ContactMailLimits::for($this->acme, $this->mia)->claim())->toBeNull();

    $token = 'isolation-token';
    $invite = OrganizationInvite::factory()->withToken($token)->create(['email' => 'invitee@example.com']);
    Mail::to('invitee@example.com')->send(new OrganizationInvitationMail($invite, $token));

    expect(msiMessageCount('array'))->toBe(0)
        ->and(msiMailRecords('mail.skipped'))->toHaveCount(1);

    $this->mia->notify(new QueuedResetPassword('reset-token-abc123'));
    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'zoe@client.test', 'Quote', 'Hi');

    expect(msiMessageCount('array'))->toBe(1)
        ->and(msiMessageCount('second'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(1);
});

test('a queued quote email is cancelled at delivery when the secondary budget was spent meanwhile', function () {
    $row = msiQuoteRow();
    msiSpendSecondary();

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    $skipped = msiMailRecords('mail.skipped');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_BUDGET)
        ->and($skipped)->toHaveCount(1)
        ->and($skipped[0]->context['mailer'])->toBe('second')
        ->and($skipped[0]->context['window'])->toBe('daily')
        ->and(msiMessageCount('second'))->toBe(0)
        ->and(msiMessageCount('array'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(0);
});

test('when the second service is down the mail is retried on it, never sent through the main sender, and ends failed', function () {
    msiFailingSecondSender();
    $row = msiQuoteRow();
    $mail = new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi');

    $thrown = null;
    try {
        $mail->send(app('mail.manager'));
    } catch (TransportException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(TransportException::class)
        ->and(msiMessageCount('array'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(0)
        ->and($row->fresh()->status)->toBe(OutboundEmailStatus::Queued);

    $mail->failed($thrown);

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and(msiMessageCount('array'))->toBe(0);
});

test('the queued failure is logged with the second mailer and leaves nothing on the main one', function () {
    msiFailingSecondSender();
    $row = msiQuoteRow();

    expect(fn () => Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi')))->toThrow(TransportException::class);

    $failed = msiMailRecords('mail.failed');

    expect($failed)->toHaveCount(1)
        ->and($failed[0]->context)->toBe([
            'mail' => QuoteMail::class,
            'mailer' => 'second',
            'error' => TransportException::class,
        ])
        ->and(msiMessageCount('array'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(0)
        ->and(json_encode($failed[0]->context))->not->toContain('zoe@client.test')
        ->and(json_encode($failed[0]->context))->not->toContain('second service is down');
});

test('a second mailer that does not exist makes the mail fail and never falls back to the main sender', function () {
    config(['mail.secondary.mailer' => 'nope']);
    $row = msiQuoteRow();
    $mail = new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi');

    $thrown = null;
    try {
        $mail->send(app('mail.manager'));
    } catch (InvalidArgumentException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBeInstanceOf(InvalidArgumentException::class)
        ->and(msiMessageCount('array'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(0);

    $mail->failed($thrown);

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Failed)
        ->and(msiMessageCount('array'))->toBe(0);
});

test('the sender comes from the mail class only, never from anything the mail carries', function () {
    $constructor = (new ReflectionClass(QuoteMail::class))->getConstructor();
    $parameters = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $constructor->getParameters());

    expect($parameters)->toBe(['outboundEmailId', 'organizationId', 'subjectLine', 'messageText'])
        ->and(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull()
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(1);
});
