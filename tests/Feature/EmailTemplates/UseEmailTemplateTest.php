<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * FEAT-198: picking an email template in the Send email modal of View contact, View deal and Edit company.
 */
function useTemplateSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function useTemplateNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(useTemplateSentMessages())->toBe([]);
}

beforeEach(function () {
    $this->travelTo('2026-12-05 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Client & Co']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->company->contacts()->attach($this->zoe);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'company_id' => $this->company->id,
        'title' => 'Website redesign',
    ]);

    $this->template = EmailTemplate::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Follow-up',
        'subject' => 'Next steps for {{company.name}}',
        'body' => '<p>Hello {{contact.first_name}},</p><p>About {{deal.name}} for {{company.name}}.</p><p>{{user.name}}<br>{{organization.name}}</p>',
    ]);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->contactPage = fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');
    $this->dealPage = fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])->mountAction('sendEmail');
    $this->companyPage = fn () => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()])->mountAction('sendEmail');
});

it('fills every field on View deal and sends the email as shown', function () {
    $page = ($this->dealPage)()
        ->set('mountedActions.0.data.email_template_id', $this->template->id)
        ->assertSchemaStateSet([
            'subject' => 'Next steps for Client & Co',
            'message' => '<p>Hello Zoé,</p><p>About Website redesign for Client &amp; Co.</p><p>Mia Member<br>Acme Studio</p>',
        ])
        ->assertNotNotified(Notification::make()->warning()->title('Some merge fields are not filled in'));

    $page->callMountedAction()->assertHasNoActionErrors();
    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    $sent = useTemplateSentMessages();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getSubject())->toBe('Next steps for Client & Co')
        ->and($sent[0]->getHtmlBody())->toContain('About Website redesign for Client &amp; Co.')
        ->and(OutboundEmail::sole()->contact_id)->toBe($this->zoe->id);
});

it('leaves the deal field on View contact and refuses the send until it is replaced', function () {
    $page = ($this->contactPage)()
        ->set('mountedActions.0.data.email_template_id', $this->template->id)
        ->assertSchemaStateSet([
            'subject' => 'Next steps for Client & Co',
            'message' => '<p>Hello Zoé,</p><p>About {{deal.name}} for Client &amp; Co.</p><p>Mia Member<br>Acme Studio</p>',
        ]);

    $page->assertNotified(Notification::make()->warning()->title('Some merge fields are not filled in')->body('Replace {{deal.name}} with your own words before sending.'));

    $page->callMountedAction();
    expect($page->errors()->get('mountedActions.0.data.message'))->toBe(['The merge field {{deal.name}} is not filled in. Replace it with your own words.']);
    useTemplateNothingWritten();

    $page->setActionData(['message' => richTextDoc('Hello Zoé,', 'About the redesign.')])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(useTemplateSentMessages())->toHaveCount(1)
        ->and(OutboundEmail::count())->toBe(1);
});

it('leaves the company field unfilled for a contact with two companies', function () {
    $beta = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Beta Ltd']);
    $beta->contacts()->attach($this->zoe);

    $page = ($this->contactPage)()->set('mountedActions.0.data.email_template_id', $this->template->id);

    $page->assertSchemaStateSet(['subject' => 'Next steps for {{company.name}}'])
        ->assertNotified(Notification::make()->warning()->title('Some merge fields are not filled in')->body('Replace {{company.name}}, {{deal.name}} with your own words before sending.'));

    $page->callMountedAction();
    expect($page->errors()->get('mountedActions.0.data.subject'))->toBe(['The merge field {{company.name}} is not filled in. Replace it with your own words.']);
    useTemplateNothingWritten();
});

it('waits for a contact on Edit company, then fills it, and asks again when the contact changes', function () {
    $yann = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Yann Petit', 'email' => 'yann@client.test']);
    $this->company->contacts()->attach($yann);

    $page = ($this->companyPage)()
        ->assertSchemaComponentExists('email_template_id', checkComponentUsing: fn (Select $select): bool => $select->isDisabled());

    $page->set('mountedActions.0.data.contact_id', $yann->id)
        ->assertSchemaComponentExists('email_template_id', checkComponentUsing: fn (Select $select): bool => ! $select->isDisabled())
        ->set('mountedActions.0.data.email_template_id', $this->template->id)
        ->assertSchemaStateSet([
            'subject' => 'Next steps for Client & Co',
            'message' => '<p>Hello Yann,</p><p>About {{deal.name}} for Client &amp; Co.</p><p>Mia Member<br>Acme Studio</p>',
        ]);

    $page->set('mountedActions.0.data.contact_id', $this->zoe->id)
        ->assertSchemaStateSet([
            'email_template_id' => null,
            'message' => '<p>Hello Yann,</p><p>About {{deal.name}} for Client &amp; Co.</p><p>Mia Member<br>Acme Studio</p>',
        ])
        ->assertNotified(Notification::make()->warning()->title('Check the message')->body('The template was filled in for the previous contact. Pick the template again to fill it in for this one.'));
});

it('changing the contact before any template is picked sends no warning', function () {
    $yann = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Yann Petit', 'email' => 'yann@client.test']);
    $this->company->contacts()->attach($yann);

    ($this->companyPage)()
        ->set('mountedActions.0.data.contact_id', $yann->id)
        ->assertNotNotified(Notification::make()->warning()->title('Check the message')->body('The template was filled in for the previous contact. Pick the template again to fill it in for this one.'));
});

it('replaces what was typed, and "No template" changes nothing', function () {
    $page = ($this->dealPage)()
        ->setActionData(['subject' => 'Mine', 'message' => richTextDoc('My text')])
        ->set('mountedActions.0.data.email_template_id', $this->template->id)
        ->assertSchemaStateSet(['subject' => 'Next steps for Client & Co']);

    $page->set('mountedActions.0.data.email_template_id', null)
        ->assertSchemaStateSet(['subject' => 'Next steps for Client & Co']);
});

it('lists only this organization\'s templates by name, and hides the field when there are none', function () {
    $globex = Organization::factory()->paid()->create(['name' => 'Globex']);
    EmailTemplate::factory()->create(['organization_id' => $globex->id, 'name' => 'Globex intro']);
    $zeta = EmailTemplate::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zeta']);

    ($this->contactPage)()
        ->assertSchemaComponentExists('email_template_id', checkComponentUsing: fn (Select $select): bool => $select->getOptions() === [
            $this->template->id => 'Follow-up',
            $zeta->id => 'Zeta',
        ] && $select->isVisible());

    EmailTemplate::query()->delete();

    ($this->contactPage)()->assertSchemaComponentHidden('email_template_id');
});

it('refuses a hand-typed merge field at send, and accepts an unknown name', function () {
    $page = ($this->contactPage)()
        ->setActionData(['subject' => 'Hi {{contact.name}}', 'message' => richTextDoc('Body')])
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.subject'))->toBe(['The merge field {{contact.name}} is not filled in. Replace it with your own words.']);
    useTemplateNothingWritten();

    $page->setActionData(['subject' => 'Price {{total}}', 'message' => richTextDoc('Body')])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(useTemplateSentMessages())->toHaveCount(1);
});
