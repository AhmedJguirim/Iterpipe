<?php

use App\Enums\MailPriority;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Mail\ContactMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Support\Mail\ContactMailAttachments;
use App\Support\Mail\MailBudget;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;

/**
 * FEAT-193: files attached to the Send email of View contact, View deal and Edit company.
 */
function attachmentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

/**
 * A real PDF (sniffs as application/pdf) of the given size, or a small one.
 */
function attachmentPdf(int $bytes = 0): string
{
    return $bytes === 0 ? "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n" : str_pad("%PDF-1.4\n", $bytes, ' ');
}

function attachmentPng(): string
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function attachmentUpload(string $name, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

/**
 * @return list<string>
 */
function attachmentStoredFiles(): array
{
    return Storage::disk('local')->allFiles(ContactMailAttachments::DIRECTORY);
}

/**
 * The uploaded files still waiting in Livewire's temporary folder (its `.json` metadata files are not counted: Livewire's
 * own cleanup and `uploads:prune` remove them after a day).
 *
 * @return list<string>
 */
function attachmentTemporaryUploads(): array
{
    return array_values(array_filter(Storage::disk('tmp-for-tests')->allFiles('livewire-tmp'), fn (string $file): bool => ! str_ends_with($file, '.json')));
}

function attachmentNothingWritten(object $t): void
{
    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(attachmentMessages())->toBe([])
        ->and(attachmentStoredFiles())->toBe([])
        ->and((int) RateLimiter::attempts('contact-mails:organization:'.$t->acme->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user:'.$t->mia->id))->toBe(0)
        ->and((int) RateLimiter::attempts('contact-mails:user-hour:'.$t->mia->id))->toBe(0);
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
    $this->paul = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Paul Durand', 'email' => 'paul@client.test']);
    $this->initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech']);
    $this->initech->contacts()->attach([$this->zoe->id, $this->paul->id]);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'company_id' => $this->initech->id, 'title' => 'Website']);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->contactPage = fn () => Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()]);
    $this->dealPage = fn () => Livewire::test(ViewDeal::class, ['record' => $this->deal->getRouteKey()]);
    $this->companyPage = fn () => Livewire::test(EditCompany::class, ['record' => $this->initech->getRouteKey()]);

    $this->attach = function ($page, array $files, array $data = []) {
        $page->mountAction('sendEmail')->setActionData($data + ['subject' => 'Next steps', 'message' => '<p>Body</p>']);

        foreach ($files as $key => $file) {
            $page->set('mountedActions.0.data.attachments.'.$key, $file);
        }

        return $page;
    };
});

it('sends two real files from View contact, deletes them afterwards and names them in the note', function () {
    $pdf = attachmentPdf();
    $png = attachmentPng();

    $page = ($this->attach)(($this->contactPage)(), ['a' => attachmentUpload('quote.pdf', $pdf), 'b' => attachmentUpload('plan.png', $png)])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $page->assertNotified(Notification::make()->success()->title('Email sent')->body('It is on its way to zoe@client.test.'));

    $sent = attachmentMessages();
    $attachments = $sent[0]->getAttachments();

    expect(OutboundEmail::sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($sent)->toHaveCount(1)
        ->and($attachments)->toHaveCount(2)
        ->and($attachments[0]->getFilename())->toBe('quote.pdf')
        ->and($attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype())->toBe('application/pdf')
        ->and($attachments[0]->getBody())->toBe($pdf)
        ->and($attachments[1]->getFilename())->toBe('plan.png')
        ->and($attachments[1]->getMediaType().'/'.$attachments[1]->getMediaSubtype())->toBe('image/png')
        ->and($attachments[1]->getBody())->toBe($png)
        ->and(Activity::sole()->notes)->toBe("Body\n\nAttachments: quote.pdf, plan.png")
        ->and(attachmentStoredFiles())->toBe([])
        ->and(attachmentTemporaryUploads())->toBe([]);
});

it('names a client file safely', function (string $client, string $name) {
    expect(ContactMailAttachments::displayName($client))->toBe($name);
})->with([
    'quotes and capital extension' => ['Devis Zoé "final".PDF', 'Devis Zoé "final".pdf'],
    'path traversal' => ['../../etc/passwd.pdf', 'passwd.pdf'],
    'backslashes' => ['..\\..\\x.pdf', 'x.pdf'],
    'bidi override' => ["inv\u{202E}fdp.exe.pdf", 'invfdp.exe.pdf'],
    'header injection' => ["a\r\nBcc: x@evil.test.pdf", 'aBcc: x@evil.test.pdf'],
    'only an extension' => ['.pdf', 'attachment.pdf'],
    'only spaces and an extension' => ['   .pdf', 'attachment.pdf'],
    'too long' => [str_repeat('é', 150).'.pdf', str_repeat('é', 100).'.pdf'],
    'nul byte' => ["x\0y.pdf", 'xy.pdf'],
    'capital zip' => ['archive.ZIP', 'archive.zip'],
    'no extension' => ['README', 'README'],
    'odd extension characters' => ['a.p-d f', 'a.pdf'],
]);

it('sends the same files to the To contact and every Cc from Edit company, and to the contact from View deal', function () {
    $page = ($this->attach)(($this->companyPage)(), ['a' => attachmentUpload('quote.pdf', attachmentPdf())], ['contact_id' => $this->zoe->id, 'cc_contact_ids' => [$this->paul->id]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $sent = attachmentMessages();

    expect($sent)->toHaveCount(1)
        ->and(collect($sent[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and(collect($sent[0]->getCc())->map->getAddress()->all())->toBe(['paul@client.test'])
        ->and($sent[0]->getAttachments())->toHaveCount(1)
        ->and($sent[0]->getAttachments()[0]->getFilename())->toBe('quote.pdf')
        ->and(Activity::query()->withoutGlobalScopes()->orderBy('id')->pluck('notes')->all())->toBe(["Body\n\nAttachments: quote.pdf", "Body\n\nAttachments: quote.pdf"])
        ->and(attachmentStoredFiles())->toBe([]);

    ($this->attach)(($this->dealPage)(), ['a' => attachmentUpload('notes.txt', "Call on Monday\n")], ['contact_id' => $this->zoe->id])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $dealMail = attachmentMessages()[1];

    expect($dealMail->getAttachments()[0]->getFilename())->toBe('notes.txt')
        ->and($dealMail->getAttachments()[0]->getMediaType().'/'.$dealMail->getAttachments()[0]->getMediaSubtype())->toBe('text/plain')
        ->and(attachmentStoredFiles())->toBe([]);
});

it('changes nothing for a mail without attachments', function () {
    ($this->attach)(($this->contactPage)(), [])->callMountedAction()->assertHasNoActionErrors();

    expect(attachmentMessages()[0]->getAttachments())->toBe([])
        ->and(Activity::sole()->notes)->toBe('Body');
});

it('refuses a bad set of files with a message on the field and writes, counts and stores nothing', function (Closure $files, string $error) {
    $page = ($this->attach)(($this->contactPage)(), $files());
    $page->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.attachments'))->toBe([$error]);
    attachmentNothingWritten($this);
})->with([
    'six files' => [fn () => collect(range(1, 6))->mapWithKeys(fn (int $i) => ["f{$i}" => attachmentUpload("a{$i}.pdf", attachmentPdf())])->all(), 'You can attach at most 5 files.'],
    'an svg' => [fn () => ['a' => attachmentUpload('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')], ContactMailAttachments::typeMessage()],
    'a legacy xls' => [fn () => ['a' => attachmentUpload('old.xls', 'x')->mimeType('application/vnd.ms-excel')], 'old.xls cannot be attached. Attach a PDF, an image (PNG, JPEG, GIF or WebP), a Word, Excel or PowerPoint file (.docx, .xlsx, .pptx), an OpenDocument file (.odt, .ods), a CSV or a text file.'],
    'a file over 10 MB' => [fn () => ['a' => attachmentUpload('big.pdf', attachmentPdf(ContactMailAttachments::MAX_FILE_BYTES + 1))], 'big.pdf is larger than 10 MB.'],
    'two files over 15 MB together' => [fn () => ['a' => attachmentUpload('a.pdf', attachmentPdf(7_864_320)), 'b' => attachmentUpload('b.pdf', attachmentPdf(7_864_321))], 'The attachments are larger than 15 MB together. Remove some files or send them in separate emails.'],
    'an empty file' => [fn () => ['a' => attachmentUpload('empty.pdf', '')], 'empty.pdf is empty.'],
]);

it('refuses a zip and a macro document at the upload endpoint, so they never reach the field state', function (string $name, string $type) {
    $page = ($this->attach)(($this->contactPage)(), ['a' => attachmentUpload($name, 'PK')->mimeType($type)]);

    expect($page->errors()->get('mountedActions.0.data.attachments.a'))->toBe(['This file type is not accepted. Check the accepted types under the field.'])
        ->and(attachmentTemporaryUploads())->toBe([]);
})->with([
    'a zip' => ['archive.zip', 'application/zip'],
    'a macro docm' => ['macro.docm', 'application/vnd.ms-word.document.macroEnabled.12'],
]);

it('accepts the boundaries of the caps', function (Closure $files, array $names) {
    ($this->attach)(($this->contactPage)(), $files())->callMountedAction()->assertHasNoActionErrors();

    expect(collect(attachmentMessages()[0]->getAttachments())->map->getFilename()->all())->toBe($names)
        ->and(attachmentStoredFiles())->toBe([]);
})->with([
    'five files' => [fn () => collect(range(1, 5))->mapWithKeys(fn (int $i) => ["f{$i}" => attachmentUpload("a{$i}.pdf", attachmentPdf())])->all(), ['a1.pdf', 'a2.pdf', 'a3.pdf', 'a4.pdf', 'a5.pdf']],
    'exactly 10 MB' => [fn () => ['a' => attachmentUpload('ten.pdf', attachmentPdf(ContactMailAttachments::MAX_FILE_BYTES))], ['ten.pdf']],
    'exactly 15 MB together' => [fn () => ['a' => attachmentUpload('a.pdf', attachmentPdf(7_864_320)), 'b' => attachmentUpload('b.pdf', attachmentPdf(7_864_320))], ['a.pdf', 'b.pdf']],
]);

it('sends a Windows-1252 csv as text/csv', function () {
    ($this->attach)(($this->contactPage)(), ['a' => attachmentUpload('list.csv', "nom;ville\nZo\xe9;Montr\xe9al\n")])->callMountedAction()->assertHasNoActionErrors();

    $attachment = attachmentMessages()[0]->getAttachments()[0];

    expect($attachment->getFilename())->toBe('list.csv')
        ->and($attachment->getMediaType().'/'.$attachment->getMediaSubtype())->toBe('text/csv');
});

/**
 * A minimal zip that libmagic sniffs as an OOXML or OpenDocument file (entries in the order the sniffer looks for).
 *
 * @param  array<string, string>  $entries
 */
function attachmentZip(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }

    $zip->close();

    return (string) file_get_contents($path);
}

it('sends the other allowed types', function (string $name, string $content, string $type) {
    ($this->attach)(($this->contactPage)(), ['a' => attachmentUpload($name, $content)])->callMountedAction()->assertHasNoActionErrors();

    $attachment = attachmentMessages()[0]->getAttachments()[0];

    expect($attachment->getMediaType().'/'.$attachment->getMediaSubtype())->toBe($type);
})->with([
    'docx' => fn () => ['plan.docx', attachmentZip(['[Content_Types].xml' => '<Types/>', '_rels/.rels' => '<r/>', 'word/document.xml' => '<w/>']), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'xlsx' => fn () => ['sheet.xlsx', attachmentZip(['[Content_Types].xml' => '<Types/>', '_rels/.rels' => '<r/>', 'xl/workbook.xml' => '<w/>']), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    'pptx' => fn () => ['deck.pptx', attachmentZip(['[Content_Types].xml' => '<Types/>', '_rels/.rels' => '<r/>', 'ppt/presentation.xml' => '<w/>']), 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
    'odt' => fn () => ['letter.odt', attachmentZip(['mimetype' => 'application/vnd.oasis.opendocument.text']), 'application/vnd.oasis.opendocument.text'],
    'ods' => fn () => ['sheet.ods', attachmentZip(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet']), 'application/vnd.oasis.opendocument.spreadsheet'],
    'gif' => fn () => ['a.gif', base64_decode('R0lGODlhAQABAAAAACw='), 'image/gif'],
    'jpg' => fn () => ['a.jpg', (function (): string {
        ob_start();
        imagejpeg(imagecreatetruecolor(2, 2));

        return (string) ob_get_clean();
    })(), 'image/jpeg'],
]);

/**
 * An upload waiting in Livewire's temporary folder, as the field hands it to the action.
 */
function attachmentTemporary(string $name, string $content): TemporaryUploadedFile
{
    $filename = Str::random(30).'-meta'.str_replace('/', '_', base64_encode($name)).'-.'.pathinfo($name, PATHINFO_EXTENSION);

    Storage::disk('tmp-for-tests')->put('livewire-tmp/'.$filename, $content);

    return TemporaryUploadedFile::createFromLivewire($filename);
}

function attachmentStoredPath(int $organizationId, string $extension = 'pdf'): string
{
    return ContactMailAttachments::DIRECTORY.'/o'.$organizationId.'-'.strtolower((string) Str::ulid()).'.'.$extension;
}

/**
 * @param  list<string>  $paths
 * @return list<array{path: string, name: string, mime: string}>
 */
function attachmentPayload(array $paths): array
{
    return array_map(fn (string $path): array => ['path' => $path, 'name' => 'quote.pdf', 'mime' => 'application/pdf'], $paths);
}

function attachmentQueuedRow(object $t): OutboundEmail
{
    return OutboundEmail::factory()->create([
        'organization_id' => $t->acme->id,
        'sender_id' => $t->mia->id,
        'contact_id' => $t->zoe->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Contact,
        'recipient_email' => 'zoe@client.test',
    ]);
}

it('cancels a mail whose file disappeared before delivery and tells the sender', function () {
    $row = attachmentQueuedRow($this);
    $path = attachmentStoredPath($this->acme->id);

    Mail::queue(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, null, attachmentPayload([$path])));

    $data = $this->mia->notifications()->sole()->data;

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_ATTACHMENT_MISSING)
        ->and($data['title'])->toBe('Your email to Zoé Martin was not sent')
        ->and($data['body'])->toBe('An attachment was no longer available when the email was due to leave. Send it again with the files.')
        ->and(attachmentMessages())->toBe([])
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('deletes the stored files whenever the ledger row becomes final', function (Closure $case, ?OutboundEmailStatus $status) {
    $row = attachmentQueuedRow($this);
    $path = attachmentStoredPath($this->acme->id);
    Storage::disk('local')->put($path, attachmentPdf());
    $mail = new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, null, attachmentPayload([$path]));

    $case($this, $row, $mail);

    Storage::disk('local')->assertMissing($path);
    expect($status === null || $row->fresh()->status === $status)->toBeTrue();
})->with([
    'sent' => [function ($t, $row, $mail) {
        Mail::queue($mail);
    }, OutboundEmailStatus::Sent],
    'the contact was deleted' => [function ($t, $row, $mail) {
        $t->zoe->delete();
        Mail::queue($mail);
    }, OutboundEmailStatus::Cancelled],
    'the sender was removed' => [function ($t, $row, $mail) {
        $t->acme->members()->detach($t->mia->id);
        Mail::queue($mail);
    }, OutboundEmailStatus::Cancelled],
    'the row already left queued' => [function ($t, $row, $mail) {
        $row->update(['status' => OutboundEmailStatus::Sent]);
        Mail::queue($mail);
    }, OutboundEmailStatus::Sent],
    'after the last try' => [function ($t, $row, $mail) {
        $mail->failed(new RuntimeException('boom'));
    }, OutboundEmailStatus::Failed],
    'the budget is spent' => [function ($t, $row, $mail) {
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);
        Mail::queue($mail);
    }, OutboundEmailStatus::Cancelled],
]);

it('keeps the file while a transport error will be retried', function () {
    $row = attachmentQueuedRow($this);
    $path = attachmentStoredPath($this->acme->id);
    Storage::disk('local')->put($path, attachmentPdf());
    Mail::shouldReceive('mailer')->never();

    $mail = new ContactMail($row->id, $this->acme->id, 'Hi', 'Body', null, null, attachmentPayload([$path]));
    $mailer = Mockery::mock(Mailer::class);
    $mailer->shouldReceive('send')->andThrow(new RuntimeException('transport down'));

    expect(fn () => $mail->send($mailer))->toThrow(RuntimeException::class);

    Storage::disk('local')->assertExists($path);
    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Queued);
});

it('sends a payload queued before this feature with no attachment', function () {
    $row = attachmentQueuedRow($this);
    $payload = serialize(new ContactMail($row->id, $this->acme->id, 'Hi', 'Body'));
    $old = preg_replace('/s:\d+:"storedAttachments";a:0:\{\}/', '', $payload, -1, $removed);
    $old = preg_replace_callback('/\AO:(\d+):"App\\\\Mail\\\\ContactMail":(\d+):/', fn (array $m): string => 'O:'.$m[1].':"App\\Mail\\ContactMail":'.($m[2] - 1).':', $old);

    $mail = unserialize($old);

    expect($removed)->toBe(1)
        ->and($mail->storedAttachments)->toBe([]);

    Mail::queue($mail);

    expect(attachmentMessages())->toHaveCount(1)
        ->and(attachmentMessages()[0]->getAttachments())->toBe([])
        ->and($row->fresh()->status)->toBe(OutboundEmailStatus::Sent);
});

it('covers every accepted type of the attachments field with the upload endpoint allow-list', function () {
    $allowed = collect(config('livewire.temporary_file_upload.rules'))->first(fn (string $rule): bool => str_starts_with($rule, 'mimetypes:'));
    $allowedTypes = explode(',', substr($allowed, strlen('mimetypes:')));

    ($this->contactPage)()
        ->mountAction('sendEmail')
        ->assertSchemaComponentExists('attachments', 'mountedActionSchema0', function (FileUpload $field) use ($allowedTypes): bool {
            $covered = fn (string $type): bool => in_array($type, $allowedTypes, true) || in_array(strtok($type, '/').'/*', $allowedTypes, true);

            return $field->getAcceptedFileTypes() !== []
                && array_filter($field->getAcceptedFileTypes(), fn (string $type): bool => ! $covered($type)) === []
                && $field->getMaxFiles() === 5
                && $field->isMultiple()
                && ! $field->shouldStoreFiles();
        });
});

it('offers the field on all three pages', function () {
    foreach ([$this->contactPage, $this->dealPage, $this->companyPage] as $page) {
        $page()->mountAction('sendEmail')->assertSchemaComponentExists('attachments', 'mountedActionSchema0');
    }
});

it('only stores files the path guard accepts and deletes only those', function () {
    $own = attachmentStoredPath($this->acme->id);
    $foreign = attachmentStoredPath($this->globex->id);
    Storage::disk('local')->put($own, 'x');
    Storage::disk('local')->put($foreign, 'x');

    ContactMailAttachments::delete($this->acme->id, attachmentPayload([$own, $foreign, '../../.env', 'contact-mail-attachments/o'.$this->acme->id.'-../x.pdf']));

    Storage::disk('local')->assertMissing($own);
    Storage::disk('local')->assertExists($foreign);
    expect(ContactMailAttachments::isStoredPath($this->acme->id, $own))->toBeTrue()
        ->and(ContactMailAttachments::isStoredPath($this->acme->id, $own."\n"))->toBeFalse()
        ->and(ContactMailAttachments::isStoredPath($this->acme->id, $foreign))->toBeFalse()
        ->and(ContactMailAttachments::isStoredPath($this->acme->id, 'contact-mail-attachments/o'.$this->acme->id.'-'.str_repeat('a', 26).'.php'))->toBeFalse()
        ->and(ContactMailAttachments::isStoredPath($this->acme->id, 'x/'.$own))->toBeFalse();
});
