<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\RecurringInvoiceState;
use App\Exceptions\RecurringInvoiceRefused;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Invoices\RecurringInvoices;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * FEAT-260: the service that creates, pauses, resumes and deletes recurring invoice templates.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->owner = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);
    $this->acme->members()->attach($this->owner, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->owner);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Big deal']);

    $this->invoice = fn (array $attributes = [], ?array $lines = null): Invoice => recurringSourceInvoice($this->acme, [
        'contact_id' => $this->ada->id,
        'deal_id' => $this->deal->id,
        ...$attributes,
    ], $lines);

    $this->service = fn (): RecurringInvoices => app(RecurringInvoices::class);

    $this->make = fn (Invoice $invoice, array $input = []): RecurringInvoice => ($this->service)()->createFromInvoice(
        $invoice,
        $this->owner,
        $input['day'] ?? 31,
        $input['starts_on'] ?? '2027-02-01',
        $input['ends_on'] ?? null,
        $input['max'] ?? null,
    );

    $this->templates = fn () => RecurringInvoice::query()->forOrganization($this->acme->id);

    $this->assertNothingWritten = function (?Invoice $invoice = null): void {
        expect(($this->templates)()->count())->toBe(0)
            ->and(RecurringInvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);

        if ($invoice !== null) {
            $row = DB::table('invoices')->where('id', $invoice->id)->first();

            expect($row?->recurring_invoice_id)->toBeNull()
                ->and($row?->recurring_period)->toBeNull();
        }
    };

    $this->row = fn (RecurringInvoice $template): object => DB::table('recurring_invoices')->where('id', $template->id)->first();
});

test('the first issue date is the wanted day of that month, or of the next month when it is past', function (int $day, string $from, string $date) {
    $template = new RecurringInvoice(['day_of_month' => $day]);

    expect($template->firstIssueDateFrom(CarbonImmutable::parse($from))->toDateString())->toBe($date);
})->with([
    [31, '2027-02-01', '2027-02-28'],
    [5, '2027-02-10', '2027-03-05'],
    [10, '2027-02-10', '2027-02-10'],
    [30, '2027-02-28', '2027-02-28'],
    [5, '2027-12-10', '2028-01-05'],
]);

test('the earliest start is today or the month after the invoice, and the latest two years later', function (string $issuedAt, string $now, string $earliest, string $latest) {
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $invoice = ($this->invoice)(['issued_at' => $issuedAt]);

    expect(($this->service)()->earliestStart($invoice))->toBe($earliest)
        ->and(($this->service)()->latestStart($invoice))->toBe($latest);
})->with([
    ['2027-01-31', '2027-01-10 09:00', '2027-02-01', '2029-02-01'],
    ['2026-12-05', '2027-01-10 09:00', '2027-01-10', '2029-01-10'],
    ['2027-01-05', '2027-02-09 23:30', '2027-02-10', '2029-02-10'],
]);

test('the template copies the invoice, links it and writes nothing else on it, without any current organization', function () {
    $invoice = ($this->invoice)(['tax_exempt_note' => 'Art. 5']);
    $before = (array) DB::table('invoices')->where('id', $invoice->id)->first();
    Filament::setTenant(null);

    $template = ($this->make)($invoice);

    $row = (array) ($this->row)($template);
    $after = (array) DB::table('invoices')->where('id', $invoice->id)->first();
    $line = RecurringInvoiceLine::query()->forOrganization($this->acme->id)->sole();

    expect($row['organization_id'])->toBe($this->acme->id)
        ->and($row['contact_id'])->toBe($this->ada->id)
        ->and($row['company_id'])->toBeNull()
        ->and($row['deal_id'])->toBe($this->deal->id)
        ->and($row['currency'])->toBe('USD')
        ->and($row['payment_terms'])->toBe(15)
        ->and($row['default_tax_rate'])->toBe('19.00')
        ->and($row['tax_exempt_note'])->toBe('Art. 5')
        ->and($row['notes'])->toBe('Thanks')
        ->and($row['day_of_month'])->toBe(31)
        ->and($row['starts_on'])->toBe('2027-02-01')
        ->and($row['ends_on'])->toBeNull()
        ->and($row['max_invoices'])->toBeNull()
        ->and($row['next_issue_on'])->toBe('2027-02-28')
        ->and($row['invoices_created'])->toBe(0)
        ->and($row['paused_at'])->toBeNull()
        ->and($row['created_by'])->toBe($this->owner->id)
        ->and([$line->recurring_invoice_id, $line->position, $line->description, $line->quantity, $line->unit_price, $line->tax_rate])
        ->toBe([$template->id, 1, 'Retainer', '2.00', '500.00', '19.00'])
        ->and($after['recurring_invoice_id'])->toBe($template->id)
        ->and($after['recurring_period'])->toBe('2027-01-01')
        ->and($after['recurring_late'])->toBeFalse()
        ->and(array_diff_key($after, array_flip(['recurring_invoice_id', 'recurring_period', 'updated_at'])))
        ->toBe(array_diff_key($before, array_flip(['recurring_invoice_id', 'recurring_period', 'updated_at'])))
        ->and($invoice->recurring_invoice_id)->toBe($template->id);
});

test('the generator continues from the month after the invoice', function () {
    ($this->make)(($this->invoice)());

    $this->travelTo(CarbonImmutable::parse('2027-02-28 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');

    $draft = Invoice::query()->forOrganization($this->acme->id)->whereDate('issued_at', '2027-02-28')->sole();

    expect($draft->status)->toBe(InvoiceStatus::Draft)
        ->and($draft->due_at->toDateString())->toBe('2027-03-15')
        ->and($draft->amount)->toBe('1190.00');
});

test('the service refuses and writes nothing', function (string $state, string $message) {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $invoice = ($this->invoice)(['company_id' => $company->id]);

    match ($state) {
        'cancelled' => $invoice->update(['status' => InvoiceStatus::Cancelled]),
        'invoice deleted' => $invoice->newQuery()->whereKey($invoice->id)->delete(),
        'contact deleted' => $this->ada->delete(),
        'contact erased' => app(ContactEraser::class)->erase($this->ada, $this->owner),
        'company deleted' => $company->delete(),
    };

    expect(fn () => ($this->make)($invoice))->toThrow(RecurringInvoiceRefused::class, $message);

    ($this->assertNothingWritten)($state === 'invoice deleted' ? null : $invoice);
})->with([
    ['cancelled', 'A cancelled invoice can\'t be made recurring.'],
    ['invoice deleted', 'This invoice was deleted. Reload the page.'],
    ['contact deleted', 'The contact of this recurring invoice was deleted.'],
    ['contact erased', 'The contact of this recurring invoice was deleted.'],
    ['company deleted', 'The company of this recurring invoice was deleted.'],
]);

test('a deal that is not in the organization is refused', function () {
    $other = Deal::factory()->create(['organization_id' => Organization::factory()->create()->id]);
    $invoice = ($this->invoice)();
    DB::table('invoices')->where('id', $invoice->id)->update(['deal_id' => $other->id]);

    expect(fn () => ($this->make)($invoice))->toThrow(RecurringInvoiceRefused::class, 'The deal of this invoice can\'t be used. Pick another deal on the invoice, then try again.');

    ($this->assertNothingWritten)($invoice);
});

test('the refusals are checked in order', function () {
    $invoice = ($this->invoice)(['status' => InvoiceStatus::Draft]);
    ($this->make)($invoice);
    DB::table('invoices')->where('id', $invoice->id)->update(['status' => InvoiceStatus::Cancelled->value]);

    expect(fn () => ($this->make)($invoice, ['starts_on' => '2020-01-01']))
        ->toThrow(RecurringInvoiceRefused::class, 'This invoice is already recurring.');
});

test('the start limits and the end date are checked on the server, to the day', function (array $input, ?string $message) {
    $invoice = ($this->invoice)();

    if ($message === null) {
        expect(($this->make)($invoice, $input)->exists)->toBeTrue();

        return;
    }

    expect(fn () => ($this->make)($invoice, $input))->toThrow(RecurringInvoiceRefused::class, $message);

    ($this->assertNothingWritten)($invoice);
})->with([
    'the earliest day' => [['starts_on' => '2027-02-01'], null],
    'a day too early' => [['starts_on' => '2027-01-31'], 'Choose a start date on or after Feb 1, 2027.'],
    'the latest day' => [['starts_on' => '2029-02-01'], null],
    'a day too late' => [['starts_on' => '2029-02-02'], 'Choose a start date on or before Feb 1, 2029.'],
    'the first invoice on the end date' => [['ends_on' => '2027-02-28'], null],
    'the end date before the first invoice' => [['ends_on' => '2027-02-27'], 'No invoice would be created before the end date. Choose a later end date.'],
]);

test('the end date and the maximum are stored', function () {
    $template = ($this->make)(($this->invoice)(), ['day' => 5, 'starts_on' => '2027-02-10', 'ends_on' => '2027-12-31', 'max' => 12]);

    $row = ($this->row)($template);

    expect([$row->day_of_month, $row->starts_on, $row->next_issue_on, $row->ends_on, $row->max_invoices])
        ->toBe([5, '2027-02-10', '2027-03-05', '2027-12-31', 12]);
});

test('a paid invoice keeps its status, amount paid and paid date', function () {
    $invoice = ($this->invoice)();
    $invoice->update(['status' => InvoiceStatus::Paid, 'paid_at' => '2027-01-05']);

    ($this->make)($invoice->fresh());

    $row = DB::table('invoices')->where('id', $invoice->id)->first();

    expect([$row->status, $row->amount_paid, $row->paid_at, $row->amount])->toBe(['paid', '1190.00', '2027-01-05', '1190.00'])
        ->and($row->recurring_invoice_id)->not->toBeNull();
});

test('a company only invoice in another currency gives a template in that currency without a contact', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $invoice = ($this->invoice)(['contact_id' => null, 'company_id' => $company->id, 'deal_id' => null, 'currency' => Currency::Eur]);

    $template = ($this->make)($invoice);

    expect([$template->currency, $template->contact_id, $template->company_id, $template->deal_id])
        ->toBe([Currency::Eur, null, $company->id, null]);
});

test('an invoice without stored lines gives one line from its deal title and amount', function () {
    $invoice = ($this->invoice)();
    InvoiceLine::query()->forOrganization($this->acme->id)->delete();
    DB::table('invoices')->where('id', $invoice->id)->update(['amount' => '750.00']);

    ($this->make)($invoice);

    $line = RecurringInvoiceLine::query()->forOrganization($this->acme->id)->sole();

    expect([$line->position, $line->description, $line->quantity, $line->unit_price, $line->tax_rate])
        ->toBe([1, 'Big deal', '1.00', '750.00', '0.00']);
});

test('several lines keep their order', function () {
    ($this->make)(($this->invoice)(lines: [
        invoiceLineState('Design', '1', '10.00', '0'),
        invoiceLineState('Hosting', '2', '20.00', '7'),
    ]));

    expect(RecurringInvoiceLine::query()->forOrganization($this->acme->id)->orderBy('position')->get()->map(fn (RecurringInvoiceLine $line): array => [$line->position, $line->description, $line->tax_rate])->all())
        ->toBe([[1, 'Design', '0.00'], [2, 'Hosting', '7.00']]);
});

test('an organization keeps at most 100 templates, whatever their state', function () {
    $globex = Organization::factory()->create();
    RecurringInvoice::factory()->create(['organization_id' => $globex->id]);
    RecurringInvoice::factory()->count(98)->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);
    RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'paused_at' => now()]);
    RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'max_invoices' => 1, 'invoices_created' => 1]);
    $invoice = ($this->invoice)();

    expect(fn () => ($this->make)($invoice))
        ->toThrow(RecurringInvoiceRefused::class, 'This organization already has 100 recurring invoices. Delete one you no longer use, then try again.');

    expect(($this->templates)()->count())->toBe(100)
        ->and(DB::table('invoices')->where('id', $invoice->id)->value('recurring_invoice_id'))->toBeNull();

    ($this->templates)()->orderByDesc('id')->first()->delete();

    expect(($this->make)($invoice)->exists)->toBeTrue()
        ->and(($this->templates)()->count())->toBe(100);
});

test('the advisory lock comes first, then the contact and company shared, then the invoice for update', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $invoice = ($this->invoice)(['company_id' => $company->id]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    ($this->make)($invoice);

    $position = fn (string $needle, string $lock): int|false => collect($queries)
        ->search(fn (array $query): bool => str_contains($query['sql'], $needle) && str_contains($query['sql'], $lock));

    $advisory = $position('pg_advisory_xact_lock', 'hashtextextended');
    $contact = $position('from "contacts"', 'for share');
    $company = $position('from "companies"', 'for share');
    $source = $position('from "invoices"', 'for update');

    expect($advisory)->toBeInt()
        ->and($contact)->toBeInt()->toBeGreaterThan($advisory)
        ->and($company)->toBeInt()->toBeGreaterThan($contact)
        ->and($source)->toBeInt()->toBeGreaterThan($company)
        ->and($queries[$advisory]['bindings'])->toBe(['recurring-invoice:'.$this->acme->id])
        ->and(collect($queries)->contains(fn (array $query): bool => str_contains($query['sql'], 'from "organizations"') && str_contains($query['sql'], 'for ')))->toBeFalse();
});

test('deleting locks the contact and company shared, then the template for update, before it deletes', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'company_id' => $company->id]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    ($this->service)()->delete($template);

    $position = fn (string $needle, string $lock): int|false => collect($queries)
        ->search(fn (string $sql): bool => str_contains($sql, $needle) && str_contains($sql, $lock));

    $contact = $position('from "contacts"', 'for share');
    $party = $position('from "companies"', 'for share');
    $locked = $position('from "recurring_invoices"', 'for update');
    $deleted = $position('delete from "recurring_invoices"', '"id"');

    expect($contact)->toBeInt()
        ->and($party)->toBeInt()->toBeGreaterThan($contact)
        ->and($locked)->toBeInt()->toBeGreaterThan($party)
        ->and($deleted)->toBeInt()->toBeGreaterThan($locked);
});

test('a template moved or deleted while the delete takes its locks is left alone and not logged', function (string $change) {
    $log = fakeSecurityLog();
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $otherContact = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $otherCompany = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'company_id' => $company->id]);
    $changed = false;
    DB::listen(function (QueryExecuted $query) use (&$changed, $change, $template, $otherContact, $otherCompany): void {
        if ($changed || ! str_contains($query->sql, 'from "contacts"') || ! str_contains($query->sql, 'for share')) {
            return;
        }

        $changed = true;
        $row = DB::table('recurring_invoices')->where('id', $template->id);

        match ($change) {
            'contact' => $row->update(['contact_id' => $otherContact->id]),
            'company' => $row->update(['company_id' => $otherCompany->id]),
            'gone' => $row->delete(),
        };
    });

    if ($change === 'gone') {
        expect(($this->service)()->delete($template))->toBeFalse();
    } else {
        expect(fn () => ($this->service)()->delete($template))
            ->toThrow(RecurringInvoiceRefused::class, 'This recurring invoice was changed. Reload the page and try again.');

        expect(($this->templates)()->whereKey($template->id)->exists())->toBeTrue()
            ->and(RecurringInvoiceLine::query()->forOrganization($this->acme->id)->count())->toBe(1);
    }

    expect($changed)->toBeTrue()
        ->and(securityLogEntries($log))->toBe([]);
})->with(['contact', 'company', 'gone']);

test('a template whose contact or company is deleted, or that has no contact, can still be deleted', function (string $case) {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = recurringTemplate($this->acme, [
        'contact_id' => $case === 'company only' ? null : $this->ada->id,
        'company_id' => $company->id,
    ]);

    match ($case) {
        'contact deleted' => $this->ada->delete(),
        'company deleted', 'company only' => $company->delete(),
    };

    expect(($this->service)()->delete($template))->toBeTrue()
        ->and(($this->templates)()->count())->toBe(0);
})->with(['contact deleted', 'company deleted', 'company only']);

test('an invoice moved to another contact while the locks are taken is refused', function () {
    $invoice = ($this->invoice)();
    $other = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $moved = false;
    DB::listen(function (QueryExecuted $query) use (&$moved, $invoice, $other): void {
        if (! $moved && str_contains($query->sql, 'from "contacts"') && str_contains($query->sql, 'for share')) {
            $moved = true;
            DB::table('invoices')->where('id', $invoice->id)->update(['contact_id' => $other->id]);
        }
    });

    expect(fn () => ($this->make)($invoice))->toThrow(RecurringInvoiceRefused::class, 'This invoice was changed. Reload the page and try again.');

    expect($moved)->toBeTrue()
        ->and(($this->templates)()->count())->toBe(0);
});

test('the state is the first that applies', function (array $attributes, bool $contactDeleted, RecurringInvoiceState $state) {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, ...$attributes]);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    expect(($this->service)()->stateOf($template->fresh()))->toBe($state);
})->with([
    'active' => [[], false, RecurringInvoiceState::Active],
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], false, RecurringInvoiceState::Paused],
    'contact deleted' => [[], true, RecurringInvoiceState::Blocked],
    'paused and contact deleted' => [['paused_at' => '2027-01-09 10:00:00'], true, RecurringInvoiceState::Paused],
    'maximum reached' => [['max_invoices' => 2, 'invoices_created' => 2], false, RecurringInvoiceState::Finished],
    'maximum not reached' => [['max_invoices' => 2, 'invoices_created' => 1], false, RecurringInvoiceState::Active],
    'after the end date and paused' => [['next_issue_on' => '2027-04-05', 'ends_on' => '2027-03-31', 'paused_at' => '2027-01-09 10:00:00'], false, RecurringInvoiceState::Finished],
    'on the end date' => [['ends_on' => '2027-02-05'], false, RecurringInvoiceState::Active],
]);

test('the total of a template adds the tax of each line', function () {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id], [
        ['description' => 'A', 'quantity' => '2.00', 'unit_price' => '500.00', 'tax_rate' => '19.00'],
        ['description' => 'B', 'quantity' => '1.00', 'unit_price' => '0.10', 'tax_rate' => '0.00'],
    ]);

    expect($template->totalCents())->toBe(119010);
});

test('pausing sets the time once', function () {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);

    expect(($this->service)()->pause($template))->toBeTrue();
    $pausedAt = ($this->row)($template)->paused_at;

    $this->travelTo(CarbonImmutable::parse('2027-01-20 09:00', 'UTC'));

    expect(($this->service)()->pause($template))->toBeTrue()
        ->and($pausedAt)->toBe('2027-01-10 09:00:00')
        ->and(($this->row)($template)->paused_at)->toBe($pausedAt);
});

test('pausing and resuming lock the template for update before they write', function (string $action) {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'paused_at' => $action === 'resume' ? '2027-01-09 10:00:00' : null]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    ($this->service)()->{$action}($template);

    $position = fn (string $needle, string $part): int|false => collect($queries)
        ->search(fn (string $sql): bool => str_contains($sql, $needle) && str_contains($sql, $part));

    $locked = $position('from "recurring_invoices"', 'for update');
    $written = $position('update "recurring_invoices"', '"paused_at"');

    expect($locked)->toBeInt()
        ->and($written)->toBeInt()->toBeGreaterThan($locked);
})->with(['pause', 'resume']);

test('a paused template makes no draft', function () {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00', 'UTC'));
    ($this->service)()->pause($template);

    $this->travelTo(CarbonImmutable::parse('2027-02-05 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');

    expect(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(0);
});

test('resuming skips the paused months and never goes back', function (string $next, string $now, string $result) {
    $template = recurringTemplate($this->acme, [
        'contact_id' => $this->ada->id,
        'next_issue_on' => $next,
        'invoices_created' => 1,
        'paused_at' => '2027-01-09 10:00:00',
    ]);
    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    $resumed = ($this->service)()->resume($template);

    $row = ($this->row)($template);

    expect([$row->next_issue_on, $row->paused_at, $row->invoices_created])->toBe([$result, null, 1])
        ->and($resumed->next_issue_on->toDateString())->toBe($result);
})->with([
    ['2027-02-05', '2027-04-10 09:00', '2027-05-05'],
    ['2027-02-05', '2027-04-05 09:00', '2027-04-05'],
    ['2027-02-05', '2027-04-04 23:30', '2027-04-05'],
    ['2027-02-05', '2027-04-05 23:30', '2027-05-05'],
    ['2027-05-05', '2027-04-10 09:00', '2027-05-05'],
]);

test('after a resume the generator makes only the next month, on time', function () {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'invoices_created' => 1, 'paused_at' => '2027-01-09 10:00:00']);
    $this->travelTo(CarbonImmutable::parse('2027-04-10 09:00', 'UTC'));
    ($this->service)()->resume($template);
    $drafts = fn () => Invoice::query()->forOrganization($this->acme->id)->where('recurring_invoice_id', $template->id);

    $this->travelTo(CarbonImmutable::parse('2027-04-10 10:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');

    expect($drafts()->count())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2027-05-05 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');

    expect($drafts()->sole()->recurring_late)->toBeFalse();
});

test('resuming a template that is not paused changes nothing', function () {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $this->travelTo(CarbonImmutable::parse('2027-04-10 09:00', 'UTC'));

    ($this->service)()->resume($template);

    expect(($this->row)($template)->next_issue_on)->toBe('2027-02-05');
});

test('deleting removes the template and its lines, keeps the invoices and logs once', function () {
    $log = fakeSecurityLog();
    $invoice = ($this->invoice)();
    $template = ($this->make)($invoice);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'organization_id' => $this->acme->id, 'position' => 2]);
    $this->travelTo(CarbonImmutable::parse('2027-02-28 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');

    expect(($this->service)()->delete($template))->toBeTrue()
        ->and(($this->templates)()->count())->toBe(0)
        ->and(RecurringInvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(2)
        ->and(Invoice::query()->forOrganization($this->acme->id)->whereNotNull('recurring_period')->count())->toBe(2)
        ->and(collect(securityLogEntries($log))->where('event', 'recurring_invoice.deleted')->values()->all())
        ->toHaveCount(1)
        ->and(securityLogEntries($log)[0]['context'])->toMatchArray(['recurring_invoice_id' => $template->id, 'user_id' => $this->owner->id]);
});

test('a template deleted meanwhile changes nothing', function () {
    $log = fakeSecurityLog();
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    DB::table('recurring_invoices')->where('id', $template->id)->delete();

    expect(($this->service)()->pause($template))->toBeFalse()
        ->and(($this->service)()->delete($template))->toBeFalse()
        ->and(fn () => ($this->service)()->resume($template))->toThrow(RecurringInvoiceRefused::class, 'This recurring invoice was deleted. Reload the page.')
        ->and(securityLogEntries($log))->toBe([]);
});
