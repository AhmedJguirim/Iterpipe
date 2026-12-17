<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\EmailTemplates\Pages\ManageEmailTemplates;
use App\Filament\Support\GuardedRichEditor;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/*
 * FEAT-191: who may change templates, other organizations' templates, and a forged editor state on the body.
 */

beforeEach(function () {
    $this->acme = Organization::factory()->paid()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->paid()->create(['name' => 'Globex']);
    $this->olivia = User::factory()->onboardingCompleted()->create(['name' => 'Olivia Owner']);
    $this->acme->members()->attach($this->olivia, ['role' => OrganizationRole::Owner->value]);

    $this->followUp = EmailTemplate::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Follow-up', 'subject' => 'Following up on our call']);
    $this->globexIntro = EmailTemplate::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex intro', 'subject' => 'Hello from Globex']);

    $this->actAs = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member']);
        $this->acme->members()->attach($user, ['role' => $role->value]);
        $this->actingAs($user);
        Filament::setTenant($this->acme);

        return $user;
    };

    $this->valid = fn (array $overrides = []): array => [
        'name' => 'Meeting recap',
        'subject' => 'Recap',
        'body' => richTextDoc('Hello {{contact.first_name}}'),
        ...$overrides,
    ];

    $this->untouched = function (): void {
        expect(EmailTemplate::query()->forOrganization($this->acme->id)->pluck('name')->all())->toBe(['Follow-up'])
            ->and($this->followUp->fresh()->subject)->toBe('Following up on our call')
            ->and($this->followUp->fresh()->body)->toBe($this->followUp->body)
            ->and(EmailTemplate::query()->forOrganization($this->globex->id)->count())->toBe(1);
    };
});

test('a member or viewer forging create, edit or delete changes nothing', function (OrganizationRole $role) {
    ($this->actAs)($role);

    $page = Livewire::test(ManageEmailTemplates::class)
        ->assertActionHidden(CreateAction::class)
        ->assertActionHidden(TestAction::make(EditAction::class)->table($this->followUp))
        ->assertActionHidden(TestAction::make(DeleteAction::class)->table($this->followUp));

    $page->call('mountAction', 'create', [], [])->assertActionNotMounted()
        ->set('mountedActions.0.data.name', 'Hacked')
        ->call('callMountedAction')
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => (string) $this->followUp->getKey()])->assertActionNotMounted()
        ->call('callMountedAction')
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => (string) $this->followUp->getKey()])->assertActionNotMounted()
        ->call('callMountedAction')
        ->set('selectedTableRecords', [(string) $this->followUp->getKey()])
        ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])->assertActionNotMounted()
        ->call('callMountedAction');

    ($this->untouched)();
})->with([
    'member' => [OrganizationRole::Member],
    'viewer' => [OrganizationRole::Viewer],
]);

test('an admin cannot mount edit or delete on the template of another organization', function () {
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    $key = (string) $this->globexIntro->getKey();

    Livewire::test(ManageEmailTemplates::class)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => $key])->assertActionNotMounted()
        ->call('callMountedAction')
        ->call('mountAction', 'delete', [], ['table' => true, 'recordKey' => $key])->assertActionNotMounted()
        ->call('callMountedAction');

    expect($this->globexIntro->fresh()->name)->toBe('Globex intro')
        ->and($this->globexIntro->fresh()->subject)->toBe('Hello from Globex');
});

test('a bulk delete forged with another organization id deletes nothing of it', function () {
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    Livewire::test(ManageEmailTemplates::class)
        ->set('selectedTableRecords', [(string) $this->globexIntro->getKey()])
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    expect(EmailTemplate::query()->forOrganization($this->globex->id)->count())->toBe(1);
});

test('a junk record key is refused without a 500', function (string $key) {
    config(['app.debug' => true]);
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    Livewire::test(ManageEmailTemplates::class)
        ->call('mountAction', 'edit', [], ['table' => true, 'recordKey' => $key])
        ->assertStatus(419);
})->with(['letters' => 'abc', 'negative' => '-1', 'padded' => ' 5', 'huge' => '9999999999999999999']);

test('a forged body state is refused, logged once and creates nothing', function (mixed $forged) {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    $page = Livewire::test(ManageEmailTemplates::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.name', 'Meeting recap')
        ->set('mountedActions.0.data.subject', 'Recap')
        ->set('mountedActions.0.data.body', $forged)
        ->callMountedAction();

    $lines = collect(securityLogEntries($log))
        ->where('event', 'request.forged_value')
        ->where('context.guard', GuardedRichEditor::GUARD)
        ->values();

    expect($page->errors()->get('mountedActions.0.data.body'))->toBe(['Write a message before sending.'])
        ->and($lines)->toHaveCount(1)
        ->and(EmailTemplate::query()->forOrganization($this->acme->id)->count())->toBe(1);
})->with([
    'an integer' => 5,
    'true' => true,
    'a list that is no document' => [[1, 2]],
]);

test('a forged body sent through the parent path creates nothing', function () {
    config(['app.debug' => true]);
    $log = fakeSecurityLog();
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    $page = Livewire::test(ManageEmailTemplates::class)->mountAction('create');
    $page->set('mountedActions.0.data', ['name' => 'Meeting recap', 'subject' => 'Recap', 'body' => 5])->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.body'))->toBe(['Write a message before sending.'])
        ->and(collect(securityLogEntries($log))->where('event', 'request.forged_value')->count())->toBe(1)
        ->and(EmailTemplate::query()->forOrganization($this->acme->id)->count())->toBe(1);
});

test('hostile text in a body or subject is never evaluated', function () {
    $this->actingAs($this->olivia);
    Filament::setTenant($this->acme);

    Livewire::test(ManageEmailTemplates::class)
        ->callAction(CreateAction::class, ($this->valid)([
            'subject' => '{!! phpinfo() !!} @php echo 1 @endphp ${7*7}',
            'body' => richTextDoc('{{ system("id") }}'),
        ]))
        ->assertHasActionErrors(['body']);

    expect(EmailTemplate::query()->forOrganization($this->acme->id)->count())->toBe(1);
});

test('a template body is cut by the model even when written without the form', function () {
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->acme->id,
        'body' => '<p onclick="x()">Hi <img src="https://t.test/p.gif" onerror="x()"></p><script>alert(1)</script><a href="javascript:alert(1)">x</a>',
    ]);

    expect($template->body)->not->toContain('onclick')
        ->and($template->body)->not->toContain('<script')
        ->and($template->body)->not->toContain('<img')
        ->and($template->body)->not->toContain('javascript:');
});

/*
 * FEAT-198: using a template in the Send email modal.
 */
function templateUseAbuseSetup(object $t): void
{
    config(['mail.from.address' => 'no-reply@iterpipe.test']);
    $t->mia = ($t->actAs)(OrganizationRole::Member);
    $t->acme->update(['name' => 'Acme Studio']);
    $t->company = Company::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Client & Co']);
    $t->zoe = Contact::factory()->create(['organization_id' => $t->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $t->company->contacts()->attach($t->zoe);
}

function templateUseAbuseNothingWritten(): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0);
}

test('a member picking another organization\'s template id fills nothing', function () {
    templateUseAbuseSetup($this);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.email_template_id', $this->globexIntro->id)
        ->assertNotified(Notification::make()->warning()->title('Template not found')->body('This template no longer exists. Pick another one.'))
        ->assertSchemaStateSet([
            'subject' => '',
            'message' => '<p>Hello Zoé Martin,</p><p></p><p>Kind regards,<br>Mia Member</p>',
            'email_template_id' => null,
        ]);

    templateUseAbuseNothingWritten();
});

test('a template deleted while the modal is open never blocks the send', function () {
    templateUseAbuseSetup($this);

    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.email_template_id', $this->followUp->id);

    EmailTemplate::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Second template']);
    $this->followUp->delete();

    $page->assertSchemaComponentVisible('email_template_id')
        ->set('mountedActions.0.data.subject', 'Hello')
        ->set('mountedActions.0.data.message', richTextDoc('Hello Zoé'))
        ->assertSchemaStateSet(['email_template_id' => $this->followUp->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(OutboundEmail::sole()->contact_id)->toBe($this->zoe->id);
});

test('a junk template id never answers 500 and fills nothing', function (mixed $value) {
    config(['app.debug' => true]);
    templateUseAbuseSetup($this);

    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.email_template_id', $value);

    expect($page->effects['redirect'] ?? null)->toBeNull()
        ->and($page->instance()->mountedActions[0]['data']['subject'] ?? '')->toBe('');

    templateUseAbuseNothingWritten();
})->with([
    'letters' => 'abc',
    'negative' => '-1',
    'twenty digits' => '99999999999999999999',
    'padded' => ' 5',
    'array' => [['x']],
]);

test('on Edit company a contact id from outside the company fills no contact value', function () {
    templateUseAbuseSetup($this);
    $other = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Else Inc']);
    $outsider = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Outsider', 'email' => 'outsider@else.test']);
    $other->contacts()->attach($outsider);

    $page = Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.contact_id', $outsider->id)
        ->set('mountedActions.0.data.email_template_id', $this->followUp->id)
        ->assertSchemaStateSet(['message' => '<p>Hello {{contact.first_name}},</p><p>Thanks for your time today.</p><p>Mia Member</p>']);

    $page->setActionData(['message' => richTextDoc('Hello'), 'subject' => 'Hi'])->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->not->toBe([]);
    templateUseAbuseNothingWritten();
});

test('a payload in a contact name stays text in the sent mail', function (string $payload) {
    templateUseAbuseSetup($this);
    $this->zoe->update(['name' => $payload]);
    $this->followUp->update(['subject' => 'Hi {{contact.name}}', 'body' => '<p>Hi {{contact.name}}</p>']);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.email_template_id', $this->followUp->id)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $mail = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    $html = $mail->getHtmlBody();

    expect($html)
        ->not->toMatch('/<(script|img|svg|iframe|style)\b/i')
        ->not->toMatch('/<a\b[^>]*evil\.example/i')
        ->not->toMatch('/javascript:/i')
        ->and($mail->getSubject())->toBe('Hi '.preg_replace('/\s+/u', ' ', trim($payload)))
        ->and(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))->toContain($payload);
})->with(SecurityPayloads::xss());

test('a template id forged while the select is hidden fills nothing', function () {
    templateUseAbuseSetup($this);
    EmailTemplate::query()->delete();

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->assertSchemaComponentHidden('email_template_id')
        ->set('mountedActions.0.data.email_template_id', $this->globexIntro->id)
        ->assertSchemaStateSet(['subject' => '', 'message' => '<p>Hello Zoé Martin,</p><p></p><p>Kind regards,<br>Mia Member</p>']);

    templateUseAbuseNothingWritten();
});

test('a viewer cannot open the send email modal to use a template', function () {
    templateUseAbuseSetup($this);
    ($this->actAs)(OrganizationRole::Viewer);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->call('mountAction', 'sendEmail', [], [])
        ->assertActionNotMounted()
        ->set('mountedActions.0.data.email_template_id', $this->followUp->id)
        ->call('callMountedAction');

    templateUseAbuseNothingWritten();
});
