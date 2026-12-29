<?php

use App\Enums\ActivityType;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\Tag;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * FEAT-217: forged, repeated and stale erase calls change nothing.
 */
function erasureAbuseNotifications(): Collection
{
    $notifications = sentFilamentNotifications();

    return $notifications;
}

function erasureAbuseSnapshot(Contact $contact): array
{
    return [
        'contact' => (array) DB::table('contacts')->where('id', $contact->id)->first(),
        'tags' => DB::table('contact_tag')->where('contact_id', $contact->id)->count(),
        'invoices' => DB::table('invoices')->where('contact_id', $contact->id)->get()->map(fn ($row) => (array) $row)->all(),
        'ledger' => DB::table('outbound_emails')->where('contact_id', $contact->id)->count(),
        'activities' => DB::table('contact_activities')->where('contact_id', $contact->id)->pluck('subject')->all(),
    ];
}

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->userWith = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->acme->members()->attach($user->id, ['role' => $role->value]);

        return $user;
    };
    $this->ann = ($this->userWith)(OrganizationRole::Admin, 'Ann Admin');
    $this->bob = ($this->userWith)(OrganizationRole::Member, 'Bob Member');
    $this->vera = ($this->userWith)(OrganizationRole::Viewer, 'Vera Viewer');

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'phone' => '+33 6 12 34 56 78']);
    $this->ada->tags()->attach(Tag::factory()->for($this->acme)->create());
    Activity::factory()->type(ActivityType::Call)->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'Call with Ada']);
    Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'status' => InvoiceStatus::Sent]);
    OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'ada@example.test']);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $this->globexAda = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
});

it('refuses a forged erase call from a member or a viewer and writes nothing', function (string $who) {
    $log = fakeSecurityLog();
    $before = erasureAbuseSnapshot($this->ada);
    $this->actingAs($this->{$who});

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])->assertActionHidden('erase');

    if ($who === 'bob') {
        Livewire::test(EditContact::class, ['record' => $this->ada->id])->assertActionHidden('erase');
    }

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->call('mountAction', 'erase')
        ->assertActionNotMounted()
        ->call('callMountedAction', ['confirmation' => 'Ada Lovelace']);

    expect(erasureAbuseSnapshot($this->ada))->toBe($before)
        ->and(collect(securityLogEntries($log))->where('event', 'contact.erased'))->toBeEmpty()
        ->and(erasureAbuseNotifications())->toHaveCount(0);
})->with(['member' => 'bob', 'viewer' => 'vera']);

it('writes nothing when the admin was removed from the organization while the page was open', function () {
    $log = fakeSecurityLog();
    $before = erasureAbuseSnapshot($this->ada);
    $this->actingAs($this->ann);

    $page = Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->setActionData(['confirmation' => 'Ada Lovelace']);

    $this->acme->members()->detach($this->ann->id);
    $this->ann->forgetRoles();

    $page->callMountedAction();

    expect(erasureAbuseSnapshot($this->ada))->toBe($before)
        ->and(collect(securityLogEntries($log))->where('event', 'contact.erased'))->toBeEmpty();
});

it('writes nothing when the role is lost between the click and the service call', function () {
    $log = fakeSecurityLog();
    $before = erasureAbuseSnapshot($this->ada);
    $this->acme->members()->updateExistingPivot($this->ann->id, ['role' => OrganizationRole::Member->value]);

    expect(app(ContactEraser::class)->erase($this->ada, $this->ann))->toBeFalse()
        ->and(erasureAbuseSnapshot($this->ada))->toBe($before)
        ->and(collect(securityLogEntries($log))->where('event', 'contact.erased'))->toBeEmpty();
});

it('answers 404 for the contact of another organization and leaves it unchanged', function (string $page) {
    $before = erasureAbuseSnapshot($this->globexAda);

    $this->get(ContactResource::getUrl($page, ['record' => $this->globexAda->id]))->assertNotFound();

    expect(erasureAbuseSnapshot($this->globexAda))->toBe($before);
})->with(['view', 'edit']);

it('refuses a member of another organization at the service', function () {
    $log = fakeSecurityLog();
    $before = erasureAbuseSnapshot($this->globexAda);

    expect(app(ContactEraser::class)->erase($this->globexAda, $this->olga))->toBeFalse()
        ->and(erasureAbuseSnapshot($this->globexAda))->toBe($before)
        ->and(collect(securityLogEntries($log))->where('event', 'contact.erased'))->toBeEmpty();
});

it('refuses a wrong name and a forged confirmation and writes nothing', function (mixed $typed) {
    $before = erasureAbuseSnapshot($this->ada);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->callAction('erase', ['confirmation' => $typed])
        ->assertHasActionErrors(['confirmation']);

    expect(erasureAbuseSnapshot($this->ada))->toBe($before);
})->with(['partial name' => 'Ada', 'empty' => '', 'other name' => 'Ada Lovelace2']);

it('refuses an array sent as the confirmation and writes nothing', function () {
    $before = erasureAbuseSnapshot($this->ada);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->set('mountedActions.0.data.confirmation', ['Ada Lovelace'])
        ->callMountedAction()
        ->assertHasActionErrors(['confirmation']);

    expect(erasureAbuseSnapshot($this->ada))->toBe($before);
});

it('says the name does not match', function () {
    $page = Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->callAction('erase', ['confirmation' => 'Ada']);

    expect($page->errors()->get('mountedActions.0.data.confirmation'))->toBe(['The name doesn\'t match. Type the contact\'s name exactly as shown above.']);
});

it('writes once when two tabs submit: the second tab is refused, nothing more is written or logged', function () {
    $log = fakeSecurityLog();

    $first = Livewire::test(ViewContact::class, ['record' => $this->ada->id])->mountAction('erase');
    $second = Livewire::test(ViewContact::class, ['record' => $this->ada->id])->mountAction('erase');

    $first->setActionData(['confirmation' => 'Ada Lovelace'])->callMountedAction()->assertHasNoActionErrors();
    $erased = (array) DB::table('contacts')->where('id', $this->ada->id)->first();

    $this->travel(5)->minutes();
    $second->setActionData(['confirmation' => 'Ada Lovelace'])->callMountedAction();

    expect((array) DB::table('contacts')->where('id', $this->ada->id)->first())->toBe($erased)
        ->and(collect(securityLogEntries($log))->where('event', 'contact.erased'))->toHaveCount(1);
});

it('says "Not erased" when the service refuses after the action was authorized', function () {
    $this->partialMock(ContactEraser::class, fn ($mock) => $mock->shouldReceive('erase')->once()->andReturnFalse());

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->callAction('erase', ['confirmation' => 'Ada Lovelace'])
        ->assertNoRedirect();

    $notification = erasureAbuseNotifications()->last();

    expect($notification->getTitle())->toBe('Not erased')
        ->and($notification->getBody())->toBe('This contact was already erased or merged.')
        ->and(Contact::find($this->ada->id)->name)->toBe('Ada Lovelace');
});

it('returns false and writes nothing on a second call to the service', function () {
    $log = fakeSecurityLog();
    $eraser = app(ContactEraser::class);

    expect($eraser->erase($this->ada, $this->olga))->toBeTrue();

    $after = erasureAbuseSnapshot($this->ada);

    expect($eraser->erase($this->ada, $this->ann))->toBeFalse()
        ->and(erasureAbuseSnapshot($this->ada))->toBe($after)
        ->and(Contact::withTrashed()->find($this->ada->id)->erased_by_id)->toBe($this->olga->id)
        ->and(collect(securityLogEntries($log))->where('event', 'contact.erased'))->toHaveCount(1);
});

it('refuses to erase a merged contact on its own', function () {
    $loser = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.', 'email' => 'ada.l@example.test']);
    app(ContactMerger::class)->merge($this->ada, $loser, [], $this->olga);
    $merged = Contact::withTrashed()->find($loser->id);
    $before = erasureAbuseSnapshot($merged);

    expect($this->olga->can('erase', $merged))->toBeFalse()
        ->and(app(ContactEraser::class)->erase($merged, $this->olga))->toBeFalse()
        ->and(erasureAbuseSnapshot($merged))->toBe($before);

    Livewire::test(ViewContact::class, ['record' => $merged->id])->assertActionHidden('erase');
});

it('shows a contact named with HTML escaped in the modal', function () {
    $evil = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => '<img src=x onerror=alert(1)>']);

    Livewire::test(ViewContact::class, ['record' => $evil->id])
        ->mountAction('erase')
        ->assertMountedActionModalSeeHtml('&lt;img src=x onerror=alert(1)&gt;')
        ->assertMountedActionModalDontSeeHtml('<img src=x');
});

it('erases a contact whose name and email fill their columns and keeps the invoice copy', function () {
    $name = str_repeat('é', 255);
    $email = str_repeat('a', 242).'@example.test';
    $long = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => $name, 'email' => $email, 'phone' => str_repeat('1', 50)]);
    $invoice = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $long->id, 'status' => InvoiceStatus::Paid]);

    expect(app(ContactEraser::class)->erase($long, $this->olga))->toBeTrue();

    $invoice = Invoice::withoutGlobalScopes()->find($invoice->id);

    expect($invoice->billing_contact_name)->toBe($name)
        ->and($invoice->billing_contact_email)->toBe($email)
        ->and(strlen($email))->toBe(255);
});

it('does not send a mail queued to the person before the erasure', function () {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->bob->id,
        'contact_id' => $this->ada->id,
        'kind' => OutboundEmailKind::Contact,
        'recipient_email' => 'ada@example.test',
        'status' => OutboundEmailStatus::Queued,
    ]);

    expect(app(ContactEraser::class)->erase($this->ada, $this->olga))->toBeTrue()
        ->and(OutboundEmail::withoutGlobalScopes()->whereKey($row->id)->exists())->toBeFalse();

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0)
        ->and(Activity::withoutGlobalScopes()->where('type', ActivityType::Email->value)->count())->toBe(0);
});

it('does not blank an activity of another organization forged onto the deal of the erased contact', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);
    $globexDeal = Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->globexAda->id]);
    $foreign = Activity::factory()->onlyOnDeal($globexDeal)->create(['subject' => 'Globex text', 'notes' => 'Globex notes']);
    DB::table('contact_activities')->where('id', $foreign->id)->update(['deal_id' => $deal->id]);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->callAction('erase', ['confirmation' => 'Ada Lovelace'])
        ->assertHasNoActionErrors();

    $row = DB::table('contact_activities')->where('id', $foreign->id)->first();

    expect(Contact::withTrashed()->find($this->ada->id)->isErased())->toBeTrue()
        ->and($row->subject)->toBe('Globex text')
        ->and($row->notes)->toBe('Globex notes');
});

it('does not blank an activity of the organization linked to a deal of another organization that names the erased contact', function () {
    $globexDeal = Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => null]);
    DB::table('deals')->where('id', $globexDeal->id)->update(['contact_id' => $this->ada->id]);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => null]);
    $activity = Activity::factory()->onlyOnDeal($deal)->create(['subject' => 'Acme text', 'notes' => 'Acme notes']);
    DB::table('contact_activities')->where('id', $activity->id)->update(['deal_id' => $globexDeal->id]);

    expect(app(ContactEraser::class)->erase($this->ada, $this->olga))->toBeTrue();

    $row = DB::table('contact_activities')->where('id', $activity->id)->first();

    expect($row->subject)->toBe('Acme text')
        ->and($row->notes)->toBe('Acme notes');
});

it('leaves the contactless activity on the deal as it was when the erasure is refused', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);
    $activity = Activity::factory()->onlyOnDeal($deal)->create(['subject' => 'Call text', 'notes' => 'Call notes']);

    expect(app(ContactEraser::class)->erase($this->ada, $this->bob))->toBeFalse()
        ->and($activity->fresh()->subject)->toBe('Call text')
        ->and($activity->fresh()->notes)->toBe('Call notes');
});
