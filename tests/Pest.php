<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\PipelineStage;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\Segment;
use App\Models\Task;
use App\Notifications\ConfirmNewEmailAddress;
use App\Services\Deals\DefaultPipeline;
use App\Services\Invoices\InvoiceLines;
use App\Support\Tenancy\TenantContext;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * The stage of the organization's default pipeline with this name.
 *
 * @throws InvalidArgumentException
 */
function pipelineStageNamed(Organization|int $organization, string $name): PipelineStage
{
    return DefaultPipeline::stagesOf($organization instanceof Organization ? $organization->getKey() : $organization)->firstWhere('name', $name)
        ?? throw new InvalidArgumentException("No pipeline stage named \"{$name}\".");
}

/**
 * The attributes of a model, ready for a direct `DB::table()` insert: what the database stores, with timestamps.
 *
 * @return array<string, mixed>
 */
function storedRowOf(Model $model): array
{
    return [...$model->getAttributes(), 'created_at' => now(), 'updated_at' => now()];
}

/**
 * Simulates a race on a unique custom field: right after the first query that compares the custom field value with
 * `$value` (the form rule, or the import's pre-check) the competing row is inserted, so the check passed and the
 * value is taken before the save.
 *
 * @param  array<string, mixed>  $row
 */
function insertCompetingRowAfterUniquenessCheck(string $table, array $row, string $value): void
{
    $inserted = false;

    DB::listen(function (QueryExecuted $query) use (&$inserted, $table, $row, $value): void {
        if ($inserted || ! str_contains($query->sql, '->>') || ! in_array($value, $query->bindings, true)) {
            return;
        }

        $inserted = true;
        DB::table($table)->insert($row);
    });
}

/**
 * Writes an .xlsx file to the faked local disk and returns its stored path. Each entry of $extraSheets becomes
 * another worksheet after the first one.
 *
 * @param  array<int, array<int, mixed>>  $rows
 * @param  array<int, array<int, array<int, mixed>>>  $extraSheets
 */
function makeXlsx(array $rows, array $extraSheets = []): string
{
    $path = 'contact-imports/test-'.uniqid().'.xlsx';
    Storage::disk('local')->makeDirectory('contact-imports');

    $writer = SimpleExcelWriter::create(Storage::disk('local')->path($path))->noHeaderRow();
    $dateStyle = (new Style)->setFormat('dd-mm-yyyy');
    $toRow = fn (array $row): Row => new Row(array_map(
        fn (mixed $value): Cell => $value instanceof DateTimeInterface
            ? Cell::fromValue($value, $dateStyle)
            : Cell::fromValue($value),
        $row,
    ));

    foreach ($rows as $row) {
        $writer->addRow($toRow($row));
    }

    foreach ($extraSheets as $sheetRows) {
        $writer->addNewSheetAndMakeItCurrent();

        foreach ($sheetRows as $row) {
            $writer->addRow($toRow($row));
        }
    }

    $writer->close();

    return $path;
}

/**
 * The confirmation links of the faked `ConfirmNewEmailAddress` notifications sent to the address, oldest first (SEC-56).
 *
 * @return list<string>
 */
function emailChangeUrlsSentTo(string $address): array
{
    return collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])
        ->flatten(2)
        ->filter(fn ($entry): bool => ($entry['notification'] ?? null) instanceof ConfirmNewEmailAddress
            && ($entry['notifiable']->routes['mail'] ?? null) === $address)
        ->map(fn ($entry): string => $entry['notification']->url)
        ->values()
        ->all();
}

/**
 * Route the `security` log channel to an in-memory handler and return it.
 */
function fakeSecurityLog(): TestHandler
{
    config(['logging.channels.security' => ['driver' => 'monolog', 'handler' => TestHandler::class, 'level' => 'debug']]);
    Log::forgetChannel('security');

    return Log::channel('security')->getLogger()->getHandlers()[0];
}

/**
 * The editor state of typed text, the way the browser sends it: one paragraph per argument.
 *
 * @return array{type: string, content: list<array<string, mixed>>}
 */
function richTextDoc(string ...$paragraphs): array
{
    return [
        'type' => 'doc',
        'content' => array_map(fn (string $paragraph): array => [
            'type' => 'paragraph',
            'content' => [['type' => 'text', 'text' => $paragraph]],
        ], array_values($paragraphs)),
    ];
}

/**
 * @return list<array{event: string, level: string, context: array<string, mixed>}>
 */
function securityLogEntries(TestHandler $log): array
{
    return array_map(fn (LogRecord $record): array => ['event' => $record->message, 'level' => $record->level->toPsrLogLevel(), 'context' => $record->context], $log->getRecords());
}

/**
 * Create one row of every kind an organization owns (contact, company, deal, invoice with a payment, task, activity,
 * published segment) and return the tables they are in, for the organization-deletion tests (SEC-51).
 *
 * @return list<string>
 */
function seedOrganizationRows(Organization $organization): array
{
    $contact = Contact::factory()->create(['organization_id' => $organization->id, 'name' => 'Ada Lovelace']);
    Company::factory()->create(['organization_id' => $organization->id]);
    $deal = Deal::factory()->inStage('Won')->create(['organization_id' => $organization->id, 'contact_id' => $contact->id]);
    $invoice = Invoice::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id, 'deal_id' => $deal->id]);
    InvoicePayment::factory()->create(['invoice_id' => $invoice->id]);
    InvoiceLine::factory()->create(['invoice_id' => $invoice->id]);
    $quote = Quote::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id]);
    QuoteLine::factory()->create(['quote_id' => $quote->id]);
    $template = RecurringInvoice::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id]);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id]);
    $invoice->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => '2027-01-01'])->save();
    Task::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id]);
    Activity::factory()->create(['organization_id' => $organization->id, 'contact_id' => $contact->id]);
    Segment::factory()->published()->create(['organization_id' => $organization->id]);

    return ['contacts', 'companies', 'deals', 'invoices', 'invoice_payments', 'invoice_lines', 'quotes', 'quote_lines', 'recurring_invoices', 'recurring_invoice_lines', 'tasks', 'contact_activities', 'segments', 'pipelines', 'pipeline_stages', 'organization_user'];
}

/**
 * How many rows of each of those tables belong to the organization.
 *
 * @param  list<string>  $tables
 * @return array<string, int>
 */
function organizationRowCounts(Organization $organization, array $tables): array
{
    return collect($tables)->mapWithKeys(fn (string $table): array => [
        $table => DB::table($table)->where('organization_id', $organization->id)->count(),
    ])->all();
}

/**
 * How many SQL queries the callback runs on the default connection (query-count guards, REF-39).
 */
function queryCountOf(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

/**
 * One invoice line as the form state holds it; the tax rate is added only when given.
 *
 * @return array{description: string, quantity: string, unit_price: string, tax_rate?: string}
 */
function invoiceLineState(string $description = 'Consulting', string $quantity = '1', string $unitPrice = '100.00', ?string $taxRate = null): array
{
    $line = ['description' => $description, 'quantity' => $quantity, 'unit_price' => $unitPrice];

    if ($taxRate !== null) {
        $line['tax_rate'] = $taxRate;
    }

    return $line;
}

/**
 * The raw arrays of the Filament notifications sent since the last read, oldest first. Filament 5.12 keeps them in a
 * cache mailbox keyed by the session; reading empties it, like a page load does, so keep the result in a variable.
 *
 * @return array<int, array<string, mixed>>
 */
function sentFilamentNotificationData(): array
{
    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();

    return $mailbox->pull();
}

/**
 * The Filament notifications sent since the last read, oldest first (empties the mailbox, see sentFilamentNotificationData()).
 *
 * @return Collection<int, FilamentNotification>
 */
function sentFilamentNotifications(): Collection
{
    return collect(sentFilamentNotificationData())->map(fn (array $data): FilamentNotification => FilamentNotification::fromArray($data))->values();
}

/**
 * Switches a table column on through the column manager. Filament 5.12 ignores a sort on a column that is toggled hidden
 * (`CanSortRecords.php:115`), so a test that sorts by a column hidden by default has to show it first.
 */
function showTableColumn(Testable $page, string $name): Testable
{
    $state = collect($page->instance()->getDefaultTableColumnState())
        ->map(fn (array $column): array => $column['name'] === $name ? [...$column, 'isToggled' => true] : $column)
        ->all();

    return $page->call('applyTableColumnManager', $state);
}

/**
 * A Draft invoice to make recurring (FEAT-260): dated 2027-01-31, Net 15, notes "Thanks", 19 % default tax and one
 * line `Retainer` 2 x 500.00 at 19 % (total 1190.00), the lines written by `InvoiceLines`. Pass `contact_id`.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<array<string, string>>|null  $lines
 */
function recurringSourceInvoice(Organization $organization, array $attributes, ?array $lines = null): Invoice
{
    $invoice = Invoice::factory()->create([
        'organization_id' => $organization->id,
        'status' => InvoiceStatus::Draft,
        'currency' => Currency::Usd,
        'issued_at' => '2027-01-31',
        'due_at' => '2027-02-15',
        'payment_terms' => 15,
        'amount' => '0.00',
        'amount_paid' => 0,
        'default_tax_rate' => '19.00',
        'notes' => 'Thanks',
        ...$attributes,
    ]);

    app(TenantContext::class)->run($organization->id, fn () => app(InvoiceLines::class)->replace($invoice, $lines ?? [invoiceLineState('Retainer', '2', '500.00', '19')]));

    return Invoice::query()->forOrganization($organization->id)->findOrFail($invoice->id);
}

/**
 * A recurring template of the organization (day 5, next date 2027-02-05 unless given) with one line of 2 x 500.00 at 19 %.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<array<string, mixed>>|null  $lines
 */
function recurringTemplate(Organization $organization, array $attributes = [], ?array $lines = null): RecurringInvoice
{
    $template = RecurringInvoice::factory()->create([
        'organization_id' => $organization->id,
        'day_of_month' => 5,
        'next_issue_on' => '2027-02-05',
        ...$attributes,
    ]);

    foreach ($lines ?? [['description' => 'Retainer', 'quantity' => '2.00', 'unit_price' => '500.00', 'tax_rate' => '19.00']] as $index => $line) {
        RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'organization_id' => $organization->id, 'position' => $index + 1, ...$line]);
    }

    return $template;
}

/**
 * Due dates outside the 1900-2100 range of the task forms (BUG-142): organization timezone, value, expected message.
 */
dataset('due dates the task forms cannot store', [
    'year 10000 once in UTC' => ['America/New_York', '9999-12-31 23:59:00', 'Choose an earlier due date.'],
    'year 0 once in UTC' => ['Asia/Tokyo', '0001-01-01 00:00:00', 'Choose a later due date.'],
    'first moment after the range' => ['UTC', '2101-01-01 00:00:00', 'Choose an earlier due date.'],
    'last moment before the range' => ['UTC', '1899-12-31 23:59:59', 'Choose a later due date.'],
    'relative offset in a forged value' => ['UTC', '2026-01-01 10:00:00 +8000 years', 'Choose an earlier due date.'],
]);
