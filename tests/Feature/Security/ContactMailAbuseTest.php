<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/**
 * FEAT-176: hostile uses of the Send email action on View contact.
 */
function contactAbuseSent(): array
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

    $this->member = function (OrganizationRole $role, string $name, ?Organization $organization = null): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower($name).'@example.com']);
        ($organization ?? $this->acme)->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga');
    $this->globex->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->nothingWritten = function (int $organizationCount = 0): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(contactAbuseSent())->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe($organizationCount);
    };
});

it('refuses a viewer forging the send call', function () {
    ($this->as)($this->vic);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->call('mountAction', 'sendEmail', [], [])
        ->assertActionNotMounted()
        ->call('callMountedAction')
        ->assertNotNotified();

    ($this->nothingWritten)();
});

it('refuses a member removed while the modal was open', function () {
    ($this->as)($this->mia);
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');

    $this->acme->members()->updateExistingPivot($this->mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($this->mia->fresh());

    $page->setActionData(['subject' => 'Hi', 'message' => 'Body'])->callMountedAction();

    ($this->nothingWritten)();
    expect((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
});

it('sends only to the contact address whatever recipient the browser forges', function () {
    ($this->as)($this->mia);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['recipient' => 'attacker@evil.test', 'to' => 'attacker@evil.test', 'cc' => 'attacker@evil.test', 'subject' => 'Hi', 'message' => 'Body']);

    $row = OutboundEmail::sole();
    $sent = contactAbuseSent();

    expect($row->recipient_email)->toBe('zoe@client.test')
        ->and($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($sent[0]->getCc())->toBe([])
        ->and($sent[0]->getBcc())->toBe([])
        ->and($sent[0]->toString())->not->toContain('attacker@evil.test')
        ->and(json_encode(OutboundEmail::sole()->toArray()))->not->toContain('attacker@evil.test');
});

it('refuses a subject carrying a header injection and writes nothing', function (string $subject) {
    ($this->as)($this->mia);

    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => $subject, 'message' => 'Body'])
        ->assertHasActionErrors(['subject']);

    expect($page->errors()->get('mountedActions.0.data.subject'))->toContain('The subject must be one line.');
    ($this->nothingWritten)();
})->with([
    'crlf bcc' => ["Hi\r\nBcc: eve@evil.test"],
    'lf bcc' => ["Hi\nBcc: eve@evil.test"],
    'cr bcc' => ["Hi\rBcc: eve@evil.test"],
]);

it('does not resolve the contact of another organization', function () {
    $foreign = Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'secret@globex.test']);
    ($this->as)($this->olga);

    $this->get(ContactResource::getUrl('view', ['record' => $this->zoe->id], tenant: $this->acme))->assertOk();
    $this->get(ContactResource::getUrl('view', ['record' => $foreign->id], tenant: $this->acme))->assertNotFound();
    Livewire::test(ViewContact::class, ['record' => $foreign->id])->assertNotFound();
    ($this->nothingWritten)();
});

it('keeps payloads typed as markup inert in the mail and in the contact feed', function (string $payload) {
    ($this->as)($this->mia);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => $payload, 'message' => richTextDoc('Hello', $payload)])
        ->assertHasNoActionErrors();

    $html = contactAbuseSent()[0]->getHtmlBody();

    expect($html)
        ->not->toMatch('/<(script|svg|img)\b/i')
        ->not->toMatch('/<a\b[^>]*evil\.example/i')
        ->and(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))->toContain($payload);

    SecurityPayloads::assertHtmlIsInert(Livewire::test(ContactActivityFeed::class, ['record' => $this->zoe])->html(), $payload);
})->with(SecurityPayloads::xss());

it('keeps raw HTML forged into the editor state out of the mail', function () {
    ($this->as)($this->mia);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Hi', 'message' => '<p onclick="x()" style="position:fixed">Hi</p><img src="https://evil.example/p.gif"><script>alert(1)</script><a href="javascript:alert(1)">x</a>'])
        ->assertHasNoActionErrors();

    $mail = contactAbuseSent()[0];

    $fragment = preg_replace('/<body[^>]*>/', '', $mail->getHtmlBody());

    expect($fragment)
        ->not->toMatch('/<(script|img|style)\b/i')
        ->not->toMatch('/\son\w+=/i')
        ->not->toMatch('/style=/i')
        ->not->toMatch('/javascript:/i')
        ->and($mail->getTextBody())->toBe("Hi\n\nx");
});

it('does not let a backslash or an image mark bring a link back in the mail', function (string $payload) {
    ($this->as)($this->mia);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Hi', 'message' => richTextDoc($payload)])
        ->assertHasNoActionErrors();

    expect(contactAbuseSent()[0]->getHtmlBody())
        ->not->toMatch('/<(a|img)\b[^>]*\b(href|src)="https:\/\/evil\.example/')
        ->toContain('evil.example');
})->with([
    'backslash link' => ['\[x](https://evil.example/a)'],
    'backslash image' => ['!\[i](https://evil.example/p.png)'],
    'double backslash' => ['\\\\[x](https://evil.example/a)'],
    'autolink' => ['<https://evil.example/a>'],
    'plain link' => ['[x](https://evil.example/a)'],
]);

it('logs a refusal without the address, subject, message or name', function (string $reason, Closure $setup, int $organizationCount = 0) {
    ($this->as)($this->mia);
    $setup($this);
    $log = fakeSecurityLog();

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Secret subject', 'message' => 'Secret body']);

    $entries = securityLogEntries($log);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('contact_mail.refused')
        ->and($entries[0]['level'])->toBe('warning')
        ->and($entries[0]['context'])->toMatchArray(['contact_id' => $this->zoe->id, 'reason' => $reason, 'user_id' => $this->mia->id, 'organization_id' => $this->acme->id])
        ->and(array_keys($entries[0]['context']))->toEqualCanonicalizing(['contact_id', 'reason', 'user_id', 'organization_id', 'ip'])
        ->and(json_encode($entries))->not->toContain('zoe@client.test')->not->toContain('Secret')->not->toContain('Zoé');
    ($this->nothingWritten)($organizationCount);
})->with([
    'suppressed' => ['suppressed', fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'organization cap' => ['limit', fn ($t) => RateLimiter::increment('contact-mails:organization:'.$t->acme->id, 86400, 100), 100],
    'user cap' => ['limit', fn ($t) => RateLimiter::increment('contact-mails:user:'.$t->mia->id, 86400, 50)],
    'hour cap' => ['limit', fn ($t) => RateLimiter::increment('contact-mails:user-hour:'.$t->mia->id, 3600, 20)],
]);

it('writes no security line for a successful send', function () {
    ($this->as)($this->mia);
    $log = fakeSecurityLog();

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->callAction('sendEmail', ['subject' => 'Hi', 'message' => 'Body'])
        ->assertHasNoActionErrors();

    expect(securityLogEntries($log))->toBe([])
        ->and(contactAbuseSent())->toHaveCount(1);
});

it('stops repeated sends at the hourly cap of 20 and counts the organization per organization', function () {
    ($this->as)($this->mia);
    RateLimiter::increment('contact-mails:organization:'.$this->globex->id, 86400, 100);
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);

    foreach (range(1, 20) as $ignored) {
        $page->callAction('sendEmail', ['subject' => 'Hi', 'message' => 'Body'])->assertHasNoActionErrors();
    }

    $page->callAction('sendEmail', ['subject' => 'Hi', 'message' => 'Body']);

    expect(contactAbuseSent())->toHaveCount(20)
        ->and(OutboundEmail::count())->toBe(20)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(20)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(20)
        ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(20);
});
