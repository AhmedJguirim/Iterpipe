<?php

use App\Enums\ActivityType;
use App\Enums\EmailDirection;
use App\Enums\MailPriority;
use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Contacts\ContactResource;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\MailBudget;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/**
 * FEAT-176: the queued contact mail, its service, its delivery re-checks and its activity.
 */
function contactMailSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function contactMailQueuedRow(object $t): OutboundEmail
{
    return OutboundEmail::factory()->create([
        'organization_id' => $t->acme->id,
        'sender_id' => $t->mia->id,
        'contact_id' => $t->zoe->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Contact,
        'recipient_email' => 'zoe@client.test',
    ]);
}

beforeEach(function () {
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com', 'name' => 'Olga Owner']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->globex = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'Zoe@Client.test ']);
});

it('queues the mail, sends it to the contact address and logs the Email activity', function () {
    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, " Next steps \n", '<p>Hi Zoé,</p><p>Here is the plan.<br>Call me.</p><p>Mia</p>');

    $ledger = OutboundEmail::forOrganization($this->acme->id)->get();
    $sent = contactMailSent();

    expect($this->zoe->fresh()->email)->toBe('zoe@client.test')
        ->and($ledger)->toHaveCount(1)
        ->and($row->is($ledger->first()))->toBeTrue()
        ->and($ledger->first()->organization_id)->toBe($this->acme->id)
        ->and($ledger->first()->kind)->toBe(OutboundEmailKind::Contact)
        ->and($ledger->first()->contact_id)->toBe($this->zoe->id)
        ->and($ledger->first()->invoice_id)->toBeNull()
        ->and($ledger->first()->sender_id)->toBe($this->mia->id)
        ->and($ledger->first()->recipient_email)->toBe('zoe@client.test')
        ->and($ledger->first()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($ledger->first()->status_reason)->toBeNull()
        ->and($ledger->first()->sent_at)->not->toBeNull()
        ->and($ledger->first()->provider_message_id)->not->toBeEmpty()
        ->and($sent)->toHaveCount(1);

    $message = $sent[0];

    expect($message->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test')
        ->and($message->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($message->getReplyTo())->toHaveCount(1)
        ->and($message->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and($message->getReplyTo()[0]->getName())->toBe('Mia Member')
        ->and(collect($message->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($message->getCc())->toBe([])
        ->and($message->getBcc())->toBe([])
        ->and($message->getAttachments())->toBe([])
        ->and($message->getSubject())->toBe('Next steps')
        ->and($message->getHtmlBody())->toContain('Here is the plan.<br')
        ->and($message->getHtmlBody())->toContain('Call me.')
        ->and($message->getTextBody())->toBe("Hi Zoé,\n\nHere is the plan.\nCall me.\n\nMia");

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->type)->toBe(ActivityType::Email)
        ->and($activity->email_direction)->toBe(EmailDirection::Sent)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->company_id)->toBeNull()
        ->and($activity->subject)->toBe('Next steps')
        ->and($activity->notes)->toBe("Hi Zoé,\n\nHere is the plan.\nCall me.\n\nMia");
});

it('turns the message into paragraphs of trimmed lines in the text part and the notes', function () {
    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hello', '<p>  Hi  <br>  there </p><p></p><p></p><p>Bye</p><p>End<br> <br>End2</p>');

    $expected = "Hi\nthere\n\nBye\n\nEnd\n\nEnd2";

    expect(contactMailSent()[0]->getTextBody())->toBe($expected)
        ->and(Activity::forOrganization($this->acme->id)->sole()->notes)->toBe($expected);
});

it('keeps a single line break as a break and a blank line as a new paragraph in the HTML', function () {
    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hello', '<p>Line one<br>Line two</p><p>Second paragraph</p>');

    $html = contactMailSent()[0]->getHtmlBody();

    expect($html)->toMatch('/Line one<br\s*\/?>\s*Line two/')
        ->and($html)->toMatch('/>Second paragraph<\/p>/');
});

it('refuses a contact without a usable address, an invalid subject or message and a sender outside the organization', function (Closure $call, string $message) {
    expect(fn () => $call($this))->toThrow(InvalidArgumentException::class, $message);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(contactMailSent())->toBe([]);
})->with([
    'no email' => [fn ($t) => app(ContactEmails::class)->queue(tap($t->zoe)->forceFill(['email' => null]), $t->mia, 'Hi', 'Body'), 'Invalid recipient.'],
    'two addresses' => [fn ($t) => app(ContactEmails::class)->queue(tap($t->zoe)->forceFill(['email' => 'a@b.test,c@d.test']), $t->mia, 'Hi', 'Body'), 'Invalid recipient.'],
    'empty subject' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, '  ', 'Body'), 'Invalid subject.'],
    'multiline subject' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, "Hi\r\nBcc: x@y.test", 'Body'), 'Invalid subject.'],
    'long subject' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, str_repeat('a', 201), 'Body'), 'Invalid subject.'],
    'empty message' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, 'Hi', " \n "), 'Invalid message.'],
    'long message' => [fn ($t) => app(ContactEmails::class)->queue($t->zoe, $t->mia, 'Hi', str_repeat('a', 10001)), 'Invalid message.'],
]);

it('accepts a subject and a message at the maximum length', function () {
    app(ContactEmails::class)->queue($this->zoe, $this->mia, str_repeat('s', 200), str_repeat('m', 10000));

    expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent);
});

it('refuses a sender who is not a member of the contact organization', function () {
    $stranger = User::factory()->onboardingCompleted()->create();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $stranger, 'Hi', 'Body'))->toThrow(AuthorizationException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(contactMailSent())->toBe([]);
});

it('carries only ids and text in its payload and sits in the budget list as Standard', function () {
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body');

    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and(MailBudget::priorityOf(ContactMail::class))->toBe(MailPriority::Standard)
        ->and($mail->middleware())->toHaveCount(1);
});

it('cancels the delivery when something changed after queueing, sends nothing, logs no activity and tells the sender', function (string $reason, string $text, Closure $change) {
    $row = contactMailQueuedRow($this);
    $change($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    $row = $row->fresh();
    $notifications = $this->mia->notifications()->get();

    expect(contactMailSent())->toBe([])
        ->and($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe($reason)
        ->and($row->sent_at)->toBeNull()
        ->and($row->provider_message_id)->toBeNull()
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and($notifications)->toHaveCount(1)
        ->and($notifications->first()->data['title'])->toBe('Your email to Zoé Martin was not sent')
        ->and($notifications->first()->data['body'])->toBe($text)
        ->and($notifications->first()->data['status'])->toBe('warning')
        ->and($notifications->first()->data['actions'])->toHaveCount(1)
        ->and($notifications->first()->data['actions'][0]['label'])->toBe('View contact')
        ->and($notifications->first()->data['actions'][0]['url'])->toBe(ContactResource::getUrl('view', ['record' => $this->zoe], tenant: $this->acme))
        ->and(json_encode($notifications->first()->data))->not->toContain('zoe@client.test')
        ->and($this->olga->notifications()->count())->toBe(0);
})->with([
    'the contact is deleted' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.', fn ($t) => $t->zoe->delete()],
    'the contact is merged' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.', function ($t) {
        $t->zoe->forceFill(['merged_into_id' => Contact::factory()->create(['organization_id' => $t->acme->id])->id, 'merged_at' => now()])->save();
    }],
    'the address changed' => [OutboundEmail::REASON_RECIPIENT_CHANGED, "The contact's email address changed before the email left. Check it and send again.", fn ($t) => $t->zoe->update(['email' => 'zoe@new.test'])],
    'the address was cleared' => [OutboundEmail::REASON_RECIPIENT_CHANGED, "The contact's email address changed before the email left. Check it and send again.", fn ($t) => $t->zoe->update(['email' => null])],
    'the contact is marked do not email' => [OutboundEmail::REASON_SUPPRESSED, 'The address is marked "Do not email" on a contact.', fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'the daily budget is spent' => [OutboundEmail::REASON_BUDGET, 'The app had reached its email limit. Send it again later.', function () {
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);
    }],
]);

it('cancels without a notification when the sender left the organization', function () {
    $row = contactMailQueuedRow($this);
    $this->acme->members()->detach($this->mia->id);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_SENDER_NOT_MEMBER)
        ->and($this->mia->notifications()->count())->toBe(0)
        ->and(contactMailSent())->toBe([])
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('cancels when the organization was deleted', function () {
    $row = contactMailQueuedRow($this);
    $this->acme->delete();

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_ORGANIZATION_DELETED)
        ->and(contactMailSent())->toBe([]);
});

it('never delivers the contact of another organization under this organization row', function () {
    $other = Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'zoe@client.test']);
    $row = contactMailQueuedRow($this);
    DB::table('outbound_emails')->where('id', $row->id)->update(['contact_id' => $other->id]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_CONTACT_UNAVAILABLE)
        ->and(contactMailSent())->toBe([]);
});

it('tells the sender without a link when the ledger row has no contact left', function () {
    $row = contactMailQueuedRow($this);
    DB::table('outbound_emails')->where('id', $row->id)->update(['contact_id' => null]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    $data = $this->mia->notifications()->sole()->data;

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_CONTACT_UNAVAILABLE)
        ->and($data['title'])->toBe('An email to a contact was not sent')
        ->and($data['actions'])->toBe([]);
});

it('never sends a row that already left queued, nor the same row twice', function (OutboundEmailStatus $status) {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'contact_id' => $this->zoe->id,
        'recipient_email' => 'zoe@client.test',
        'status' => $status,
        'status_reason' => $status === OutboundEmailStatus::Cancelled ? 'suppressed' : null,
    ]);
    $before = $row->fresh()->toArray();

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toBe([])
        ->and($row->fresh()->toArray())->toBe($before)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
})->with([OutboundEmailStatus::Sent, OutboundEmailStatus::Cancelled, OutboundEmailStatus::Failed]);

it('still delivers a mail queued while the organization was paid after it is switched to free', function () {
    $row = contactMailQueuedRow($this);

    Organization::query()->find($this->acme->id)->forceFill(['plan' => OrganizationPlan::Free])->save();

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toHaveCount(1)
        ->and($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(Activity::withoutGlobalScopes()->where('type', ActivityType::Email)->count())->toBe(1);
});

it('a retry after a successful send sends nothing more and logs one activity', function () {
    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body');

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(1);
});

it('marks the row failed after the last attempt, without tenant context and without the address, and tells the sender', function () {
    $row = contactMailQueuedRow($this);
    $other = OutboundEmail::factory()->create(['organization_id' => $this->globex->id]);

    (new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'))->failed(new RuntimeException('550 zoe@client.test rejected'));

    $row = $row->fresh();
    $data = $this->mia->notifications()->sole()->data;

    expect($row->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and(json_encode($row->toArray()))->not->toContain('rejected')
        ->and($other->fresh()->status)->toBe(OutboundEmailStatus::Queued)
        ->and($data['status'])->toBe('danger')
        ->and($data['title'])->toBe('Your email to Zoé Martin was not sent')
        ->and(json_encode($data))->not->toContain('zoe@client.test')->not->toContain('rejected')
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('does not turn a row that already left queued into failed', function () {
    $row = OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id]);

    (new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'))->failed(new RuntimeException('late'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($this->mia->notifications()->count())->toBe(0);
});

it('keeps the sent ledger row when the activity cannot be written', function () {
    Activity::creating(fn () => throw new RuntimeException('boom'));

    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(contactMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('is not stopped by a do not email contact with the same address in another organization', function () {
    Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'zoe@client.test', 'do_not_email' => true]);

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body');

    expect(contactMailSent())->toHaveCount(1);
});

it('carries the deal id in an encrypted payload that still holds only ids and text', function () {
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body', 12);

    expect($mail->dealId)->toBe(12)
        ->and($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and((new ContactMail(7, $this->acme->id, 'Hi', 'Body'))->dealId)->toBeNull();
});

it('refuses a deal that is not the contact deal and queues nothing', function (Closure $deal) {
    Mail::fake();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', $deal($this)))
        ->toThrow(InvalidArgumentException::class, 'Invalid deal.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'a deal of another contact' => [fn ($t) => Deal::factory()->create([
        'organization_id' => $t->acme->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $t->acme->id])->id,
    ])],
    'a deal of another organization with the contact id forced' => [function ($t) {
        $deal = Deal::factory()->create(['organization_id' => $t->globex->id]);
        $deal->forceFill(['contact_id' => $t->zoe->id])->save();

        return $deal;
    }],
]);

it('queues with the deal id and links the activity to the deal', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', $deal);

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($activity->deal_id)->toBe($deal->id)
        ->and($activity->contact_id)->toBe($this->zoe->id);
});

it('never links the activity to a deal of another organization', function () {
    $foreign = Deal::factory()->create(['organization_id' => $this->globex->id]);
    $row = contactMailQueuedRow($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', $foreign->id));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(Activity::forOrganization($this->acme->id)->sole()->deal_id)->toBeNull();
});

it('carries the company id in an encrypted payload that still holds only ids and text', function () {
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body', null, 3);

    expect($mail->companyId)->toBe(3)
        ->and($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and((new ContactMail(7, $this->acme->id, 'Hi', 'Body'))->companyId)->toBeNull();
});

it('refuses a company that is not the contact company and queues nothing', function (Closure $company) {
    Mail::fake();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, $company($this)))
        ->toThrow(InvalidArgumentException::class, 'Invalid company.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'a company the contact is not linked to' => [fn ($t) => Company::factory()->create(['organization_id' => $t->acme->id])],
    'a company of another organization with the pivot attached by hand' => [function ($t) {
        $company = Company::factory()->create(['organization_id' => $t->globex->id]);
        DB::table('company_contact')->insert(['company_id' => $company->id, 'contact_id' => $t->zoe->id]);

        return $company;
    }],
]);

it('queues with the company id and links the activity to the company', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $company->contacts()->attach($this->zoe);

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, $company);

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($activity->company_id)->toBe($company->id)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->deal_id)->toBeNull();
});

it('never links the activity to a company of another organization', function () {
    $foreign = Company::factory()->create(['organization_id' => $this->globex->id]);
    $row = contactMailQueuedRow($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, $foreign->id));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(Activity::forOrganization($this->acme->id)->sole()->company_id)->toBeNull();
});

function contactMailCcSetUp(object $t): void
{
    $t->company = Company::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Initech']);
    $t->paul = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $t->lea = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Lea Roux', 'email' => 'lea@client.test']);
    $t->company->contacts()->attach([$t->zoe->id, $t->paul->id, $t->lea->id]);
}

function contactMailCcs(object $t, OutboundEmail $row): Builder
{
    return OutboundEmailCc::forOrganization($t->acme->id)->where('outbound_email_id', $row->id);
}

function contactMailCcRow(object $t): OutboundEmail
{
    $row = contactMailQueuedRow($t);

    foreach ([$t->paul, $t->lea] as $cc) {
        OutboundEmailCc::factory()->create([
            'organization_id' => $t->acme->id,
            'outbound_email_id' => $row->id,
            'contact_id' => $cc->id,
            'recipient_email' => $cc->email,
        ]);
    }

    return $row;
}

it('queues with Cc contacts, writes the Cc rows in the ledger, copies the addresses and logs one activity per recipient', function () {
    contactMailCcSetUp($this);
    $this->paul->update(['email' => ' Paul@Client.test ']);

    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Proposal', 'Hi all', null, $this->company, [$this->paul, $this->lea]);

    $sent = contactMailSent();

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(contactMailCcs($this, $row)->orderBy('id')->pluck('recipient_email')->all())->toBe(['paul@client.test', 'lea@client.test'])
        ->and(contactMailCcs($this, $row)->pluck('dropped_reason')->filter()->all())->toBe([])
        ->and(contactMailCcs($this, $row)->orderBy('id')->pluck('contact_id')->all())->toBe([$this->paul->id, $this->lea->id])
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->all())->toBe(['paul@client.test', 'lea@client.test'])
        ->and($sent[0]->getBcc())->toBe([])
        ->and(Activity::forOrganization($this->acme->id)->orderBy('id')->pluck('contact_id')->all())->toBe([$this->zoe->id, $this->paul->id, $this->lea->id])
        ->and(Activity::forOrganization($this->acme->id)->pluck('subject')->unique()->all())->toBe(['Proposal'])
        ->and(Activity::forOrganization($this->acme->id)->pluck('company_id')->unique()->all())->toBe([$this->company->id])
        ->and(Activity::forOrganization($this->acme->id)->pluck('user_id')->unique()->all())->toBe([$this->mia->id])
        ->and($this->mia->notifications()->count())->toBe(0);
});

it('keeps the payload free of any Cc address', function () {
    contactMailCcSetUp($this);
    $mail = new ContactMail(7, $this->acme->id, 'Hi', 'Body', null, $this->company->id);

    expect(serialize($mail))->not->toContain('paul@client.test')
        ->and((new ReflectionClass($mail))->getConstructor()->getNumberOfParameters())->toBe(7);
});

it('refuses a bad Cc before writing anything', function (Closure $ccs) {
    contactMailCcSetUp($this);
    Mail::fake();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, $this->company, $ccs($this)))
        ->toThrow(InvalidArgumentException::class, 'Invalid cc.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'a contact not linked to the company' => [fn ($t) => [Contact::factory()->create(['organization_id' => $t->acme->id, 'email' => 'omar@client.test'])]],
    'a contact of another organization' => [function ($t) {
        $foreign = Contact::factory()->create(['organization_id' => $t->globex->id, 'email' => 'gus@globex.test']);
        DB::table('company_contact')->insert(['company_id' => $t->company->id, 'contact_id' => $foreign->id]);

        return [$foreign];
    }],
    'the To contact itself' => [fn ($t) => [$t->zoe]],
    'six contacts' => [function ($t) {
        $more = Contact::factory()->count(4)->create(['organization_id' => $t->acme->id]);
        $t->company->contacts()->attach($more->pluck('id'));

        return [$t->paul, $t->lea, ...$more->all()];
    }],
    'a deleted contact' => [function ($t) {
        $t->paul->delete();

        return [$t->paul];
    }],
    'a merged contact' => [function ($t) {
        $t->paul->forceFill(['merged_into_id' => $t->lea->id, 'merged_at' => now()])->save();

        return [$t->paul];
    }],
    'an address the app cannot mail' => [function ($t) {
        DB::table('contacts')->where('id', $t->paul->id)->update(['email' => 'a b@x.test']);

        return [$t->paul->fresh()];
    }],
    'the same contact twice' => [fn ($t) => [$t->paul, $t->paul]],
]);

it('accepts exactly five Cc contacts', function () {
    contactMailCcSetUp($this);
    $more = Contact::factory()->count(3)->create(['organization_id' => $this->acme->id]);
    $this->company->contacts()->attach($more->pluck('id'));

    $row = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, $this->company, [$this->paul, $this->lea, ...$more->all()]);

    expect(contactMailCcs($this, $row)->count())->toBe(5)
        ->and(contactMailSent())->toHaveCount(1);
});

it('drops a Cc that can no longer be mailed at delivery, sends to the others and tells the sender', function (string $reason, string $text, Closure $change, string $name = 'Paul Durand') {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    $change($this);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, $this->company->id));

    $sent = contactMailSent();
    $notifications = $this->mia->notifications()->get();
    $paulCc = contactMailCcs($this, $row)->where('contact_id', $this->paul->id)->sole();

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->all())->toBe(['lea@client.test'])
        ->and($paulCc->dropped_reason)->toBe($reason)
        ->and(contactMailCcs($this, $row)->where('contact_id', $this->lea->id)->sole()->dropped_reason)->toBeNull()
        ->and(Activity::forOrganization($this->acme->id)->orderBy('id')->pluck('contact_id')->all())->toBe([$this->zoe->id, $this->lea->id])
        ->and($notifications)->toHaveCount(1)
        ->and($notifications->first()->data['status'])->toBe('warning')
        ->and($notifications->first()->data['title'])->toBe('Your email to Zoé Martin was sent without some copies')
        ->and($notifications->first()->data['body'])->toBe("{$name}: {$text}")
        ->and($notifications->first()->data['actions'][0]['label'])->toBe('View contact')
        ->and($notifications->first()->data['actions'][0]['url'])->toBe(ContactResource::getUrl('view', ['record' => $this->zoe], tenant: $this->acme))
        ->and(json_encode($notifications->first()->data))->not->toContain('paul@')->not->toContain('lea@client.test');
})->with([
    'the address changed' => [OutboundEmail::REASON_RECIPIENT_CHANGED, "The contact's email address changed before the email left. Check it and send again.", fn ($t) => $t->paul->update(['email' => 'paul@new.test'])],
    'marked do not email' => [OutboundEmail::REASON_SUPPRESSED, 'The address is marked "Do not email" on a contact.', fn ($t) => $t->paul->update(['do_not_email' => true])],
    'merged' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.', fn ($t) => $t->paul->forceFill(['merged_into_id' => $t->lea->id, 'merged_at' => now()])->save()],
    'deleted' => [OutboundEmail::REASON_CONTACT_UNAVAILABLE, 'The contact was deleted or merged before the email left.', fn ($t) => $t->paul->delete()],
]);

it('drops a Cc whose contact row no longer exists and names them as a contact', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    contactMailCcs($this, $row)->where('contact_id', $this->paul->id)->update(['contact_id' => null]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailCcs($this, $row)->where('recipient_email', 'paul@client.test')->sole()->dropped_reason)->toBe(OutboundEmail::REASON_CONTACT_UNAVAILABLE)
        ->and($this->mia->notifications()->first()->data['body'])->toBe('A contact: The contact was deleted or merged before the email left.');
});

it('lists every dropped Cc in one notification', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    $this->paul->update(['email' => 'paul@new.test']);
    $this->lea->update(['do_not_email' => true]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    $sent = contactMailSent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getCc())->toBe([])
        ->and($this->mia->notifications()->count())->toBe(1)
        ->and($this->mia->notifications()->first()->data['body'])->toBe("Paul Durand: The contact's email address changed before the email left. Check it and send again. Lea Roux: The address is marked \"Do not email\" on a contact.")
        ->and(Activity::forOrganization($this->acme->id)->pluck('contact_id')->all())->toBe([$this->zoe->id]);
});

it('does not tell a sender who left the organization about a dropped Cc', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    $this->paul->update(['email' => 'paul@new.test']);
    $this->acme->members()->detach($this->mia->id);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and(contactMailCcs($this, $row)->whereNotNull('dropped_reason')->count())->toBe(0)
        ->and($this->mia->notifications()->count())->toBe(0);
});

it('keeps the whole mail cancelled when the To contact fails, leaving the Cc rows and writing no activity', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    $this->zoe->update(['email' => 'zoe@new.test']);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_RECIPIENT_CHANGED)
        ->and(contactMailSent())->toBe([])
        ->and(contactMailCcs($this, $row)->whereNotNull('dropped_reason')->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('does not re-send or re-drop on a second delivery of the same row', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    $this->paul->update(['email' => 'paul@new.test']);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));
    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toHaveCount(1)
        ->and($this->mia->notifications()->count())->toBe(1)
        ->and(Activity::forOrganization($this->acme->id)->count())->toBe(2);
});

it('skips a Cc row already dropped, never mails it and still tells the sender about it', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    contactMailCcs($this, $row)->where('contact_id', $this->paul->id)->update(['dropped_reason' => OutboundEmail::REASON_SUPPRESSED]);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(collect(contactMailSent()[0]->getCc())->map->getAddress()->all())->toBe(['lea@client.test'])
        ->and($this->mia->notifications()->count())->toBe(1)
        ->and($this->mia->notifications()->first()->data['body'])->toBe('Paul Durand: The address is marked "Do not email" on a contact.');
});

it('never mails a Cc row of another organization written under this ledger row', function () {
    contactMailCcSetUp($this);
    $row = contactMailQueuedRow($this);
    OutboundEmailCc::factory()->create(['organization_id' => $this->globex->id, 'outbound_email_id' => $row->id, 'contact_id' => null, 'recipient_email' => 'foreign@globex.test']);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(contactMailSent())->toHaveCount(1)
        ->and(contactMailSent()[0]->getCc())->toBe([]);
});

it('refuses two Cc rows with the same address on one mail', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);

    expect(fn () => DB::transaction(fn () => OutboundEmailCc::factory()->create(['organization_id' => $this->acme->id, 'outbound_email_id' => $row->id, 'contact_id' => null, 'recipient_email' => 'paul@client.test'])))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('deletes the Cc rows with their ledger row and keeps them when the contact is hard deleted', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);

    DB::table('contacts')->where('id', $this->paul->id)->delete();

    $cc = OutboundEmailCc::withoutGlobalScopes()->where('recipient_email', 'paul@client.test')->sole();

    expect($cc->contact_id)->toBeNull();

    $row->delete();

    expect(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0);
});

it('tells the sender once about a Cc dropped by an attempt that failed, when a later attempt sends', function () {
    contactMailCcSetUp($this);
    $row = contactMailCcRow($this);
    $this->paul->update(['do_not_email' => true]);
    $attempts = 0;
    Event::listen(MessageSending::class, function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new RuntimeException('smtp down');
        }
    });

    $first = new ContactMail($row->id, $this->acme->id, 'Hi', 'Body');
    $second = new ContactMail($row->id, $this->acme->id, 'Hi', 'Body');

    app(TenantContext::class)->run($this->acme->id, function () use ($first, $row) {
        expect(fn () => $first->send(Mail::mailer()))->toThrow(RuntimeException::class);
        expect($row->fresh()->status)->toBe(OutboundEmailStatus::Queued)
            ->and(OutboundEmailCc::where('contact_id', $this->paul->id)->sole()->dropped_reason)->toBe(OutboundEmail::REASON_SUPPRESSED)
            ->and($this->mia->notifications()->count())->toBe(0);
    });

    app(TenantContext::class)->run($this->acme->id, fn () => $second->send(Mail::mailer()));

    $notifications = $this->mia->notifications()->get();

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(collect(contactMailSent()[0]->getCc())->map->getAddress()->all())->toBe(['lea@client.test'])
        ->and($notifications)->toHaveCount(1)
        ->and($notifications->first()->data['status'])->toBe('warning')
        ->and($notifications->first()->data['title'])->toBe('Your email to Zoé Martin was sent without some copies')
        ->and($notifications->first()->data['body'])->toBe('Paul Durand: The address is marked "Do not email" on a contact.');
});

function contactMailCcReachSetUp(object $t): void
{
    contactMailCcSetUp($t);
    $t->hooli = Company::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Hooli']);
    $t->hank = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Hank Hill', 'email' => 'hank@hooli.test']);
    $t->hooli->contacts()->attach([$t->zoe->id, $t->hank->id]);
    $t->omar = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Omar Outside', 'email' => 'omar@client.test']);
    $t->umbrella = Company::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Umbrella']);
    $t->uma = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Uma Old', 'email' => 'uma@umbrella.test']);
    $t->umbrella->contacts()->attach([$t->zoe->id, $t->uma->id]);
    $t->umbrella->delete();
    $t->deal = Deal::factory()->create(['organization_id' => $t->acme->id, 'contact_id' => $t->zoe->id, 'company_id' => $t->company->id]);
}

it('refuses a Cc not reachable from the contact or deal context before writing anything (FEAT-196)', function (Closure $context) {
    contactMailCcReachSetUp($this);
    Mail::fake();

    [$deal, $cc] = $context($this);

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', $deal, null, [$cc]))
        ->toThrow(InvalidArgumentException::class, 'Invalid cc.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'no deal, a contact without a company' => [fn ($t) => [null, $t->omar]],
    'no deal, a contact of a deleted company' => [fn ($t) => [null, $t->uma]],
    'no deal, a contact of a company the To contact is not linked to' => [function ($t) {
        $t->hooli->contacts()->detach($t->zoe);

        return [null, $t->hank];
    }],
    'a deal, a contact of another company than the deal company' => [fn ($t) => [$t->deal, $t->hank]],
    'a deal without a company' => [function ($t) {
        $t->deal->update(['company_id' => null]);

        return [$t->deal->fresh(), $t->paul];
    }],
    'a deal whose company is deleted' => [function ($t) {
        $t->company->delete();

        return [$t->deal->fresh(), $t->paul];
    }],
    'no deal, the shared company is deleted' => [function ($t) {
        $t->hooli->delete();

        return [null, $t->hank];
    }],
]);

it('accepts a Cc sharing a company with the contact, and a Cc of the deal company (FEAT-196)', function () {
    contactMailCcReachSetUp($this);

    $first = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', null, null, [$this->hank]);
    $second = app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', 'Body', $this->deal, null, [$this->paul]);

    expect(contactMailCcs($this, $first)->pluck('recipient_email')->all())->toBe(['hank@hooli.test'])
        ->and(contactMailCcs($this, $second)->pluck('recipient_email')->all())->toBe(['paul@client.test']);
});
