<?php

use App\Enums\OrganizationRole;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Support\GuardedRichEditor;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\Organization;
use App\Models\User;
use App\Support\Mail\EmailSignature;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/**
 * FEAT-192: a stored or forged signature never reaches the editor or the mail as live markup.
 */
const ESA_HOSTILE = '<p style="color:red">Mia<img src="https://t.test/p.gif"><script>alert(1)</script><a href="javascript:alert(1)">x</a></p>';

beforeEach(function () {
    config(['app.debug' => true]);
    $this->travelTo('2026-12-05 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->bob = User::factory()->onboardingCompleted()->create(['name' => 'Bob Member', 'email' => 'bob@example.com']);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->bob, ['role' => OrganizationRole::Member->value]);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);
});

test('forged raw html in the profile form is stored sanitised', function () {
    Livewire::test(EditProfile::class)
        ->set('data.email_signature', ESA_HOSTILE)
        ->call('save')
        ->assertHasNoFormErrors();

    $stored = $this->mia->fresh()->email_signature;

    expect($stored)->toContain('Mia')
        ->not->toContain('<script')
        ->not->toContain('<img')
        ->not->toContain('style=')
        ->not->toContain('javascript:');
});

test('a direct model write is sanitised by the mutator', function () {
    $this->mia->forceFill(['email_signature' => ESA_HOSTILE])->save();

    expect(DB::table('users')->where('id', $this->mia->id)->value('email_signature'))->toBe('<p>Mia<a rel="noopener noreferrer">x</a></p>');
});

test('an empty html signature written to the model is stored as null', function () {
    $this->mia->forceFill(['email_signature' => '<p></p>'])->save();

    expect(DB::table('users')->where('id', $this->mia->id)->value('email_signature'))->toBeNull();
});

test('a forged editor state never gives a 500 and saves no signature', function (mixed $forged) {
    $log = fakeSecurityLog();
    $this->mia->forceFill(['email_signature' => '<p>Ann</p>'])->save();

    $page = Livewire::test(EditProfile::class)
        ->set('data.email_signature', $forged)
        ->call('save');

    $forgedLines = collect(securityLogEntries($log))
        ->where('event', 'request.forged_value')
        ->where('context.guard', GuardedRichEditor::GUARD)
        ->values();

    expect($forgedLines)->toHaveCount(1)
        ->and($page->errors()->has('data.email_signature'))->toBeFalse()
        ->and($this->mia->fresh()->email_signature)->toBeNull();
})->with([
    'an integer' => 5,
    'a list' => [[1, 2]],
]);

test('payloads typed in the signature stay text in the mail', function (string $payload) {
    Livewire::test(EditProfile::class)
        ->set('data.email_signature', richTextDoc($payload))
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.subject', 'Hello')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $html = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage()->getHtmlBody();

    expect($html)->not->toContain('<script')
        ->not->toContain('<svg')
        ->not->toContain('<img')
        ->not->toContain('onerror=')
        ->not->toContain('href="https://evil.example')
        ->and(Activity::sole()->notes)->toContain($payload);
})->with(SecurityPayloads::xss());

test('another member\'s signature is never used', function () {
    $this->bob->forceFill(['email_signature' => '<p>Bob Secret</p>'])->save();

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['message' => '<p>Hello Zoé Martin,</p><p></p><p>Kind regards,<br>Mia Member</p>']);
});

test('a signature written around the mutator is sanitised again in the modal prefill', function (string $stored, string $closing) {
    DB::table('users')->where('id', $this->mia->id)->update(['email_signature' => $stored]);
    $this->actingAs($this->mia->fresh());

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['message' => '<p>Hello Zoé Martin,</p><p></p>'.$closing]);
})->with([
    'an image' => ['<p>Mia<img src="https://t.test/p.gif"></p>', '<p>Kind regards,</p><p>Mia</p>'],
    'a heading' => ['<h1>Mia</h1>', '<p>Kind regards,<br>Mia Member</p>'],
]);

test('a stored signature that is only markup falls back to the plain closing', function () {
    DB::table('users')->where('id', $this->mia->id)->update(['email_signature' => '<img src="https://t.test/p.gif">']);
    $this->actingAs($this->mia->fresh());

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->assertSchemaStateSet(['message' => '<p>Hello Zoé Martin,</p><p></p><p>Kind regards,<br>Mia Member</p>']);
});

test('a signature written around the mutator is sanitised again when a template is picked', function (string $stored, string $tail) {
    DB::table('users')->where('id', $this->mia->id)->update(['email_signature' => $stored]);
    $this->actingAs($this->mia->fresh());
    $template = EmailTemplate::factory()->create([
        'organization_id' => $this->acme->id,
        'subject' => 'Next steps',
        'body' => '<p>Thanks.</p>',
    ]);

    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.email_template_id', $template->id)
        ->assertSchemaStateSet(['message' => '<p>Thanks.</p>'.$tail]);
})->with([
    'an image' => ['<p>Mia<img src="https://t.test/p.gif"></p>', '<p></p><p>Mia</p>'],
    'a heading' => ['<h1>Mia</h1>', ''],
]);

test('the signature read for the modal is sanitised again and empty when nothing is left', function (string $stored, ?string $expected) {
    DB::table('users')->where('id', $this->mia->id)->update(['email_signature' => $stored]);

    expect(EmailSignature::of($this->mia->fresh()))->toBe($expected);
})->with([
    'a script around the mutator' => ['<p>Mia<script>alert(1)</script></p>', '<p>Mia</p>'],
    'a style and a javascript link' => [ESA_HOSTILE, '<p>Mia<a rel="noopener noreferrer">x</a></p>'],
    'only markup' => ['<script>alert(1)</script>', null],
    'an empty paragraph' => ['<p></p>', null],
]);
