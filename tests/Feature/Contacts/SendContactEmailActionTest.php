<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-176: the Send email action of View contact.
 */
function contactActionSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function contactActionNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(contactActionSentMessages())->toBe([]);
}

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower(explode(' ', $name)[0]).'@example.com']);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga Owner');
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia Member');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic Viewer');

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'Zoe@Client.test ']);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    ($this->as)($this->mia);
});

it('lets a member send an email from the contact page', function () {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->assertActionVisible('sendEmail')
        ->assertActionEnabled('sendEmail')
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['subject' => '', 'message' => '<p>Hello Zoé Martin,</p><p></p><p>Kind regards,<br>Mia Member</p>'])
        ->setActionData(['subject' => 'Next steps', 'message' => '<p>Hi Zoé,</p><p>Here is the plan.<br>Call me.</p><p>Mia</p>'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    $row = OutboundEmail::sole();
    $sent = contactActionSentMessages();

    expect($row->kind)->toBe(OutboundEmailKind::Contact)
        ->and($row->contact_id)->toBe($this->zoe->id)
        ->and($row->sender_id)->toBe($this->mia->id)
        ->and($row->recipient_email)->toBe('zoe@client.test')
        ->and($row->status)->toBe(OutboundEmailStatus::Sent)
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($sent[0]->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test')
        ->and($sent[0]->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($sent[0]->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and($sent[0]->getReplyTo()[0]->getName())->toBe('Mia Member')
        ->and($sent[0]->getSubject())->toBe('Next steps')
        ->and($sent[0]->getHtmlBody())->toContain('Here is the plan.<br')
        ->and($sent[0]->getHtmlBody())->toContain('Call me.');

    $activity = Activity::sole();

    expect($activity->type)->toBe(ActivityType::Email)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->subject)->toBe('Next steps')
        ->and($activity->notes)->toBe("Hi Zoé,\n\nHere is the plan.\nCall me.\n\nMia")
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->company_id)->toBeNull();
});

it('shows the contact name and address in the modal', function () {
    $action = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->instance()
        ->getMountedAction();

    expect($action->getModalHeading())->toBe('Email Zoé Martin')
        ->and($action->getModalDescription())->toBe('To zoe@client.test. Replies go to your email address. The email is logged on each contact.')
        ->and($action->getModalSubmitActionLabel())->toBe('Send');
});

it('refuses on submit, writing nothing and queuing nothing', function (Closure $change, string $title, string $body) {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');
    $change($this);

    $page->setActionData(['subject' => 'Hello', 'message' => 'Body'])->callMountedAction();

    $page->assertNotified(Notification::make()->danger()->title($title)->body($body));
    contactActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0);
})->with([
    'do not email' => [fn ($t) => $t->zoe->update(['do_not_email' => true]), 'Email not sent', 'zoe@client.test is marked "Do not email" on the contact Zoé Martin.'],
    'hourly cap' => [fn ($t) => RateLimiter::increment('contact-mails:user-hour:'.$t->mia->id, 3600, 20), 'Too many emails', 'You have sent 20 emails to contacts in the last hour. Try again later.'],
]);

it('refuses a contact that changed under the open modal, through the page check and through Filament', function (Closure $change, string $body) {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');
    $change($this);

    $page->setActionData(['subject' => 'Hello', 'message' => 'Body'])->callMountedAction();

    contactActionNothingWritten();

    SendContactEmailAction::send(Contact::withTrashed()->findOrFail($this->zoe->id), ['subject' => 'Hello', 'message' => 'Body']);

    $page->assertNotified(Notification::make()->danger()->title('Email not sent')->body($body));
    contactActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0);
})->with([
    'cleared address' => [fn ($t) => $t->zoe->update(['email' => null]), 'This contact has no email address. Add one before emailing them.'],
    'soft-deleted' => [fn ($t) => $t->zoe->delete(), 'This contact is deleted. Restore it before emailing them.'],
    'merged' => [function ($t) {
        $survivor = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Zoé M.']);
        $t->zoe->forceFill(['merged_into_id' => $survivor->id, 'merged_at' => now()])->save();
    }, 'This contact was merged. Email the contact it was merged into.'],
]);

it('shows a name with markup as text in the refusal', function () {
    $this->zoe->update(['do_not_email' => true, 'name' => '<b>Zoé</b> & Co']);
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);

    $page->callAction('sendEmail', ['subject' => 'Hello', 'message' => 'Body']);

    $page->assertNotified(Notification::make()->danger()->title('Email not sent')->body('zoe@client.test is marked "Do not email" on the contact &lt;b&gt;Zoé&lt;/b&gt; &amp; Co.'));
    contactActionNothingWritten();
});

it('refuses a form that is not valid and writes nothing', function (array $data, string $field, string $rule) {
    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', $data)
        ->assertHasActionErrors([$field => $rule]);

    contactActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
})->with([
    'empty subject' => [['subject' => '', 'message' => 'Body'], 'subject', 'required'],
    'newline in subject' => [['subject' => "Line one\r\nBcc: x@y.test", 'message' => 'Body'], 'subject', 'not_regex'],
    'long subject' => [['subject' => str_repeat('a', 201), 'message' => 'Body'], 'subject', 'max'],
    'blank subject' => [['subject' => '   ', 'message' => 'Body'], 'subject', 'required'],
]);

it('shows the message problem in the modal and writes nothing', function (mixed $message, string $error) {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Hello', 'message' => $message]);

    expect($page->errors()->get('mountedActions.0.data.message'))->toBe([$error]);

    $page->assertActionMounted('sendEmail');
    contactActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
})->with([
    'empty message' => ['', 'Write a message before sending.'],
    'blank paragraphs typed' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => ' ']]], ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '']]]]], 'Write a message before sending.'],
    'long message' => ['<p>'.str_repeat('a', 10001).'</p>', 'The message must not be longer than 10,000 characters.'],
]);

it('refuses a body that skipped the form, before any counter, and the service throws', function () {
    SendContactEmailAction::send($this->zoe, ['subject' => 'Hi', 'message' => '<p> </p>']);

    Notification::assertNotified(Notification::make()->danger()->title('Email not sent')->body('Write a message before sending.'));
    contactActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0)
        ->and(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', '<p></p>'))->toThrow(InvalidArgumentException::class, 'Invalid message.');
    contactActionNothingWritten();
});

it('sends the formatting as HTML with a text part and the same text in the notes', function () {
    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', [
            'subject' => 'Next steps',
            'message' => '<p>Hi <strong>Zoé</strong>,</p><ul><li><p>Call me</p></li></ul><p>See <a href="https://acme.test/offer">our offer</a></p>',
        ])
        ->assertHasNoActionErrors();

    $mail = contactActionSentMessages()[0];
    $text = "Hi Zoé,\n\n- Call me\n\nSee our offer (https://acme.test/offer)";

    expect($mail->getHtmlBody())->toContain('<strong>Zoé</strong>')
        ->and($mail->getHtmlBody())->toContain('<ul><li><p>Call me</p></li></ul>')
        ->and($mail->getHtmlBody())->toContain('<a href="https://acme.test/offer" rel="noopener noreferrer">our offer</a>')
        ->and($mail->getHtmlBody())->not->toContain(config('app.name'))
        ->and($mail->getTextBody())->toBe($text)
        ->and(Activity::sole()->notes)->toBe($text);
});

it('escapes the names in the prefill', function () {
    $this->zoe->update(['name' => 'Zoé <b>&</b> Co']);
    $this->mia->update(['name' => 'Mia <i>M</i>']);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['message' => '<p>Hello Zoé &lt;b&gt;&amp;&lt;/b&gt; Co,</p><p></p><p>Kind regards,<br>Mia &lt;i&gt;M&lt;/i&gt;</p>']);
});

it('says the subject must be one line', function () {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => "A\nB", 'message' => 'Body']);

    expect($page->errors()->get('mountedActions.0.data.subject'))->toContain('The subject must be one line.');
});

it('accepts a subject and a message at the maximum length', function () {
    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => str_repeat('s', ContactEmails::MAX_SUBJECT_LENGTH), 'message' => '<p>'.str_repeat('m', ContactEmails::MAX_MESSAGE_LENGTH).'</p>'])
        ->assertHasNoActionErrors();

    expect(OutboundEmail::sole()->status)->toBe(OutboundEmailStatus::Sent);
});

it('counts the send against the caps and gives them back when queuing throws', function () {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);

    $page->callAction('sendEmail', ['subject' => 'One', 'message' => 'Body']);

    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(1)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(1)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(1);

    OutboundEmail::creating(fn () => throw new RuntimeException('boom'));

    expect(fn () => $page->callAction('sendEmail', ['subject' => 'Two', 'message' => 'Body']))->toThrow(RuntimeException::class);

    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(1)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(1)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(1)
        ->and(OutboundEmail::count())->toBe(1);
});

it('shows the action per role and state', function () {
    $page = fn (Contact $contact) => Livewire::test(ViewContact::class, ['record' => $contact->getRouteKey()]);

    ($this->as)($this->olga);
    $page($this->zoe)->assertActionVisible('sendEmail')->assertActionEnabled('sendEmail');

    ($this->as)($this->mia);
    $page($this->zoe)->assertActionVisible('sendEmail');

    ($this->as)($this->vic);
    $page($this->zoe)->assertActionHidden('sendEmail');

    ($this->as)($this->olga);
    $survivor = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $merged = Contact::factory()->mergedInto($survivor)->create(['organization_id' => $this->acme->id]);
    $page($merged)->assertActionHidden('sendEmail');

    $this->zoe->delete();
    $page($this->zoe)->assertActionHidden('sendEmail');
});

it('shows the action disabled with a tooltip for a contact without an email', function () {
    $nora = Contact::factory()->withoutEmail()->create(['organization_id' => $this->acme->id]);

    Livewire::test(ViewContact::class, ['record' => $nora->getRouteKey()])
        ->assertActionVisible('sendEmail')
        ->assertActionDisabled('sendEmail')
        ->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === 'Add an email address to this contact first.');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a stored address the app cannot mail, offers no button and counts nothing', function () {
    $this->zoe->update(['email' => '"a b"@example.com']);
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->assertActionVisible('sendEmail')
        ->assertActionDisabled('sendEmail')
        ->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === "Correct this contact's email address first.");

    SendContactEmailAction::send(Contact::withTrashed()->findOrFail($this->zoe->id), ['subject' => 'Hello', 'message' => 'Body']);

    $page->assertNotified(Notification::make()->danger()->title('Email not sent')->body("This contact's email address cannot receive mail from the app. Correct it on the contact first."));
    contactActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(0);
});

it('refuses an unsendable address before the do not email check', function () {
    $this->zoe->update(['email' => '"a b"@example.com', 'do_not_email' => true]);
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);

    SendContactEmailAction::send(Contact::withTrashed()->findOrFail($this->zoe->id), ['subject' => 'Hello', 'message' => 'Body']);

    $page->assertNotified(Notification::make()->danger()->title('Email not sent')->body("This contact's email address cannot receive mail from the app. Correct it on the contact first."));
    contactActionNothingWritten();
});

it('says which addresses the app can mail', function (?string $email, bool $sendable) {
    expect(ContactEmails::isSendableAddress($email))->toBe($sendable);
})->with([
    'plain' => ['zoe@client.test', true],
    'padded and mixed case' => [' Zoe@Client.test ', true],
    'quoted local part with a space' => ['"a b"@example.com', false],
    'two addresses' => ['a@b.test,c@d.test', false],
    'angle brackets' => ['Zoe <zoe@client.test>', false],
    'semicolon' => ['a@b.test;c@d.test', false],
    '254 characters' => [str_repeat('a', 242).'@example.com', true],
    '255 characters' => [str_repeat('a', 243).'@example.com', false],
    'no domain' => ['zoe', false],
    'empty' => ['', false],
    'null' => [null, false],
]);
