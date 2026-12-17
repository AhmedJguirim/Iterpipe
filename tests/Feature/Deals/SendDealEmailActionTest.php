<?php

use App\Enums\ActivityType;
use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-189: the Send email action of View deal.
 */
function dealActionSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function dealActionNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(dealActionSentMessages())->toBe([]);
}

function dealActionNothingCounted(object $t): void
{
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id))->toBe(0);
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
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'company_id' => null,
        'title' => 'Website redesign',
    ]);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->page = fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]);

    ($this->as)($this->mia);
});

it('lets a member send an email from the deal page and logs it on the deal and the contact', function () {
    $page = ($this->page)()
        ->assertActionVisible('sendEmail')
        ->assertActionEnabled('sendEmail')
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['subject' => '', 'message' => '<p>Hello Zoé Martin,</p><p></p><p>Kind regards,<br>Mia Member</p>', 'contact_id' => $this->zoe->id]);

    $action = $page->instance()->getMountedAction();

    expect($action->getModalHeading())->toBe('Email Zoé Martin')
        ->and($action->getModalDescription())->toBe('To zoe@client.test. Replies go to your email address. The email is logged on each contact and on this deal.');

    $page->setActionData(['subject' => 'Proposal', 'message' => '<p>Hi Zoé,</p><p>The quote is attached to the deal.</p><p>Mia</p>', 'contact_id' => $this->zoe->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    $row = OutboundEmail::sole();
    $sent = dealActionSentMessages();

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
        ->and($sent[0]->getSubject())->toBe('Proposal');

    $activity = Activity::sole();

    expect($activity->type)->toBe(ActivityType::Email)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->deal_id)->toBe($this->deal->id)
        ->and($activity->company_id)->toBeNull()
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->subject)->toBe('Proposal')
        ->and($activity->notes)->toBe("Hi Zoé,\n\nThe quote is attached to the deal.\n\nMia");

    Livewire::test(DealActivityFeed::class, ['record' => $this->deal])->assertSee('Proposal');
    Livewire::test(ContactActivityFeed::class, ['record' => $this->zoe])->assertSee('Proposal');
});

it('can email a won deal', function () {
    DealStageMover::move($this->deal, DefaultPipeline::stageOfType($this->acme->id, DealStatus::Won));

    ($this->page)()
        ->assertActionVisible('sendEmail')
        ->assertActionEnabled('sendEmail')
        ->callAction('sendEmail', ['subject' => 'Thanks', 'message' => 'Body', 'contact_id' => $this->zoe->id])
        ->assertHasNoActionErrors();

    expect(Activity::sole()->deal_id)->toBe($this->deal->id)
        ->and(OutboundEmail::sole()->status)->toBe(OutboundEmailStatus::Sent);
});

it('disables the button with a tooltip when the contact of the deal cannot be mailed', function (Closure $change, string $tooltip) {
    $change($this);
    ($this->as)($this->olga);

    ($this->page)()
        ->assertActionVisible('sendEmail')
        ->assertActionDisabled('sendEmail')
        ->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === $tooltip);

    dealActionNothingWritten();
})->with([
    'no contact' => [fn ($t) => $t->deal->update(['contact_id' => null]), 'Link a contact to this deal first.'],
    'deleted contact' => [fn ($t) => $t->zoe->delete(), "This deal's contact is deleted. Restore it or link another contact first."],
    'no address' => [fn ($t) => $t->zoe->update(['email' => null]), "Add an email address to this deal's contact first."],
    'unsendable address' => [fn ($t) => $t->zoe->update(['email' => '"a b"@example.com']), "Correct the email address of this deal's contact first."],
    'merged contact' => [fn ($t) => $t->zoe->forceFill(['merged_into_id' => $t->paul->id, 'merged_at' => now()])->save(), "This deal's contact was merged. Link the contact it was merged into first."],
]);

it('has no tooltip when the contact can be mailed', function () {
    ($this->page)()->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === null);
});

it('refuses on submit, writing nothing, queuing nothing and counting nothing', function (Closure $change, string $title, string $body) {
    $page = ($this->page)()->mountAction('sendEmail');
    $change($this);

    $page->setActionData(['subject' => 'Hello', 'message' => 'Body', 'contact_id' => $this->zoe->id])->callMountedAction();

    $page->assertNotified(Notification::make()->danger()->title($title)->body($body));
    dealActionNothingWritten();
    dealActionNothingCounted($this);
})->with([
    'do not email' => [fn ($t) => $t->zoe->update(['do_not_email' => true]), 'Email not sent', 'zoe@client.test is marked "Do not email" on the contact Zoé Martin.'],
    'contact swapped' => [fn ($t) => $t->deal->update(['contact_id' => $t->paul->id]), 'Email not sent', "This deal's contact changed while you were writing. Check the recipient and send again."],
]);

it('refuses at the hourly cap and counts nothing new', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, 3600, 20);

    $page = ($this->page)()->callAction('sendEmail', ['subject' => 'Hello', 'message' => 'Body', 'contact_id' => $this->zoe->id]);

    $page->assertNotified(Notification::make()->danger()->title('Too many emails')->body('You have sent 20 emails to contacts in the last hour. Try again later.'));
    dealActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(20)
        ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
});

it('refuses in the method itself when the deal or the form cannot be trusted', function (Closure $change, mixed $shown, string $body) {
    $change($this);
    $data = ['subject' => 'Hello', 'message' => 'Body'] + ($shown === 'missing' ? [] : ['contact_id' => $shown === 'zoe' ? $this->zoe->id : $shown]);

    SendContactEmailAction::sendForDeal($this->deal->fresh(), $data);

    $notification = collect(sentFilamentNotificationData())->last();
    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['body'])->toBe($body);
    dealActionNothingWritten();
    dealActionNothingCounted($this);
})->with([
    'no contact' => [fn ($t) => $t->deal->update(['contact_id' => null]), 'zoe', 'This deal has no contact. Link one before emailing.'],
    'deleted contact' => [fn ($t) => $t->zoe->delete(), 'zoe', "This deal's contact is deleted. Restore it or link another contact before emailing."],
    'text id' => [fn () => null, 'abc', "This deal's contact changed while you were writing. Check the recipient and send again."],
    'missing id' => [fn () => null, 'missing', "This deal's contact changed while you were writing. Check the recipient and send again."],
    'array id' => [fn () => null, ['x'], "This deal's contact changed while you were writing. Check the recipient and send again."],
]);

it('refuses a contact id that only starts like the real one', function () {
    SendContactEmailAction::sendForDeal($this->deal->fresh(), ['subject' => 'Hello', 'message' => 'Body', 'contact_id' => $this->zoe->id.'abc']);

    $notification = collect(sentFilamentNotificationData())->last();
    expect($notification['body'])->toBe("This deal's contact changed while you were writing. Check the recipient and send again.");
    dealActionNothingWritten();
});

it('reads the contact of the deal again instead of trusting a loaded relation', function () {
    $deal = $this->deal->fresh();
    $deal->load('contact');
    $this->zoe->delete();

    SendContactEmailAction::sendForDeal($deal, ['subject' => 'Hello', 'message' => 'Body', 'contact_id' => $this->zoe->id]);

    $notification = collect(sentFilamentNotificationData())->last();
    expect($notification['body'])->toBe("This deal's contact is deleted. Restore it or link another contact before emailing.");
    dealActionNothingWritten();
});

it('shows the action per role', function () {
    ($this->as)($this->olga);
    ($this->page)()->assertActionVisible('sendEmail');

    ($this->as)($this->mia);
    ($this->page)()->assertActionVisible('sendEmail');

    ($this->as)($this->vic);
    ($this->page)()->assertActionHidden('sendEmail');
});

it('delivers after the deal was deleted, with the activity on the contact only', function () {
    Mail::fake();

    SendContactEmailAction::sendForDeal($this->deal->fresh(), ['subject' => 'Hello', 'message' => 'Body', 'contact_id' => $this->zoe->id]);

    $row = OutboundEmail::sole();
    Mail::assertQueued(ContactMail::class, fn (ContactMail $mail): bool => $mail->dealId === $this->deal->id);

    $this->deal->delete();

    Mail::clearResolvedInstance('mail.manager');
    app()->forgetInstance('mail.manager');
    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hello', 'Body', $this->deal->id));

    $activity = Activity::sole();

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(dealActionSentMessages())->toHaveCount(1)
        ->and(collect(dealActionSentMessages()[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->deal_id)->toBeNull();
});

it('shares the caps with the contact page', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, 3600, 19);

    $page = ($this->page)();
    $page->callAction('sendEmail', ['subject' => 'One', 'message' => 'Body', 'contact_id' => $this->zoe->id])->assertHasNoActionErrors();
    $page->callAction('sendEmail', ['subject' => 'Two', 'message' => 'Body', 'contact_id' => $this->zoe->id]);

    $page->assertNotified(Notification::make()->danger()->title('Too many emails')->body('You have sent 20 emails to contacts in the last hour. Try again later.'));
    expect(OutboundEmail::count())->toBe(1)
        ->and(dealActionSentMessages())->toHaveCount(1);
});

it('refuses a form that is not valid and writes nothing', function (array $data, string $field) {
    ($this->page)()
        ->callAction('sendEmail', $data + ['contact_id' => $this->zoe->id])
        ->assertHasActionErrors([$field]);

    dealActionNothingWritten();
    dealActionNothingCounted($this);
})->with([
    'empty subject' => [['subject' => '', 'message' => 'Body'], 'subject'],
    'newline in subject' => [['subject' => "Hi\r\nBcc: x@y.test", 'message' => 'Body'], 'subject'],
    'long message' => [['subject' => 'Hi', 'message' => str_repeat('a', 10001)], 'message'],
]);
