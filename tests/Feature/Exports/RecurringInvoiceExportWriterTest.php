<?php

use App\Enums\Currency;
use App\Enums\ExportFormat;
use App\Enums\OrganizationRole;
use App\Jobs\ExportRecurringInvoicesJob;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\RecurringInvoiceExportWriter;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * FEAT-263: the cells of the recurring invoices export.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00:00', 'UTC'));

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.test']);
    $this->acme = Organization::factory()->timezone('Africa/Tunis')->create(['currency' => Currency::Usd, 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $this->template = fn (array $attributes = []): RecurringInvoice => recurringTemplate($this->acme, ['contact_id' => $this->ada->id, ...$attributes]);

    $this->writer = new RecurringInvoiceExportWriter('Africa/Tunis');
    $this->row = fn (RecurringInvoice $template, ExportFormat $format = ExportFormat::Csv): array => array_combine(
        RecurringInvoiceExportWriter::COLUMNS,
        $this->writer->row(
            RecurringInvoice::query()->forOrganization($this->acme->id)->with(['contact', 'company', 'deal', 'creator', 'lines'])->findOrFail($template->id),
            $format,
        ),
    );
});

it('has 26 columns, the timestamps naming the timezone', function () {
    $headers = $this->writer->headers();

    expect($headers)->toBe([
        'id', 'state', 'currency', 'subtotal', 'tax', 'amount', 'payment terms (days)', 'day of month', 'starts on', 'ends on',
        'next draft on', 'invoices created', 'max invoices', 'contact id', 'contact', 'contact email', 'deal id', 'deal',
        'company id', 'company', 'created by', 'notes', 'tax exempt note', 'paused at (Africa/Tunis)',
        'created at (Africa/Tunis)', 'updated at (Africa/Tunis)',
    ])->and($headers)->toHaveCount(26);
});

it('writes an active recurring invoice in CSV', function () {
    $template = ($this->template)(['created_by' => $this->olga->id, 'notes' => 'Thanks']);

    expect(($this->row)($template))->toBe([
        'id' => $template->id,
        'state' => 'Active',
        'currency' => 'USD',
        'subtotal' => '1000.00',
        'tax' => '190.00',
        'amount' => '1190.00',
        'payment terms (days)' => 30,
        'day of month' => 5,
        'starts on' => '01-01-2027',
        'ends on' => '',
        'next draft on' => '05-02-2027',
        'invoices created' => 0,
        'max invoices' => '',
        'contact id' => $this->ada->id,
        'contact' => 'Ada Lovelace',
        'contact email' => 'ada@example.test',
        'deal id' => '',
        'deal' => '',
        'company id' => '',
        'company' => '',
        'created by' => 'olga@example.test',
        'notes' => 'Thanks',
        'tax exempt note' => '',
        'paused at' => '',
        'created at' => '10-01-2027 10:00',
        'updated at' => '10-01-2027 10:00',
    ]);
});

it('writes the three amounts as numbers in Excel', function () {
    $row = ($this->row)(($this->template)(), ExportFormat::Xlsx);

    expect($row['subtotal'])->toBe(1000.0)
        ->and($row['tax'])->toBe(190.0)
        ->and($row['amount'])->toBe(1190.0);
});

it('shows the state and hides the next draft when none is coming', function (array $attributes, string $state, string $next) {
    $row = ($this->row)(($this->template)($attributes));

    expect($row['state'])->toBe($state)
        ->and($row['next draft on'])->toBe($next);
})->with([
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], 'Paused', ''],
    'finished by its end date' => [['ends_on' => '2027-01-31'], 'Finished', ''],
    'finished by its maximum' => [['max_invoices' => 2, 'invoices_created' => 2], 'Finished', ''],
]);

it('writes when it was paused in the organization timezone', function () {
    $row = ($this->row)(($this->template)(['paused_at' => '2027-01-09 10:00:00']));

    expect($row['paused at'])->toBe('09-01-2027 11:00');
});

it('writes the dates and counts that are set', function () {
    $row = ($this->row)(($this->template)(['ends_on' => '2027-12-31', 'max_invoices' => 12, 'invoices_created' => 3, 'tax_exempt_note' => 'Art. 293 B']));

    expect($row['ends on'])->toBe('31-12-2027')
        ->and($row['max invoices'])->toBe(12)
        ->and($row['invoices created'])->toBe(3)
        ->and($row['tax exempt note'])->toBe('Art. 293 B');
});

it('keeps the name and email of an archived contact and says it needs attention', function () {
    $template = ($this->template)();
    $this->ada->delete();

    $row = ($this->row)($template);

    expect($row['state'])->toBe('Needs attention')
        ->and($row['next draft on'])->toBe('05-02-2027')
        ->and($row['contact'])->toBe('Ada Lovelace')
        ->and($row['contact email'])->toBe('ada@example.test');
});

it('shows an erased contact as it is stored and keeps the notes', function () {
    $template = ($this->template)(['notes' => 'Thanks']);
    expect(app(ContactEraser::class)->erase($this->ada, $this->olga))->toBeTrue();

    $row = ($this->row)($template);

    expect($row['contact'])->toBe("Erased contact #{$this->ada->id}")
        ->and($row['contact email'])->toBe('')
        ->and($row['state'])->toBe('Needs attention')
        ->and($row['notes'])->toBe('Thanks')
        ->and(json_encode($row))->not->toContain('Lovelace')->not->toContain('ada@example.test');
});

it('writes the company and the deal of a template billed to a company', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Analytical Engines']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Engine retainer']);
    $template = ($this->template)(['contact_id' => null, 'company_id' => $company->id, 'deal_id' => $deal->id]);

    $row = ($this->row)($template);

    expect($row['company id'])->toBe($company->id)
        ->and($row['company'])->toBe('Analytical Engines')
        ->and($row['deal id'])->toBe($deal->id)
        ->and($row['deal'])->toBe('Engine retainer')
        ->and($row['contact id'])->toBe('')
        ->and($row['contact'])->toBe('')
        ->and($row['contact email'])->toBe('');
});

it('guards a formula in a CSV cell and leaves the Excel cell alone', function () {
    $template = ($this->template)(['notes' => '=HYPERLINK("http://x.test")']);

    expect(($this->row)($template)['notes'])->toBe('\'=HYPERLINK("http://x.test")')
        ->and(($this->row)($template, ExportFormat::Xlsx)['notes'])->toBe('=HYPERLINK("http://x.test")');
});

it('runs no query per row', function () {
    $make = function (): int {
        $contact = Contact::factory()->create(['organization_id' => $this->acme->id]);
        $company = Company::factory()->create(['organization_id' => $this->acme->id]);
        $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $contact->id]);

        return recurringTemplate($this->acme, [
            'contact_id' => $contact->id,
            'company_id' => $company->id,
            'deal_id' => $deal->id,
            'created_by' => User::factory()->create()->id,
        ])->id;
    };
    $ids = [$make(), $make(), $make(), $make(), $make()];
    $queries = function (array $ids): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ExportRecurringInvoicesJob::dispatchSync($ids, $this->acme->id, $this->olga->id, 'csv', 'recurring-invoices-2027-01-10.csv');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries([$ids[0]]);

    expect($queries($ids))->toBe($queries([$ids[0]]));
});
