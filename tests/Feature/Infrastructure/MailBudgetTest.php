<?php

use App\Enums\AccountSecurityEvent;
use App\Enums\MailPriority;
use App\Enums\MailSender;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Enums\TaskStatus;
use App\Mail\ContactMail;
use App\Mail\OrganizationInvitationMail;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\Task;
use App\Models\User;
use App\Notifications\AccountSecurityNotification;
use App\Notifications\QueuedResetPassword;
use App\Notifications\TaskDailyDigestNotification;
use App\Notifications\TaskDueSoonNotification;
use App\Support\Mail\MailBudget;
use App\Support\Mail\MailEventSubscriber;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Email;

function budgetLogRecords(): array
{
    return Log::channel('mail')->getLogger()->getHandlers()[0]->getRecords();
}

function budgetSkippedRecords(): array
{
    return array_values(array_filter(budgetLogRecords(), fn ($record): bool => $record->message === 'mail.skipped'));
}

function budgetSentCount(): int
{
    return Mail::mailer()->getSymfonyTransport()->messages()->count();
}

function budgetSendInvitation(): void
{
    $email = 'invitee-'.uniqid().'@example.com';
    $token = 'budget-token-'.uniqid();
    $invite = OrganizationInvite::factory()->withToken($token)->create(['email' => $email]);

    Mail::to($email)->send(new OrganizationInvitationMail($invite, $token));
}

function budgetSendReset(): void
{
    test()->alice->notify(new QueuedResetPassword('reset-token-abc123'));
}

function budgetSendDueSoon(): void
{
    test()->alice->notify(new TaskDueSoonNotification(test()->task, test()->org, 'key-'.uniqid()));
}

function budgetClaimCritical(int $times): void
{
    foreach (range(1, $times) as $ignored) {
        MailBudget::claim(MailPriority::Critical);
    }
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:30:00', 'UTC'));
    config(['tasks.notifications.send_email' => true]);

    $this->alice = User::factory()->onboardingCompleted()->create(['email' => 'alice.private@example.com']);
    $this->org = Organization::factory()->timezone('UTC')->create(['created_by' => $this->alice->id, 'name' => 'Acme']);
    $this->org->members()->attach($this->alice, ['role' => OrganizationRole::Owner->value]);
    $this->task = Task::factory()->create([
        'organization_id' => $this->org->id,
        'created_by' => $this->alice->id,
        'owner_id' => $this->alice->id,
        'title' => 'Call Acme',
        'status' => TaskStatus::Pending,
        'due_at' => '2026-12-03 07:30:00',
    ]);
    $this->dailyKey = 'mail-budget:daily:2026-12-02';
});

test('no budget configured changes nothing', function () {
    config(['mail.budget.daily' => 0, 'mail.budget.hourly' => 0]);

    budgetSendReset();
    $this->alice->notify(new TaskDailyDigestNotification($this->org, collect([$this->task]), collect()));

    expect(budgetSentCount())->toBe(2)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T10'))->toBe(0)
        ->and(budgetSkippedRecords())->toBe([]);
});

test('a negative budget counts as no budget', function () {
    config(['mail.budget.daily' => -5, 'mail.budget.hourly' => -1]);

    budgetSendInvitation();

    expect(budgetSentCount())->toBe(1)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(0);
});

test('budget 1 skips the digest while security mail still goes', function () {
    config(['mail.budget.daily' => 1]);

    $this->alice->notify(new TaskDailyDigestNotification($this->org, collect([$this->task]), collect()));

    $records = budgetSkippedRecords();
    expect(budgetSentCount())->toBe(0)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->context)->toBe([
            'mail' => TaskDailyDigestNotification::class,
            'mailer' => 'array',
            'priority' => 'low',
            'window' => 'daily',
        ]);

    budgetSendReset();
    budgetSendReset();

    expect(budgetSentCount())->toBe(2)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(2);
});

test('task mail stops at 80 percent, invitations at 100 percent, security never', function () {
    config(['mail.budget.daily' => 10]);
    budgetClaimCritical(7);

    budgetSendDueSoon();
    budgetSendDueSoon();
    budgetSendInvitation();
    budgetSendInvitation();
    budgetSendInvitation();
    $this->alice->notify(new AccountSecurityNotification(AccountSecurityEvent::PasswordChanged, CarbonImmutable::now(), '203.0.113.9'));

    $records = budgetSkippedRecords();
    expect(budgetSentCount())->toBe(4)
        ->and($records)->toHaveCount(2)
        ->and($records[0]->context['priority'])->toBe('low')
        ->and($records[0]->context['window'])->toBe('daily')
        ->and($records[1]->context['priority'])->toBe('standard')
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(11);
});

test('a skipped task mail keeps the bell', function () {
    config(['mail.budget.daily' => 1]);

    budgetSendDueSoon();

    expect(budgetSentCount())->toBe(0)
        ->and($this->alice->notifications()->where('type', TaskDueSoonNotification::class)->count())->toBe(1);
});

test('the hourly window opens again at the next UTC hour', function () {
    config(['mail.budget.hourly' => 1]);

    budgetSendReset();

    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:59:59', 'UTC'));
    budgetSendInvitation();

    $records = budgetSkippedRecords();
    expect(budgetSentCount())->toBe(1)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->context['window'])->toBe('hourly');

    $this->travelTo(CarbonImmutable::parse('2026-12-02 11:00:00', 'UTC'));
    budgetSendInvitation();

    expect(budgetSentCount())->toBe(2)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T11'))->toBe(1);
});

test('the daily window opens again at UTC midnight', function () {
    config(['mail.budget.daily' => 1]);

    $this->travelTo(CarbonImmutable::parse('2026-12-02 23:59:59', 'UTC'));
    budgetSendInvitation();
    budgetSendInvitation();

    $records = budgetSkippedRecords();
    expect(budgetSentCount())->toBe(1)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->context['window'])->toBe('daily');

    $this->travelTo(CarbonImmutable::parse('2026-12-03 00:00:00', 'UTC'));
    budgetSendInvitation();

    expect(budgetSentCount())->toBe(2)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-03'))->toBe(1);
});

test('the windows follow UTC, not the app timezone', function () {
    config(['mail.budget.daily' => 1, 'app.timezone' => 'Pacific/Auckland']);
    $this->travelTo(CarbonImmutable::parse('2026-12-02 23:30:00', 'UTC'));

    budgetSendInvitation();

    expect(RateLimiter::attempts('mail-budget:daily:2026-12-02'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:daily:2026-12-03'))->toBe(0);
});

test('a mail with no known class counts as standard', function () {
    config(['mail.budget.daily' => 1]);
    budgetClaimCritical(1);

    Mail::raw('Hello', fn ($message) => $message->to('someone@example.com'));

    $records = budgetSkippedRecords();
    expect(budgetSentCount())->toBe(0)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->context['mail'])->toBe('unknown')
        ->and($records[0]->context['priority'])->toBe('standard');
});

test('a refusal gives back what it counted', function () {
    config(['mail.budget.daily' => 3, 'mail.budget.hourly' => 5]);

    foreach (range(1, 3) as $ignored) {
        expect(MailBudget::claim(MailPriority::Standard))->toBeNull();
    }

    expect(MailBudget::claim(MailPriority::Standard))->toBe('daily')
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(3)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T10'))->toBe(3);
});

test('an hourly refusal gives back the daily count too', function () {
    config(['mail.budget.daily' => 10, 'mail.budget.hourly' => 2]);

    MailBudget::claim(MailPriority::Standard);
    MailBudget::claim(MailPriority::Standard);

    expect(MailBudget::claim(MailPriority::Standard))->toBe('hourly')
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(2)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T10'))->toBe(2);
});

test('roomFor reads without writing and matches claim', function () {
    config(['mail.budget.daily' => 2]);

    expect(MailBudget::roomFor(MailPriority::Standard))->toBeNull()
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(0);

    MailBudget::claim(MailPriority::Standard);
    MailBudget::claim(MailPriority::Standard);

    expect(MailBudget::roomFor(MailPriority::Standard))->toBe('daily')
        ->and(MailBudget::roomFor(MailPriority::Low))->toBe('daily')
        ->and(MailBudget::roomFor(MailPriority::Critical))->toBeNull()
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(2);
});

test('refusal messages are the plain texts', function () {
    expect(MailBudget::refusalMessage('daily'))->toBe('The app has reached its email limit for today. Try again after midnight UTC.')
        ->and(MailBudget::refusalMessage('hourly'))->toBe('The app has reached its email limit for this hour. Try again in an hour.')
        ->and(MailBudget::refusalMessage('monthly'))->toBe('The app has reached its email limit for this month. Try again after midnight UTC on the 1st.');
});

test('every mail class has its priority', function (string $class, MailPriority $priority) {
    expect(MailBudget::priorityOf($class))->toBe($priority);
})->with([
    ['App\Notifications\QueuedVerifyEmail', MailPriority::Critical],
    ['App\Notifications\ConfirmNewEmailAddress', MailPriority::Critical],
    ['App\Notifications\QueuedResetPassword', MailPriority::Critical],
    ['App\Notifications\AccountSecurityNotification', MailPriority::Critical],
    ['App\Notifications\SecurityOwnerAlertNotification', MailPriority::Critical],
    ['App\Notifications\DiskSpaceAlertNotification', MailPriority::Critical],
    ['App\Notifications\QueueWaitAlertNotification', MailPriority::Critical],
    ['App\Notifications\MailBudgetAlertNotification', MailPriority::Critical],
    ['App\Mail\OrganizationInvitationMail', MailPriority::Standard],
    ['App\Mail\InvoiceMail', MailPriority::Standard],
    ['App\Mail\QuoteMail', MailPriority::Standard],
    ['App\Mail\ContactMail', MailPriority::Standard],
    ['App\Notifications\TaskDueSoonNotification', MailPriority::Low],
    ['App\Notifications\TaskOverdueNotification', MailPriority::Low],
    ['App\Notifications\TaskDailyDigestNotification', MailPriority::Low],
    ['unknown', MailPriority::Standard],
]);

test('a new mail class cannot ship unclassified', function () {
    $files = [...glob(app_path('Notifications/*.php')), ...glob(app_path('Mail/*Mail.php'))];
    $classes = array_map(
        fn (string $file): string => 'App\\'.str_replace('/', '\\', substr($file, strlen(app_path()) + 1, -4)),
        $files,
    );

    expect($classes)->not->toBeEmpty();

    foreach ($classes as $class) {
        expect(MailBudget::PRIORITIES)->toHaveKey($class);
    }
});

test('a member flooding invitations cannot block a password reset', function () {
    config(['mail.budget.daily' => 2]);

    budgetSendInvitation();
    budgetSendInvitation();
    budgetSendInvitation();

    expect(budgetSentCount())->toBe(2);

    budgetSendReset();

    expect(budgetSentCount())->toBe(3)
        ->and(json_encode(array_map(fn ($record): array => [$record->message, $record->context], budgetSkippedRecords())))->not->toContain('@')
        ->and(json_encode(array_map(fn ($record): array => $record->context, budgetLogRecords())))->not->toContain('example.com');
});

test('a cache failure never stops a password reset', function () {
    config(['mail.budget.daily' => 1]);
    Exceptions::fake();
    RateLimiter::shouldReceive('increment')->andThrow(new RuntimeException('redis down'));

    budgetSendReset();

    Exceptions::assertReported(RuntimeException::class);
    expect(budgetSentCount())->toBe(1);
});

test('a log failure after a refusal still cancels the mail', function () {
    config(['mail.budget.daily' => 1]);
    budgetClaimCritical(1);
    Exceptions::fake();
    Log::shouldReceive('channel')->with('mail')->andThrow(new RuntimeException('disk full'));

    budgetSendInvitation();

    Exceptions::assertReported(RuntimeException::class);
    expect(budgetSentCount())->toBe(0);
});

test('a mail that may go leaves later sending listeners to run', function () {
    config(['mail.budget.daily' => 5]);
    $later = 0;
    Event::listen(MessageSending::class, function () use (&$later): void {
        $later++;
    });

    budgetSendReset();

    expect(budgetSentCount())->toBe(1)
        ->and($later)->toBe(1);
});

test('the example env ships the budget with no limit', function () {
    $contents = file_get_contents(base_path('.env.example'));

    expect($contents)->toMatch('/^MAIL_DAILY_BUDGET=0$/m')
        ->and($contents)->toMatch('/^MAIL_HOURLY_BUDGET=0$/m')
        ->and($contents)->toMatch('/^MAIL_MONTHLY_BUDGET=0$/m')
        ->and($contents)->toMatch('/^MAIL_SECONDARY_MAILER=$/m')
        ->and($contents)->toMatch('/^MAIL_SECONDARY_FROM_ADDRESS=$/m')
        ->and($contents)->toMatch('/^MAIL_SECONDARY_DAILY_BUDGET=0$/m')
        ->and($contents)->toMatch('/^MAIL_SECONDARY_HOURLY_BUDGET=0$/m')
        ->and($contents)->toMatch('/^MAIL_SECONDARY_MONTHLY_BUDGET=0$/m');
});

test('the budget config defaults to no budget', function () {
    $config = require config_path('mail.php');

    expect($config['budget'])->toBe(['daily' => 0, 'hourly' => 0, 'monthly' => 0])
        ->and($config['secondary'])->toBe([
            'mailer' => null,
            'from_address' => null,
            'budget' => ['daily' => 0, 'hourly' => 0, 'monthly' => 0],
        ])
        ->and($config['mailers']['secondary']['transport'])->toBe('smtp');
});

test('a claim and a peek count every recipient', function () {
    config(['mail.budget.daily' => 5]);

    expect(MailBudget::claim(MailPriority::Standard, 3))->toBeNull()
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(3)
        ->and(MailBudget::roomFor(MailPriority::Standard, 2))->toBeNull()
        ->and(MailBudget::roomFor(MailPriority::Standard, 3))->toBe('daily')
        ->and(MailBudget::claim(MailPriority::Standard, 3))->toBe('daily')
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(3)
        ->and(MailBudget::claim(MailPriority::Standard, 2))->toBeNull()
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(5);
});

test('a contact mail to To and two Cc counts three and is skipped as a whole when the budget has room for fewer', function () {
    config(['mail.budget.hourly' => 10, 'mail.budget.daily' => 0, 'mail.from.address' => 'no-reply@iterpipe.test']);
    $hourKey = 'mail-budget:hourly:2026-12-02T10';
    RateLimiter::increment($hourKey, 7200, 8);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'zoe@client.test']);
    $paul = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'paul@client.test']);
    $lea = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'lea@client.test']);
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->org->id, 'sender_id' => $this->alice->id, 'contact_id' => $contact->id,
        'invoice_id' => null, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'zoe@client.test',
    ]);
    OutboundEmailCc::factory()->create(['organization_id' => $this->org->id, 'outbound_email_id' => $row->id, 'contact_id' => $paul->id, 'recipient_email' => 'paul@client.test']);
    OutboundEmailCc::factory()->create(['organization_id' => $this->org->id, 'outbound_email_id' => $row->id, 'contact_id' => $lea->id, 'recipient_email' => 'lea@client.test']);

    Mail::queue(new ContactMail($row->id, $this->org->id, 'Hi', 'Body'));

    expect(budgetSentCount())->toBe(0)
        ->and($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_BUDGET)
        ->and(RateLimiter::attempts($hourKey))->toBe(8)
        ->and(budgetSkippedRecords())->toHaveCount(1);

    RateLimiter::clear($hourKey);
    RateLimiter::increment($hourKey, 7200, 7);
    $second = OutboundEmail::factory()->create([
        'organization_id' => $this->org->id, 'sender_id' => $this->alice->id, 'contact_id' => $contact->id,
        'invoice_id' => null, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'zoe@client.test',
    ]);
    OutboundEmailCc::factory()->create(['organization_id' => $this->org->id, 'outbound_email_id' => $second->id, 'contact_id' => $paul->id, 'recipient_email' => 'paul@client.test']);
    OutboundEmailCc::factory()->create(['organization_id' => $this->org->id, 'outbound_email_id' => $second->id, 'contact_id' => $lea->id, 'recipient_email' => 'lea@client.test']);

    Mail::queue(new ContactMail($second->id, $this->org->id, 'Hi', 'Body'));

    expect(budgetSentCount())->toBe(1)
        ->and($second->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(RateLimiter::attempts($hourKey))->toBe(10);
});

test('a mail to one person still counts one', function () {
    config(['mail.budget.daily' => 5]);

    budgetSendInvitation();

    expect(RateLimiter::attempts($this->dailyKey))->toBe(1);
});

function budgetSecondSender(array $budgets = []): void
{
    config([
        'mail.mailers.second' => ['transport' => 'array'],
        'mail.secondary.mailer' => 'second',
        'mail.secondary.from_address' => 'quotes@iterpipe.test',
        'mail.secondary.budget' => array_merge(['daily' => 0, 'hourly' => 0, 'monthly' => 0], $budgets),
    ]);
    Mail::purge('second');
}

function budgetSecondSentCount(): int
{
    return Mail::mailer('second')->getSymfonyTransport()->messages()->count();
}

test('each sender has its own counters and a refused claim touches only its own', function () {
    config(['mail.budget.daily' => 2]);
    budgetSecondSender(['daily' => 3]);
    $secondKey = 'mail-budget:secondary:daily:2026-12-02';

    foreach (range(1, 3) as $ignored) {
        expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull();
    }

    expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBe('daily')
        ->and(RateLimiter::attempts($secondKey))->toBe(3)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(0)
        ->and(MailBudget::claim(MailPriority::Standard))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Standard))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Standard))->toBe('daily')
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(2)
        ->and(RateLimiter::attempts($secondKey))->toBe(3);
});

test('the month is checked first and a spent month never says try again after midnight', function () {
    budgetSecondSender(['monthly' => 2, 'daily' => 2]);
    $monthKey = 'mail-budget:secondary:monthly:2026-12';
    $dayKey = 'mail-budget:secondary:daily:2026-12-02';
    RateLimiter::increment($monthKey, 5356800, 2);
    RateLimiter::increment($dayKey, 172800, 2);

    expect(MailBudget::roomFor(MailPriority::Standard, 1, MailSender::Secondary))->toBe('monthly')
        ->and(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBe('monthly')
        ->and(RateLimiter::attempts($monthKey))->toBe(2)
        ->and(RateLimiter::attempts($dayKey))->toBe(2);

    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC'));

    expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull()
        ->and(RateLimiter::attempts('mail-budget:secondary:monthly:2027-01'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2027-01-01'))->toBe(1)
        ->and(RateLimiter::attempts($monthKey))->toBe(2);
});

test('the main month is a window of its own with its own key', function () {
    config(['mail.budget.monthly' => 2]);

    expect(MailBudget::claim(MailPriority::Standard))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Standard))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Standard))->toBe('monthly')
        ->and(RateLimiter::attempts('mail-budget:monthly:2026-12'))->toBe(2)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(0);
});

test('an hourly refusal gives back the monthly and daily counts of that sender only', function () {
    config(['mail.budget' => ['daily' => 10, 'hourly' => 10, 'monthly' => 10]]);
    budgetSecondSender(['monthly' => 10, 'daily' => 10, 'hourly' => 1]);

    expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBe('hourly')
        ->and(RateLimiter::attempts('mail-budget:secondary:monthly:2026-12'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-02'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:secondary:hourly:2026-12-02T10'))->toBe(1)
        ->and(RateLimiter::attempts('mail-budget:monthly:2026-12'))->toBe(0)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T10'))->toBe(0);
});

test('security mail is counted but never refused when the month is spent, task mail stops at 80 percent of it', function () {
    config(['mail.budget.monthly' => 10]);
    RateLimiter::increment('mail-budget:monthly:2026-12', 5356800, 10);

    expect(MailBudget::claim(MailPriority::Critical))->toBeNull()
        ->and(RateLimiter::attempts('mail-budget:monthly:2026-12'))->toBe(11);

    RateLimiter::clear('mail-budget:monthly:2026-12');
    RateLimiter::increment('mail-budget:monthly:2026-12', 5356800, 7);

    expect(MailBudget::claim(MailPriority::Low))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Low))->toBe('monthly')
        ->and(RateLimiter::attempts('mail-budget:monthly:2026-12'))->toBe(8);
});

test('while the second sender is off, a Secondary claim uses the main budget and its keys', function (?string $mailer) {
    config([
        'mail.secondary.mailer' => $mailer,
        'mail.secondary.budget' => ['daily' => 1, 'hourly' => 1, 'monthly' => 1],
        'mail.budget.daily' => 2,
    ]);

    expect(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull()
        ->and(MailBudget::claim(MailPriority::Standard, 1, MailSender::Secondary))->toBeNull()
        ->and(MailBudget::roomFor(MailPriority::Standard, 1, MailSender::Secondary))->toBe('daily')
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(2)
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-02'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:hourly:2026-12-02T10'))->toBe(0)
        ->and(RateLimiter::attempts('mail-budget:secondary:monthly:2026-12'))->toBe(0);
})->with([null, '', 'array']);

test('a contact mail to To and two Cc counts three on the second sender and is skipped whole when it has room for fewer', function () {
    config(['mail.budget.hourly' => 100, 'mail.from.address' => 'no-reply@iterpipe.test']);
    budgetSecondSender(['hourly' => 10]);
    $hourKey = 'mail-budget:secondary:hourly:2026-12-02T10';
    RateLimiter::increment($hourKey, 7200, 8);

    $contact = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'zoe@client.test']);
    $paul = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'paul@client.test']);
    $lea = Contact::factory()->create(['organization_id' => $this->org->id, 'email' => 'lea@client.test']);
    $queueWithTwoCc = function () use ($contact, $paul, $lea): OutboundEmail {
        $row = OutboundEmail::factory()->create([
            'organization_id' => $this->org->id, 'sender_id' => $this->alice->id, 'contact_id' => $contact->id,
            'invoice_id' => null, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'zoe@client.test',
        ]);
        OutboundEmailCc::factory()->create(['organization_id' => $this->org->id, 'outbound_email_id' => $row->id, 'contact_id' => $paul->id, 'recipient_email' => 'paul@client.test']);
        OutboundEmailCc::factory()->create(['organization_id' => $this->org->id, 'outbound_email_id' => $row->id, 'contact_id' => $lea->id, 'recipient_email' => 'lea@client.test']);
        Mail::queue(new ContactMail($row->id, $this->org->id, 'Hi', 'Body'));

        return $row;
    };

    $first = $queueWithTwoCc();

    expect(budgetSecondSentCount())->toBe(0)
        ->and(budgetSentCount())->toBe(0)
        ->and($first->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($first->fresh()->status_reason)->toBe(OutboundEmail::REASON_BUDGET)
        ->and(RateLimiter::attempts($hourKey))->toBe(8)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T10'))->toBe(0)
        ->and(budgetSkippedRecords())->toHaveCount(1)
        ->and(budgetSkippedRecords()[0]->context['mailer'])->toBe('second');

    RateLimiter::clear($hourKey);
    RateLimiter::increment($hourKey, 7200, 7);
    $second = $queueWithTwoCc();

    expect(budgetSecondSentCount())->toBe(1)
        ->and(budgetSentCount())->toBe(0)
        ->and($second->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(RateLimiter::attempts($hourKey))->toBe(10)
        ->and(RateLimiter::attempts('mail-budget:hourly:2026-12-02T10'))->toBe(0);
});

test('a month counter lives for the whole month and the next one, so a spent month never reopens', function (MailSender $sender) {
    if ($sender === MailSender::Secondary) {
        budgetSecondSender(['monthly' => 2]);
    } else {
        config(['mail.budget' => ['daily' => 0, 'hourly' => 0, 'monthly' => 2]]);
    }

    $this->travelTo(CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC'));

    expect(MailBudget::claim(MailPriority::Standard, 2, $sender))->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59:59', 'UTC'));

    expect(MailBudget::claim(MailPriority::Standard, 1, $sender))->toBe('monthly')
        ->and(MailBudget::roomFor(MailPriority::Standard, 1, $sender))->toBe('monthly');

    $this->travelTo(CarbonImmutable::parse('2027-01-30 23:59:59', 'UTC'));

    $previous = collect(MailBudget::readings())
        ->first(fn (array $reading): bool => $reading['sender'] === $sender && $reading['window'] === 'monthly' && ! $reading['current']);

    expect($previous['start']->format('Y-m'))->toBe('2026-12')
        ->and($previous['count'])->toBe(2);
})->with([MailSender::Main, MailSender::Secondary]);

test('every budget setting is read from its own environment name', function () {
    $names = [
        'MAIL_DAILY_BUDGET' => '11',
        'MAIL_HOURLY_BUDGET' => '12',
        'MAIL_MONTHLY_BUDGET' => '13',
        'MAIL_SECONDARY_MAILER' => 'secondary',
        'MAIL_SECONDARY_FROM_ADDRESS' => 'quotes@iterpipe.test',
        'MAIL_SECONDARY_DAILY_BUDGET' => '21',
        'MAIL_SECONDARY_HOURLY_BUDGET' => '22',
        'MAIL_SECONDARY_MONTHLY_BUDGET' => '23',
    ];

    $before = [];

    foreach ($names as $name => $value) {
        $before[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        $_ENV[$name] = $_SERVER[$name] = $value;
        putenv("{$name}={$value}");
    }

    try {
        $config = require config_path('mail.php');
    } finally {
        foreach ($before as $name => [$env, $server, $process]) {
            $env === null ? Arr::forget($_ENV, $name) : $_ENV[$name] = $env;
            $server === null ? Arr::forget($_SERVER, $name) : $_SERVER[$name] = $server;
            putenv($process === false ? $name : "{$name}={$process}");
        }
    }

    expect($config['budget'])->toBe(['daily' => 11, 'hourly' => 12, 'monthly' => 13])
        ->and($config['secondary'])->toBe([
            'mailer' => 'secondary',
            'from_address' => 'quotes@iterpipe.test',
            'budget' => ['daily' => 21, 'hourly' => 22, 'monthly' => 23],
        ]);
});

test('a mail event without a usable mailer name is charged to the main sender', function (mixed $mailer) {
    budgetSecondSender(['daily' => 5]);
    config(['mail.budget.daily' => 1]);
    RateLimiter::increment($this->dailyKey, 172800);
    $data = ['__laravel_notification' => TaskDailyDigestNotification::class];

    if ($mailer !== 'missing') {
        $data['mailer'] = $mailer;
    }

    $message = (new Email)->to('zoe@client.test');
    $result = app(MailEventSubscriber::class)->handleMessageSending(new MessageSending($message, $data));
    $skipped = budgetSkippedRecords();

    expect($result)->toBeFalse()
        ->and($skipped)->toHaveCount(1)
        ->and($skipped[0]->context['mailer'])->toBe('array')
        ->and(RateLimiter::attempts('mail-budget:secondary:daily:2026-12-02'))->toBe(0)
        ->and(RateLimiter::attempts($this->dailyKey))->toBe(1);
})->with(['missing', 'an array' => [['second']], 'an empty string' => [''], 'null' => [null]]);
