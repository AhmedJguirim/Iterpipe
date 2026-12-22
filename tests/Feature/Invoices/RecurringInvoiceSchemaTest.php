<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->acme = Organization::factory()->create();
    $this->globex = Organization::factory()->create();
    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id]);

    $this->insertTemplate = fn (array $attributes = []): bool => DB::table('recurring_invoices')->insert([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'company_id' => null,
        'currency' => 'USD',
        'day_of_month' => 1,
        'starts_on' => '2027-01-01',
        'next_issue_on' => '2027-01-01',
        'created_at' => now(),
        'updated_at' => now(),
        ...$attributes,
    ]);

    $this->template = fn (?Organization $organization = null): RecurringInvoice => RecurringInvoice::factory()->create([
        'organization_id' => ($organization ?? $this->acme)->id,
    ]);

    $this->invoiceFor = fn (RecurringInvoice $template, ?string $period): Invoice => Invoice::factory()
        ->create(['organization_id' => $template->organization_id, 'contact_id' => $template->contact_id, 'status' => InvoiceStatus::Draft])
        ->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => $period]);

    $this->plainInvoice = fn (): Invoice => Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'status' => InvoiceStatus::Draft,
    ]);
});

test('the database refuses a bad template', function (array $attributes, string $constraint) {
    $before = DB::table('recurring_invoices')->count();

    expect(fn () => DB::transaction(fn () => ($this->insertTemplate)($attributes)))
        ->toThrow(QueryException::class, $constraint);

    expect(DB::table('recurring_invoices')->count())->toBe($before);
})->with([
    'billed to nobody' => [['contact_id' => null, 'company_id' => null], 'recurring_invoices_billed_party_check'],
    'day 0' => [['day_of_month' => 0], 'recurring_invoices_day_of_month_check'],
    'day 32' => [['day_of_month' => 32], 'recurring_invoices_day_of_month_check'],
    'ends before it starts' => [['starts_on' => '2027-01-15', 'next_issue_on' => '2027-01-15', 'ends_on' => '2027-01-14'], 'recurring_invoices_ends_on_check'],
    'next issue before the start' => [['starts_on' => '2027-01-15', 'next_issue_on' => '2027-01-14'], 'recurring_invoices_next_issue_on_check'],
    'max invoices 0' => [['max_invoices' => 0], 'recurring_invoices_max_invoices_check'],
    'negative invoices created' => [['invoices_created' => -1], 'recurring_invoices_invoices_created_check'],
    'payment terms 366' => [['payment_terms' => 366], 'recurring_invoices_payment_terms_check'],
    'default tax rate above 100' => [['default_tax_rate' => '100.01'], 'recurring_invoices_default_tax_rate_range_check'],
    'negative default tax rate' => [['default_tax_rate' => '-0.01'], 'recurring_invoices_default_tax_rate_range_check'],
]);

test('the template edges are accepted', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);

    $template = RecurringInvoice::factory()->billedToCompany($company)->create([
        'day_of_month' => 31,
        'starts_on' => '2027-01-31',
        'next_issue_on' => '2027-01-31',
        'ends_on' => '2027-01-31',
        'max_invoices' => 1,
        'payment_terms' => 0,
        'default_tax_rate' => '100.00',
    ]);

    $fresh = $template->fresh();

    expect($fresh->contact_id)->toBeNull()
        ->and($fresh->day_of_month)->toBe(31)
        ->and($fresh->payment_terms)->toBe(0)
        ->and($fresh->default_tax_rate)->toBe('100.00')
        ->and(($this->insertTemplate)(['day_of_month' => 1, 'payment_terms' => 365, 'default_tax_rate' => '0.00', 'invoices_created' => 0]))->toBeTrue();
});

test('the database refuses a bad template line', function (array $attributes, string $constraint) {
    $template = ($this->template)();
    $before = DB::table('recurring_invoice_lines')->count();

    expect(fn () => DB::transaction(fn () => RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, ...$attributes])))
        ->toThrow(QueryException::class, $constraint);

    expect(DB::table('recurring_invoice_lines')->count())->toBe($before);
})->with([
    'zero quantity' => [['quantity' => '0.00'], 'recurring_invoice_lines_quantity_positive_check'],
    'negative unit price' => [['unit_price' => '-1.00'], 'recurring_invoice_lines_unit_price_not_negative_check'],
    'position zero' => [['position' => 0], 'recurring_invoice_lines_position_positive_check'],
    'tax rate above 100' => [['tax_rate' => '100.01'], 'recurring_invoice_lines_tax_rate_range_check'],
    'negative tax rate' => [['tax_rate' => '-0.01'], 'recurring_invoice_lines_tax_rate_range_check'],
]);

test('the template line edges are accepted', function () {
    $template = ($this->template)();

    $line = RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'quantity' => '0.01', 'unit_price' => '0.00', 'tax_rate' => '100.00']);

    expect($line->fresh()->unit_price)->toBe('0.00')->and($line->fresh()->tax_rate)->toBe('100.00');
});

test('a position is unique within a template', function () {
    $template = ($this->template)();
    $other = ($this->template)();
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 1]);

    expect(fn () => DB::transaction(fn () => RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 1])))
        ->toThrow(UniqueConstraintViolationException::class);

    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $other->id, 'position' => 1]);

    expect(DB::table('recurring_invoice_lines')->where('recurring_invoice_id', $template->id)->count())->toBe(1)
        ->and(DB::table('recurring_invoice_lines')->count())->toBe(2);
});

test('the database allows one invoice per template and month', function () {
    $template = ($this->template)();
    $other = ($this->template)();
    ($this->invoiceFor)($template, '2027-02-01')->save();

    $second = ($this->plainInvoice)();
    $second->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => '2027-02-01']);

    expect(fn () => DB::transaction(fn () => $second->save()))->toThrow(UniqueConstraintViolationException::class);

    expect(DB::table('invoices')->where('id', $second->id)->value('recurring_invoice_id'))->toBeNull();

    ($this->invoiceFor)($template, '2027-03-01')->save();
    ($this->invoiceFor)($other, '2027-02-01')->save();
    ($this->plainInvoice)();

    expect(DB::table('invoices')->where('recurring_invoice_id', $template->id)->count())->toBe(2)
        ->and(DB::table('invoices')->where('recurring_invoice_id', $other->id)->count())->toBe(1)
        ->and(DB::table('invoices')->whereNull('recurring_invoice_id')->whereNull('recurring_period')->count())->toBe(2);
});

test('the invoice columns stay consistent', function (?string $period, string $constraint) {
    $template = ($this->template)();
    $invoice = ($this->plainInvoice)();
    $invoice->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => $period]);

    expect(fn () => DB::transaction(fn () => $invoice->save()))->toThrow(QueryException::class, $constraint);

    expect(DB::table('invoices')->where('id', $invoice->id)->value('recurring_invoice_id'))->toBeNull();
})->with([
    'a template without a period' => [null, 'invoices_recurring_period_present_check'],
    'a period that is not the first of the month' => ['2027-02-05', 'invoices_recurring_period_month_check'],
]);

test('a period without a template is allowed', function () {
    $invoice = ($this->plainInvoice)();
    $invoice->forceFill(['recurring_period' => '2027-02-01'])->save();

    expect($invoice->fresh()->recurring_period->toDateString())->toBe('2027-02-01');
});

test('deleting a template keeps its invoices and deletes its lines', function () {
    $template = ($this->template)();
    $other = ($this->template)();
    $invoice = ($this->invoiceFor)($template, '2027-02-01');
    $invoice->save();
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 1]);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 2]);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $other->id, 'position' => 1]);

    $template->delete();

    $fresh = Invoice::withoutGlobalScopes()->find($invoice->id);

    expect($fresh)->not->toBeNull()
        ->and($fresh->recurring_invoice_id)->toBeNull()
        ->and($fresh->recurring_period->toDateString())->toBe('2027-02-01')
        ->and(DB::table('recurring_invoice_lines')->where('recurring_invoice_id', $template->id)->count())->toBe(0)
        ->and(DB::table('recurring_invoice_lines')->where('recurring_invoice_id', $other->id)->count())->toBe(1);
});

test('deleting the deal or the creator keeps the template', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id]);
    $user = User::factory()->create();
    $byDeal = RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'deal_id' => $deal->id]);
    $byUser = RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'created_by' => $user->id]);

    DB::table('deals')->where('id', $deal->id)->delete();
    DB::table('users')->where('id', $user->id)->delete();

    expect($byDeal->fresh()->deal_id)->toBeNull()
        ->and($byUser->fresh())->not->toBeNull()
        ->and($byUser->fresh()->created_by)->toBeNull();
});

test('a contact or a company with a template cannot be hard deleted by itself', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    RecurringInvoice::factory()->billedToCompany($company)->create();
    RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->contact->id]);

    expect(fn () => DB::transaction(fn () => DB::table('companies')->where('id', $company->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('contacts')->where('id', $this->contact->id)->delete()))->toThrow(QueryException::class)
        ->and(DB::table('recurring_invoices')->count())->toBe(2);
});

test('the casts and relations read back', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id]);
    $user = User::factory()->create();
    $template = RecurringInvoice::factory()->billedToCompany($company, true)->create([
        'deal_id' => $deal->id,
        'created_by' => $user->id,
        'paused_at' => '2027-01-05 10:00:00',
        'max_invoices' => 12,
        'ends_on' => '2027-12-01',
    ]);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 2]);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 1]);
    $invoice = ($this->invoiceFor)($template, '2027-02-01');
    $invoice->save();

    app(TenantContext::class)->run($this->acme->id, function () use ($template, $company, $deal, $user, $invoice) {
        $fresh = RecurringInvoice::query()->with(['company', 'contact', 'deal', 'creator', 'lines.recurringInvoice', 'invoices'])->find($template->id);
        $freshInvoice = Invoice::query()->with('recurringInvoice')->find($invoice->id);

        expect($fresh->currency)->toBe(Currency::Usd)
            ->and($fresh->default_tax_rate)->toBe('0.00')
            ->and($fresh->payment_terms)->toBe(30)
            ->and($fresh->day_of_month)->toBe(1)
            ->and($fresh->max_invoices)->toBe(12)
            ->and($fresh->invoices_created)->toBe(0)
            ->and($fresh->starts_on->toDateString())->toBe('2027-01-01')
            ->and($fresh->ends_on->toDateString())->toBe('2027-12-01')
            ->and($fresh->next_issue_on->toDateString())->toBe('2027-01-01')
            ->and($fresh->paused_at->toDateTimeString())->toBe('2027-01-05 10:00:00')
            ->and($fresh->company->is($company))->toBeTrue()
            ->and($fresh->contact->organization_id)->toBe($this->acme->id)
            ->and($fresh->deal->is($deal))->toBeTrue()
            ->and($fresh->creator->is($user))->toBeTrue()
            ->and($fresh->lines->pluck('position')->all())->toBe([1, 2])
            ->and($fresh->lines->first()->recurringInvoice->is($fresh))->toBeTrue()
            ->and($fresh->invoices->modelKeys())->toBe([$invoice->id])
            ->and($freshInvoice->recurringInvoice->is($fresh))->toBeTrue()
            ->and($freshInvoice->recurring_period->toDateString())->toBe('2027-02-01');
    });
});

test('a deleted contact and a deleted company are still read on the template', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = RecurringInvoice::factory()->billedToCompany($company, true)->create();
    Contact::query()->forOrganization($this->acme->id)->findOrFail($template->contact_id)->delete();
    Company::query()->forOrganization($this->acme->id)->findOrFail($company->id)->delete();

    app(TenantContext::class)->run($this->acme->id, function () use ($template, $company) {
        $fresh = RecurringInvoice::query()->with(['contact', 'company'])->find($template->id);

        expect($fresh->contact)->not->toBeNull()
            ->and($fresh->company->is($company))->toBeTrue();
    });
});

test('hostile: another organization sees nothing', function () {
    $template = ($this->template)($this->globex);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id]);

    app(TenantContext::class)->run($this->acme->id, function () use ($template) {
        expect(RecurringInvoice::query()->find($template->id))->toBeNull()
            ->and(RecurringInvoice::query()->count())->toBe(0)
            ->and(RecurringInvoiceLine::query()->count())->toBe(0);
    });

    app(TenantContext::class)->run($this->globex->id, function () use ($template) {
        expect(RecurringInvoice::query()->find($template->id))->not->toBeNull()
            ->and(RecurringInvoiceLine::query()->count())->toBe(1);
    });

    expect(RecurringInvoice::query()->count())->toBe(0)
        ->and(RecurringInvoiceLine::query()->count())->toBe(0);
});

test('hostile: a forged form cannot write the server-only columns', function () {
    $template = new RecurringInvoice;
    $template->fill(['next_issue_on' => '2020-01-01', 'invoices_created' => 0, 'paused_at' => now(), 'day_of_month' => 5]);

    $invoice = new Invoice;
    $invoice->fill(['recurring_invoice_id' => 1, 'recurring_period' => '2027-02-01', 'recurring_late' => true, 'status' => InvoiceStatus::Draft]);

    expect($template->getAttributes())->toBe(['day_of_month' => 5])
        ->and($invoice->getAttributes())->not->toHaveKey('recurring_invoice_id')
        ->and($invoice->getAttributes())->not->toHaveKey('recurring_period')
        ->and($invoice->getAttributes())->not->toHaveKey('recurring_late');

    $forged = [
        'organization_id' => $this->acme->id,
        'contact_id' => $this->contact->id,
        'currency' => Currency::Usd,
        'day_of_month' => 5,
        'starts_on' => '2027-01-01',
        'next_issue_on' => '2027-01-01',
        'invoices_created' => 9,
        'paused_at' => now(),
    ];

    expect(fn () => DB::transaction(fn () => RecurringInvoice::create($forged)))->toThrow(QueryException::class, 'next_issue_on');

    $created = RecurringInvoice::factory()->create(['organization_id' => $this->acme->id]);
    $created->fill(['invoices_created' => 9, 'paused_at' => now(), 'next_issue_on' => '2030-01-01'])->save();

    $fresh = $created->fresh();

    expect($fresh->invoices_created)->toBe(0)
        ->and($fresh->paused_at)->toBeNull()
        ->and($fresh->next_issue_on->toDateString())->toBe('2027-01-01');
});
