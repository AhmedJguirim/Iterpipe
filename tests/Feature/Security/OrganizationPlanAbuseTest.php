<?php

use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Filament\Pages\Tenancy\RegisterOrganization;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\ContactMailAttachments;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * FEAT-241: hostile scenarios for the organization plan: a stale modal, direct calls, a forged plan, a forged contact
 * id, a hidden Bcc in an address and operator output.
 */

const PLAN_REFUSAL = 'Your organization is on the free plan, so this email was not sent. Click Send email again to write it in your own mail app.';

function planAbuseNothingWritten(object $t): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(Mail::mailer()->getSymfonyTransport()->messages()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles(ContactMailAttachments::DIRECTORY))->toBe([])
        ->and((int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$t->mia->id))->toBe(0);
}

function planAbuseTemporary(string $name, string $content): TemporaryUploadedFile
{
    $filename = Str::random(30).'-meta'.str_replace('/', '_', base64_encode($name)).'-.'.pathinfo($name, PATHINFO_EXTENSION);

    Storage::disk('tmp-for-tests')->put('livewire-tmp/'.$filename, $content);

    return TemporaryUploadedFile::createFromLivewire($filename);
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    $this->travelTo('2026-12-04 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Globex']);

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner', 'email' => 'olga@example.com']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->acme->members()->attach($this->olga, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);

    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->company->contacts()->attach([$this->zoe->id, $this->paul->id]);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'company_id' => $this->company->id, 'title' => 'Website']);
    $this->greta = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Greta Globex', 'email' => 'greta@globex.test']);

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->switchToFree = fn () => Organization::query()->find($this->acme->id)->forceFill(['plan' => OrganizationPlan::Free])->save();

    $this->pageFor = fn (string $page) => match ($page) {
        'contact' => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]),
        'deal' => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]),
        'company' => Livewire::test(EditCompany::class, ['record' => $this->company->getRouteKey()]),
    };

    $this->dataFor = fn (string $page): array => ['subject' => 'Next steps', 'message' => '<p>Hi</p>']
        + ($page === 'deal' ? ['contact_id' => $this->zoe->id] : [])
        + ($page === 'company' ? ['contact_id' => $this->zoe->id] : []);

    ($this->as)($this->mia);
});

it('refuses a send from a modal opened while paid when the plan was switched to free before submit', function (string $page) {
    $log = fakeSecurityLog();

    $component = ($this->pageFor)($page)->mountAction('sendEmail')->setActionData(($this->dataFor)($page));

    ($this->switchToFree)();

    $component->callMountedAction();

    $component->assertNotified(Notification::make()->danger()->title('Email not sent')->body(PLAN_REFUSAL));

    $refusals = collect(securityLogEntries($log))->where('event', 'contact_mail.refused');
    $idKey = ['contact' => 'contact_id', 'deal' => 'deal_id', 'company' => 'company_id'][$page];

    expect($refusals)->toHaveCount(1)
        ->and($refusals->first()['context']['reason'])->toBe('plan')
        ->and($refusals->first()['context'])->toHaveKey($idKey);

    planAbuseNothingWritten($this);
})->with(['contact', 'deal', 'company']);

it('refuses a send with attachments from a stale modal and keeps the temporary upload', function () {
    $file = UploadedFile::fake()->createWithContent('quote.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");

    $component = ($this->pageFor)('contact')->mountAction('sendEmail')->setActionData(['subject' => 'Next steps', 'message' => '<p>Hi</p>']);
    $component->set('mountedActions.0.data.attachments.0', $file);

    ($this->switchToFree)();

    $component->callMountedAction();

    $component->assertNotified(Notification::make()->danger()->title('Email not sent')->body(PLAN_REFUSAL));
    planAbuseNothingWritten($this);
    expect(array_filter(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'), fn (string $f): bool => ! str_ends_with($f, '.json')))->not->toBeEmpty();
});

it('refuses a free member who calls the action with forged data and no button', function (string $page) {
    ($this->switchToFree)();
    $log = fakeSecurityLog();

    $component = ($this->pageFor)($page)->mountAction('sendEmail');
    $component->set('mountedActions.0.data', ['subject' => 'Forged', 'message' => '<p>Forged</p>', 'contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id]]);
    $component->call('callMountedAction');

    $component->assertNotified(Notification::make()->danger()->title('Email not sent')->body(PLAN_REFUSAL));

    expect(collect(securityLogEntries($log))->where('event', 'contact_mail.refused')->pluck('context.reason')->all())->toBe(['plan']);

    planAbuseNothingWritten($this);
})->with(['contact', 'deal', 'company']);

it('gives a field error and writes nothing for a forged contact id on the free company modal', function () {
    ($this->switchToFree)();

    $component = ($this->pageFor)('company')->mountAction('sendEmail');
    $component->set('mountedActions.0.data.contact_id', $this->greta->id);
    $component->call('callMountedAction');

    expect(sentFilamentNotificationData())->toBe([]);
    planAbuseNothingWritten($this);
});

it('refuses send, sendForContact, sendForDeal and sendForCompany called directly on a free organization', function () {
    ($this->switchToFree)();
    $log = fakeSecurityLog();
    $data = ['subject' => 'Direct', 'message' => '<p>Direct</p>', 'contact_id' => $this->zoe->id];

    $calls = [
        fn () => SendContactEmailAction::send($this->zoe, $data),
        fn () => SendContactEmailAction::send($this->zoe, $data, $this->deal, $this->company, [$this->paul]),
        fn () => SendContactEmailAction::sendForContact($this->zoe, $data),
        fn () => SendContactEmailAction::sendForDeal($this->deal, $data),
        fn () => SendContactEmailAction::sendForCompany($this->company, $data),
    ];

    foreach ($calls as $call) {
        $call();
    }

    expect(collect(securityLogEntries($log))->where('event', 'contact_mail.refused')->pluck('context.reason')->all())->toBe(array_fill(0, 5, 'plan'));

    planAbuseNothingWritten($this);
});

it('answers the plan refusal, not another one, when the forged data would fail an earlier check', function (string $call) {
    ($this->switchToFree)();

    match ($call) {
        'contact' => SendContactEmailAction::sendForContact($this->zoe, ['cc_contact_ids' => 'forged', 'subject' => 'x', 'message' => '<p>x</p>']),
        'deal' => SendContactEmailAction::sendForDeal($this->deal, ['contact_id' => $this->paul->id, 'cc_contact_ids' => 'forged']),
        'company' => SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->greta->id, 'cc_contact_ids' => 'forged']),
        'deleted company' => tap($this->company)->delete() && SendContactEmailAction::sendForCompany($this->company, ['contact_id' => $this->zoe->id]),
    };

    $notifications = sentFilamentNotificationData();

    expect($notifications)->toHaveCount(1)
        ->and($notifications[0]['body'])->toBe(PLAN_REFUSAL);

    planAbuseNothingWritten($this);
})->with(['contact', 'deal', 'company', 'deleted company']);

it('reads the plan fresh: a paid organization sends, the same call after the switch does not', function () {
    SendContactEmailAction::sendForContact($this->zoe, ['subject' => 'First', 'message' => '<p>Hi</p>']);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(1);

    ($this->switchToFree)();

    SendContactEmailAction::sendForContact($this->zoe, ['subject' => 'Second', 'message' => '<p>Hi</p>']);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(1);
});

it('refuses the queuing service on a free organization before any file is stored', function () {
    ($this->switchToFree)();
    $file = planAbuseTemporary('quote.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hello', '<p>Hi</p>', attachments: [$file]))
        ->toThrow(AuthorizationException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles(ContactMailAttachments::DIRECTORY))->toBe([])
        ->and(Storage::disk('tmp-for-tests')->exists('livewire-tmp/'.$file->getFilename()))->toBeTrue();
});

it('refuses the queuing service for a contact of a deleted organization', function () {
    $this->acme->delete();

    expect(fn () => app(ContactEmails::class)->queue($this->zoe->fresh(), $this->mia, 'Hello', '<p>Hi</p>'))
        ->toThrow(AuthorizationException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
});

it('does not show another organization\'s contact on the free company modal', function () {
    ($this->switchToFree)();

    $component = ($this->pageFor)('company')->mountAction('sendEmail');
    $component->set('mountedActions.0.data.contact_id', $this->greta->id);

    $component->assertMountedActionModalDontSeeHtml(['greta@globex.test', 'Greta', 'mailto:', 'Open my mail app']);
});

it('ignores a forged plan on the organization settings page and at registration', function () {
    ($this->as)($this->olga);
    $this->acme->forceFill(['plan' => OrganizationPlan::Free])->save();

    Livewire::test(EditOrganization::class)
        ->set('data.plan', 'paid')
        ->call('save');

    expect(Organization::query()->find($this->acme->id)->plan)->toBe(OrganizationPlan::Free);

    Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Forged Co'])
        ->set('data.plan', 'paid')
        ->call('register');

    expect(Organization::query()->where('name', 'Forged Co')->sole()->plan)->toBe(OrganizationPlan::Free);
});

it('gives a new organization the free plan although its creator owns a paid one', function () {
    ($this->as)($this->olga);

    Livewire::test(RegisterOrganization::class)
        ->fillForm(['name' => 'Another Co'])
        ->call('register')
        ->assertHasNoFormErrors();

    expect($this->acme->fresh()->isPaid())->toBeTrue()
        ->and(Organization::query()->where('name', 'Another Co')->sole()->isPaid())->toBeFalse();
});

it('puts no hidden Bcc in the free modal for an address with a question mark', function () {
    ($this->switchToFree)();
    $this->zoe->update(['email' => 'a?bcc=evil@client.test']);

    ($this->pageFor)('contact')->mountAction('sendEmail')
        ->assertMountedActionModalDontSeeHtml(['mailto:a?bcc', 'mailto:a?'])
        ->assertMountedActionModalSeeHtml('mailto:a%3Fbcc%3Devil@client.test');
});

it('prints an organization name with console tags and an escape character as literal text in the plan command', function () {
    $name = "<href=https://evil.test>Acme</>\e[2J";
    Organization::query()->whereKey($this->acme->id)->update(['name' => $name]);
    $output = new BufferedOutput(decorated: true);

    Artisan::call("organizations:set-plan {$this->acme->id} free", [], $output);
    $already = $output->fetch();
    Artisan::call("organizations:set-plan {$this->acme->id} free", [], $output);
    $again = $output->fetch();
    Artisan::call('organizations:set-plan', ['organization' => "<href=https://evil.test>x</>\e[2J", 'plan' => 'paid'], $output);
    $unknown = $output->fetch();

    $this->acme->delete();
    Artisan::call("organizations:set-plan {$this->acme->id} paid", [], $output);
    $deleted = $output->fetch();

    foreach ([$already, $again, $unknown, $deleted] as $text) {
        expect($text)->not->toContain("\e[2J")
            ->and($text)->not->toContain("\e]8;");
    }

    expect($again)->toContain('<href=https://evil.test>Acme</>[2J')
        ->and($unknown)->toContain('<href=https://evil.test>x</>[2J')
        ->and($deleted)->toContain('<href=https://evil.test>Acme</>[2J');
});
