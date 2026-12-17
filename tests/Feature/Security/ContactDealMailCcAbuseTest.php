<?php

use App\Enums\OrganizationRole;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\Pages\ViewContact;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/**
 * FEAT-196: hostile uses of the Cc field of the Send email action on View contact and View deal.
 */
function contactDealCcAbuseSent(): array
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
    Company::factory()->create(['organization_id' => $this->globex->id])->contacts()->attach($this->gus->id);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'company_id' => $this->company->id]);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->pages = [
        'contact' => fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]),
        'deal' => fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]),
    ];
    $this->payload = fn (string $page, array $extra): array => $extra + ['subject' => 'Hi', 'message' => 'Body'] + ($page === 'deal' ? ['contact_id' => $this->zoe->id] : []);

    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(OutboundEmailCc::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(contactDealCcAbuseSent())->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(0);
    };
});

it('ignores forged cc, bcc and address keys: only the picked contacts are mailed', function (string $page) {
    ($this->as)($this->mia);

    ($this->pages[$page])()->callAction('sendEmail', ($this->payload)($page, [
        'cc_contact_ids' => [],
        'cc' => 'attacker@evil.test',
        'bcc' => 'attacker@evil.test',
        'cc_emails' => ['attacker@evil.test'],
    ]));

    $sent = contactDealCcAbuseSent();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getCc())->toBe([])
        ->and($sent[0]->getBcc())->toBe([])
        ->and($sent[0]->toString())->not->toContain('attacker@evil.test')
        ->and(OutboundEmailCc::count())->toBe(0)
        ->and(json_encode(Activity::all()->toArray()))->not->toContain('attacker@evil.test');
})->with(['contact', 'deal']);

it('refuses a forged cc_contact_ids as a form error, never a 500, and writes nothing', function (string $page, Closure $forged) {
    ($this->as)($this->mia);

    $mounted = ($this->pages[$page])()->mountAction('sendEmail')
        ->setActionData(($this->payload)($page, ['cc_contact_ids' => $forged($this)]))
        ->callMountedAction();

    expect(collect($mounted->errors()->keys())->filter(fn (string $key): bool => str_contains($key, 'cc_contact_ids')))->not->toBeEmpty();
    ($this->nothingWritten)();
})->with(['contact', 'deal'])->with([
    'a scalar' => [fn () => 'abc'],
    'an injection string' => [fn () => ['1 OR 1=1']],
    'a padded id' => [fn ($t) => [' '.$t->paul->id]],
    'a nested array' => [fn () => [[1]]],
    'an id of another organization' => [fn ($t) => [$t->gus->id]],
    'a huge id' => [fn () => ['9999999999999999999']],
]);

it('refuses forged Cc ids handed to the methods without a 500 and writes nothing', function (string $page, mixed $forged, string $body) {
    ($this->as)($this->mia);
    $data = ($this->payload)($page, ['cc_contact_ids' => $forged($this)]);

    match ($page) {
        'contact' => SendContactEmailAction::sendForContact($this->zoe, $data),
        'deal' => SendContactEmailAction::sendForDeal($this->deal, $data),
    };

    $notification = collect(sentFilamentNotificationData())->last();

    expect($notification['status'])->toBe('danger')
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['body'])->toBe($body);
    ($this->nothingWritten)();
})->with([
    'contact page, a string' => ['contact', fn () => 'abc', 'Pick the contacts to copy again.'],
    'contact page, a nested array' => ['contact', fn () => [[1]], 'Pick the contacts to copy again.'],
    'contact page, another organization' => ['contact', fn ($t) => [$t->gus->id], 'A contact in Cc no longer shares a company with this contact. Remove it and send again.'],
    'deal page, a string' => ['deal', fn () => 'abc', 'Pick the contacts to copy again.'],
    'deal page, a nested array' => ['deal', fn () => [[1]], 'Pick the contacts to copy again.'],
    'deal page, another organization' => ['deal', fn ($t) => [$t->gus->id], "A contact in Cc is no longer linked to this deal's company. Remove it and send again."],
]);

it('refuses a viewer forging the send call on both pages', function (string $page) {
    ($this->as)($this->vic);

    ($this->pages[$page])()
        ->call('mountAction', 'sendEmail', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction')
        ->assertNotNotified();

    ($this->nothingWritten)();
})->with(['contact', 'deal']);

it('refuses a member demoted to viewer while the modal with Cc was open, nothing written', function (string $page) {
    ($this->as)($this->mia);
    $mounted = ($this->pages[$page])()->mountAction('sendEmail');

    $this->acme->members()->updateExistingPivot($this->mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->mia->fresh());

    $mounted->setActionData(($this->payload)($page, ['cc_contact_ids' => [$this->paul->id]]))->callMountedAction();

    ($this->nothingWritten)();
})->with(['contact', 'deal']);

it('keeps payloads typed as markup inert in the Cc select label and the refusal notification', function (string $payload) {
    ($this->as)($this->mia);
    $this->paul->update(['name' => $payload]);

    foreach (['contact', 'deal'] as $page) {
        $mounted = ($this->pages[$page])()->mountAction('sendEmail');

        $mounted->assertSchemaComponentExists('cc_contact_ids', checkComponentUsing: fn (Select $select): bool => ! $select->isHtmlAllowed() && in_array($payload.' — paul@client.test', $select->getOptions(), true));

        foreach (['<script>alert(1)</script>', '<img src=x onerror', '<svg onload', 'href="https://evil.example"'] as $marker) {
            expect($mounted->html())->not->toContain($marker);
        }
    }

    $this->paul->update(['do_not_email' => true]);
    SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);
    SendContactEmailAction::sendForDeal($this->deal, ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);
    $this->paul->update(['do_not_email' => false]);
    $this->company->contacts()->detach($this->paul);
    SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => [$this->paul->id], 'subject' => 'Hi', 'message' => 'Body']);

    $notifications = collect(sentFilamentNotificationData());

    expect($notifications)->toHaveCount(3);

    foreach ($notifications as $notification) {
        expect($notification['body'])->not->toMatch('/<[a-z]/i');
    }
})->with(SecurityPayloads::xss());
