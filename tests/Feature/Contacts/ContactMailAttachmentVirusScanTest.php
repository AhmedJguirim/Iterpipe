<?php

use App\Enums\OrganizationRole;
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
use App\Support\Mail\ContactMailAttachments;
use App\Support\Mail\ContactMailLimits;
use App\Support\Security\VirusScanner;
use App\Support\Security\VirusScanResult;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * FEAT-199: the Send email attachments are scanned by ClamAV after the mail limits are claimed. The scanner is a fake:
 * no test opens a real socket.
 */
final class VirusScannerFake extends VirusScanner
{
    /** @var list<string> */
    public array $scanned = [];

    /**
     * @param  Closure(string): VirusScanResult  $answer
     */
    public function __construct(private Closure $answer) {}

    public function scan(string $path): VirusScanResult
    {
        $this->scanned[] = $path;

        return ($this->answer)($path);
    }
}

function virusScanFake(Closure $answer): VirusScannerFake
{
    $fake = new VirusScannerFake($answer);
    app()->instance(VirusScanner::class, $fake);

    return $fake;
}

function virusScanPdf(): string
{
    return "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
}

function virusScanPng(): string
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function virusScanUpload(string $name, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

/**
 * @return list<string>
 */
function virusScanSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage())->values()->all();
}

/**
 * The uploads still waiting in Livewire's temporary folder, without their `.json` metadata files.
 *
 * @return list<string>
 */
function virusScanTemporaryUploads(): array
{
    return array_values(array_filter(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'), fn (string $file): bool => ! str_ends_with($file, '.json')));
}

/**
 * @return array{title: string, body: string, status: string}
 */
function virusScanLastNotification(): array
{
    $notifications = sentFilamentNotifications();
    $last = $notifications->last();

    return ['title' => (string) $last->getTitle(), 'body' => (string) $last->getBody(), 'status' => (string) $last->getStatus()];
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    config(['mail.from.address' => 'no-reply@iterpipe.test', 'security.antivirus.enabled' => true, 'security.antivirus.when_unavailable' => 'refuse']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->ada = User::factory()->onboardingCompleted()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->ada, ['role' => OrganizationRole::Admin->value]);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->initech->contacts()->attach([$this->zoe->id]);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'company_id' => $this->initech->id, 'title' => 'Website']);

    $this->log = fakeSecurityLog();

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->contactPage = fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);
    $this->dealPage = fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]);
    $this->companyPage = fn () => Livewire::test(EditCompany::class, ['record' => $this->initech->getRouteKey()]);

    $this->attach = function ($page, array $files, array $data = []) {
        $page->mountAction('sendEmail')->setActionData($data + ['subject' => 'Quote', 'message' => '<p>Body</p>']);

        foreach ($files as $key => $file) {
            $page->set('mountedActions.0.data.attachments.'.$key, $file);
        }

        return $page;
    };

    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(virusScanSentMessages())->toBe([])
            ->and(Storage::disk('local')->allFiles(ContactMailAttachments::DIRECTORY))->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(0);
    };
});

it('sends clean attachments after scanning each file once', function () {
    $fake = virusScanFake(fn () => VirusScanResult::clean());

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf()), 'b' => virusScanUpload('plan.png', virusScanPng())])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $notification = virusScanLastNotification();

    expect($fake->scanned)->toHaveCount(2)
        ->and($notification['title'])->toBe('Email sent')
        ->and(virusScanSentMessages())->toHaveCount(1)
        ->and(virusScanSentMessages()[0]->getAttachments())->toHaveCount(2)
        ->and(collect(securityLogEntries($this->log))->pluck('event')->all())->not->toContain('contact_mail.refused')
        ->and(collect(securityLogEntries($this->log))->pluck('event')->all())->not->toContain('contact_mail.attachment_not_scanned');
});

it('stops the email for an infected file, deletes that upload and gives the quota back', function () {
    $fake = virusScanFake(fn (string $path) => str_starts_with((string) file_get_contents($path), '%PDF') ? VirusScanResult::clean() : VirusScanResult::infected('Win.Test.EICAR_HDB-1'));

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf()), 'b' => virusScanUpload('plan.png', virusScanPng())])
        ->callMountedAction();

    $notification = virusScanLastNotification();
    $refused = collect(securityLogEntries($this->log))->where('event', 'contact_mail.refused')->values();

    expect($fake->scanned)->toHaveCount(2)
        ->and($notification['title'])->toBe('Email not sent')
        ->and($notification['status'])->toBe('danger')
        ->and($notification['body'])->toBe('plan.png looks like it contains a virus, so the email was not sent. Remove the file and try again.')
        ->and(virusScanTemporaryUploads())->toHaveCount(1)
        ->and(Storage::disk('tmp-for-tests')->get(virusScanTemporaryUploads()[0]))->toStartWith('%PDF')
        ->and($refused)->toHaveCount(1)
        ->and($refused[0]['context'])->toMatchArray(['reason' => 'virus', 'signature' => 'Win.Test.EICAR_HDB-1', 'contact_id' => $this->zoe->id])
        ->and(json_encode(securityLogEntries($this->log)))->not->toContain('plan.png');

    ($this->nothingWritten)();
});

it('stops at the first infected file and does not scan the rest', function () {
    $fake = virusScanFake(fn () => VirusScanResult::infected('Bad.One'));

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf()), 'b' => virusScanUpload('plan.png', virusScanPng())])
        ->callMountedAction();

    expect($fake->scanned)->toHaveCount(1)
        ->and(virusScanLastNotification()['body'])->toBe('quote.pdf looks like it contains a virus, so the email was not sent. Remove the file and try again.')
        ->and(virusScanTemporaryUploads())->toHaveCount(1);
});

it('shows a cleaned file name and never the signature when a file is infected', function () {
    virusScanFake(fn () => VirusScanResult::infected('Win.Test.EICAR_HDB-1'));

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload("evil\r\nBcc: x@y.test<b>.pdf", virusScanPdf())])
        ->callMountedAction();

    $notification = virusScanLastNotification();

    expect($notification['body'])->toBe('evilBcc: x@y.test&lt;b&gt;.pdf looks like it contains a virus, so the email was not sent. Remove the file and try again.')
        ->and($notification['body'])->not->toContain("\n")->not->toContain('EICAR');
});

it('handles a scanner that is down according to the setting', function (string $setting, bool $sent) {
    config(['security.antivirus.when_unavailable' => $setting]);
    $fake = virusScanFake(fn () => VirusScanResult::unavailable());

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())])->callMountedAction();

    $notification = virusScanLastNotification();
    $events = collect(securityLogEntries($this->log));

    expect($fake->scanned)->toHaveCount(1);

    if (! $sent) {
        expect($notification['title'])->toBe('Email not sent')
            ->and($notification['status'])->toBe('danger')
            ->and($notification['body'])->toBe('The virus scan of the attachments is not available right now, so the email was not sent. Try again in a few minutes, or send the email without attachments.')
            ->and($events->where('event', 'contact_mail.refused')->first()['context'])->toMatchArray(['reason' => 'scanner_unavailable'])
            ->and($events->where('event', 'contact_mail.refused')->first()['context'])->not->toHaveKey('signature')
            ->and($events->where('event', 'contact_mail.attachment_not_scanned'))->toHaveCount(0);
        ($this->nothingWritten)();

        return;
    }

    expect($notification['title'])->toBe('Email sent')
        ->and(virusScanSentMessages())->toHaveCount(1)
        ->and(virusScanSentMessages()[0]->getAttachments())->toHaveCount(1)
        ->and($events->where('event', 'contact_mail.attachment_not_scanned')->values())->toHaveCount(1)
        ->and($events->where('event', 'contact_mail.attachment_not_scanned')->first()['context'])->toMatchArray(['file_count' => 1])
        ->and($events->where('event', 'contact_mail.refused'))->toHaveCount(0);
})->with([
    'refuse' => ['refuse', false],
    'nonsense is refuse' => ['nonsense', false],
    'ALLOW in capitals is refuse' => ['ALLOW', false],
    'empty is refuse' => ['', false],
    'allow' => ['allow', true],
]);

it('under allow logs once for several files and stops scanning at the first unavailable answer', function () {
    config(['security.antivirus.when_unavailable' => 'allow']);
    $fake = virusScanFake(fn () => VirusScanResult::unavailable());

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf()), 'b' => virusScanUpload('plan.png', virusScanPng())])
        ->callMountedAction();

    $lines = collect(securityLogEntries($this->log))->where('event', 'contact_mail.attachment_not_scanned');

    expect($fake->scanned)->toHaveCount(1)
        ->and($lines)->toHaveCount(1)
        ->and($lines->first()['context'])->toMatchArray(['file_count' => 2])
        ->and(virusScanSentMessages()[0]->getAttachments())->toHaveCount(2);
});

it('does not scan a mail without attachments', function () {
    $fake = virusScanFake(fn () => throw new RuntimeException('The scanner must not be called.'));

    ($this->attach)(($this->contactPage)(), [], ['subject' => 'Hello'])->callMountedAction()->assertHasNoActionErrors();

    expect(virusScanLastNotification()['title'])->toBe('Email sent')
        ->and($fake->scanned)->toBe([])
        ->and(virusScanSentMessages())->toHaveCount(1);
});

it('does not scan, and logs nothing about a scan, when scanning is off', function () {
    config(['security.antivirus.enabled' => false]);
    $fake = virusScanFake(fn () => throw new RuntimeException('The scanner must not be called.'));

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())])->callMountedAction()->assertHasNoActionErrors();

    expect(virusScanLastNotification()['title'])->toBe('Email sent')
        ->and($fake->scanned)->toBe([])
        ->and(virusScanSentMessages()[0]->getAttachments())->toHaveCount(1)
        ->and(collect(securityLogEntries($this->log))->pluck('event')->all())->not->toContain('contact_mail.attachment_not_scanned');
});

it('treats a setting that is not exactly true as off', function (mixed $value) {
    config(['security.antivirus.enabled' => $value]);
    $fake = virusScanFake(fn () => throw new RuntimeException('The scanner must not be called.'));

    expect(ContactMailAttachments::scanProblem([virusScanUpload('quote.pdf', virusScanPdf())]))->toBeNull()
        ->and($fake->scanned)->toBe([]);
})->with([false, null, 'true', 1]);

it('checks the mail limit before the scan', function () {
    $fake = virusScanFake(fn () => throw new RuntimeException('The scanner must not be called.'));
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, ContactMailLimits::HOUR_SECONDS, ContactMailLimits::USER_PER_HOUR);

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())])->callMountedAction();

    expect(virusScanLastNotification()['title'])->toBe('Too many emails')
        ->and($fake->scanned)->toBe([])
        ->and(virusScanSentMessages())->toBe([])
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
});

it('gives the quota back on a refusal, so a following clean send is not limited', function () {
    $answers = [VirusScanResult::infected('Bad.One'), VirusScanResult::clean()];
    virusScanFake(function () use (&$answers) {
        return array_shift($answers);
    });
    RateLimiter::increment('contact-mails:user-hour:'.$this->mia->id, ContactMailLimits::HOUR_SECONDS, ContactMailLimits::USER_PER_HOUR - 1);

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())])->callMountedAction();

    expect(virusScanLastNotification()['title'])->toBe('Email not sent')
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(ContactMailLimits::USER_PER_HOUR - 1);

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())])->callMountedAction();

    expect(virusScanLastNotification()['title'])->toBe('Email sent')
        ->and(virusScanSentMessages())->toHaveCount(1);
});

it('does not give the new hour extra emails when the scan ends after the hour', function () {
    config(['mail.budget.daily' => 0, 'mail.budget.hourly' => 0]);
    Carbon::setTestNow('2026-12-18 12:30:00');
    virusScanFake(function () {
        Carbon::setTestNow('2026-12-18 13:30:01');
        ContactMailLimits::for($this->acme, $this->mia)->claim(20);

        return VirusScanResult::infected('Bad.One');
    });

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())])->callMountedAction();

    expect(virusScanLastNotification()['title'])->toBe('Email not sent')
        ->and(virusScanSentMessages())->toBe([])
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$this->mia->id))->toBe(20)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(20)
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('scans the same way on View deal and Edit company', function (string $role, string $page) {
    $this->actingAs($role === 'admin' ? $this->ada : $this->mia);
    Filament::setTenant($this->acme);
    $fake = virusScanFake(fn () => VirusScanResult::infected('Bad.One'));

    ($this->attach)(($this->{$page})(), ['a' => virusScanUpload('quote.pdf', virusScanPdf())], ['contact_id' => $this->zoe->id])->callMountedAction();

    expect($fake->scanned)->toHaveCount(1)
        ->and(virusScanLastNotification()['body'])->toBe('quote.pdf looks like it contains a virus, so the email was not sent. Remove the file and try again.')
        ->and(virusScanSentMessages())->toBe([])
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'member on View deal' => ['member', 'dealPage'],
    'admin on Edit company' => ['admin', 'companyPage'],
]);

it('does not scan anything that is not an upload', function () {
    $fake = virusScanFake(fn () => throw new RuntimeException('The scanner must not be called.'));

    expect(ContactMailAttachments::scanProblem(['contact-mail-attachments/o1-x.pdf', 5, null, ['a']]))->toBeNull()
        ->and($fake->scanned)->toBe([]);
});

it('hands the scanner the server path of the temporary upload, never the client name', function () {
    $fake = virusScanFake(fn () => VirusScanResult::clean());

    ($this->attach)(($this->contactPage)(), ['a' => virusScanUpload('..%2f..%2fetc%2fpasswd.pdf', virusScanPdf())])->callMountedAction();

    expect($fake->scanned)->toHaveCount(1)
        ->and($fake->scanned[0])->toStartWith(Storage::disk('tmp-for-tests')->path('livewire-tmp'))
        ->and($fake->scanned[0])->not->toContain('etc%2fpasswd');
});
