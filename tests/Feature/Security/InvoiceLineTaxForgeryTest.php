<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('a member forging line_tax and line_total in the create form cannot change the stored tax', function () {
    Repeater::fake();

    $forged = [...invoiceLineState('Audit', '1', '100.00', '20'), 'line_tax' => '99.00', 'line_total' => '1.00'];

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [$forged]])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->firstOrFail();
    $line = $invoice->lines()->firstOrFail();

    expect($invoice->amount)->toBe('120.00')
        ->and($invoice->tax_total)->toBe('20.00')
        ->and($line->line_total)->toBe('100.00')
        ->and($line->line_tax)->toBe('20.00');
});

test('a forged tax total and amount in the form data are ignored', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '20')]])
        ->set('data.tax_total', '50.00')
        ->set('data.amount', '999.00')
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->firstOrFail();

    expect($invoice->tax_total)->toBe('20.00')
        ->and($invoice->amount)->toBe('120.00');
});

test('a forged out-of-range rate set straight into the Livewire state is refused', function () {
    Repeater::fake();

    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '20')]])
        ->set('data.lines.0.tax_rate', '150')
        ->call('create')
        ->assertHasFormErrors(['lines.0.tax_rate']);

    expect($page->errors()->get('data.lines.0.tax_rate'))->toBe(['Enter a tax rate from 0 to 100 with at most 2 decimals.'])
        ->and(Invoice::query()->count())->toBe(0)
        ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('a forged array rate is refused and nothing is written', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '20')]])
        ->set('data.lines.0.tax_rate', ['20'])
        ->call('create')
        ->assertHasFormErrors(['lines.0.tax_rate']);

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('a negative-zero rate is turned into a plain zero by the form (Filament 5.12) and never reaches the service as a refusal', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('Audit', '1', '100.00', '-0')]])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(sentFilamentNotifications()->last()->getTitle())->toBe('Invoice created')
        ->and(Invoice::query()->count())->toBe(1)
        ->and(InvoiceLine::query()->withoutGlobalScopes()->pluck('tax_rate')->all())->toBe(['0.00'])
        ->and(Invoice::query()->firstOrFail()->tax_total)->toBe('0.00');
});

test('forged rates on an issued invoice are ignored', function () {
    Repeater::fake();

    $invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'status' => InvoiceStatus::Draft,
        'amount' => '100.00',
        'amount_paid' => 0,
        'paid_at' => null,
        'due_at' => '2026-03-20',
    ]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Audit', '1', '100.00')]);
    $invoice->forceFill(['status' => InvoiceStatus::Sent])->save();

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.lines', [invoiceLineState('X', '1', '1', '50')])
        ->call('save');

    $invoice->refresh();
    $line = $invoice->lines()->sole();

    expect($invoice->amount)->toBe('100.00')
        ->and($invoice->tax_total)->toBe('0.00')
        ->and($line->description)->toBe('Audit')
        ->and($line->tax_rate)->toBe('0.00')
        ->and($invoice->lines()->count())->toBe(1);
});

test('the service input of the form keeps four line keys', function () {
    $lines = BillingDocumentFields::linesForService([
        [...invoiceLineState('A', '2', '10.00', '20'), 'line_tax' => '9.99', 'organization_id' => 99, 'invoice_id' => 1],
        'not an array',
        ['description' => 'B', 'quantity' => 1, 'unit_price' => 2.5, 'tax_rate' => 20],
        ['description' => 'C', 'quantity' => '1', 'unit_price' => '5', 'tax_rate' => 5.5],
        ['description' => 'D', 'quantity' => '1', 'unit_price' => '5', 'tax_rate' => null],
    ]);

    expect($lines)->toBe([
        ['description' => 'A', 'quantity' => '2', 'unit_price' => '10.00', 'tax_rate' => '20'],
        'not an array',
        ['description' => 'B', 'quantity' => '1', 'unit_price' => '2.5', 'tax_rate' => '20'],
        ['description' => 'C', 'quantity' => '1', 'unit_price' => '5', 'tax_rate' => '5.5'],
        ['description' => 'D', 'quantity' => '1', 'unit_price' => '5', 'tax_rate' => null],
    ])->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
});
