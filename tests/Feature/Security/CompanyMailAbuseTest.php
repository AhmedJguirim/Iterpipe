<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/**
 * FEAT-194: hostile uses of the Send email action on Edit company.
 */
function companyAbuseSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-04 12:00:00');
    Cache::flush();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Globex']);

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower($name).'@example.com']);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga');
    $this->globex->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->omar = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Omar Outside', 'email' => 'omar@client.test']);
    $this->company->contacts()->attach($this->zoe);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->page = fn () => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()]);

    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(companyAbuseSent())->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(0);
    };
});

it('refuses a viewer forging the send call', function () {
    ($this->as)($this->vic);

    $this->get(CompanyResource::getUrl('edit', ['record' => $this->company->id], tenant: $this->acme))->assertForbidden();

    ($this->nothingWritten)();
});

it('sends only to the picked contact whatever recipient the browser forges', function () {
    ($this->as)($this->mia);

    ($this->page)()
        ->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'recipient' => 'attacker@evil.test', 'to' => 'attacker@evil.test', 'cc' => 'attacker@evil.test', 'subject' => 'Hi', 'message' => 'Body']);

    $sent = companyAbuseSent();

    expect(OutboundEmail::sole()->recipient_email)->toBe('zoe@client.test')
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($sent[0]->getCc())->toBe([])
        ->and($sent[0]->getBcc())->toBe([])
        ->and($sent[0]->toString())->not->toContain('attacker@evil.test')
        ->and(json_encode(OutboundEmail::sole()->toArray()))->not->toContain('attacker@evil.test')
        ->and(json_encode(Activity::sole()->toArray()))->not->toContain('attacker@evil.test');
});

it('refuses a forged contact id as a form error, never a 500, and sends to nobody', function (Closure $forged) {
    ($this->as)($this->mia);
    $globexContact = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Gina Globex', 'email' => 'gina@globex.test']);

    $page = ($this->page)()
        ->mountAction('sendEmail')
        ->setActionData(['contact_id' => $forged($this, $globexContact), 'subject' => 'Hi', 'message' => 'Body'])
        ->callMountedAction()
        ->assertHasActionErrors(['contact_id'])
        ->assertNotNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    expect($page->errors()->get('mountedActions.0.data.contact_id'))->not->toBeEmpty();
    ($this->nothingWritten)();
})->with([
    'a contact of the organization not linked to the company' => [fn ($t) => $t->omar->id],
    'a contact of another organization' => [fn ($t, $globexContact) => $globexContact->id],
    'an array' => [fn () => ['x']],
    'an id followed by letters' => [fn ($t) => $t->zoe->id.'abc'],
    'a padded id' => [fn ($t) => ' '.$t->zoe->id.' '],
]);

it('does not resolve a company of another organization', function () {
    $foreign = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Co']);
    ($this->as)($this->olga);

    $this->get(CompanyResource::getUrl('edit', ['record' => $this->company->id], tenant: $this->acme))->assertOk();
    $this->get(CompanyResource::getUrl('edit', ['record' => $foreign->id], tenant: $this->acme))->assertNotFound();
    ($this->nothingWritten)();
});

it('refuses a member demoted to viewer while the modal was open', function () {
    ($this->as)($this->mia);
    $page = ($this->page)()->mountAction('sendEmail');

    $this->acme->members()->updateExistingPivot($this->mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->mia->fresh());

    $page->set('mountedActions.0.data', ['contact_id' => $this->zoe->id, 'subject' => 'Hi', 'message' => 'Body'])->assertForbidden();

    ($this->nothingWritten)();
});

it('keeps payloads typed as markup inert in the mail, the select label and the company feed', function (string $payload) {
    ($this->as)($this->mia);
    $this->zoe->update(['name' => $payload]);

    $page = ($this->page)()->mountAction('sendEmail');

    $page->assertSchemaComponentExists('contact_id', checkComponentUsing: fn (Select $select): bool => ! $select->isHtmlAllowed() && array_values($select->getOptions()) === [$payload.' — zoe@client.test']);

    foreach (['<script>alert(1)</script>', '<img src=x onerror', '<svg onload', 'href="https://evil.example"'] as $marker) {
        expect($page->html())->not->toContain($marker);
    }

    $page->setActionData(['contact_id' => $this->zoe->id, 'subject' => 'Hi', 'message' => richTextDoc('Hello', $payload)])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $html = companyAbuseSent()[0]->getHtmlBody();

    expect($html)
        ->not->toMatch('/<(script|svg|img)\b/i')
        ->not->toMatch('/<a\b[^>]*evil\.example/i')
        ->and(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))->toContain($payload);

    SecurityPayloads::assertHtmlIsInert(Livewire::test(CompanyActivityFeed::class, ['record' => $this->company])->html(), $payload);
})->with(SecurityPayloads::xss());

it('logs a refused company send with the company id and without the address, subject, message or name', function () {
    ($this->as)($this->mia);
    $this->zoe->update(['do_not_email' => true]);
    $log = fakeSecurityLog();

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'subject' => 'Secret subject', 'message' => 'Secret body']);

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('contact_mail.refused')
        ->and($entries[0]['context'])->toMatchArray(['contact_id' => $this->zoe->id, 'company_id' => $this->company->id, 'reason' => 'suppressed', 'user_id' => $this->mia->id, 'organization_id' => $this->acme->id])
        ->and(array_keys($entries[0]['context']))->toEqualCanonicalizing(['contact_id', 'company_id', 'reason', 'user_id', 'organization_id', 'ip'])
        ->and(json_encode($entries))->not->toContain('zoe@client.test')->not->toContain('Secret')->not->toContain('Zoé');
    ($this->nothingWritten)();
});
