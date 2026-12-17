<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailStatus;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\Pages\ViewContact;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-196: the Cc field of the Send email action of View contact.
 */
function contactCcSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function contactCcNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(contactCcSent())->toBe([]);
}

function contactCcCounters(object $t): array
{
    return [
        (int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id),
        (int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id),
        (int) RateLimiter::attempts('contact-mails:user-hour:'.$t->mia->id),
    ];
}

function contactCcHelperText(Select $select): string
{
    return collect($select->getChildComponents($select::BELOW_CONTENT_SCHEMA_KEY))->map(fn ($component): string => (string) $component->getContent())->implode(' ');
}

function contactCcLastNotification(): array
{
    return collect(sentFilamentNotificationData())->last();
}

beforeEach(function () {
    $this->travelTo('2026-12-04 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Globex']);

    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);

    $contact = fn (string $name, string $email, ?Organization $org = null): Contact => Contact::factory()->create(['organization_id' => ($org ?? $this->acme)->id, 'name' => $name, 'email' => $email]);

    $this->initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->hooli = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Hooli']);
    $this->umbrella = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Umbrella']);

    $this->zoe = $contact('Zoé Martin', 'zoe@client.test');
    $this->paul = $contact('Paul Durand', 'paul@client.test');
    $this->lea = $contact('Lea Roux', 'lea@client.test');
    $this->hank = $contact('Hank Hill', 'hank@hooli.test');
    $this->uma = $contact('Uma Old', 'uma@umbrella.test');
    $this->omar = $contact('Omar Outside', 'omar@client.test');
    $this->gus = $contact('Gus Globex', 'gus@globex.test', $this->globex);

    $this->initech->contacts()->attach([$this->zoe->id, $this->paul->id, $this->lea->id]);
    $this->hooli->contacts()->attach([$this->zoe->id, $this->hank->id]);
    $this->umbrella->contacts()->attach([$this->zoe->id, $this->uma->id]);
    $this->umbrella->delete();

    $globexCompany = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Corp']);
    $globexCompany->contacts()->attach($this->gus->id);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->page = fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);
});

it('offers the contacts sharing a live company, by name, with a helper text and an empty Cc', function () {
    $dead = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Dora Dead', 'email' => 'dora@client.test']);
    $merged = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Mick Merged', 'email' => 'mick@client.test', 'merged_into_id' => $this->paul->id, 'merged_at' => now()]);
    $noEmail = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Nina Noemail', 'email' => null]);
    $this->initech->contacts()->attach([$dead->id, $merged->id, $noEmail->id]);
    $dead->delete();

    $page = ($this->page)()
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['cc_contact_ids' => []])
        ->assertSchemaComponentExists('cc_contact_ids', checkComponentUsing: fn (Select $select): bool => $select->isMultiple()
            && $select->getMaxItems() === SendContactEmailAction::MAX_CC
            && $select->getLabel() === 'Cc'
            && contactCcHelperText($select) === 'Only contacts that share a company with this contact can be copied.'
            && $select->getOptions() === [
                $this->hank->id => 'Hank Hill — hank@hooli.test',
                $this->lea->id => 'Lea Roux — lea@client.test',
                $this->paul->id => 'Paul Durand — paul@client.test',
            ]);

    expect($page->instance()->getMountedAction()->getModalDescription())->toBe('To zoe@client.test. Replies go to your email address. The email is logged on each contact.');
});

it('lets a member copy two contacts: one mail, a Cc ledger, one activity per recipient and three counted emails', function () {
    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(['cc_contact_ids' => [$this->paul->id, $this->hank->id], 'subject' => 'Proposal', 'message' => 'Hi all'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test and 2 contacts in Cc.'));

    $row = OutboundEmail::sole();
    $sent = contactCcSent();

    expect($row->recipient_email)->toBe('zoe@client.test')
        ->and($row->status)->toBe(OutboundEmailStatus::Sent)
        ->and($row->ccs()->orderBy('recipient_email')->pluck('recipient_email')->all())->toBe(['hank@hooli.test', 'paul@client.test'])
        ->and($row->ccs()->pluck('dropped_reason')->filter()->all())->toBe([])
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->sort()->values()->all())->toBe(['hank@hooli.test', 'paul@client.test'])
        ->and($sent[0]->getBcc())->toBe([]);

    $activities = Activity::all();

    expect($activities)->toHaveCount(3)
        ->and($activities->pluck('contact_id')->sort()->values()->all())->toBe(collect([$this->zoe->id, $this->paul->id, $this->hank->id])->sort()->values()->all())
        ->and($activities->pluck('type')->unique()->all())->toBe([ActivityType::Email])
        ->and($activities->pluck('subject')->unique()->all())->toBe(['Proposal'])
        ->and($activities->pluck('deal_id')->unique()->all())->toBe([null])
        ->and($activities->pluck('company_id')->unique()->all())->toBe([null])
        ->and(contactCcCounters($this))->toBe([3, 3, 3]);
});

it('behaves as before without Cc', function (array $extra) {
    ($this->page)()->callAction('sendEmail', ['subject' => 'Hi', 'message' => 'Body'] + $extra)
        ->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    expect(OutboundEmailCc::count())->toBe(0)
        ->and(contactCcSent()[0]->getCc())->toBe([])
        ->and(Activity::count())->toBe(1)
        ->and(contactCcCounters($this))->toBe([1, 1, 1]);
})->with([
    'an empty Cc' => [['cc_contact_ids' => []]],
    'no Cc key at all' => [[]],
]);

it('shows a form error and writes nothing when the Cc is invalid', function (Closure $cc, string $field, string $message) {
    $more = Contact::factory()->count(4)->create(['organization_id' => $this->acme->id]);
    $this->initech->contacts()->attach($more->pluck('id'));

    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(['cc_contact_ids' => $cc($this, $more), 'subject' => 'Hi', 'message' => 'Body'])
        ->callMountedAction()
        ->assertHasActionErrors([$field]);

    expect($page->errors()->get('mountedActions.0.data.'.$field))->toContain($message);
    contactCcNothingWritten();
    expect(contactCcCounters($this))->toBe([0, 0, 0]);
})->with([
    'a contact without a company' => [fn ($t) => [$t->omar->id], 'cc_contact_ids.0', 'A contact in Cc no longer shares a company with this contact. Remove it.'],
    'a contact of a deleted company' => [fn ($t) => [$t->uma->id], 'cc_contact_ids.0', 'A contact in Cc no longer shares a company with this contact. Remove it.'],
    'a contact of another organization' => [fn ($t) => [$t->gus->id], 'cc_contact_ids.0', 'A contact in Cc no longer shares a company with this contact. Remove it.'],
    'the To contact itself' => [fn ($t) => [$t->zoe->id], 'cc_contact_ids.0', 'A contact in Cc no longer shares a company with this contact. Remove it.'],
    'six contacts' => [fn ($t, $more) => [$t->paul->id, $t->lea->id, ...$more->pluck('id')->all()], 'cc_contact_ids', 'You can copy at most 5 contacts.'],
]);

it('refuses at submit with a named message, nothing written or counted', function (Closure $change, string $body) {
    $change($this);

    SendContactEmailAction::sendForContact($this->zoe->fresh(), ['cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    $notification = contactCcLastNotification();

    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['body'])->toBe($body);
    contactCcNothingWritten();
    expect(contactCcCounters($this))->toBe([0, 0, 0]);
})->with([
    'Paul is unlinked from Initech' => [fn ($t) => $t->initech->contacts()->detach($t->paul), 'A contact in Cc no longer shares a company with this contact. Remove it and send again.'],
    'Initech is deleted' => [fn ($t) => $t->initech->delete(), 'A contact in Cc no longer shares a company with this contact. Remove it and send again.'],
    'Paul is deleted' => [fn ($t) => $t->paul->delete(), 'A contact in Cc no longer shares a company with this contact. Remove it and send again.'],
    'Paul was merged (a merge soft-deletes the merged contact)' => [function ($t) {
        $t->paul->forceFill(['merged_into_id' => $t->lea->id, 'merged_at' => now()])->save();
        $t->paul->delete();
    }, 'A contact in Cc no longer shares a company with this contact. Remove it and send again.'],
    'Paul is merged but still live' => [fn ($t) => $t->paul->forceFill(['merged_into_id' => $t->lea->id, 'merged_at' => now()])->save(), 'Paul Durand was merged. Remove them from Cc and copy the contact they were merged into.'],
    'Paul is marked do not email' => [fn ($t) => $t->paul->update(['do_not_email' => true]), 'paul@client.test is marked "Do not email" on the contact Paul Durand.'],
    'Paul has an address the app cannot mail' => [fn ($t) => DB::table('contacts')->where('id', $t->paul->id)->update(['email' => 'a b@x.test']), 'Paul Durand has no email address the app can mail. Remove them from Cc.'],
]);

it('refuses the To contact in Cc handed straight to the method, nothing written or counted', function () {
    SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => [$this->paul->id, $this->zoe->id], 'subject' => 'Hi', 'message' => 'Body']);

    expect(contactCcLastNotification()['body'])->toBe('The contact in To cannot also be in Cc.');
    contactCcNothingWritten();
    expect(contactCcCounters($this))->toBe([0, 0, 0]);
});

it('refuses six ids handed straight to the method', function () {
    SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => [1, 2, 3, 4, 5, 6], 'subject' => 'Hi', 'message' => 'Body']);

    expect(contactCcLastNotification()['body'])->toBe('You can copy at most 5 contacts.');
    contactCcNothingWritten();
});

it('refuses a Cc whose company link was removed under the open modal', function () {
    $page = ($this->page)()->mountAction('sendEmail');
    $this->initech->contacts()->detach($this->paul);

    $page->setActionData(['cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body'])
        ->callMountedAction()
        ->assertHasActionErrors(['cc_contact_ids.0']);

    expect($page->errors()->get('mountedActions.0.data.cc_contact_ids.0'))->toContain('A contact in Cc no longer shares a company with this contact. Remove it.');
    contactCcNothingWritten();
});

it('sends once to a Cc picked twice in the state', function () {
    SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => [$this->paul->id, (string) $this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    expect(OutboundEmail::sole()->ccs()->count())->toBe(1)
        ->and(contactCcCounters($this))->toBe([2, 2, 2]);
});

it('counts every recipient against the hourly cap and writes nothing when refused', function () {
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, 3600, 19);

    SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    expect(contactCcLastNotification()['title'])->toBe('Too many emails');
    contactCcNothingWritten();
    expect(contactCcCounters($this))->toBe([0, 0, 19]);
});
