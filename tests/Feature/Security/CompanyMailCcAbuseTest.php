<?php

use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Companies\CompanyResource;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/**
 * FEAT-195: hostile uses of the Cc field of the Send email action on Edit company.
 */
function ccAbuseSent(): array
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

    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->gus = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Gus Globex', 'email' => 'gus@globex.test']);
    $this->company->contacts()->attach([$this->zoe->id, $this->paul->id]);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->page = fn () => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()]);

    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(ccAbuseSent())->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(0);
    };
});

it('ignores forged cc, bcc and address keys: only the picked contacts are mailed', function () {
    ($this->as)($this->mia);

    ($this->page)()->callAction('sendEmail', [
        'contact_id' => $this->zoe->id,
        'cc_contact_ids' => [],
        'cc' => 'attacker@evil.test',
        'bcc' => 'attacker@evil.test',
        'cc_emails' => ['attacker@evil.test'],
        'subject' => 'Hi',
        'message' => 'Body',
    ]);

    $sent = ccAbuseSent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getCc())->toBe([])
        ->and($sent[0]->getBcc())->toBe([])
        ->and($sent[0]->toString())->not->toContain('attacker@evil.test')
        ->and(OutboundEmailCc::count())->toBe(0)
        ->and(json_encode(Activity::all()->toArray()))->not->toContain('attacker@evil.test');
});

it('refuses a forged cc_contact_ids as a form error, never a 500, and writes nothing', function (Closure $forged) {
    ($this->as)($this->mia);

    $page = ($this->page)()->mountAction('sendEmail')
        ->setActionData(['contact_id' => $this->zoe->id, 'cc_contact_ids' => $forged($this), 'subject' => 'Hi', 'message' => 'Body'])
        ->callMountedAction();

    expect(collect($page->errors()->keys())->filter(fn (string $key): bool => str_contains($key, 'cc_contact_ids')))->not->toBeEmpty();
    ($this->nothingWritten)();
})->with([
    'a scalar' => [fn () => 'abc'],
    'a number as a scalar' => [fn ($t) => $t->paul->id],
    'an injection string' => [fn () => ['1 OR 1=1']],
    'a padded id' => [fn ($t) => [' '.$t->paul->id]],
    'a nested array' => [fn () => [[1]]],
    'an id of another organization' => [fn ($t) => [$t->gus->id]],
    'a huge id' => [fn () => ['9999999999999999999']],
]);

it('refuses a forged Cc handed to the method itself without a 500 and writes nothing', function (mixed $forged) {
    ($this->as)($this->mia);

    SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => $forged, 'subject' => 'Hi', 'message' => 'Body']);

    $notification = collect(sentFilamentNotificationData())->last();

    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent');
    ($this->nothingWritten)();
})->with([
    'a string' => ['abc'],
    'a nested array' => [[[1]]],
    'an injection string' => [['1 OR 1=1']],
    'a float string' => [['1e3x']],
    'six ids' => [[1, 2, 3, 4, 5, 6]],
]);

it('does not let a Cc of another organization through the method', function () {
    ($this->as)($this->mia);

    SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->gus->id], 'subject' => 'Hi', 'message' => 'Body']);

    expect(collect(sentFilamentNotificationData())->last()['body'])->toBe('A contact in Cc is no longer linked to this company. Remove it and send again.');
    ($this->nothingWritten)();
});

it('refuses a viewer reaching the page that holds the action', function () {
    ($this->as)($this->vic);

    $this->get(CompanyResource::getUrl('edit', ['record' => $this->company->id], tenant: $this->acme))->assertForbidden();
    ($this->nothingWritten)();
});

it('refuses a member demoted to viewer while the modal with Cc was open, nothing written', function () {
    ($this->as)($this->mia);
    $page = ($this->page)()->mountAction('sendEmail');

    $this->acme->members()->updateExistingPivot($this->mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->mia->fresh());

    $page->set('mountedActions.0.data', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body'])->assertForbidden();

    ($this->nothingWritten)();
});

it('keeps payloads typed as markup inert in the Cc select label, the refusal and the drop notice', function (string $payload) {
    ($this->as)($this->mia);
    $this->paul->update(['name' => $payload]);

    $page = ($this->page)()->mountAction('sendEmail');

    $page->assertSchemaComponentExists('cc_contact_ids', checkComponentUsing: fn (Select $select): bool => ! $select->isHtmlAllowed() && in_array($payload.' — paul@client.test', $select->getOptions(), true));

    foreach (['<script>alert(1)</script>', '<img src=x onerror', '<svg onload', 'href="https://evil.example"'] as $marker) {
        expect($page->html())->not->toContain($marker);
    }

    $this->paul->update(['do_not_email' => true]);
    SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);
    $this->paul->update(['do_not_email' => false, 'email' => null]);
    SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    foreach (sentFilamentNotificationData() as $notification) {
        expect($notification['body'])->not->toMatch('/<[a-z]/i');
    }

    $this->paul->update(['email' => 'paul@client.test']);
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id, 'sender_id' => $this->mia->id, 'contact_id' => $this->zoe->id,
        'invoice_id' => null, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'zoe@client.test',
    ]);
    OutboundEmailCc::factory()->create(['organization_id' => $this->acme->id, 'outbound_email_id' => $row->id, 'contact_id' => $this->paul->id, 'recipient_email' => 'paul@client.test']);
    $this->paul->update(['email' => 'paul@new.test']);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));

    $notice = $this->mia->notifications()->sole();

    expect($notice->data['body'])->not->toMatch('/<[a-z]/i')
        ->and($notice->data['body'])->toContain('The contact\'s email address changed');
})->with(SecurityPayloads::xss());

it('logs a refused Cc with the ids and the count only, never an address or a name', function () {
    ($this->as)($this->mia);
    $this->paul->update(['do_not_email' => true]);
    $log = fakeSecurityLog();

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Secret subject', 'message' => 'Secret body']);

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('contact_mail.refused')
        ->and($entries[0]['context'])->toMatchArray(['contact_id' => $this->zoe->id, 'company_id' => $this->company->id, 'cc_count' => 1, 'reason' => 'suppressed'])
        ->and(array_keys($entries[0]['context']))->toEqualCanonicalizing(['contact_id', 'company_id', 'cc_count', 'reason', 'user_id', 'organization_id', 'ip'])
        ->and(json_encode($entries))->not->toContain('paul@client.test')->not->toContain('Paul')->not->toContain('Secret');
    ($this->nothingWritten)();
});

it('keeps the log context of a send without Cc unchanged', function () {
    ($this->as)($this->mia);
    $this->zoe->update(['do_not_email' => true]);
    $log = fakeSecurityLog();

    ($this->page)()->callAction('sendEmail', ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [], 'subject' => 'Hi', 'message' => 'Body']);

    expect(array_keys(securityLogEntries($log)[0]['context']))->toEqualCanonicalizing(['contact_id', 'company_id', 'reason', 'user_id', 'organization_id', 'ip']);
});
