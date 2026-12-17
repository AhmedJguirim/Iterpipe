<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailStatus;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-195: the Cc field of the Send email action of Edit company.
 */
function ccActionSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function ccActionNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(ccActionSent())->toBe([]);
}

function ccActionCounters(object $t): array
{
    return [
        (int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id),
        (int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id),
        (int) RateLimiter::attempts('contact-mails:user-hour:'.$t->mia->id),
    ];
}

function ccActionLastNotification(): array
{
    return collect(sentFilamentNotificationData())->last();
}

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Globex']);

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower(explode(' ', $name)[0]).'@example.com']);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga Owner');
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia Member');

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->lea = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Lea Roux', 'email' => 'lea@client.test']);
    $this->omar = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Omar Outside', 'email' => 'omar@client.test']);
    $this->gus = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Gus Globex', 'email' => 'gus@globex.test']);
    $this->company->contacts()->attach([$this->zoe->id, $this->paul->id, $this->lea->id]);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->page = fn () => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()]);
});

it('offers the same contacts in Cc as in To, starts with no Cc and describes the log', function () {
    $page = ($this->page)()
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['cc_contact_ids' => []])
        ->assertSchemaComponentExists('cc_contact_ids', checkComponentUsing: fn (Select $select): bool => $select->isMultiple()
            && $select->getMaxItems() === SendContactEmailAction::MAX_CC
            && $select->getLabel() === 'Cc'
            && $select->getOptions() === [
                $this->lea->id => 'Lea Roux — lea@client.test',
                $this->paul->id => 'Paul Durand — paul@client.test',
                $this->zoe->id => 'Zoé Martin — zoe@client.test',
            ]);

    expect($page->instance()->getMountedAction()->getModalDescription())->toBe('Replies go to your email address. The email is logged on each contact and on this company.')
        ->and(SendContactEmailAction::MAX_CC)->toBe(5);
});

it('lets a member copy two contacts: one mail, a Cc ledger, one activity per recipient and three counted emails', function () {
    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id, $this->lea->id], 'subject' => 'Proposal', 'message' => 'Hi all'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test and 2 contacts in Cc.'));

    $row = OutboundEmail::sole();
    $sent = ccActionSent();

    expect($row->recipient_email)->toBe('zoe@client.test')
        ->and($row->status)->toBe(OutboundEmailStatus::Sent)
        ->and($row->ccs()->orderBy('recipient_email')->pluck('recipient_email')->all())->toBe(['lea@client.test', 'paul@client.test'])
        ->and($row->ccs()->pluck('dropped_reason')->filter()->all())->toBe([])
        ->and($row->ccs()->orderBy('recipient_email')->pluck('contact_id')->all())->toBe([$this->lea->id, $this->paul->id])
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->sort()->values()->all())->toBe(['lea@client.test', 'paul@client.test'])
        ->and($sent[0]->getBcc())->toBe([])
        ->and($sent[0]->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($sent[0]->getReplyTo()[0]->getAddress())->toBe('mia@example.com');

    $activities = Activity::orderBy('contact_id')->get();

    expect($activities)->toHaveCount(3)
        ->and($activities->pluck('contact_id')->sort()->values()->all())->toBe(collect([$this->zoe->id, $this->paul->id, $this->lea->id])->sort()->values()->all())
        ->and($activities->pluck('type')->unique()->all())->toBe([ActivityType::Email])
        ->and($activities->pluck('subject')->unique()->all())->toBe(['Proposal'])
        ->and($activities->pluck('company_id')->unique()->all())->toBe([$this->company->id])
        ->and($activities->pluck('user_id')->unique()->all())->toBe([$this->mia->id])
        ->and(ccActionCounters($this))->toBe([3, 3, 3]);
});

it('behaves as before without Cc', function (array $extra) {
    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'subject' => 'Hi', 'message' => 'Body'] + $extra)
        ->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    expect(OutboundEmailCc::count())->toBe(0)
        ->and(ccActionSent()[0]->getCc())->toBe([])
        ->and(Activity::count())->toBe(1)
        ->and(ccActionCounters($this))->toBe([1, 1, 1]);
})->with([
    'an empty Cc' => [['cc_contact_ids' => []]],
    'no Cc key at all' => [[]],
]);

it('says "1 contact" for a single copy', function () {
    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body'])
        ->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test and 1 contact in Cc.'));

    expect(ccActionCounters($this))->toBe([2, 2, 2]);
});

it('sends once to a Cc picked twice in the state', function () {
    SendContactEmailAction::sendForCompany($this->company, ['contact_id' => (string) $this->zoe->id, 'cc_contact_ids' => [$this->paul->id, (string) $this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    expect(OutboundEmail::sole()->ccs()->count())->toBe(1)
        ->and(ccActionCounters($this))->toBe([2, 2, 2]);
});

it('shows a form error and writes nothing when the Cc is invalid', function (Closure $cc, string $field, string $message) {
    $more = Contact::factory()->count(4)->create(['organization_id' => $this->acme->id]);
    $this->company->contacts()->attach($more->pluck('id'));

    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(['contact_id' => $this->zoe->id, 'cc_contact_ids' => $cc($this, $more), 'subject' => 'Hi', 'message' => 'Body'])
        ->callMountedAction()
        ->assertHasActionErrors([$field]);

    expect($page->errors()->get('mountedActions.0.data.'.$field))->toContain($message);
    ccActionNothingWritten();
    expect(ccActionCounters($this))->toBe([0, 0, 0]);
})->with([
    'the To contact' => [fn ($t) => [$t->zoe->id], 'cc_contact_ids', 'The contact in To cannot also be in Cc.'],
    'six contacts' => [fn ($t, $more) => [$t->paul->id, $t->lea->id, ...$more->pluck('id')->all()], 'cc_contact_ids', 'You can copy at most 5 contacts.'],
    'a contact of the organization not linked to the company' => [fn ($t) => [$t->omar->id], 'cc_contact_ids.0', 'A contact in Cc can no longer be emailed from this company. Remove it.'],
    'a contact of another organization' => [fn ($t) => [$t->gus->id], 'cc_contact_ids.0', 'A contact in Cc can no longer be emailed from this company. Remove it.'],
]);

it('refuses at submit with a named message, nothing written or counted', function (Closure $change, string $body) {
    $change($this);

    SendContactEmailAction::sendForCompany($this->company->fresh(), ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    $notification = ccActionLastNotification();

    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['body'])->toBe($body);
    ccActionNothingWritten();
    expect(ccActionCounters($this))->toBe([0, 0, 0]);
})->with([
    'Paul is unlinked from the company' => [fn ($t) => $t->company->contacts()->detach($t->paul), 'A contact in Cc is no longer linked to this company. Remove it and send again.'],
    'Paul is deleted' => [fn ($t) => $t->paul->delete(), 'A contact in Cc is no longer linked to this company. Remove it and send again.'],
    'Paul is marked do not email' => [fn ($t) => $t->paul->update(['do_not_email' => true]), 'paul@client.test is marked "Do not email" on the contact Paul Durand.'],
    'Paul has an address the app cannot mail' => [fn ($t) => DB::table('contacts')->where('id', $t->paul->id)->update(['email' => 'a b@x.test']), 'Paul Durand has no email address the app can mail. Remove them from Cc.'],
    'Paul has no address' => [fn ($t) => $t->paul->update(['email' => null]), 'Paul Durand has no email address the app can mail. Remove them from Cc.'],
    'Paul was merged' => [fn ($t) => $t->paul->forceFill(['merged_into_id' => $t->lea->id, 'merged_at' => now()])->save(), 'Paul Durand was merged. Remove them from Cc and copy the contact they were merged into.'],
]);

it('refuses a deleted or merged Cc contact handed straight to send()', function (Closure $change, string $body) {
    $change($this);

    SendContactEmailAction::send($this->zoe, ['subject' => 'Hi', 'message' => 'Body'], null, $this->company, [$this->paul]);

    expect(ccActionLastNotification()['body'])->toBe($body);
    ccActionNothingWritten();
    expect(ccActionCounters($this))->toBe([0, 0, 0]);
})->with([
    'deleted' => [fn ($t) => $t->paul->delete(), 'Paul Durand is deleted. Remove them from Cc.'],
    'merged' => [fn ($t) => $t->paul->forceFill(['merged_into_id' => $t->lea->id, 'merged_at' => now()])->save(), 'Paul Durand was merged. Remove them from Cc and copy the contact they were merged into.'],
]);

it('refuses the same address twice in To and Cc handed straight to send(), never a 500', function () {
    SendContactEmailAction::send($this->zoe, ['subject' => 'Hi', 'message' => 'Body'], null, $this->company, [$this->paul, $this->paul]);

    expect(ccActionLastNotification()['body'])->toBe('Paul Durand has the same email address as another contact in To or Cc. Remove one of them.');
    ccActionNothingWritten();
    expect(ccActionCounters($this))->toBe([0, 0, 0]);
});

it('counts every recipient against the hourly cap and gives nothing back to a refused send', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, 3600, 18);

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id, $this->lea->id], 'subject' => 'Hi', 'message' => 'Body'])
        ->assertNotified(Notification::make()->danger()->title('Too many emails')->body('You have sent 20 emails to contacts in the last hour. Try again later. Each person in To or Cc counts as one email.'));

    ccActionNothingWritten();
    expect(ccActionCounters($this))->toBe([0, 0, 18]);

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body'])
        ->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test and 1 contact in Cc.'));

    expect(ccActionCounters($this)[2])->toBe(20);
});

it('counts every recipient against the global budget before counting the contact caps', function () {
    config(['mail.budget.hourly' => 2]);

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);
    expect(OutboundEmail::sole()->status)->toBe(OutboundEmailStatus::Sent);

    config(['mail.budget.hourly' => 2]);
    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'subject' => 'Again', 'message' => 'Body'])
        ->assertNotified(Notification::make()->danger()->title('Too many emails')->body('The app has reached its email limit for this hour. Try again in an hour.'));

    expect(OutboundEmail::count())->toBe(1)
        ->and(ccActionCounters($this))->toBe([2, 2, 2]);
});

it('gives the counted recipients back when queuing fails', function () {
    $this->acme->members()->detach($this->mia->id);

    expect(fn () => SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id, $this->lea->id], 'subject' => 'Hi', 'message' => 'Body']))
        ->toThrow(AuthorizationException::class);

    expect(ccActionCounters($this))->toBe([0, 0, 0])
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0);
});

it('queues the Cc rows with the mail and carries no address in the queued payload', function () {
    Mail::fake();

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id, $this->lea->id], 'subject' => 'Hi', 'message' => 'Body']);

    $row = OutboundEmail::sole();

    expect($row->status)->toBe(OutboundEmailStatus::Queued)
        ->and($row->ccs()->count())->toBe(2);
    Mail::assertQueued(ContactMail::class, 1);
    Mail::assertQueued(ContactMail::class, fn (ContactMail $mail): bool => $mail->companyId === $this->company->id
        && ! str_contains(serialize($mail), 'paul@client.test') && ! str_contains(serialize($mail), 'lea@client.test'));
});

it('refuses the To contact in Cc handed straight to the method, nothing written or counted', function () {
    SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id, $this->zoe->id], 'subject' => 'Hi', 'message' => 'Body']);

    expect(ccActionLastNotification()['body'])->toBe('The contact in To cannot also be in Cc.');
    ccActionNothingWritten();
    expect(ccActionCounters($this))->toBe([0, 0, 0]);
});
