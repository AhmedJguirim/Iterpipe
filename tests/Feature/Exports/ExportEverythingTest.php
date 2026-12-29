<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ActivityType;
use App\Enums\ContactAttribute;
use App\Enums\ContactStatus;
use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\ImportMode;
use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Enums\TaskType;
use App\Filament\Pages\Tenancy\EditOrganization;
use App\Jobs\ExportContactsJob;
use App\Jobs\ProcessCompanyImportJob;
use App\Jobs\ProcessContactImportJob;
use App\Models\Activity;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\LostReason;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Models\Quote;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\ContactExportWriter;
use App\Services\Exports\OrganizationArchiveWriter;
use App\Services\RecurringInvoiceExportWriter;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\SimpleExcel\SimpleExcelReader;

/**
 * FEAT-221: one ZIP with a file per kind of record and a README, for the owner.
 * FEAT-222: and a `definitions/` folder of reference files.
 */
const EVERYTHING_RECORD_KINDS = ['contacts', 'companies', 'deals', 'tasks', 'activities', 'invoices', 'payments', 'quotes', 'catalog-items', 'recurring-invoices'];

const EVERYTHING_DEFINITION_KINDS = ['tags', 'company-types', 'contact-custom-fields', 'company-custom-fields', 'pipeline-stages', 'lost-reasons', 'segments', 'email-templates'];

function everythingSnapshot(Contact $contact): array
{
    return [
        'name' => $contact->name,
        'email' => $contact->email,
        'phone' => $contact->phone,
        'tags' => $contact->tags()->pluck('name')->sort()->values()->all(),
        'companies' => $contact->companies()->pluck('name')->sort()->values()->all(),
        'custom_field_values' => collect($contact->custom_field_values)->sortKeys()->all(),
    ];
}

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
    $region = CompanyCustomField::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Region', 'type' => 'text', 'unique' => false, 'order' => 1]);
    $this->ada = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'custom_field_values' => [$nickname->key => 'Countess'],
    ]);
    $this->engines = Company::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Analytical Engines',
        'custom_field_values' => [$region->key => 'North'],
    ]);
    $this->vip = Tag::factory()->for($this->acme)->create(['name' => 'VIP', 'color' => '#ff0000']);
    $this->ada->tags()->attach($this->vip);
    Tag::factory()->for($this->acme)->create(['name' => 'Old tag'])->delete();
    CompanyType::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Partner']);
    CompanyType::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Former'])->delete();
    CustomField::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Plan', 'type' => 'select', 'required' => true, 'unique' => false, 'order' => 2, 'options' => [['label' => 'Basic', 'value' => 'basic'], ['label' => 'Pro', 'value' => 'pro']]]);
    CustomField::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Legacy', 'type' => 'text', 'unique' => false, 'order' => 3])->delete();
    LostReason::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Too expensive']);
    LostReason::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Gone quiet'])->delete();
    $statusIsLead = fn (): SegmentConditionData => SegmentConditionData::make(SegmentConditionType::Attribute, ContactAttribute::Status->value, SegmentOperator::Is, ['value' => ContactStatus::Lead->value]);
    $hasNoTags = fn (): SegmentConditionData => SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasNoTags);
    Segment::factory()->for($this->acme)->published()->withRules([new SegmentRuleData('rule-1', 'Rule 1', [$statusIsLead()])])->create(['name' => 'Leads']);
    Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule 1', [SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasAnyOf, ['values' => [$this->vip->id]])]),
    ])->create([
        'name' => 'VIPs',
        'draft_rules' => [(new SegmentRuleData('rule-1', 'Rule 1', [$hasNoTags()]))->toArray()],
    ]);
    Segment::factory()->for($this->acme)->withRules([new SegmentRuleData('rule-1', 'Rule 1')])->create(['name' => 'Draft one']);
    EmailTemplate::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Welcome', 'subject' => 'Hello {{contact.first_name}}', 'body' => '<p>Hi {{contact.first_name}}</p>']);
    $this->ada->companies()->attach($this->engines);

    Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Old Lead'])->delete();
    Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Gone Ltd'])->delete();
    Contact::factory()->mergedInto($this->ada)->create(['organization_id' => $this->acme->id, 'name' => 'Babbage']);
    Contact::factory()->erased()->create(['organization_id' => $this->acme->id]);

    Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Engine for Ada']);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Send Ada the proposal']);
    Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Old follow-up'])->delete();
    Activity::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'Call with Ada', 'type' => ActivityType::Call]);
    $sent = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'invoice_number' => 'INV-2026-0001', 'amount' => '1200.00', 'status' => InvoiceStatus::Sent]);
    Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'invoice_number' => 'INV-DRAFT', 'amount' => '300.00', 'status' => InvoiceStatus::Draft]);
    InvoicePayment::factory()->create(['organization_id' => $this->acme->id, 'invoice_id' => $sent->id, 'kind' => InvoicePaymentKind::Payment, 'amount' => '200.00', 'paid_on' => '2026-12-01']);

    Quote::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'quote_number' => 'Q-2026-0001', 'status' => QuoteStatus::Sent]);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    Tag::factory()->for($this->globex)->create(['name' => 'Globex VIP']);
    CompanyType::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex type']);
    CustomField::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex field', 'type' => 'text', 'unique' => false]);
    CompanyCustomField::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex company field', 'type' => 'text', 'unique' => false]);
    LostReason::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex reason']);
    Segment::factory()->for($this->globex)->published()->create(['name' => 'Globex segment']);
    EmailTemplate::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex template']);
    $globexAda = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Ada', 'email' => 'ada@example.test']);
    $globexCompany = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Corp']);
    Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'title' => 'Globex deal']);
    Task::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'title' => 'Globex task']);
    Activity::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'subject' => 'Globex call']);
    $globexInvoice = Invoice::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'invoice_number' => 'INV-GLOBEX', 'status' => InvoiceStatus::Sent]);
    InvoicePayment::factory()->create(['organization_id' => $this->globex->id, 'invoice_id' => $globexInvoice->id, 'amount' => '77.00', 'reference' => 'globex-payment']);
    Quote::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $globexAda->id, 'quote_number' => 'Q-GLOBEX']);

    $this->export = function (string $format = 'csv') {
        DatabaseNotification::query()->delete();
        Storage::disk('local')->deleteDirectory('exports');

        return Livewire::test(EditOrganization::class)->callAction('exportEverything', ['format' => $format]);
    };

    $this->storedPath = fn (): string => Storage::disk('local')->path(Storage::disk('local')->files('exports')[0]);
    $this->zipEntry = function (string $entry): string {
        $zip = new ZipArchive;
        $zip->open(($this->storedPath)());
        $contents = $zip->getFromName($entry);
        $zip->close();

        return (string) $contents;
    };
    $this->zipRows = function (string $entry): array {
        $extension = pathinfo($entry, PATHINFO_EXTENSION);
        $temporary = tempnam(sys_get_temp_dir(), 'zip-entry').'.'.$extension;
        file_put_contents($temporary, ($this->zipEntry)($entry));
        $rows = SimpleExcelReader::create($temporary, $extension)->getRows()->all();
        unlink($temporary);

        return $rows;
    };
    $this->names = fn (array $rows, string $column): array => array_column($rows, $column);
});

it('gives the owner one ZIP with nineteen entries', function (string $format) {
    ($this->export)($format)->assertHasNoActionErrors();

    $zip = new ZipArchive;
    $zip->open(($this->storedPath)());
    $entries = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();

    $files = Storage::disk('local')->files('exports');
    $notification = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole();
    $url = $notification->data['actions'][0]['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $expected = ['README.txt'];
    foreach (EVERYTHING_RECORD_KINDS as $kind) {
        $expected[] = "{$kind}.{$format}";
    }
    foreach (EVERYTHING_DEFINITION_KINDS as $kind) {
        $expected[] = "definitions/{$kind}.{$format}";
    }

    expect($files)->toHaveCount(1)
        ->and($files[0])->toMatch('/^exports\/everything-o'.$this->acme->id.'-u'.$this->olga->id.'-[A-Za-z0-9]{40}\.zip$/')
        ->and($entries)->toBe($expected)
        ->and($entries)->toHaveCount(19)
        ->and($notification->data['title'])->toBe('Export ready')
        ->and($notification->data['body'])->toBe('9 records')
        ->and((int) $query['expires'])->toBe(now()->addHours(24)->getTimestamp())
        ->and($query['name'])->toBe('everything-2026-12-08.zip')
        ->and(($this->names)(($this->zipRows)("contacts.{$format}"), 'name'))->toBe(['Ada Lovelace'])
        ->and(($this->names)(($this->zipRows)("payments.{$format}"), 'id'))->toHaveCount(1);
})->with(['xlsx', 'csv']);

it('holds the live definitions of the organization in the definition files', function () {
    ($this->export)('csv');

    $tags = ($this->zipRows)('definitions/tags.csv');
    expect(array_keys($tags[0]))->toBe(['id', 'name', 'color'])
        ->and($tags)->toHaveCount(1)
        ->and($tags[0]['id'])->toBe((string) $this->vip->id)
        ->and($tags[0]['name'])->toBe('VIP')
        ->and($tags[0]['color'])->toBe('#ff0000')
        ->and(($this->names)(($this->zipRows)('definitions/company-types.csv'), 'name'))->toBe(['Partner']);

    $fields = ($this->zipRows)('definitions/contact-custom-fields.csv');
    expect(array_keys($fields[0]))->toBe(['id', 'key', 'name', 'type', 'options', 'required', 'unique', 'order'])
        ->and($fields)->toHaveCount(2)
        ->and(Arr::only($fields[0], ['name', 'type', 'options', 'required', 'unique', 'order']))->toBe(['name' => 'Nickname', 'type' => 'Text', 'options' => '', 'required' => 'No', 'unique' => 'No', 'order' => '1'])
        ->and(Arr::only($fields[1], ['name', 'type', 'options', 'required', 'unique', 'order']))->toBe(['name' => 'Plan', 'type' => 'Select (Dropdown)', 'options' => 'Basic; Pro', 'required' => 'Yes', 'unique' => 'No', 'order' => '2'])
        ->and($fields[1]['key'])->toBe(CustomField::forOrganization($this->acme->id)->where('name', 'Plan')->value('key'))
        ->and(($this->names)(($this->zipRows)('definitions/company-custom-fields.csv'), 'name'))->toBe(['Region'])
        ->and(($this->names)(($this->zipRows)('definitions/lost-reasons.csv'), 'name'))->toBe(['Too expensive']);

    $stages = ($this->zipRows)('definitions/pipeline-stages.csv');
    $positions = PipelineStage::forOrganization($this->acme->id)->orderBy('position')->pluck('position')->map(fn (int $position): string => (string) $position)->all();
    expect(array_keys($stages[0]))->toBe(['id', 'pipeline', 'position', 'name', 'type', 'win probability', 'color', 'automatic task', 'task type', 'task due after (days)'])
        ->and(array_map(fn (array $row): array => Arr::only($row, ['pipeline', 'name', 'type', 'win probability', 'color']), $stages))->toBe([
            ['pipeline' => 'Sales pipeline', 'name' => 'Lead', 'type' => 'Open', 'win probability' => '10', 'color' => 'Gray'],
            ['pipeline' => 'Sales pipeline', 'name' => 'Discovery', 'type' => 'Open', 'win probability' => '25', 'color' => 'Sky'],
            ['pipeline' => 'Sales pipeline', 'name' => 'Proposal Sent', 'type' => 'Open', 'win probability' => '50', 'color' => 'Yellow'],
            ['pipeline' => 'Sales pipeline', 'name' => 'Negotiating', 'type' => 'Open', 'win probability' => '75', 'color' => 'Orange'],
            ['pipeline' => 'Sales pipeline', 'name' => 'Won', 'type' => 'Won', 'win probability' => '100', 'color' => 'Green'],
            ['pipeline' => 'Sales pipeline', 'name' => 'Lost', 'type' => 'Lost', 'win probability' => '0', 'color' => 'Gray'],
        ])
        ->and(array_column($stages, 'position'))->toBe($positions);

    $templates = ($this->zipRows)('definitions/email-templates.csv');
    $template = EmailTemplate::forOrganization($this->acme->id)->sole();
    expect(array_keys($templates[0]))->toBe(['id', 'name', 'subject', 'body'])
        ->and($templates)->toHaveCount(1)
        ->and($templates[0]['name'])->toBe('Welcome')
        ->and($templates[0]['subject'])->toBe('Hello {{contact.first_name}}')
        ->and($templates[0]['body'])->toBe($template->body)
        ->and($template->body)->toContain('{{contact.first_name}}');

    $dump = '';
    foreach (EVERYTHING_DEFINITION_KINDS as $kind) {
        $dump .= ($this->zipEntry)("definitions/{$kind}.csv");
    }
    expect($dump)->not->toContain('Globex')->not->toContain('Old tag')->not->toContain('Former')->not->toContain('Legacy')->not->toContain('Gone quiet');
});

it('writes the segment rules as sentences', function () {
    ($this->export)('csv');

    $rows = ($this->zipRows)('definitions/segments.csv');

    expect(array_keys($rows[0]))->toBe(['id', 'name', 'status', 'published rules', 'rules being edited'])
        ->and(array_map(fn (array $row): array => Arr::except($row, ['id']), $rows))->toBe([
            ['name' => 'Leads', 'status' => 'Published', 'published rules' => 'Rule 1: If the contact Status is Lead', 'rules being edited' => ''],
            ['name' => 'VIPs', 'status' => 'Unsaved changes', 'published rules' => 'Rule 1: If the contact has any of VIP', 'rules being edited' => 'Rule 1: If the contact has no tags'],
            ['name' => 'Draft one', 'status' => 'Not published', 'published rules' => '', 'rules being edited' => 'Rule 1: (no conditions)'],
        ]);
});

it('joins several rules with OR and several conditions with and', function () {
    Segment::query()->delete();
    Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule 1', [SegmentConditionData::make(SegmentConditionType::Attribute, ContactAttribute::Status->value, SegmentOperator::Is, ['value' => ContactStatus::Lead->value])]),
        new SegmentRuleData('rule-2', 'Rule 2', [SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasNoTags)]),
    ])->create(['name' => 'Two rules']);
    Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'Rule 1', [
            SegmentConditionData::make(SegmentConditionType::Attribute, ContactAttribute::Status->value, SegmentOperator::Is, ['value' => ContactStatus::Lead->value]),
            SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasNoTags),
        ]),
    ])->create(['name' => 'Two conditions']);

    ($this->export)('csv');

    expect(array_column(($this->zipRows)('definitions/segments.csv'), 'published rules'))->toBe([
        'Rule 1: If the contact Status is Lead OR Rule 2: If the contact has no tags',
        'Rule 1: If the contact Status is Lead and If the contact has no tags',
    ]);
});

it('writes the automatic task of each stage and leaves the cells of the others empty', function (string $format) {
    pipelineStageNamed($this->acme->id, 'Lead')->update(['task_type' => TaskType::Call, 'task_due_in_days' => 9]);
    pipelineStageNamed($this->acme->id, 'Proposal Sent')->update(['task_title' => 'Send the proposal', 'task_type' => TaskType::FollowUp, 'task_due_in_days' => 5]);

    ($this->export)($format);

    $rows = collect(($this->zipRows)("definitions/pipeline-stages.{$format}"));
    $taskCells = $rows->keyBy('name')->map(fn (array $row): array => [$row['automatic task'], $row['task type'], $row['task due after (days)']]);

    expect(array_keys($rows->first()))->toBe(['id', 'pipeline', 'position', 'name', 'type', 'win probability', 'color', 'automatic task', 'task type', 'task due after (days)'])
        ->and($taskCells->get('Proposal Sent'))->toBe(['Send the proposal', 'Follow-up', $format === 'xlsx' ? 5 : '5'])
        ->and($taskCells->except('Proposal Sent')->values()->all())->toBe(array_fill(0, 5, ['', '', '']));
})->with(['csv', 'xlsx']);

it('keeps the integer of a number in the xlsx definitions', function () {
    ($this->export)('xlsx');

    $lead = collect(($this->zipRows)('definitions/pipeline-stages.xlsx'))->firstWhere('name', 'Lead');

    expect($lead['win probability'])->toBe(10)
        ->and($lead['position'])->toBeInt();
});

it('keeps the rows of the list exports: the same columns, only the live rows of the organization', function () {
    ($this->export)('csv');

    $contacts = ($this->zipRows)('contacts.csv');
    $headers = (new ContactExportWriter(CustomField::forOrganization($this->acme->id)->orderBy('order')->get()))->headers(ExportFormat::Csv);

    expect(array_keys($contacts[0]))->toBe($headers)
        ->and(array_keys($contacts[0])[0])->toBe('id')
        ->and($contacts)->toHaveCount(1)
        ->and($contacts[0]['name'])->toBe('Ada Lovelace')
        ->and($contacts[0]['Nickname'])->toBe('Countess')
        ->and($contacts[0]['tags'])->toBe('VIP');

    $companies = ($this->zipRows)('companies.csv');
    expect($companies)->toHaveCount(1)
        ->and($companies[0]['name'])->toBe('Analytical Engines')
        ->and($companies[0]['Region'])->toBe('North');

    expect(($this->names)(($this->zipRows)('tasks.csv'), 'title'))->toBe(['Send Ada the proposal'])
        ->and(($this->names)(($this->zipRows)('deals.csv'), 'title'))->toBe(['Engine for Ada'])
        ->and(($this->names)(($this->zipRows)('activities.csv'), 'subject'))->toBe(['Call with Ada'])
        ->and(($this->names)(($this->zipRows)('invoices.csv'), 'number'))->toBe(['INV-2026-0001', 'INV-DRAFT'])
        ->and(($this->zipRows)('payments.csv'))->toHaveCount(1)
        ->and(($this->names)(($this->zipRows)('quotes.csv'), 'number'))->toBe(['Q-2026-0001']);

    $dump = ($this->zipEntry)('contacts.csv').($this->zipEntry)('companies.csv').($this->zipEntry)('payments.csv').($this->zipEntry)('invoices.csv').($this->zipEntry)('quotes.csv');

    expect($dump)->not->toContain('Globex')->not->toContain('Old Lead')->not->toContain('Gone Ltd')->not->toContain('Babbage')
        ->not->toContain('Erased contact')->not->toContain('globex-payment')->not->toContain('INV-GLOBEX')->not->toContain('Q-GLOBEX');
});

it('writes the README with the frozen time, the ids and no name', function () {
    ($this->export)('csv');

    $lines = explode("\n", ($this->zipEntry)('README.txt'));

    expect($lines[0])->toBe("Export of organization #{$this->acme->id}, made 08-12-2026 10:00 (Europe/Paris).")
        ->and($lines[1])->toBe('')
        ->and($lines[2])->toBe('contacts.csv: the contacts, with their tags, companies and custom fields. Re-import it with Contacts > Import Excel.')
        ->and($lines[3])->toBe('companies.csv: the companies, with their address, type and custom fields. Re-import it with Companies > Import Excel.')
        ->and($lines[4])->toBe('deals.csv: the deals of the pipeline.')
        ->and($lines[5])->toBe('tasks.csv: the tasks.')
        ->and($lines[6])->toBe('activities.csv: the activities (calls, meetings, notes, emails).')
        ->and($lines[7])->toStartWith('invoices.csv: the invoices, drafts included, with their amount in ')
        ->and($lines[8])->toBe('payments.csv: the payments and refunds of those invoices.')
        ->and($lines[9])->toBe('quotes.csv: the quotes, drafts included, with the invoice each one was converted to.')
        ->and($lines[10])->toBe('catalog-items.csv: the products and services of the catalog, with their price in '.$this->acme->currencyCode().'.')
        ->and($lines[11])->toBe('recurring-invoices.csv: the recurring invoices (monthly templates), with the total of one invoice of each.')
        ->and($lines[12])->toBe('')
        ->and($lines[13])->toBe('The definitions folder shows how the organization is set up. Its files are for reference: they cannot be imported.')
        ->and($lines[14])->toBe('definitions/tags.csv: the tags.')
        ->and($lines[15])->toBe('definitions/company-types.csv: the company types.')
        ->and($lines[16])->toBe('definitions/contact-custom-fields.csv: the custom fields of contacts, with their type, options and whether they are required or unique.')
        ->and($lines[17])->toBe('definitions/company-custom-fields.csv: the custom fields of companies, the same way.')
        ->and($lines[18])->toBe('definitions/pipeline-stages.csv: the stages of the pipeline, in board order, with their win probability and the task created when a deal enters them.')
        ->and($lines[19])->toBe('definitions/lost-reasons.csv: the reasons a deal can be lost.')
        ->and($lines[20])->toBe('definitions/segments.csv: the segments and their rules, written as sentences.')
        ->and($lines[21])->toBe('definitions/email-templates.csv: the email templates, with their message as HTML.')
        ->and($lines[22])->toBe('')
        ->and($lines[23])->toBe('Archived (deleted) contacts, companies, tasks, catalog items, tags, company types, custom fields and lost reasons are not included.')
        ->and($lines[24])->toBe('Timestamps are in the organization\'s timezone, named in each header. Calendar dates are not shifted.')
        ->and($lines)->toHaveCount(26)
        ->and($lines[25])->toBe('')
        ->and(($this->zipEntry)('README.txt'))->not->toContain('Acme')->not->toContain('Ada')->not->toContain('Olga');
});

it('writes nineteen entries with their header row only for an organization with nothing', function () {
    $empty = Organization::factory()->create(['name' => 'Empty']);
    $empty->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    Filament::setTenant($empty);

    ($this->export)('csv')->assertHasNoActionErrors();

    foreach (EVERYTHING_RECORD_KINDS as $kind) {
        expect(($this->zipRows)("{$kind}.csv"))->toBe([])
            ->and(trim(($this->zipEntry)("{$kind}.csv"), "\xEF\xBB\xBF \n"))->toContain(',');
    }

    foreach (array_diff(EVERYTHING_DEFINITION_KINDS, ['pipeline-stages']) as $kind) {
        expect(($this->zipRows)("definitions/{$kind}.csv"))->toBe([])
            ->and(trim(($this->zipEntry)("definitions/{$kind}.csv"), "\xEF\xBB\xBF \n"))->toContain('name');
    }

    expect(array_column(($this->zipRows)('definitions/pipeline-stages.csv'), 'name'))->toBe(['Lead', 'Discovery', 'Proposal Sent', 'Negotiating', 'Won', 'Lost'])
        ->and(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['body'])->toBe('0 records');
});

it('neutralises a formula in a contact name', function () {
    $this->ada->update(['name' => '=HYPERLINK("http://x.test")']);

    ($this->export)('csv');

    expect(($this->zipRows)('contacts.csv')[0]['name'])->toBe('\'=HYPERLINK("http://x.test")');
});

it('gives back contacts and companies that import again with no change', function () {
    $contacts = fn (): array => Contact::forOrganization($this->acme->id)->orderBy('id')->get()->mapWithKeys(fn (Contact $contact): array => [$contact->id => everythingSnapshot($contact)])->all();
    $companies = fn (): array => Company::forOrganization($this->acme->id)->orderBy('id')->get()->mapWithKeys(fn (Company $company): array => [$company->id => $company->only(['name', 'website', 'phone', 'custom_field_values'])])->all();
    $beforeContacts = $contacts();
    $beforeCompanies = $companies();

    ($this->export)('csv');
    Storage::disk('local')->put('contact-imports/everything.csv', ($this->zipEntry)('contacts.csv'));
    Storage::disk('local')->put('company-imports/everything.csv', ($this->zipEntry)('companies.csv'));
    DatabaseNotification::query()->delete();

    ProcessContactImportJob::dispatchSync('contact-imports/everything.csv', $this->acme->id, $this->olga->id, ImportMode::UpdateOnly);
    ProcessCompanyImportJob::dispatchSync('company-imports/everything.csv', $this->acme->id, $this->olga->id, ImportMode::UpdateOnly);

    $bodies = DatabaseNotification::where('notifiable_id', $this->olga->id)->pluck('data')->pluck('body')->all();

    expect($bodies)->toHaveCount(2)
        ->and($bodies[0])->toStartWith('Created: 0 | Updated: 1 | Failed: 0')
        ->and($bodies[1])->toStartWith('Created: 0 | Updated: 1 | Failed: 0')
        ->and($contacts())->toEqual($beforeContacts)
        ->and($companies())->toEqual($beforeCompanies);
});

it('logs the queued archive with the real row count and no name', function () {
    $log = fakeSecurityLog();

    ($this->export)('csv');

    $line = collect(securityLogEntries($log))->firstWhere('event', 'data.export_queued');
    $expected = Contact::forOrganization($this->acme->id)->count() + Company::forOrganization($this->acme->id)->count()
        + Deal::forOrganization($this->acme->id)->count() + Task::forOrganization($this->acme->id)->count()
        + Activity::forOrganization($this->acme->id)->count() + Invoice::forOrganization($this->acme->id)->count()
        + InvoicePayment::forOrganization($this->acme->id)->count() + Quote::forOrganization($this->acme->id)->count();

    expect($line['context']['list'])->toBe('everything')
        ->and($line['context']['format'])->toBe('csv')
        ->and($line['context']['rows'])->toBe($expected)
        ->and($line['context']['rows'])->toBe(9)
        ->and(json_encode($line['context']))->not->toContain('Acme')->not->toContain('Ada');
});

it('gives the other exports the same 24 hours of link life', function () {
    ExportContactsJob::dispatchSync([$this->ada->id], $this->acme->id, $this->olga->id, 'csv', 'contacts-2026-12-08.csv');

    $url = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['actions'][0]['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect((int) $query['expires'])->toBe(now()->addHours(24)->getTimestamp());
});

it('builds the URL of the download for the file of the owner', function () {
    ($this->export)('csv');

    $url = DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['actions'][0]['url'];

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/zip');
});

it('writes the quotes of the organization it is given, even when another tenant is the one in use', function () {
    Filament::setTenant($this->globex);
    $zipPath = tempnam(sys_get_temp_dir(), 'archive').'.zip';

    $total = (new OrganizationArchiveWriter($this->acme->id, 'Europe/Paris', 'USD'))->write($zipPath, ExportFormat::Csv);

    $zip = new ZipArchive;
    $zip->open($zipPath);
    $quotes = (string) $zip->getFromName('quotes.csv');
    $zip->close();
    unlink($zipPath);

    expect($total)->toBe(9)
        ->and($quotes)->toContain('Q-2026-0001')
        ->and($quotes)->not->toContain('Q-GLOBEX');
});

it('names the quotes in the export modal', function () {
    Livewire::test(EditOrganization::class)
        ->mountAction('exportEverything')
        ->assertMountedActionModalSee('invoices, payments, quotes, catalog items and recurring invoices, one file each');
});

it('adds the catalog items of the organization, archived ones left out, right after the quotes', function () {
    $this->acme->update(['currency' => Currency::Eur]);
    foreach ([['Consulting day', '650.00', '20.00'], ['Hosting month', '49.90', null], ['Workshop', '1200.00', '5.50']] as [$name, $price, $tax]) {
        CatalogItem::factory()->create(['organization_id' => $this->acme->id, 'name' => $name, 'unit_price' => $price, 'tax_rate' => $tax]);
    }
    CatalogItem::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Old audit', 'unit_price' => '300.00'])->delete();
    CatalogItem::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex secret']);

    ($this->export)('csv');

    $zip = new ZipArchive;
    $zip->open(($this->storedPath)());
    $entries = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();
    $rows = ($this->zipRows)('catalog-items.csv');
    $lines = explode("\n", ($this->zipEntry)('README.txt'));

    expect($entries)->toHaveCount(19)
        ->and($entries[array_search('quotes.csv', $entries, true) + 1])->toBe('catalog-items.csv')
        ->and(($this->names)($rows, 'name'))->toBe(['Consulting day', 'Hosting month', 'Workshop'])
        ->and(array_unique(($this->names)($rows, 'currency')))->toBe(['EUR'])
        ->and(array_unique(($this->names)($rows, 'archived')))->toBe(['No'])
        ->and(($this->zipEntry)('catalog-items.csv'))->not->toContain('Old audit')->not->toContain('Globex secret')
        ->and(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['body'])->toBe('12 records')
        ->and($lines[10])->toBe('catalog-items.csv: the products and services of the catalog, with their price in EUR.')
        ->and($lines[23])->toBe('Archived (deleted) contacts, companies, tasks, catalog items, tags, company types, custom fields and lost reasons are not included.');
});

it('writes the catalog items of the organization it is given, even when another tenant is the one in use', function () {
    CatalogItem::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Acme item']);
    CatalogItem::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex secret']);
    Filament::setTenant($this->globex);
    $zipPath = tempnam(sys_get_temp_dir(), 'archive').'.zip';

    $total = (new OrganizationArchiveWriter($this->acme->id, 'Europe/Paris', 'USD'))->write($zipPath, ExportFormat::Csv);

    $zip = new ZipArchive;
    $zip->open($zipPath);
    $catalog = (string) $zip->getFromName('catalog-items.csv');
    $zip->close();
    unlink($zipPath);

    expect($total)->toBe(10)
        ->and($catalog)->toContain('Acme item')
        ->and($catalog)->not->toContain('Globex secret');
});

it('adds every recurring invoice of the organization, paused ones too, right after the catalog items', function () {
    $active = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $paused = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'paused_at' => '2026-12-01 10:00:00']);
    recurringTemplate($this->globex, [
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id,
        'notes' => 'Globex notes',
    ]);

    ($this->export)('csv');

    $zip = new ZipArchive;
    $zip->open(($this->storedPath)());
    $entries = array_map(fn (int $index): string => $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
    $zip->close();
    $rows = ($this->zipRows)('recurring-invoices.csv');

    expect($entries[array_search('catalog-items.csv', $entries, true) + 1])->toBe('recurring-invoices.csv')
        ->and(($this->names)($rows, 'id'))->toBe([(string) $active->id, (string) $paused->id])
        ->and(($this->names)($rows, 'state'))->toBe(['Active', 'Paused'])
        ->and(array_keys($rows[0]))->toBe((new RecurringInvoiceExportWriter('Europe/Paris'))->headers(ExportFormat::Csv))
        ->and(($this->zipEntry)('recurring-invoices.csv'))->not->toContain('Globex notes')
        ->and(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['body'])->toBe('11 records');
});

it('counts the recurring invoices and the catalog items in the security log', function () {
    recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    CatalogItem::factory()->create(['organization_id' => $this->acme->id]);
    recurringTemplate($this->globex, ['contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id]);
    CatalogItem::factory()->create(['organization_id' => $this->globex->id]);
    $log = fakeSecurityLog();

    ($this->export)('csv');

    $line = collect(securityLogEntries($log))->firstWhere('event', 'data.export_queued');

    expect($line['context']['rows'])->toBe(11)
        ->and(DatabaseNotification::where('notifiable_id', $this->olga->id)->sole()->data['body'])->toBe('11 records');
});

it('writes the recurring invoices of the organization it is given, even when another tenant is the one in use', function () {
    recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'notes' => 'Acme notes']);
    recurringTemplate($this->globex, [
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id,
        'notes' => 'Globex notes',
    ]);
    Filament::setTenant($this->globex);
    $zipPath = tempnam(sys_get_temp_dir(), 'archive').'.zip';

    $total = (new OrganizationArchiveWriter($this->acme->id, 'Europe/Paris', 'USD'))->write($zipPath, ExportFormat::Csv);

    $zip = new ZipArchive;
    $zip->open($zipPath);
    $recurring = (string) $zip->getFromName('recurring-invoices.csv');
    $zip->close();
    unlink($zipPath);

    expect($total)->toBe(10)
        ->and($recurring)->toContain('Acme notes')
        ->and($recurring)->not->toContain('Globex notes');
});
