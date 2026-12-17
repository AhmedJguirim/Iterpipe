<?php

use App\Enums\InvoiceStatus;
use App\Enums\MailSender;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Enums\TaskStatus;
use App\Mail\OrganizationInvitationMail;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\Quote;
use App\Models\Task;
use App\Models\User;
use App\Notifications\QueuedResetPassword;
use App\Notifications\TaskDueSoonNotification;
use App\Services\Contacts\ContactEmails;
use App\Services\Invoices\InvoiceEmails;
use App\Services\Quotes\QuoteEmails;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\MailEventSubscriber;
use App\Support\Mail\MailFooter;
use App\Support\Mail\MailSenders;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Email;

/**
 * FEAT-244: the "About us" footer at the end of every mail carried by the main sender.
 */
const MFT_FULL = [
    'name' => 'Example Studio SARL',
    'address' => '12 Rue de Marseille, 1000 Tunis, Tunisia',
    'phone' => '+216 70 000 000',
    'email' => 'contact@iterpipe.test',
    'abuse_name' => 'Olga Owner',
    'abuse_contact' => 'abuse@iterpipe.test',
];

const MFT_FULL_TEXT_LINES = [
    'Sent through Iterpipe, a service of Example Studio SARL',
    'Address: 12 Rue de Marseille, 1000 Tunis, Tunisia',
    'Phone: +216 70 000 000',
    'Email: contact@iterpipe.test',
    'Report abuse: Olga Owner, abuse@iterpipe.test',
];

/**
 * @param  array<string, mixed>  $values  keys not given are not set
 */
function mftFooter(array $values = MFT_FULL): void
{
    config(['mail.footer' => array_merge(
        ['name' => null, 'address' => null, 'phone' => null, 'email' => null, 'abuse_name' => null, 'abuse_contact' => null],
        $values,
    )]);
}

function mftSecondSender(): void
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
function mftMessages(string $mailer): array
{
    return Mail::mailer($mailer)->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function mftSend(string $kind, string $contactBody = '<p>Body</p>'): void
{
    $t = test();

    match ($kind) {
        'quote' => app(QuoteEmails::class)->queue($t->quote, $t->mia, 'zoe@client.test', 'Quote', 'Hi'),
        'contact' => app(ContactEmails::class)->queue($t->zoe, $t->mia, 'Hi', $contactBody),
        'invoice' => app(InvoiceEmails::class)->queue($t->invoice, $t->mia, 'zoe@client.test', 'Invoice', 'Hi'),
        'invitation' => mftSendInvitation(),
        'reset' => $t->mia->notify(new QueuedResetPassword('reset-token-abc123')),
        'task' => $t->mia->notify(new TaskDueSoonNotification($t->task, $t->acme, 'key-'.uniqid())),
    };
}

function mftSendInvitation(): void
{
    $token = 'footer-token-'.uniqid();
    $invite = OrganizationInvite::factory()->withToken($token)->create(['email' => 'invitee@example.com']);

    Mail::to('invitee@example.com')->send(new OrganizationInvitationMail($invite, $token));
}

function mftHtml(Email $message): string
{
    $html = $message->getHtmlBody();
    expect($html)->toBeString();

    return $html;
}

function mftText(Email $message): string
{
    $text = $message->getTextBody();
    expect($text)->toBeString();

    return $text;
}

function mftMessage(?string $html = '<html><body><p>Hi</p></body></html>', ?string $text = "Hi\n"): Email
{
    $message = (new Email)->from('no-reply@iterpipe.test')->to('zoe@client.test')->subject('Hello');

    if ($html !== null) {
        $message->html($html);
    }

    if ($text !== null) {
        $message->text($text);
    }

    return $message;
}

function mftHandle(Email $message, string $mailer = 'array', string $class = QueuedResetPassword::class): ?bool
{
    return app(MailEventSubscriber::class)->handleMessageSending(
        new MessageSending($message, ['mailer' => $mailer, '__laravel_notification' => $class]),
    );
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:30:00', 'UTC'));
    Repeater::fake();
    config(['app.name' => 'Iterpipe', 'mail.from.address' => 'no-reply@iterpipe.test', 'mail.budget.daily' => 10, 'tasks.notifications.send_email' => true]);
    mftFooter();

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

test('with the second sender on the footer follows the sender that carries the mail', function (string $kind, string $mailer, int $times) {
    mftSecondSender();

    mftSend($kind);

    $messages = mftMessages($mailer);

    expect($messages)->toHaveCount(1)
        ->and(substr_count(mftHtml($messages[0]), 'About us'))->toBe($times)
        ->and(substr_count(mftText($messages[0]), 'About us'))->toBe($times);
})->with([
    'a password reset' => ['reset', 'array', 1],
    'an invitation' => ['invitation', 'array', 1],
    'an invoice email' => ['invoice', 'array', 1],
    'a task reminder' => ['task', 'array', 1],
    'a quote email' => ['quote', 'second', 0],
    'an email to a contact' => ['contact', 'second', 0],
]);

test('with the second sender off a quote email and an email to a contact carry the footer once', function (string $kind) {
    config(['mail.secondary.mailer' => null]);

    mftSend($kind);

    $messages = mftMessages('array');

    expect($messages)->toHaveCount(1)
        ->and(substr_count(mftHtml($messages[0]), 'About us'))->toBe(1)
        ->and(substr_count(mftText($messages[0]), 'About us'))->toBe(1);
})->with(['quote', 'contact']);

test('no mail class is exempt', function () {
    config(['mail.budget.daily' => 1000]);

    foreach (array_keys(MailSenders::SENDERS) as $class) {
        $message = mftMessage();

        expect(mftHandle($message, 'array', $class))->toBeNull()
            ->and(substr_count(mftHtml($message), 'About us'))->toBe(1, $class)
            ->and(substr_count(mftText($message), 'About us'))->toBe(1, $class);
    }
});

test('a second sender class gets the footer only on the main mailer', function () {
    mftSecondSender();
    config(['mail.budget.daily' => 1000]);

    foreach (array_keys(MailSenders::SENDERS) as $class) {
        $onSecond = mftMessage();
        $onMain = mftMessage();

        mftHandle($onSecond, 'second', $class);
        mftHandle($onMain, 'array', $class);

        expect(mftHtml($onSecond))->toBe('<html><body><p>Hi</p></body></html>')
            ->and(mftText($onSecond))->toBe("Hi\n")
            ->and(substr_count(mftHtml($onMain), 'About us'))->toBe(1);
    }
});

test('the text part of a password reset ends with the exact block and the HTML part has the same lines right before the last body tag', function () {
    mftSend('reset');

    $message = mftMessages('array')[0];
    $text = mftText($message);
    $html = mftHtml($message);

    expect($text)->toEndWith("\n\nAbout us\n".implode("\n", MFT_FULL_TEXT_LINES)."\n")
        ->and($text)->not->toContain("-- \n")
        ->and(substr_count($html, '</body>'))->toBe(1)
        ->and($html)->toContain('<strong>About us</strong><br>'.implode('<br>', array_map('e', MFT_FULL_TEXT_LINES)).'</div>'."\n</body>")
        ->and(trim(substr($html, strripos($html, '</body>') + strlen('</body>'))))->toBe('</html>')
        ->and(mb_strpos($html, 'All rights reserved'))->toBeLessThan(mb_strpos($html, 'About us'));
});

test('the footer comes after the user signature in a contact email and after the unsubscribe line of a task reminder', function () {
    config(['mail.secondary.mailer' => null]);

    mftSend('contact', '<p>Hello Zoe</p><p>Mia, Acme Studio</p>');
    mftSend('task');

    [$contact, $task] = mftMessages('array');

    expect(mb_strpos(mftHtml($contact), 'About us'))->toBeGreaterThan(mb_strpos(mftHtml($contact), 'Mia, Acme Studio'))
        ->and(mb_strpos(mftText($contact), 'About us'))->toBeGreaterThan(mb_strpos(mftText($contact), 'Mia, Acme Studio'))
        ->and(mb_strpos(mftHtml($task), 'About us'))->toBeGreaterThan(mb_strpos(mftHtml($task), 'Unsubscribe'))
        ->and(mb_strpos(mftText($task), 'About us'))->toBeGreaterThan(mb_strpos(mftText($task), 'Unsubscribe'))
        ->and($task->getHeaders()->has('List-Unsubscribe'))->toBeTrue()
        ->and($task->getHeaders()->has('List-Unsubscribe-Post'))->toBeTrue();

    $activity = Activity::query()->where('contact_id', $this->zoe->id)->latest('id')->first();

    expect($activity)->not->toBeNull()
        ->and(json_encode($activity->getAttributes()))->not->toContain('About us');
});

test('only the lines that have a value are printed', function (array $values, array $lines) {
    mftFooter($values);
    $message = mftMessage();

    mftHandle($message);

    expect(mftText($message))->toBe("Hi\n\nAbout us\n".implode("\n", $lines)."\n")
        ->and(mftHtml($message))->toContain('<strong>About us</strong><br>'.implode('<br>', array_map('e', $lines)).'</div>');
})->with([
    'name only' => [['name' => 'Example Studio SARL'], ['Sent through Iterpipe, a service of Example Studio SARL']],
    'phone only' => [['phone' => '+216 70 000 000'], ['Phone: +216 70 000 000']],
    'abuse contact only' => [['abuse_contact' => 'abuse@iterpipe.test'], ['Report abuse: abuse@iterpipe.test']],
    'email and abuse name' => [['email' => 'contact@iterpipe.test', 'abuse_name' => 'Olga Owner'], ['Email: contact@iterpipe.test']],
    'a padded address on several lines' => [['address' => " 12 Rue\nde  Marseille\t "], ['Address: 12 Rue de Marseille']],
    'control characters in a value' => [['phone' => "+216\x00 70\x1B 000"], ['Phone: +216 70 000']],
    'a number is not a value' => [['phone' => 123456, 'email' => 'contact@iterpipe.test'], ['Email: contact@iterpipe.test']],
    'an array value is not a value' => [['phone' => ['+216 70'], 'email' => 'contact@iterpipe.test'], ['Email: contact@iterpipe.test']],
]);

test('with nothing to print the message is unchanged', function (array $values) {
    mftFooter($values);
    $message = mftMessage();

    expect(mftHandle($message))->toBeNull()
        ->and($message->getHtmlBody())->toBe('<html><body><p>Hi</p></body></html>')
        ->and($message->getTextBody())->toBe("Hi\n");
})->with([
    'all null' => [[]],
    'all empty' => [array_fill_keys(array_keys(MFT_FULL), '')],
    'all blank' => [array_fill_keys(array_keys(MFT_FULL), '   ')],
    'an abuse name only' => [['abuse_name' => 'Olga Owner']],
]);

test('bodies without the usual shape', function () {
    $noBody = mftMessage('<p>Hi</p>', 'Hi');
    $textOnly = mftMessage(null, "Hi\n");
    $htmlOnly = mftMessage('<html><body>Hi</body></html>', null);

    mftHandle($noBody);
    mftHandle($textOnly);
    mftHandle($htmlOnly);

    expect(mftHtml($noBody))->toEndWith("</div>\n")
        ->and(mftHtml($noBody))->toStartWith('<p>Hi</p><div')
        ->and($textOnly->getHtmlBody())->toBeNull()
        ->and(mftText($textOnly))->toContain('About us')
        ->and($htmlOnly->getTextBody())->toBeNull()
        ->and(mftHtml($htmlOnly))->toContain('About us');
});

test('the footer goes before the last body tag whatever its case', function () {
    $message = mftMessage('<html><BODY><p>Hi</p><!-- </body> --></BODY></html>', 'Hi');

    mftHandle($message);

    expect(mftHtml($message))->toMatch('#<!-- </body> --><div[^>]*><strong>About us.*</div>\s*</BODY></html>$#s');
});

test('adding the footer twice to the same message leaves one footer', function () {
    $message = mftMessage();

    mftHandle($message);
    mftHandle($message);
    MailFooter::addTo($message);

    expect(substr_count(mftHtml($message), 'About us'))->toBe(1)
        ->and(substr_count(mftText($message), 'About us'))->toBe(1);
});

test('attachments, inline images and the multipart structure survive', function () {
    Mail::mailer('array')->html('<html><body><p>Hi</p></body></html>', function ($message): void {
        $cid = $message->embedData('PNGDATA', 'logo.png', 'image/png');
        $message->to('zoe@client.test')->subject('Files')->attachData('hello', 'notes.txt', ['mime' => 'text/plain']);
        $message->getSymfonyMessage()->html('<html><body><p>Hi</p><img src="'.$cid.'"></body></html>')->text("Hi\n");
    });

    $message = mftMessages('array')[0];
    $names = array_map(fn ($part) => $part->getFilename(), $message->getAttachments());
    $raw = $message->toString();

    expect(substr_count(mftHtml($message), 'About us'))->toBe(1)
        ->and(substr_count(mftText($message), 'About us'))->toBe(1)
        ->and($names)->toContain('notes.txt')->toContain('logo.png')
        ->and($raw)->toContain('multipart/mixed')
        ->and($raw)->toContain('multipart/related')
        ->and($raw)->toContain('multipart/alternative')
        ->and($raw)->toContain('Content-ID:')
        ->and($raw)->toContain('cid:');
});

test('the html and text charsets are kept', function () {
    $message = mftMessage();
    $message->html('<html><body>Hi</body></html>', 'iso-8859-1')->text('Hi', 'iso-8859-1');

    mftHandle($message);

    expect($message->getHtmlCharset())->toBe('iso-8859-1')
        ->and($message->getTextCharset())->toBe('iso-8859-1');
});

test('the From, Reply-To and Subject are not touched', function () {
    $message = mftMessage()->replyTo('mia@example.com');

    mftHandle($message);

    expect($message->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test')
        ->and($message->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and($message->getSubject())->toBe('Hello');
});

test('the values are read when the mail is delivered', function () {
    mftFooter(['phone' => '+216 70 000 000']);
    $first = mftMessage();
    mftHandle($first);

    mftFooter(['phone' => '+216 71 111 111']);
    $second = mftMessage();
    mftHandle($second);

    expect(mftText($first))->toContain('+216 70 000 000')
        ->and(mftText($second))->toContain('+216 71 111 111')->not->toContain('+216 70 000 000');
});

test('configured html is shown as text', function () {
    mftFooter(['name' => '<img src=x onerror=alert(1)> & Co']);
    $message = mftMessage();

    mftHandle($message);

    expect(mftHtml($message))->toContain('&lt;img src=x onerror=alert(1)&gt; &amp; Co')
        ->and(mftHtml($message))->not->toContain('<img src=x')
        ->and(mftText($message))->toContain('<img src=x onerror=alert(1)> & Co');
});

test('configured html in every value is escaped', function () {
    mftFooter(array_map(fn (string $value): string => '<b>'.$value.'</b>', MFT_FULL));
    $message = mftMessage();

    mftHandle($message);

    expect(mftHtml($message))->not->toContain('<b>')
        ->and(substr_count(mftHtml($message), '&lt;b&gt;'))->toBe(6);
});

test('a user writing a body tag in a message cannot move or remove the footer', function () {
    config(['mail.secondary.mailer' => null]);

    mftSend('contact', '<p>Hi &lt;/body&gt; there</p>');

    $html = mftHtml(mftMessages('array')[0]);

    expect(substr_count($html, 'About us'))->toBe(1)
        ->and(mb_strpos($html, 'About us'))->toBeGreaterThan(mb_strpos($html, 'there'))
        ->and($html)->toMatch('#</div>\s*</body>\s*</html>\s*$#');
});

test('a broken budget check does not lose the footer', function () {
    Exceptions::fake();
    RateLimiter::shouldReceive('increment')->andThrow(new RuntimeException('redis down'));

    mftSend('reset');

    Exceptions::assertReported(RuntimeException::class);

    $message = mftMessages('array')[0];

    expect(substr_count(mftHtml($message), 'About us'))->toBe(1)
        ->and(substr_count(mftText($message), 'About us'))->toBe(1);
});

test('a broken value never stops a password reset', function () {
    mftFooter(['address' => "\xB1\x31", 'phone' => '+216 70 000 000']);

    mftSend('reset');

    expect(mftMessages('array'))->toHaveCount(1);

    expect(mftHandle(mftMessage()))->toBeNull();
});

test('a failure while adding the footer is reported and the mail still goes', function () {
    Exceptions::fake();
    $message = new class extends Email
    {
        public function getHtmlBody()
        {
            throw new RuntimeException('boom');
        }
    };
    $message->from('no-reply@iterpipe.test')->to('zoe@client.test')->text("Hi\n");

    expect(mftHandle($message))->toBeNull();

    Exceptions::assertReported(RuntimeException::class);
    expect($message->getTextBody())->toBe("Hi\n");
});

test('a refused mail is still refused and gets no footer', function () {
    foreach (range(1, 10) as $ignored) {
        RateLimiter::increment('mail-budget:daily:2026-12-18');
    }
    $message = mftMessage();

    expect(mftHandle($message, 'array', TaskDueSoonNotification::class))->toBeFalse()
        ->and($message->getHtmlBody())->toBe('<html><body><p>Hi</p></body></html>')
        ->and($message->getTextBody())->toBe("Hi\n");

    mftSend('task');

    expect(mftMessages('array'))->toBe([]);
});

test('an unknown mailer counts as the main sender', function () {
    expect(MailSenders::senderOfMailer('unknown-mailer'))->toBe(MailSender::Main);

    $message = mftMessage();

    mftHandle($message, 'unknown-mailer');

    expect(substr_count(mftHtml($message), 'About us'))->toBe(1);
});
