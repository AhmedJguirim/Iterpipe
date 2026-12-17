<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * FEAT-196: the Cc field of the Send email action of View deal.
 */
function dealCcSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function dealCcNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(dealCcSent())->toBe([]);
}

function dealCcCounters(object $t): array
{
    return [
        (int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id),
        (int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id),
        (int) RateLimiter::attempts('contact-mails:user-hour:'.$t->mia->id),
    ];
}

function dealCcHelperText(Select $select): string
{
    return collect($select->getChildComponents($select::BELOW_CONTENT_SCHEMA_KEY))->map(fn ($component): string => (string) $component->getContent())->implode(' ');
}

function dealCcLastNotification(): array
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

    $this->zoe = $contact('Zoé Martin', 'zoe@client.test');
    $this->paul = $contact('Paul Durand', 'paul@client.test');
    $this->lea = $contact('Lea Roux', 'lea@client.test');
    $this->hank = $contact('Hank Hill', 'hank@hooli.test');
    $this->gus = $contact('Gus Globex', 'gus@globex.test', $this->globex);

    $this->initech->contacts()->attach([$this->zoe->id, $this->paul->id, $this->lea->id]);
    $this->hooli->contacts()->attach([$this->zoe->id, $this->hank->id]);

    $this->deal = Deal::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'company_id' => $this->initech->id,
        'title' => 'Website',
    ]);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->page = fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]);
    $this->data = fn (array $extra = []): array => $extra + ['contact_id' => $this->zoe->id, 'subject' => 'Kick-off', 'message' => 'See you'];
});

it('offers the contacts of the deal company other than the deal contact, with a helper text', function () {
    ($this->page)()->mountAction('sendEmail')
        ->assertSchemaStateSet(['cc_contact_ids' => [], 'contact_id' => $this->zoe->id])
        ->assertSchemaComponentExists('cc_contact_ids', checkComponentUsing: fn (Select $select): bool => $select->isMultiple()
            && $select->getMaxItems() === SendContactEmailAction::MAX_CC
            && $select->getLabel() === 'Cc'
            && dealCcHelperText($select) === "Only contacts of this deal's company can be copied."
            && $select->getOptions() === [
                $this->lea->id => 'Lea Roux — lea@client.test',
                $this->paul->id => 'Paul Durand — paul@client.test',
            ]);
});

it('has no Cc options for a deal without a live company and sending without Cc still works', function (Closure $change) {
    $change($this);

    $page = ($this->page)()->mountAction('sendEmail')
        ->assertSchemaComponentExists('cc_contact_ids', checkComponentUsing: fn (Select $select): bool => $select->getOptions() === []
            && dealCcHelperText($select) === 'Link a company to this deal to copy its contacts.');

    $page->setActionData(($this->data)(['cc_contact_ids' => []]))->callMountedAction()->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));
    expect(OutboundEmail::sole()->ccs()->count())->toBe(0);
})->with([
    'no company' => [fn ($t) => $t->deal->update(['company_id' => null])],
    'a deleted company' => [fn ($t) => $t->initech->delete()],
]);

it('lets a member copy a contact: the mail has the Cc and each recipient gets an activity on the deal', function () {
    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(($this->data)(['cc_contact_ids' => [$this->lea->id]]))
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test and 1 contact in Cc.'));

    $sent = dealCcSent();
    $activities = Activity::orderBy('contact_id')->get();

    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->all())->toBe(['lea@client.test'])
        ->and($sent[0]->getBcc())->toBe([])
        ->and(OutboundEmail::sole()->ccs()->pluck('contact_id')->all())->toBe([$this->lea->id])
        ->and($activities)->toHaveCount(2)
        ->and($activities->pluck('contact_id')->sort()->values()->all())->toBe(collect([$this->zoe->id, $this->lea->id])->sort()->values()->all())
        ->and($activities->pluck('subject')->unique()->all())->toBe(['Kick-off'])
        ->and($activities->pluck('type')->unique()->all())->toBe([ActivityType::Email])
        ->and($activities->pluck('deal_id')->unique()->all())->toBe([$this->deal->id])
        ->and($activities->pluck('company_id')->unique()->all())->toBe([null])
        ->and(dealCcCounters($this))->toBe([2, 2, 2]);
});

it('mails the deal contact even when it is not linked to the deal company', function () {
    $this->initech->contacts()->detach($this->zoe);

    SendContactEmailAction::sendForDeal($this->deal, ($this->data)(['cc_contact_ids' => [$this->paul->id]]));

    $sent = dealCcSent();

    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->all())->toBe(['paul@client.test']);
});

it('shows a form error and writes nothing when the Cc is invalid', function (Closure $cc) {
    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(($this->data)(['cc_contact_ids' => $cc($this)]))
        ->callMountedAction()
        ->assertHasActionErrors(['cc_contact_ids.0']);

    expect($page->errors()->get('mountedActions.0.data.cc_contact_ids.0'))->toContain("A contact in Cc is no longer linked to this deal's company. Remove it.");
    dealCcNothingWritten();
    expect(dealCcCounters($this))->toBe([0, 0, 0]);
})->with([
    'a contact of another company' => [fn ($t) => [$t->hank->id]],
    'a contact of another organization' => [fn ($t) => [$t->gus->id]],
    'the deal contact' => [fn ($t) => [$t->zoe->id]],
]);

it('shows the six-contact error and writes nothing', function () {
    $more = Contact::factory()->count(4)->create(['organization_id' => $this->acme->id]);
    $this->initech->contacts()->attach($more->pluck('id'));

    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(($this->data)(['cc_contact_ids' => [$this->paul->id, $this->lea->id, ...$more->pluck('id')->all()]]))
        ->callMountedAction()
        ->assertHasActionErrors(['cc_contact_ids']);

    expect($page->errors()->get('mountedActions.0.data.cc_contact_ids'))->toContain('You can copy at most 5 contacts.');
    dealCcNothingWritten();
});

it('refuses at submit with a named message, nothing written or counted', function (Closure $change, string $body) {
    $change($this);

    SendContactEmailAction::sendForDeal($this->deal->fresh(), ($this->data)(['cc_contact_ids' => [$this->paul->id]]));

    $notification = dealCcLastNotification();

    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['body'])->toBe($body);
    dealCcNothingWritten();
    expect(dealCcCounters($this))->toBe([0, 0, 0]);
})->with([
    'the deal company set to Hooli' => [fn ($t) => $t->deal->update(['company_id' => $t->hooli->id]), "A contact in Cc is no longer linked to this deal's company. Remove it and send again."],
    'the deal company set to none' => [fn ($t) => $t->deal->update(['company_id' => null]), 'This deal has no company any more, so no one can be copied. Remove the contacts in Cc and send again.'],
    'the company is deleted' => [fn ($t) => $t->initech->delete(), 'This deal has no company any more, so no one can be copied. Remove the contacts in Cc and send again.'],
    'Paul is unlinked from the company' => [fn ($t) => $t->initech->contacts()->detach($t->paul), "A contact in Cc is no longer linked to this deal's company. Remove it and send again."],
    'the deal contact changed to Paul' => [fn ($t) => $t->deal->update(['contact_id' => $t->paul->id]), "This deal's contact changed while you were writing. Check the recipient and send again."],
    'Paul is marked do not email' => [fn ($t) => $t->paul->update(['do_not_email' => true]), 'paul@client.test is marked "Do not email" on the contact Paul Durand.'],
]);

it('refuses the To contact in Cc handed straight to the method', function () {
    SendContactEmailAction::sendForDeal($this->deal, ($this->data)(['cc_contact_ids' => [$this->zoe->id]]));

    expect(dealCcLastNotification()['body'])->toBe('The contact in To cannot also be in Cc.');
    dealCcNothingWritten();
});
