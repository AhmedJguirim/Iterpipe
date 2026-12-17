<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-194: the Send email action of Edit company.
 */
function companyActionSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function companyActionNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(companyActionSentMessages())->toBe([]);
}

function companyActionNothingCounted(object $t): void
{
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$t->mia->id))->toBe(0);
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

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'Zoe@Client.test ']);
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->nina = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Nina Noemail', 'email' => null]);
    $this->omar = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Omar Outside', 'email' => 'omar@client.test']);
    $this->company->contacts()->attach([$this->zoe->id, $this->paul->id, $this->nina->id]);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->page = fn (?Company $company = null) => Livewire::test(EditCompany::class, ['record' => ($company ?? $this->company)->getRouteKey()]);

    ($this->as)($this->mia);
});

it('lets a member send an email from the company page and logs it on the contact and the company', function () {
    $page = ($this->page)()
        ->assertActionVisible('sendEmail')
        ->assertActionEnabled('sendEmail')
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['contact_id' => null, 'subject' => '', 'message' => '<p>Hello,</p><p></p><p>Kind regards,<br>Mia Member</p>'])
        ->assertSchemaComponentExists('contact_id', checkComponentUsing: fn (Select $select): bool => $select->getOptions() === [
            $this->paul->id => 'Paul Durand — paul@client.test',
            $this->zoe->id => 'Zoé Martin — zoe@client.test',
        ]);

    $action = $page->instance()->getMountedAction();

    expect($action->getModalHeading())->toBe('Email a contact of Initech')
        ->and($action->getModalDescription())->toBe('Replies go to your email address. The email is logged on each contact and on this company.');

    $page->setActionData(['contact_id' => $this->zoe->id, 'subject' => 'Proposal', 'message' => '<p>Hi Zoé,</p><p>Here is the plan.</p><p>Mia</p>'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    $row = OutboundEmail::sole();
    $sent = companyActionSentMessages();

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
        ->and($activity->company_id)->toBe($this->company->id)
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->subject)->toBe('Proposal')
        ->and($activity->notes)->toBe("Hi Zoé,\n\nHere is the plan.\n\nMia");

    $feed = Livewire::test(CompanyActivityFeed::class, ['record' => $this->company])->assertSee('Proposal');
    expect(substr_count($feed->html(), 'Proposal'))->toBe(1);
    Livewire::test(ContactActivityFeed::class, ['record' => $this->zoe])->assertSee('Proposal');

    $this->company->contacts()->detach($this->zoe);

    Livewire::test(CompanyActivityFeed::class, ['record' => $this->company])->assertSee('Proposal');
});

it('sends the same formatted body to To and Cc and logs the same text on each contact', function () {
    ($this->page)()
        ->callAction('sendEmail', [
            'contact_id' => $this->zoe->id,
            'cc_contact_ids' => [$this->paul->id],
            'subject' => 'Proposal',
            'message' => '<p>Hi <strong>all</strong>,</p><ul><li><p>Call me</p></li></ul>',
        ])
        ->assertHasNoActionErrors();

    $sent = companyActionSentMessages();
    $text = "Hi all,\n\n- Call me";

    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getCc())->map->getAddress()->all())->toBe(['paul@client.test'])
        ->and($sent[0]->getHtmlBody())->toContain('<p>Hi <strong>all</strong>,</p><ul><li><p>Call me</p></li></ul>')
        ->and($sent[0]->getTextBody())->toBe($text)
        ->and(Activity::query()->pluck('notes')->all())->toBe([$text, $text]);
});

it('preselects the only mailable contact', function () {
    $this->company->contacts()->detach($this->paul);

    ($this->page)()
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['contact_id' => $this->zoe->id]);
});

it('leaves out of the options the contacts that cannot be mailed', function () {
    $dora = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Dora Deleted', 'email' => 'dora@client.test']);
    $max = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Max Merged', 'email' => 'max@client.test']);
    $quinn = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Quinn Quoted', 'email' => 'quinn@client.test']);
    $this->company->contacts()->attach([$dora->id, $max->id, $quinn->id]);
    $dora->delete();
    $max->forceFill(['merged_into_id' => $this->paul->id, 'merged_at' => now()])->save();
    $quinn->update(['email' => '"a b"@example.com']);

    ($this->page)()
        ->mountAction('sendEmail')
        ->assertSchemaComponentExists('contact_id', checkComponentUsing: fn (Select $select): bool => array_keys($select->getOptions()) === [$this->paul->id, $this->zoe->id]);
});

it('disables the button with a tooltip when no contact can be mailed', function (Closure $change) {
    $change($this);
    ($this->as)($this->olga);

    ($this->page)()
        ->assertActionVisible('sendEmail')
        ->assertActionDisabled('sendEmail')
        ->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === 'Link a contact with an email address to this company first.');

    companyActionNothingWritten();
})->with([
    'only a contact without address' => [fn ($t) => $t->company->contacts()->detach([$t->zoe->id, $t->paul->id])],
    'no contact at all' => [fn ($t) => $t->company->contacts()->detach()],
]);

it('has no tooltip when a contact can be mailed', function () {
    ($this->page)()->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === null);
});

it('hides the action on a deleted company', function () {
    $this->company->delete();
    ($this->as)($this->olga);

    ($this->page)()->assertActionHidden('sendEmail');
});

it('refuses on submit, writing nothing, queuing nothing and counting nothing', function (Closure $change, ?string $picked, ?string $field, ?string $title, ?string $body) {
    $page = ($this->page)()->mountAction('sendEmail');
    $change($this);

    $page->setActionData(['contact_id' => $picked === null ? null : $this->zoe->id, 'subject' => 'Hello', 'message' => 'Body'])->callMountedAction();

    if ($field !== null) {
        $page->assertHasActionErrors(['contact_id']);
        expect($page->errors()->get('mountedActions.0.data.contact_id') ?: $page->errors()->get('mountedActions.0.data.contact_id'))->not->toBeNull();
        $page->assertNotNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));
    }

    if ($title !== null) {
        $page->assertNotified(Notification::make()->danger()->title($title)->body($body));
    }

    companyActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
})->with([
    'nothing picked' => [fn () => null, null, 'contact_id', null, null],
    'unlinked' => [fn ($t) => $t->company->contacts()->detach($t->zoe), 'zoe', 'contact_id', null, null],
    'soft-deleted' => [fn ($t) => $t->zoe->delete(), 'zoe', 'contact_id', null, null],
    'do not email' => [fn ($t) => $t->zoe->update(['do_not_email' => true]), 'zoe', null, 'Email not sent', 'zoe@client.test is marked "Do not email" on the contact Zoé Martin.'],
]);

it('shows the exact form error for a contact that can no longer be emailed', function () {
    $page = ($this->page)()->mountAction('sendEmail');
    $this->company->contacts()->detach($this->zoe);

    $page->setActionData(['contact_id' => $this->zoe->id, 'subject' => 'Hello', 'message' => 'Body'])->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->toBe(['This contact can no longer be emailed from this company. Pick another one.']);
    companyActionNothingWritten();
});

it('shows the exact form error when no contact is picked', function () {
    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(['contact_id' => null, 'subject' => 'Hello', 'message' => 'Body'])
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->toBe(['Pick a contact to email.']);
    companyActionNothingWritten();
});

it('refuses at the hourly cap and counts nothing new', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, 3600, 20);

    $page = ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'subject' => 'Hello', 'message' => 'Body']);

    $page->assertNotified(Notification::make()->danger()->title('Too many emails')->body('You have sent 20 emails to contacts in the last hour. Try again later.'));
    companyActionNothingWritten();
    expect((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(20)
        ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
});

it('refuses in the method itself when the company or the form cannot be trusted', function (Closure $change, Closure $id, string $body) {
    $change($this);
    $data = ['subject' => 'Hello', 'message' => 'Body'] + ($id($this) === 'missing' ? [] : ['contact_id' => $id($this)]);

    SendContactEmailAction::sendForCompany(Company::withTrashed()->findOrFail($this->company->id), $data);

    $notification = collect(sentFilamentNotificationData())->last();
    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['body'])->toBe($body);
    companyActionNothingWritten();
    companyActionNothingCounted($this);
})->with([
    'deleted company' => [fn ($t) => $t->company->delete(), fn ($t) => $t->zoe->id, 'This company is deleted or merged. Email from a live company.'],
    'merged company' => [fn ($t) => $t->company->forceFill(['merged_into_id' => Company::factory()->create(['organization_id' => $t->acme->id])->id, 'merged_at' => now()])->save(), fn ($t) => $t->zoe->id, 'This company is deleted or merged. Email from a live company.'],
    'text id' => [fn () => null, fn () => 'abc', 'Pick a contact to email.'],
    'missing id' => [fn () => null, fn () => 'missing', 'Pick a contact to email.'],
    'array id' => [fn () => null, fn () => ['x'], 'Pick a contact to email.'],
    'contact of the organization not linked' => [fn () => null, fn ($t) => $t->omar->id, 'This contact is no longer linked to this company. Pick another one.'],
    'soft-deleted contact' => [fn ($t) => $t->zoe->delete(), fn ($t) => $t->zoe->id, 'This contact is no longer linked to this company. Pick another one.'],
]);

it('shows the action per role', function () {
    ($this->as)($this->olga);
    ($this->page)()->assertActionVisible('sendEmail');

    ($this->as)($this->mia);
    ($this->page)()->assertActionVisible('sendEmail');

    ($this->as)($this->vic);
    $this->get(CompanyResource::getUrl('edit', ['record' => $this->company->id], tenant: $this->acme))->assertForbidden();
});

it('delivers after the company was deleted, with the activity on the contact only', function () {
    Mail::fake();

    SendContactEmailAction::sendForCompany($this->company->fresh(), ['contact_id' => $this->zoe->id, 'subject' => 'Hello', 'message' => 'Body']);

    $row = OutboundEmail::sole();
    Mail::assertQueued(ContactMail::class, fn (ContactMail $mail): bool => $mail->companyId === $this->company->id && $mail->dealId === null);

    $this->company->delete();

    Mail::clearResolvedInstance('mail.manager');
    app()->forgetInstance('mail.manager');
    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hello', 'Body', null, $this->company->id));

    $activity = Activity::sole();

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(companyActionSentMessages())->toHaveCount(1)
        ->and(collect(companyActionSentMessages()[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->company_id)->toBeNull();
});

it('shares the caps with the contact page', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, 3600, 19);

    $page = ($this->page)();
    $page->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'subject' => 'One', 'message' => 'Body'])->assertHasNoActionErrors();
    $page->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'subject' => 'Two', 'message' => 'Body']);

    $page->assertNotified(Notification::make()->danger()->title('Too many emails')->body('You have sent 20 emails to contacts in the last hour. Try again later.'));
    expect(OutboundEmail::count())->toBe(1)
        ->and(companyActionSentMessages())->toHaveCount(1);
});

it('caps the options query at 200 contacts', function () {
    $contacts = Contact::factory()->count(201)->sequence(fn ($sequence) => ['email' => "bulk{$sequence->index}@client.test"])->create(['organization_id' => $this->acme->id]);
    $this->company->contacts()->attach($contacts->pluck('id')->all());

    ($this->page)()
        ->mountAction('sendEmail')
        ->assertSchemaComponentExists('contact_id', checkComponentUsing: fn (Select $select): bool => count($select->getOptions()) === 200);
});

it('refuses a form that is not valid and writes nothing', function (array $data, string $field) {
    ($this->page)()
        ->callAction('sendEmail', $data + ['contact_id' => $this->zoe->id])
        ->assertHasActionErrors([$field]);

    companyActionNothingWritten();
    companyActionNothingCounted($this);
})->with([
    'empty subject' => [['subject' => '', 'message' => 'Body'], 'subject'],
    'newline in subject' => [['subject' => "Hi\r\nBcc: x@y.test", 'message' => 'Body'], 'subject'],
    'long message' => [['subject' => 'Hi', 'message' => str_repeat('a', 10001)], 'message'],
]);
