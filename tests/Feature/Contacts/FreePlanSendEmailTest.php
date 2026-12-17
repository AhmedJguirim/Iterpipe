<?php

use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactDetailsWidget;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\EmailTemplates\EmailTemplateResource;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Support\Mail\MailtoLink;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/*
 * FEAT-241: Send email on the free plan opens a note and a link to the user's own mail app; the paid modal is unchanged.
 */

const FREE_PLAN_DESCRIPTION = 'Your organization is on the free plan. Sending email from here is part of the paid plan, so write this one in your own mail app. Use Log Activity afterwards to keep it in the history.';

beforeEach(function () {
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio']);

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower(explode(' ', $name)[0]).'@example.com']);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia Member');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic Viewer');

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'Zoe@Client.test ']);
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->company->contacts()->attach([$this->zoe->id]);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'company_id' => null, 'title' => 'Website redesign']);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->open = function (string $page) {
        $component = match ($page) {
            'contact' => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]),
            'deal' => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]),
            'company' => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()]),
        };

        return $component->mountAction('sendEmail');
    };

    $this->pick = fn ($component, Contact $contact) => $component->fillForm(['contact_id' => $contact->id]);

    ($this->as)($this->mia);
});

it('shows the free note, the address and a mail app link on the contact, deal and company pages', function (string $page) {
    $component = ($this->open)($page);

    if ($page === 'company') {
        $component = ($this->pick)($component, $this->zoe);
    }

    expect($component->instance()->getMountedAction()->getModalDescription())->toBe(FREE_PLAN_DESCRIPTION);

    $component
        ->assertMountedActionModalSeeHtml(['zoe@client.test', 'Open my mail app', 'href="mailto:zoe@client.test"'])
        ->assertMountedActionModalDontSeeHtml(['data.subject', 'data.message', 'data.cc_contact_ids', 'data.email_template_id', 'data.attachments']);

    $action = $component->instance()->getMountedAction();

    expect($action->getModalSubmitAction())->toBeNull()
        ->and($action->getModalCancelAction()->getLabel())->toBe('Close')
        ->and($action->getModalHeading())->toBe($page === 'company' ? 'Email a contact of Initech' : 'Email Zoé Martin');

})->with(['contact', 'deal', 'company']);

it('shows no address and no link on the company page until a contact is picked', function () {
    $this->company->contacts()->attach($this->paul);

    ($this->open)('company')
        ->assertMountedActionModalDontSeeHtml(['zoe@client.test', 'paul@client.test', 'mailto:', 'Open my mail app']);
});

it('preselects the only contact of the company on the free modal', function () {
    ($this->open)('company')
        ->assertSchemaStateSet(['contact_id' => $this->zoe->id])
        ->assertMountedActionModalSeeHtml('href="mailto:zoe@client.test"');
});

it('shows no address and no link for a contact id of another organization or one that is not a recipient of the company', function () {
    $other = Organization::factory()->create();
    $outsider = Contact::factory()->create(['organization_id' => $other->id, 'name' => 'Greta Globex', 'email' => 'greta@globex.test']);

    $component = ($this->open)('company');

    foreach ([$outsider, $this->paul] as $contact) {
        ($this->pick)($component, $contact);
        $component->set('mountedActions.0.data.contact_id', $contact->id)
            ->assertMountedActionModalDontSeeHtml([$contact->email, $contact->name, 'mailto:', 'Open my mail app']);
    }
});

it('keeps the paid modal as it was', function (string $page) {
    $this->acme->forceFill(['plan' => OrganizationPlan::Paid])->save();

    $component = ($this->open)($page);

    if ($page === 'company') {
        $component = ($this->pick)($component, $this->zoe);
    }

    $action = $component->instance()->getMountedAction();

    expect($action->getModalSubmitAction())->not->toBeNull()
        ->and($action->getModalSubmitAction()->getLabel())->toBe('Send')
        ->and($action->getModalCancelAction()->getLabel())->toBe('Cancel')
        ->and($action->getModalDescription())->not->toBe(FREE_PLAN_DESCRIPTION);

    $component
        ->assertMountedActionModalSeeHtml(['data.subject', 'data.message', 'data.cc_contact_ids'])
        ->assertMountedActionModalDontSeeHtml(['Open my mail app', 'mailto:']);
})->with(['contact', 'deal', 'company']);

it('shows the Do not email sentence and no link on every page', function (string $page) {
    $this->zoe->update(['do_not_email' => true]);

    $component = ($this->open)($page);

    if ($page === 'company') {
        $component = ($this->pick)($component, $this->zoe);
    }

    $component
        ->assertMountedActionModalSeeHtml('zoe@client.test is marked &quot;Do not email&quot; on the contact Zoé Martin.')
        ->assertMountedActionModalDontSeeHtml(['mailto:zoe@client.test', 'Open my mail app']);
})->with(['contact', 'deal', 'company']);

it('escapes the name of a Do not email contact', function () {
    $this->zoe->update(['do_not_email' => true, 'name' => '<b>Zoé</b> & Co']);

    ($this->open)('contact')
        ->assertMountedActionModalDontSeeHtml('<b>Zoé</b>')
        ->assertMountedActionModalSeeHtml('&lt;b&gt;Zoé&lt;/b&gt;');
});

it('keeps the button states on the free plan: no address disables, merged or deleted hides, viewer hides', function () {
    $this->zoe->update(['email' => null]);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->assertActionDisabled('sendEmail')
        ->assertActionExists('sendEmail', fn ($action): bool => $action->getTooltip() === 'Add an email address to this contact first.');

    $this->zoe->update(['email' => 'zoe@client.test']);
    $this->zoe->forceFill(['merged_into_id' => $this->paul->id, 'merged_at' => now()])->save();

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->assertActionHidden('sendEmail');

    $this->company->delete();
    Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()])->assertActionHidden('sendEmail');

    $this->paul->delete();
    ($this->as)($this->vic);

    Livewire::test(ViewContact::class, ['record' => $this->paul->getRouteKey()])->assertActionHidden('sendEmail');
    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])->assertActionHidden('sendEmail');
});

it('hides the button from a viewer on the free plan', function () {
    ($this->as)($this->vic);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->assertActionHidden('sendEmail');
});

it('builds the mail app link: lower case, trimmed, each side encoded, one recipient', function (string $address, string $link) {
    expect(MailtoLink::to($address))->toBe($link);
})->with([
    'case and spaces' => ['Zoe@Client.test ', 'mailto:zoe@client.test'],
    'hidden bcc' => ['a?bcc=evil@client.test', 'mailto:a%3Fbcc%3Devil@client.test'],
    'ampersand' => ['a&b@y.test', 'mailto:a%26b@y.test'],
    'plus' => ['a+tag@y.test', 'mailto:a%2Btag@y.test'],
    'several at signs' => ['a@b@y.test', 'mailto:a%40b@y.test'],
    'no at sign' => ['nobody', 'mailto:nobody'],
    'subject in the domain' => ['x@y.test?subject=hi', 'mailto:x@y.test%3Fsubject%3Dhi'],
]);

it('puts the encoded link in Contact Details too', function () {
    $this->zoe->update(['email' => 'a?bcc=evil@client.test']);

    Livewire::test(ContactDetailsWidget::class, ['record' => $this->zoe])
        ->assertSeeHtml('href="mailto:a%3Fbcc%3Devil@client.test"')
        ->assertDontSeeHtml('mailto:a?bcc');
});

it('does not send anything while the free modal is open or closed', function () {
    Mail::fake();

    ($this->open)('contact');

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

it('lets an admin still use the email templates page on the free plan', function () {
    $admin = ($this->member)(OrganizationRole::Admin, 'Ada Admin');
    ($this->as)($admin);

    $this->get(EmailTemplateResource::getUrl('index', tenant: $this->acme))->assertOk();
});
