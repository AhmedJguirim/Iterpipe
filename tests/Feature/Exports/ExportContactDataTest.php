<?php

use App\Enums\ActivityType;
use App\Enums\ExportFormat;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Jobs\ExportContactDataJob;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\Quote;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactDataExportWriter;
use App\Services\Contacts\ContactMerger;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-218: export everything held about one contact.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner']);
    $this->acme = Organization::factory()->timezone('Europe/Paris')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->ann = User::factory()->onboardingCompleted()->create(['name' => 'Ann Admin']);
    $this->acme->members()->attach($this->ann->id, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $nickname = CustomField::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Nickname', 'type' => 'text', 'unique' => false, 'order' => 1]);
    $this->ada = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'phone' => '+33 6 12 34 56 78',
        'custom_field_values' => [$nickname->key => 'Countess'],
    ]);
    $tag = Tag::factory()->for($this->acme)->create(['name' => 'VIP']);
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Analytical Engines']);
    $this->ada->tags()->attach($tag);
    $this->ada->companies()->attach($company);

    $this->activity = Activity::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->ada->id,
        'subject' => 'Call with Ada',
        'type' => ActivityType::Call,
    ]);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Send Ada the proposal']);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Old follow-up'])->delete();
    Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Engine for Ada', 'value' => 5000.00]);

    $this->sent = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'invoice_number' => 'INV-2026-0001', 'amount' => '1200.00', 'status' => InvoiceStatus::Sent]);
    $this->draft = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'invoice_number' => 'INV-DRAFT', 'amount' => '300.00', 'status' => InvoiceStatus::Draft]);
    InvoicePayment::factory()->create(['organization_id' => $this->acme->id, 'invoice_id' => $this->sent->id, 'kind' => InvoicePaymentKind::Payment, 'amount' => '200.00', 'paid_on' => '2026-12-01']);
    Invoice::factory()->billedToCompany($company)->create(['organization_id' => $this->acme->id, 'invoice_number' => 'INV-COMPANY-ONLY']);

    $this->adaQuote = Quote::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'quote_number' => 'Q-ADA-1', 'status' => QuoteStatus::Sent, 'amount' => '1200.00']);
    Quote::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'quote_number' => 'Q-ADA-DRAFT', 'status' => QuoteStatus::Draft]);
    Quote::factory()->billedToCompany($company)->create(['organization_id' => $this->acme->id, 'quote_number' => 'Q-COMPANY-ONLY']);

    $segment = Segment::factory()->for($this->acme)->published()->create(['name' => 'VIPs']);
    $segment->contacts()->attach($this->ada, ['created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00']);

    $this->grace = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Grace Hopper', 'email' => 'grace@example.test']);
    Activity::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->grace->id, 'subject' => 'Call with Grace']);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->grace->id, 'title' => 'Task of Grace']);
    Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->grace->id, 'title' => 'Deal of Grace']);
    $graceInvoice = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->grace->id, 'invoice_number' => 'INV-GRACE', 'status' => InvoiceStatus::Sent]);
    InvoicePayment::factory()->create(['organization_id' => $this->acme->id, 'invoice_id' => $graceInvoice->id, 'amount' => '77.00', 'reference' => 'grace-payment']);
    Quote::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->grace->id, 'quote_number' => 'Q-GRACE']);
    $this->grace->segments()->attach(Segment::factory()->for($this->acme)->published()->create(['name' => 'Graces only']));
    OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'kind' => OutboundEmailKind::Contact,
        'recipient_email' => 'ada@example.test', 'status' => OutboundEmailStatus::Sent, 'sent_at' => '2026-12-03 08:00:00', 'created_at' => '2026-12-03 07:59:00',
    ]);
    $graceMail = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id, 'contact_id' => $this->grace->id, 'kind' => OutboundEmailKind::Contact,
        'recipient_email' => 'grace@example.test', 'status' => OutboundEmailStatus::Sent, 'sent_at' => '2026-12-04 08:00:00', 'created_at' => '2026-12-04 07:59:00',
    ]);
    OutboundEmailCc::factory()->create([
        'organization_id' => $this->acme->id, 'outbound_email_id' => $graceMail->id, 'contact_id' => $this->ada->id,
        'recipient_email' => 'ada@example.test', 'dropped_reason' => OutboundEmail::REASON_SUPPRESSED,
    ]);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $globexAda = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    Activity::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'subject' => 'Globex call']);
    Quote::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'quote_number' => 'Q-GLOBEX']);

    $this->export = function (User $user, Contact $contact, string $format = 'xlsx') {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
        DatabaseNotification::query()->delete();
        Storage::disk('local')->deleteDirectory('exports');

        return Livewire::test(ViewContact::class, ['record' => $contact->id])->callAction('exportData', ['format' => $format]);
    };

    $this->storedPath = fn (): string => Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]);
    $this->sheetRows = fn (string $sheet): array => SimpleExcelReader::create(($this->storedPath)(), 'xlsx')->fromSheetName($sheet)->getRows()->all();
    $this->zipEntry = function (string $entry): string {
        $zip = new ZipArchive;
        $zip->open(($this->storedPath)());
        $contents = $zip->getFromName($entry);
        $zip->close();

        return (string) $contents;
    };
    $this->zipRows = function (string $entry): array {
        $temporary = tempnam(sys_get_temp_dir(), 'zip-entry').'.csv';
        file_put_contents($temporary, ($this->zipEntry)($entry));
        $rows = SimpleExcelReader::create($temporary, 'csv')->getRows()->all();
        unlink($temporary);

        return $rows;
    };
});

it('exports the personal data of a contact as Excel for the owner and an admin', function (string $who) {
    $log = fakeSecurityLog();

    ($this->export)($this->{$who}, $this->ada)->assertHasNoActionErrors();

    $files = Storage::disk('local')->files('exports');
    $path = ($this->storedPath)();

    expect($files)->toHaveCount(1)
        ->and(basename($path))->toMatch('/^contactdata-o'.$this->acme->id.'-u'.$this->{$who}->id.'-[A-Za-z0-9]{40}\.xlsx$/');

    $sheets = SimpleExcelReader::create($path, 'xlsx')->getSheetNames();
    $contactRows = ($this->sheetRows)('Contact');

    expect($sheets)->toBe(['Read me', 'Contact', 'Merged contacts', 'Activities', 'Tasks', 'Deals', 'Invoices', 'Payments', 'Quotes', 'Recurring invoices', 'Segments', 'Sent emails'])
        ->and($contactRows)->toHaveCount(1)
        ->and($contactRows[0]['id'])->toBe($this->ada->id)
        ->and($contactRows[0]['name'])->toBe('Ada Lovelace')
        ->and($contactRows[0]['email'])->toBe('ada@example.test')
        ->and($contactRows[0]['phone'])->toBe('+33 6 12 34 56 78')
        ->and($contactRows[0]['tags'])->toBe('VIP')
        ->and($contactRows[0]['company'])->toBe('Analytical Engines')
        ->and($contactRows[0]['Nickname'])->toBe('Countess')
        ->and(array_column(($this->sheetRows)('Activities'), 'subject'))->toBe(['Call with Ada'])
        ->and(array_column(($this->sheetRows)('Tasks'), 'title'))->toContain('Send Ada the proposal', 'Old follow-up')
        ->and(($this->sheetRows)('Tasks'))->toHaveCount(2)
        ->and(array_column(($this->sheetRows)('Deals'), 'title'))->toBe(['Engine for Ada'])
        ->and(array_column(($this->sheetRows)('Invoices'), 'number'))->toBe(['INV-2026-0001', 'INV-DRAFT'])
        ->and(array_column(($this->sheetRows)('Quotes'), 'number'))->toBe(['Q-ADA-1', 'Q-ADA-DRAFT'])
        ->and(($this->sheetRows)('Payments'))->toHaveCount(1)
        ->and((float) ($this->sheetRows)('Payments')[0]['amount'])->toBe(200.0)
        ->and(($this->sheetRows)('Merged contacts'))->toBe([]);

    $segments = ($this->sheetRows)('Segments');
    $emails = ($this->sheetRows)('Sent emails');

    expect($segments)->toHaveCount(1)
        ->and($segments[0]['name'])->toBe('VIPs')
        ->and($segments[0]['member since (Europe/Paris)'])->toBe('02-12-2026 11:00')
        ->and($emails)->toHaveCount(2)
        ->and($emails[0]['as'])->toBe('To')
        ->and($emails[0]['kind'])->toBe('Contact email')
        ->and($emails[0]['recipient email'])->toBe('ada@example.test')
        ->and($emails[0]['status'])->toBe('Sent')
        ->and($emails[0]['sent at (Europe/Paris)'])->toBe('03-12-2026 09:00')
        ->and($emails[1]['as'])->toBe('Cc')
        ->and($emails[1]['status'])->toBe('Not sent');

    $everything = '';
    foreach ($sheets as $sheet) {
        $everything .= json_encode(($this->sheetRows)($sheet));
    }

    expect($everything)->not->toContain('Call with Grace')->not->toContain('Globex call')->not->toContain('INV-COMPANY-ONLY')
        ->not->toContain('Task of Grace')->not->toContain('Deal of Grace')->not->toContain('INV-GRACE')->not->toContain('Q-GRACE')->not->toContain('Q-COMPANY-ONLY')->not->toContain('Q-GLOBEX')->not->toContain('grace-payment')->not->toContain('Graces only')
        ->and(($this->sheetRows)('Read me')[0]['Read me'])->toStartWith("Personal data held about contact #{$this->ada->id}, exported 08-12-2026 10:00 (Europe/Paris).");

    $notification = DatabaseNotification::where('notifiable_id', $this->{$who}->id)->sole();
    expect($notification->data['title'])->toBe('Export ready')
        ->and($notification->data['body'])->toBe('1 contact')
        ->and($notification->data['actions'][0]['url'])->toContain("name=contact-{$this->ada->id}-data-2026-12-08.xlsx");

    $entry = collect(securityLogEntries($log))->firstWhere('event', 'data.export_queued');

    expect($entry['context'])->toMatchArray(['list' => 'contact-data', 'format' => 'xlsx', 'rows' => 1, 'contact_id' => $this->ada->id])
        ->and(json_encode(securityLogEntries($log)))->not->toContain('Lovelace')->not->toContain('ada@example.test');
})->with(['owner' => 'olga', 'admin' => 'ann']);

it('exports a ZIP of twelve files for CSV and reads back the same contact row', function () {
    ($this->export)($this->olga, $this->ada, 'csv')->assertHasNoActionErrors();

    $zip = new ZipArchive;
    $zip->open(($this->storedPath)());
    $entries = collect(range(0, $zip->numFiles - 1))->map(fn (int $i): string => $zip->getNameIndex($i))->sort()->values()->all();
    $zip->close();

    $contactRow = ($this->zipRows)('contact.csv')[0];
    $notification = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole();

    expect(basename(($this->storedPath)()))->toEndWith('.zip')
        ->and($entries)->toBe(['README.txt', 'activities.csv', 'contact.csv', 'deals.csv', 'invoices.csv', 'merged-contacts.csv', 'payments.csv', 'quotes.csv', 'recurring-invoices.csv', 'segments.csv', 'sent-emails.csv', 'tasks.csv'])
        ->and(($this->zipEntry)('README.txt'))->toStartWith("Personal data held about contact #{$this->ada->id}, exported ")
        ->and(($this->zipEntry)('README.txt'))->toContain('quotes.csv: the quotes made out to the contact, drafts included.')
        ->and(strpos(($this->zipEntry)('README.txt'), 'quotes.csv:'))->toBeLessThan(strpos(($this->zipEntry)('README.txt'), 'segments.csv:'))
        ->and(($this->zipEntry)('README.txt'))->toContain('segments.csv: the segments the contact is in now.')
        ->not->toContain('Lovelace')
        ->and($contactRow['name'])->toBe('Ada Lovelace')
        ->and($contactRow['Nickname'])->toBe('Countess')
        ->and((int) $contactRow['id'])->toBe($this->ada->id)
        ->and($notification->data['actions'][0]['url'])->toContain("name=contact-{$this->ada->id}-data-2026-12-08.zip");

    $this->actingAs($this->olga)->get($notification->data['actions'][0]['url'])
        ->assertOk()
        ->assertHeader('Content-Type', 'application/zip')
        ->assertDownload("contact-{$this->ada->id}-data-2026-12-08.zip");
});

it('includes the contacts merged into a survivor, down a chain, with their merge snapshot', function () {
    $adaL = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.', 'email' => 'ada.l@example.test', 'phone' => '+33 6 99 99 99 99']);
    $aLovelace = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'A. Lovelace', 'email' => 'a.lovelace@example.test']);
    $merger = app(ContactMerger::class);
    $merger->merge($adaL, $aLovelace, [], $this->olga);
    $merger->merge($this->ada, $adaL, [], $this->olga);

    ($this->export)($this->olga, $this->ada)->assertHasNoActionErrors();

    $merged = ($this->sheetRows)('Merged contacts');

    expect($merged)->toHaveCount(2)
        ->and($merged[0]['name'])->toBe('A. Lovelace')
        ->and($merged[0]['merged into id'])->toBe($adaL->id)
        ->and($merged[1]['name'])->toBe('Ada L.')
        ->and($merged[1]['merged into id'])->toBe($this->ada->id)
        ->and($merged[1]['merged at (Europe/Paris)'])->toBe('08-12-2026 10:00')
        ->and($merged[1]['merge snapshot'])->toContain('+33 6 99 99 99 99')
        ->and(($this->sheetRows)('Contact')[0]['id'])->toBe($this->ada->id);
});

it('exports the rows still pointing at a merged-in contact with the survivor, and nothing of the others', function () {
    $adaL = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.']);
    app(ContactMerger::class)->merge($this->ada, $adaL, [], $this->olga);
    Activity::withoutEvents(fn () => Activity::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $adaL->id, 'subject' => 'Call with Ada L']));
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $adaL->id, 'title' => 'Task of Ada L']);
    Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $adaL->id, 'title' => 'Deal of Ada L']);
    OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id, 'contact_id' => $adaL->id, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'ada.l@example.test']);
    Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $adaL->id, 'invoice_number' => 'INV-ADAL', 'status' => InvoiceStatus::Sent]);
    Quote::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $adaL->id, 'quote_number' => 'Q-ADAL']);

    ($this->export)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect(array_column(($this->sheetRows)('Activities'), 'subject'))->toContain('Call with Ada', 'Call with Ada L')
        ->and(array_column(($this->sheetRows)('Tasks'), 'title'))->toContain('Task of Ada L')
        ->and(array_column(($this->sheetRows)('Deals'), 'title'))->toContain('Deal of Ada L')
        ->and(array_column(($this->sheetRows)('Invoices'), 'number'))->toContain('INV-ADAL')
        ->and(array_column(($this->sheetRows)('Quotes'), 'number'))->toContain('Q-ADAL')
        ->and(array_column(($this->sheetRows)('Sent emails'), 'recipient email'))->toContain('ada.l@example.test')
        ->and(json_encode(($this->sheetRows)('Activities')))->not->toContain('Call with Grace');
});

it('exports an archived contact', function () {
    $this->ada->delete();

    ($this->export)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect(($this->sheetRows)('Contact')[0]['name'])->toBe('Ada Lovelace')
        ->and(($this->sheetRows)('Tasks'))->toHaveCount(2)
        ->and(array_unique(array_column(($this->sheetRows)('Tasks'), 'contact')))->toBe(['Ada Lovelace'])
        ->and(array_unique(array_column(($this->sheetRows)('Tasks'), 'contact email')))->toBe(['ada@example.test'])
        ->and(($this->sheetRows)('Deals'))->toHaveCount(1)
        ->and(($this->sheetRows)('Deals')[0]['contact'])->toBe('Ada Lovelace')
        ->and(($this->sheetRows)('Deals')[0]['contact email'])->toBe('ada@example.test');
});

it('neutralises a formula in a field of a CSV export', function () {
    $this->activity->update(['subject' => '=HYPERLINK("http://x.test")']);

    ($this->export)($this->olga, $this->ada, 'csv')->assertHasNoActionErrors();

    expect(($this->zipRows)('activities.csv')[0]['subject'])->toBe('\'=HYPERLINK("http://x.test")');
});

it('never exports a quote of another organization that forges the id of the contact', function () {
    Quote::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->ada->id, 'quote_number' => 'Q-FORGED']);

    ($this->export)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect(array_column(($this->sheetRows)('Quotes'), 'number'))->toBe(['Q-ADA-1', 'Q-ADA-DRAFT']);
});

it('neutralises a formula in the notes of a quote in a CSV export', function () {
    $this->adaQuote->update(['notes' => '=HYPERLINK("http://x.test")']);

    ($this->export)($this->olga, $this->ada, 'csv')->assertHasNoActionErrors();

    $row = collect(($this->zipRows)('quotes.csv'))->firstWhere('number', 'Q-ADA-1');

    expect($row['notes'])->toBe('\'=HYPERLINK("http://x.test")');
});

it('names the quotes in the export modal', function () {
    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('exportData')
        ->assertMountedActionModalSee('invoices and payments, quotes, recurring invoices, segments and sent emails');
});

it('writes every part with its header even when the contact has nothing linked', function () {
    $solo = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Solo', 'email' => null]);

    ($this->export)($this->olga, $solo)->assertHasNoActionErrors();

    $sheets = SimpleExcelReader::create(($this->storedPath)(), 'xlsx')->getSheetNames();

    expect($sheets)->toHaveCount(12)
        ->and(($this->sheetRows)('Contact'))->toHaveCount(1);

    foreach (['Merged contacts', 'Activities', 'Tasks', 'Deals', 'Invoices', 'Payments', 'Quotes', 'Recurring invoices', 'Segments', 'Sent emails'] as $sheet) {
        expect(($this->sheetRows)($sheet))->toBe([])
            ->and(SimpleExcelReader::create(($this->storedPath)(), 'xlsx')->fromSheetName($sheet)->noHeaderRow()->getRows()->all())->toHaveCount(1);
    }
});

it('fails the job and frees the slot when the contact is gone or in another organization', function (string $case) {
    $id = $case === 'missing' ? 987654321 : Contact::withoutGlobalScopes()->where('organization_id', $this->globex->id)->value('id');

    ExportContactDataJob::dispatchSync([$id], $this->acme->id, $this->olga->id, 'xlsx', 'contact-1-data-2026-12-08.xlsx');
})->with(['missing', 'other organization'])->throws(RuntimeException::class, 'The contact of the export no longer exists.');

it('sends the "Export failed" notification for a contact that is gone', function () {
    $job = new ExportContactDataJob([987654321], $this->acme->id, $this->olga->id, 'xlsx', 'x.xlsx');
    $job->failed(new RuntimeException('x'));

    expect(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['title'])->toBe('Export failed')
        ->and(Storage::disk('local')->files('exports'))->toBe([]);
});

it('exports the recurring invoices made out to the contact and to those merged into it, by id', function () {
    $merged = Contact::factory()->mergedInto($this->ada)->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.']);
    $active = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $paused = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'paused_at' => '2026-12-01 10:00:00']);
    $stillOnMerged = recurringTemplate($this->acme, ['contact_id' => $merged->id]);
    recurringTemplate($this->acme, ['contact_id' => $this->grace->id, 'notes' => 'Grace notes']);
    recurringTemplate($this->acme, ['contact_id' => null, 'company_id' => Company::factory()->create(['organization_id' => $this->acme->id])->id, 'notes' => 'Company notes']);
    recurringTemplate($this->globex, ['contact_id' => $this->ada->id, 'notes' => 'Forged notes']);

    ($this->export)($this->olga, $this->ada)->assertHasNoActionErrors();

    $sheets = SimpleExcelReader::create(($this->storedPath)(), 'xlsx')->getSheetNames();
    $rows = ($this->sheetRows)('Recurring invoices');

    expect(array_slice($sheets, array_search('Quotes', $sheets, true), 3))->toBe(['Quotes', 'Recurring invoices', 'Segments'])
        ->and(array_column($rows, 'id'))->toBe([$active->id, $paused->id, $stillOnMerged->id])
        ->and(array_column($rows, 'state'))->toBe(['Active', 'Paused', 'Needs attention'])
        ->and(json_encode($rows))->not->toContain('Grace notes')->not->toContain('Company notes')->not->toContain('Forged notes');
});

it('puts the recurring invoices in the CSV ZIP with their line in the read me', function () {
    recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'notes' => '=HYPERLINK("http://x.test")']);

    ($this->export)($this->olga, $this->ada, 'csv')->assertHasNoActionErrors();

    expect(($this->zipRows)('recurring-invoices.csv'))->toHaveCount(1)
        ->and(($this->zipRows)('recurring-invoices.csv')[0]['notes'])->toBe('\'=HYPERLINK("http://x.test")')
        ->and(($this->zipEntry)('README.txt'))->toContain('recurring-invoices.csv: the recurring invoices (monthly templates) made out to the contact, paused and finished ones included.');
});

it('names the organization of the contact in the recurring invoices query, whatever tenant is in use', function () {
    $own = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    recurringTemplate($this->globex, ['contact_id' => $this->ada->id, 'notes' => 'Forged notes']);
    $contact = $this->ada->load(['tags', 'companies', 'owner']);
    Filament::setTenant($this->globex);
    $path = tempnam(sys_get_temp_dir(), 'contact-data').'.xlsx';

    (new ContactDataExportWriter('Europe/Paris', 'USD', collect()))->write($path, ExportFormat::Xlsx, $contact);

    $rows = SimpleExcelReader::create($path, 'xlsx')->fromSheetName('Recurring invoices')->getRows()->all();
    unlink($path);

    expect(array_column($rows, 'id'))->toBe([$own->id]);
});
