<?php

use App\Enums\InvoiceStatus;
use App\Enums\MailSender;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Mail\ContactMail;
use App\Mail\InvoiceMail;
use App\Mail\OrganizationInvitationMail;
use App\Mail\QuoteMail;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\Task;
use App\Models\User;
use App\Notifications\QueuedResetPassword;
use App\Notifications\TaskDueSoonNotification;
use App\Services\Contacts\ContactEmails;
use App\Services\Invoices\InvoiceEmails;
use App\Services\Quotes\QuoteEmails;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\MailBudget;
use App\Support\Mail\MailSenders;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Email;

/**
 * FEAT-243: which sending service carries which mail class, and what leaves through it.
 */
function msxSecondSender(): void
{
    config([
        'mail.mailers.second' => ['transport' => 'array'],
        'mail.secondary.mailer' => 'second',
        'mail.secondary.from_address' => 'quotes@iterpipe.test',
    ]);
    Mail::purge('second');
}

/**
 * @return list<Email>
 */
function msxMessages(string $mailer): array
{
    return Mail::mailer($mailer)->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function msxSend(string $kind): void
{
    $t = test();

    match ($kind) {
        'quote' => app(QuoteEmails::class)->queue($t->quote, $t->mia, 'zoe@client.test', 'Quote', 'Hi'),
        'contact' => app(ContactEmails::class)->queue($t->zoe, $t->mia, 'Hi', '<p>Body</p>'),
        'invoice' => app(InvoiceEmails::class)->queue($t->invoice, $t->mia, 'zoe@client.test', 'Invoice', 'Hi'),
        'invitation' => msxSendInvitation(),
        'reset' => $t->mia->notify(new QueuedResetPassword('reset-token-abc123')),
        'task' => $t->mia->notify(new TaskDueSoonNotification($t->task, $t->acme, 'key-'.uniqid())),
    };
}

function msxSendInvitation(): void
{
    $token = 'sender-token-'.uniqid();
    $invite = OrganizationInvite::factory()->withToken($token)->create(['email' => 'invitee@example.com']);

    Mail::to('invitee@example.com')->send(new OrganizationInvitationMail($invite, $token));
}

/**
 * @return list<string>
 */
function msxMailClasses(): array
{
    $files = [...glob(app_path('Notifications/*.php')), ...glob(app_path('Mail/*Mail.php'))];

    return array_map(
        fn (string $file): string => 'App\\'.str_replace('/', '\\', substr($file, strlen(app_path()) + 1, -4)),
        $files,
    );
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test', 'mail.budget.daily' => 10, 'tasks.notifications.send_email' => true]);

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com', 'name' => 'Olga Owner']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($this->olga);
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

    $this->task = Task::factory()->create([
        'organization_id' => $this->acme->id,
        'created_by' => $this->mia->id,
        'owner_id' => $this->mia->id,
        'title' => 'Call Acme',
        'status' => TaskStatus::Pending,
        'due_at' => '2026-12-19 07:30:00',
    ]);
});

test('every mail class is assigned to a sender and exactly the quote and contact mails use the second one', function () {
    $classes = msxMailClasses();

    expect($classes)->not->toBeEmpty();

    foreach ($classes as $class) {
        expect(MailSenders::SENDERS)->toHaveKey($class);
    }

    $secondary = array_keys(array_filter(MailSenders::SENDERS, fn (MailSender $sender): bool => $sender === MailSender::Secondary));

    expect(array_keys(MailSenders::SENDERS))->toEqualCanonicalizing(array_keys(MailBudget::PRIORITIES))
        ->and($secondary)->toEqualCanonicalizing([QuoteMail::class, ContactMail::class])
        ->and(MailSenders::senderOf('unknown'))->toBe(MailSender::Main);

    foreach ($secondary as $class) {
        $source = file_get_contents((new ReflectionClass($class))->getFileName());

        expect($source)->toContain('MailSenders::mailerFor(self::class)')
            ->and($source)->toContain('MailSenders::fromAddress(self::class)');
    }
});

test('no code in the app chooses a mailer by itself', function () {
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        if (preg_match('/Mail::(raw|html|plain|mailer)\(|->mailer\(/', file_get_contents($file->getPathname())) === 1) {
            $offenders[] = $file->getPathname();
        }
    }

    expect($offenders)->toBe([]);
});

test('a class is carried by the second mailer only for a Secondary class while the second sender is on', function () {
    expect(MailSenders::mailerFor(QuoteMail::class))->toBe('array')
        ->and(MailSenders::effective(MailSender::Secondary))->toBe(MailSender::Main)
        ->and(MailSenders::senderOfMailer('second'))->toBe(MailSender::Main);

    msxSecondSender();

    expect(MailSenders::mailerFor(QuoteMail::class))->toBe('second')
        ->and(MailSenders::mailerFor(ContactMail::class))->toBe('second')
        ->and(MailSenders::mailerFor(InvoiceMail::class))->toBe('array')
        ->and(MailSenders::mailerFor(QueuedResetPassword::class))->toBe('array')
        ->and(MailSenders::mailerFor('unknown'))->toBe('array')
        ->and(MailSenders::effective(MailSender::Secondary))->toBe(MailSender::Secondary)
        ->and(MailSenders::senderOfMailer('second'))->toBe(MailSender::Secondary)
        ->and(MailSenders::senderOfMailer('array'))->toBe(MailSender::Main)
        ->and(MailSenders::senderOfMailer('SECOND'))->toBe(MailSender::Main)
        ->and(MailSenders::fromAddress(QuoteMail::class))->toBe('quotes@iterpipe.test')
        ->and(MailSenders::fromAddress(InvoiceMail::class))->toBe('no-reply@iterpipe.test');
});

test('delivery with the second sender on', function (string $kind, string $mailer, string $from) {
    msxSecondSender();
    $other = $mailer === 'second' ? 'array' : 'second';

    msxSend($kind);

    $messages = msxMessages($mailer);
    $sentLines = array_values(array_filter(
        Log::channel('mail')->getLogger()->getHandlers()[0]->getRecords(),
        fn ($record): bool => $record->message === 'mail.sent',
    ));

    expect($messages)->toHaveCount(1)
        ->and(msxMessages($other))->toBe([])
        ->and($messages[0]->getFrom()[0]->getAddress())->toBe($from)
        ->and($sentLines)->toHaveCount(1)
        ->and($sentLines[0]->context['mailer'])->toBe($mailer);

    if ($mailer === 'second') {
        expect($messages[0]->getFrom()[0]->getName())->toBe('Acme Studio')
            ->and($messages[0]->getReplyTo()[0]->getAddress())->toBe('mia@example.com');
    }
})->with([
    'a quote email' => ['quote', 'second', 'quotes@iterpipe.test'],
    'an email to a contact' => ['contact', 'second', 'quotes@iterpipe.test'],
    'an invoice email' => ['invoice', 'array', 'no-reply@iterpipe.test'],
    'an invitation' => ['invitation', 'array', 'no-reply@iterpipe.test'],
    'a password reset' => ['reset', 'array', 'no-reply@iterpipe.test'],
    'a task reminder' => ['task', 'array', 'no-reply@iterpipe.test'],
]);

test('a quote email and a contact email are counted on the second sender only, the rest on the main one', function () {
    msxSecondSender();
    config(['mail.secondary.budget' => ['daily' => 10, 'hourly' => 0, 'monthly' => 10]]);

    msxSend('quote');
    msxSend('contact');
    msxSend('invoice');
    msxSend('reset');

    expect(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(2)
        ->and(RateLimiter::attempts('mail-budget:secondary:monthly:2026-12'))->toBe(2)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(2);
});

test('with the second sender off everything leaves through the default mailer and the main budget', function (?string $mailer) {
    config([
        'mail.secondary.mailer' => $mailer,
        'mail.secondary.from_address' => 'quotes@iterpipe.test',
        'mail.secondary.budget' => ['daily' => 1, 'hourly' => 1, 'monthly' => 1],
    ]);

    msxSend('quote');
    msxSend('quote');
    msxSend('reset');

    $messages = msxMessages('array');

    expect($messages)->toHaveCount(3)
        ->and(array_map(fn ($message): string => $message->getFrom()[0]->getAddress(), $messages))->toBe(array_fill(0, 3, 'no-reply@iterpipe.test'))
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-18'))->toBe(3)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-18'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:hourly:2026-12-18T10'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:monthly:2026-12'))->toBe(0);
})->with([null, '', 'array']);

test('an empty second address falls back to the main address', function (?string $address) {
    msxSecondSender();
    config(['mail.secondary.from_address' => $address]);

    msxSend('quote');

    expect(msxMessages('second'))->toHaveCount(1)
        ->and(msxMessages('second')[0]->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test');
})->with([null, '']);

test('a mail queued before the deploy with the default mailer in its payload still leaves through the second sender', function () {
    msxSecondSender();
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'quote_id' => $this->quote->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Quote,
        'contact_id' => $this->zoe->id,
        'recipient_email' => 'zoe@client.test',
    ]);
    $mail = new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi');
    $mail->mailer('array');

    Mail::queue($mail);

    expect(msxMessages('second'))->toHaveCount(1)
        ->and(msxMessages('array'))->toBe([])
        ->and(msxMessages('second')[0]->getFrom()[0]->getAddress())->toBe('quotes@iterpipe.test');
});
