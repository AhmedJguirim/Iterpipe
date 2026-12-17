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
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * FEAT-192: the user's email signature at the end of the message in the Send email modal.
 */
const SES_STORED = '<p><strong>Mia Member</strong><br />Account manager, Acme Studio</p>';
const SES_IN_EDITOR = '<p><strong>Mia Member</strong><br>Account manager, Acme Studio</p>';

function signatureSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

beforeEach(function () {
    $this->travelTo('2026-12-05 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->mia->forceFill(['email_signature' => SES_STORED])->save();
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

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->contactPage = fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');
    $this->dealPage = fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])->mountAction('sendEmail');
    $this->companyPage = fn () => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()])->mountAction('sendEmail');
});

it('ends the prefill with the signature on every page', function (string $page, string $hello) {
    ($this->{$page})()->assertSchemaStateSet(['message' => $hello.'<p></p><p>Kind regards,</p>'.SES_IN_EDITOR]);
})->with([
    'View contact' => ['contactPage', '<p>Hello Zoé Martin,</p>'],
    'View deal' => ['dealPage', '<p>Hello Zoé Martin,</p>'],
    'Edit company' => ['companyPage', '<p>Hello,</p>'],
]);

it('keeps today\'s prefill when the user has no signature', function (string $page, string $hello) {
    $this->mia->forceFill(['email_signature' => null])->save();

    ($this->{$page})()->assertSchemaStateSet(['message' => $hello.'<p></p><p>Kind regards,<br>Mia Member</p>']);
})->with([
    'View contact' => ['contactPage', '<p>Hello Zoé Martin,</p>'],
    'View deal' => ['dealPage', '<p>Hello Zoé Martin,</p>'],
    'Edit company' => ['companyPage', '<p>Hello,</p>'],
]);

it('mails the signature and logs it as typed text', function () {
    $page = ($this->contactPage)()->set('mountedActions.0.data.subject', 'Hello');
    $page->callMountedAction()->assertHasNoActionErrors();

    $sent = signatureSentMessages();

    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($sent[0]->getHtmlBody())->toContain('<strong>Mia Member</strong><br />Account manager, Acme Studio')
        ->and($sent[0]->getTextBody())->toContain("Mia Member\nAccount manager, Acme Studio")
        ->and(Activity::sole()->notes)->toBe("Hello Zoé Martin,\n\nKind regards,\n\nMia Member\nAccount manager, Acme Studio");
});

it('adds nothing at send time when the user removed the signature in the editor', function () {
    $page = ($this->contactPage)();

    $page->setActionData(['subject' => 'Hello', 'message' => richTextDoc('Hi Zoé')])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Activity::sole()->notes)->toBe('Hi Zoé')
        ->and(signatureSentMessages()[0]->getHtmlBody())->not->toContain('Mia Member');
});

it('keeps the signature at the end when a template is picked', function (string $page) {
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Follow-up',
        'subject' => 'Next steps',
        'body' => '<p>Hello {{contact.first_name}},</p><p>Thanks for your time today.</p>',
    ]);

    $component = ($this->{$page})();

    if ($page === 'companyPage') {
        $component->set('mountedActions.0.data.contact_id', $this->zoe->id);
    }

    $component->set('mountedActions.0.data.email_template_id', $template->id)
        ->assertSchemaStateSet([
            'subject' => 'Next steps',
            'message' => '<p>Hello Zoé,</p><p>Thanks for your time today.</p><p></p>'.SES_IN_EDITOR,
        ])
        ->assertNotNotified(Notification::make()->warning()->title('Some merge fields are not filled in'));

    $component->callMountedAction()->assertHasNoActionErrors();

    expect(Activity::sole()->notes)->toBe("Hello Zoé,\n\nThanks for your time today.\n\nMia Member\nAccount manager, Acme Studio");
})->with([
    'View contact' => 'contactPage',
    'View deal' => 'dealPage',
    'Edit company' => 'companyPage',
]);

it('picking a template without a signature adds nothing', function () {
    $this->mia->forceFill(['email_signature' => null])->save();
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->acme->id,
        'subject' => 'Next steps',
        'body' => '<p>Thanks.</p>',
    ]);

    ($this->contactPage)()
        ->set('mountedActions.0.data.email_template_id', $template->id)
        ->assertSchemaStateSet(['message' => '<p>Thanks.</p>']);
});

it('sends a link of the signature with its safe attributes', function () {
    $this->mia->forceFill(['email_signature' => '<p>Mia · <a href="https://acme.test">acme.test</a></p>'])->save();

    ($this->contactPage)()->set('mountedActions.0.data.subject', 'Hello')->callMountedAction()->assertHasNoActionErrors();

    expect(signatureSentMessages()[0]->getHtmlBody())
        ->toContain('href="https://acme.test"')
        ->toContain('rel="noopener noreferrer"');
});
