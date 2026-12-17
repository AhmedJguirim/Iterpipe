<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Deals\DealResource;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/**
 * FEAT-189: hostile uses of the Send email action on View deal.
 */
function dealAbuseSent(): array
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

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'company_id' => null, 'title' => 'Website redesign']);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(dealAbuseSent())->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0);
    };
});

it('refuses a viewer forging the send call', function () {
    ($this->as)($this->vic);

    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->call('mountAction', 'sendEmail', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction')
        ->assertNotNotified();

    ($this->nothingWritten)();
});

it('sends only to the contact of the deal whatever recipient the browser forges', function () {
    ($this->as)($this->mia);

    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->callAction('sendEmail', ['recipient' => 'attacker@evil.test', 'to' => 'attacker@evil.test', 'cc' => 'attacker@evil.test', 'subject' => 'Hi', 'message' => 'Body', 'contact_id' => $this->zoe->id]);

    $sent = dealAbuseSent();

    expect(OutboundEmail::sole()->recipient_email)->toBe('zoe@client.test')
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($sent[0]->getCc())->toBe([])
        ->and($sent[0]->getBcc())->toBe([])
        ->and($sent[0]->toString())->not->toContain('attacker@evil.test')
        ->and(json_encode(OutboundEmail::sole()->toArray()))->not->toContain('attacker@evil.test')
        ->and(json_encode(Activity::sole()->toArray()))->not->toContain('attacker@evil.test');
});

it('refuses another contact id of the organization without sending to anyone', function () {
    ($this->as)($this->mia);

    $page = Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->mountAction('sendEmail')
        ->setActionData(['subject' => 'Hi', 'message' => 'Body', 'contact_id' => $this->paul->id])
        ->callMountedAction();

    $page->assertNotified(Notification::make()->danger()->title('Email not sent')->body("This deal's contact changed while you were writing. Check the recipient and send again."));
    ($this->nothingWritten)();
    expect((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
});

it('refuses a malformed contact id as a form error, never a 500, and sends to nobody', function (mixed $forged) {
    ($this->as)($this->mia);

    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->mountAction('sendEmail')
        ->setActionData(['subject' => 'Hi', 'message' => 'Body', 'contact_id' => $forged])
        ->callMountedAction()
        ->assertHasActionErrors(['contact_id'])
        ->assertNotNotified();

    ($this->nothingWritten)();
    expect((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
})->with([
    'an array' => [['x']],
    'a word' => ['abc'],
    'a padded id' => [' 5 '],
]);

it('does not resolve a deal of another organization', function () {
    $foreign = Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'secret@globex.test'])->id]);
    ($this->as)($this->olga);

    $this->get(DealResource::getUrl('view', ['record' => $this->deal->id], tenant: $this->acme))->assertOk();
    $this->get(DealResource::getUrl('view', ['record' => $foreign->id], tenant: $this->acme))->assertNotFound();
    Livewire::test(ViewDeal::class, ['record' => $foreign->id])->assertNotFound();
    ($this->nothingWritten)();
});

it('keeps payloads typed as markup inert in the mail and in the deal feed', function (string $payload) {
    ($this->as)($this->mia);

    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Hi', 'message' => richTextDoc('Hello', $payload), 'contact_id' => $this->zoe->id])
        ->assertHasNoActionErrors();

    $html = dealAbuseSent()[0]->getHtmlBody();

    expect($html)
        ->not->toMatch('/<(script|svg|img)\b/i')
        ->not->toMatch('/<a\b[^>]*evil\.example/i')
        ->and(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))->toContain($payload);

    SecurityPayloads::assertHtmlIsInert(Livewire::test(DealActivityFeed::class, ['record' => $this->deal])->html(), $payload);
})->with(SecurityPayloads::xss());

it('logs a refused deal send with the deal id and without the address, subject, message or name', function () {
    ($this->as)($this->mia);
    $this->zoe->update(['do_not_email' => true]);
    $log = fakeSecurityLog();

    Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Secret subject', 'message' => 'Secret body', 'contact_id' => $this->zoe->id]);

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('contact_mail.refused')
        ->and($entries[0]['context'])->toMatchArray(['contact_id' => $this->zoe->id, 'deal_id' => $this->deal->id, 'reason' => 'suppressed', 'user_id' => $this->mia->id, 'organization_id' => $this->acme->id])
        ->and(array_keys($entries[0]['context']))->toEqualCanonicalizing(['contact_id', 'deal_id', 'reason', 'user_id', 'organization_id', 'ip'])
        ->and(json_encode($entries))->not->toContain('zoe@client.test')->not->toContain('Secret')->not->toContain('Zoé');
    ($this->nothingWritten)();
});

it('refuses a member removed while the modal was open', function () {
    ($this->as)($this->mia);
    $page = Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()])->mountAction('sendEmail');

    $this->acme->members()->updateExistingPivot($this->mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->mia->fresh());

    $page->setActionData(['subject' => 'Hi', 'message' => 'Body', 'contact_id' => $this->zoe->id])->callMountedAction();

    ($this->nothingWritten)();
    expect((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
});
