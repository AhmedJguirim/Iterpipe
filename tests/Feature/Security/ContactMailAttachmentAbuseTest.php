<?php

use App\Enums\OrganizationRole;
use App\Filament\Actions\SendContactEmailAction;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Contacts\ContactEmails;
use App\Support\Mail\ContactMailAttachments;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;

/**
 * FEAT-193: hostile uses of the attachments of the Send email action.
 */
function abuseSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function abuseStored(): array
{
    return Storage::disk('local')->allFiles(ContactMailAttachments::DIRECTORY);
}

function abuseTemporary(string $name, string $content): TemporaryUploadedFile
{
    $filename = Str::random(30).'-meta'.str_replace('/', '_', base64_encode($name)).'-.'.pathinfo($name, PATHINFO_EXTENSION);
    Storage::disk('tmp-for-tests')->put('livewire-tmp/'.$filename, $content);

    return TemporaryUploadedFile::createFromLivewire($filename);
}

function abuseForeignPath(int $organizationId): string
{
    return ContactMailAttachments::DIRECTORY.'/o'.$organizationId.'-'.strtolower((string) Str::ulid()).'.pdf';
}

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('tmp-for-tests');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->globex = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Globex']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->vic = User::factory()->onboardingCompleted()->create(['name' => 'Vic Viewer', 'email' => 'vic@example.com']);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->acme->members()->attach($this->vic, ['role' => OrganizationRole::Viewer->value]);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->log = fakeSecurityLog();

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->page = fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);

    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(abuseSent())->toBe([])
            ->and(abuseStored())->toBe([])
            ->and((int) RateLimiter::attempts('contact-mails:organization:'.$this->acme->id))->toBe(0)
            ->and((int) RateLimiter::attempts('contact-mails:user:'.$this->mia->id))->toBe(0);
    };

    $this->attach = function (array $files) {
        $page = ($this->page)()->mountAction('sendEmail')->setActionData(['subject' => 'Hi', 'message' => '<p>Body</p>']);

        foreach ($files as $key => $file) {
            $page->set('mountedActions.0.data.attachments.'.$key, $file);
        }

        return $page;
    };
});

it('refuses a file whose content does not match its name, writing and storing nothing', function (string $name, string $content, string $error) {
    $page = ($this->attach)(['a' => UploadedFile::fake()->createWithContent($name, $content)])->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.attachments'))->toBe([$error]);
    ($this->nothingWritten)();
})->with([
    'php named pdf' => ['quote.pdf', '<?php echo 1;', 'quote.pdf does not look like a .pdf file. Attach the original file.'],
    'html named txt' => ['notes.txt', '<html><body><script>alert(1)</script></body></html>', 'notes.txt does not look like a .txt file. Attach the original file.'],
    'an exe named png' => ['photo.png', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00".str_repeat("\0", 64).'PE'."\0\0", 'photo.png does not look like a .png file. Attach the original file.'],
    'a script named csv' => ['list.csv', "#!/bin/sh\nrm -rf /\n", 'list.csv does not look like a .csv file. Attach the original file.'],
    'a pdf named docx' => ['plan.docx', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n", 'plan.docx does not look like a .docx file. Attach the original file.'],
]);

it('refuses a forged attachments state, logging it and writing nothing', function (Closure $forge) {
    Storage::disk('local')->put($foreign = abuseForeignPath($this->globex->id), 'globex bytes');

    $page = ($this->page)()->mountAction('sendEmail')->setActionData(['subject' => 'Hi', 'message' => '<p>Body</p>']);
    $forge($page, $foreign);
    $page->callMountedAction();

    $forgedLines = collect(securityLogEntries($this->log))->where('event', 'request.forged_value');

    expect($page->errors()->get('mountedActions.0.data.attachments'))->toBe(['The attachments field contains a file path that is not permitted.'])
        ->and(abuseSent())->toBe([])
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk('local')->get($foreign))->toBe('globex bytes')
        ->and($forgedLines)->toHaveCount(1)
        ->and($forgedLines->first()['context']['guard'])->toBe('file_upload_path')
        ->and(json_encode(securityLogEntries($this->log)))->not->toContain($foreign);
})->with([
    'a path next to a real upload' => [function ($page, string $foreign) {
        $page->set('mountedActions.0.data.attachments.real', UploadedFile::fake()->createWithContent('quote.pdf', attachmentAbusePdf()))
            ->set('mountedActions.0.data.attachments.forged', $foreign);
    }],
    'a path alone' => [fn ($page, string $foreign) => $page->set('mountedActions.0.data.attachments.forged', $foreign)],
    'the whole state as a path' => [fn ($page, string $foreign) => $page->set('mountedActions.0.data.attachments', $foreign)],
    'the whole data as an array holding a path' => [fn ($page, string $foreign) => $page->set('mountedActions.0.data', ['subject' => 'Hi', 'message' => '<p>Body</p>', 'attachments' => ['x' => $foreign]])],
]);

function attachmentAbusePdf(): string
{
    return "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
}

it('refuses a non-file attachment reaching the server check and logs it without any path or name', function () {
    $contact = $this->zoe->refresh();

    SendContactEmailAction::send($contact, ['subject' => 'Hi', 'message' => '<p>Body</p>', 'attachments' => ['contact-mail-attachments/o1-secretname.pdf']]);

    $lines = collect(securityLogEntries($this->log))->where('event', 'contact_mail.refused')->values();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context'])->toMatchArray(['reason' => 'attachment', 'contact_id' => $contact->id])
        ->and(json_encode($lines))->not->toContain('secretname')->not->toContain('contact-mail-attachments');
    ($this->nothingWritten)();
});

it('tells the sender to attach the files again when the check refuses a non-file', function () {
    SendContactEmailAction::send($this->zoe->refresh(), ['subject' => 'Hi', 'message' => '<p>Body</p>', 'attachments' => ['x.pdf']]);

    $last = collect(sentFilamentNotificationData())->last();

    expect($last['title'])->toBe('Email not sent')
        ->and($last['body'])->toBe('Attach the files again.');
});

it('refuses at the service a file the form check would have refused, storing nothing', function () {
    $file = abuseTemporary('quote.pdf', '<?php echo 1;');

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', '<p>Body</p>', attachments: [$file]))
        ->toThrow(InvalidArgumentException::class, 'Invalid attachments.');

    ($this->nothingWritten)();
    expect($file->exists())->toBeTrue();
});

it('refuses a second submit of the same uploads', function () {
    $file = abuseTemporary('quote.pdf', attachmentAbusePdf());

    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', '<p>Body</p>', attachments: [$file]);

    expect($file->exists())->toBeFalse()
        ->and(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', '<p>Body</p>', attachments: [$file]))
        ->toThrow(InvalidArgumentException::class, 'Invalid attachments.')
        ->and(abuseSent())->toHaveCount(1)
        ->and(OutboundEmail::withoutGlobalScopes()->count())->toBe(1);
});

it('stores under server-built names whatever the client file is called', function () {
    app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', '<p>Body</p>', attachments: [abuseTemporary('../../../etc/cron.d/evil.pdf', attachmentAbusePdf())]);

    $mail = abuseSent()[0];

    expect($mail->getAttachments()[0]->getFilename())->toBe('evil.pdf')
        ->and(abuseStored())->toBe([]);
});

it('does not leave a stored file when queuing fails', function () {
    $file = abuseTemporary('quote.pdf', attachmentAbusePdf());
    OutboundEmail::creating(fn () => throw new RuntimeException('boom'));

    expect(fn () => app(ContactEmails::class)->queue($this->zoe, $this->mia, 'Hi', '<p>Body</p>', attachments: [$file]))->toThrow(RuntimeException::class);

    expect(abuseStored())->toBe([])
        ->and($file->exists())->toBeTrue();
});

it('never reads nor deletes a file of another organization named in a payload', function () {
    Storage::disk('local')->put($foreign = abuseForeignPath($this->globex->id), 'globex bytes');
    $row = OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'sender_id' => $this->mia->id, 'contact_id' => $this->zoe->id, 'recipient_email' => 'zoe@client.test']);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, null, [['path' => $foreign, 'name' => 'x.pdf', 'mime' => 'application/pdf']]));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_ATTACHMENT_MISSING)
        ->and(abuseSent())->toBe([])
        ->and(Storage::disk('local')->get($foreign))->toBe('globex bytes');
});

it('never attaches a path outside the attachment folder', function () {
    Storage::disk('local')->put('contact-imports/secret.csv', 'secret');
    $row = OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'sender_id' => $this->mia->id, 'contact_id' => $this->zoe->id, 'recipient_email' => 'zoe@client.test']);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, null, [['path' => 'contact-imports/secret.csv', 'name' => 'x.csv', 'mime' => 'text/csv']]));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_ATTACHMENT_MISSING)
        ->and(abuseSent())->toBe([])
        ->and(Storage::disk('local')->exists('contact-imports/secret.csv'))->toBeTrue();
});

it('keeps hostile file names as text in the headers, the notes and the feed', function () {
    $page = ($this->attach)([
        'a' => UploadedFile::fake()->createWithContent('<img src=x onerror=alert(1)>.pdf', attachmentAbusePdf()),
        'b' => UploadedFile::fake()->createWithContent("a\r\nBcc: x@evil.test.pdf", attachmentAbusePdf()),
    ])->callMountedAction()->assertHasNoActionErrors();

    $mail = abuseSent()[0];
    $names = collect($mail->getAttachments())->map->getFilename()->all();

    expect($names)->toBe(['<img src=x onerror=alert(1)>.pdf', 'aBcc: x@evil.test.pdf'])
        ->and($mail->getHeaders()->has('Bcc'))->toBeFalse()
        ->and($mail->getBcc())->toBe([])
        ->and(collect($mail->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(Activity::sole()->notes)->toContain('Attachments: <img src=x onerror=alert(1)>.pdf, aBcc: x@evil.test.pdf');

    $feed = Livewire::test(ContactActivityFeed::class, ['record' => $this->zoe]);

    expect($feed->html())->toContain('&lt;img src=x onerror=alert(1)&gt;.pdf')->not->toContain('<img src=x');
});

it('keeps a viewer out of Send email', function () {
    $this->actingAs($this->vic);
    Filament::setTenant($this->acme);

    ($this->page)()->assertActionHidden('sendEmail');
    ($this->nothingWritten)();
});
