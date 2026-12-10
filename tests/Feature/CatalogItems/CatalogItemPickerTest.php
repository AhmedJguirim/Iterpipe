<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Support\BillingDocumentFields;
use App\Models\CatalogItem;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use App\Services\Quotes\QuotePdf;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Usd, 'default_tax_rate' => '0']);
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->consulting = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Consulting day', 'description' => 'Senior IT consulting (day)', 'unit_price' => '650.00', 'tax_rate' => null]);
    $this->audit = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Audit', 'description' => null, 'unit_price' => '1200.00', 'tax_rate' => '20.00']);
    CatalogItem::factory()->trashed()->create(['organization_id' => $this->org->id, 'name' => 'Legacy support hour', 'unit_price' => '90.00']);
    $this->globex = Organization::factory()->create();
    CatalogItem::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex secret', 'unit_price' => '999.00']);

    $this->invoicePage = fn (array $lines = [], array $state = []): Testable => Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => $lines, ...$state]);
    $this->quotePage = fn (array $lines = [], array $state = []): Testable => Livewire::test(CreateQuote::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => $lines, ...$state]);
    $this->money = fn (mixed $value): string => number_format((float) $value, 2, '.', '');
    $this->lineOf = fn (Testable $page, int $index = 0): array => [
        $page->get("data.lines.{$index}.description"),
        ($this->money)($page->get("data.lines.{$index}.quantity")),
        ($this->money)($page->get("data.lines.{$index}.unit_price")),
        ($this->money)($page->get("data.lines.{$index}.tax_rate")),
    ];
});

test('the options are the active items of the organization by name with their price', function () {
    expect(BillingDocumentFields::catalogItemOptions())->toBe([
        $this->audit->id => 'Audit — $1,200.00',
        $this->consulting->id => 'Consulting day — $650.00',
    ]);
});

test('picking fills the line and resets the select', function () {
    $page = ($this->invoicePage)([invoiceLineState('', '', '')]);

    $page->set('data.lines.0.catalog_item_id', $this->consulting->id)->assertNotNotified();

    expect(($this->lineOf)($page))->toBe(['Senior IT consulting (day)', '1.00', '650.00', '0.00'])
        ->and($page->get('data.lines.0.catalog_item_id'))->toBeNull();
});

test('an item with its own rate and no description', function () {
    $page = ($this->invoicePage)([invoiceLineState('', '1', '')]);

    $page->set('data.lines.0.catalog_item_id', $this->audit->id);

    expect(($this->lineOf)($page))->toBe(['Audit', '1.00', '1200.00', '20.00']);
});

test('an item without a rate follows the document default', function () {
    $page = ($this->invoicePage)([invoiceLineState('', '1', '')], ['default_tax_rate' => '10']);

    $page->set('data.lines.0.catalog_item_id', $this->consulting->id);

    expect(($this->money)($page->get('data.lines.0.tax_rate')))->toBe('10.00');
});

test('a pick replaces typed values but keeps a typed quantity', function () {
    $page = ($this->invoicePage)([invoiceLineState('My text', '3', '10', '5')]);

    $page->set('data.lines.0.catalog_item_id', $this->audit->id);

    expect(($this->lineOf)($page))->toBe(['Audit', '3.00', '1200.00', '20.00']);
});

test('a blank quantity becomes 1', function () {
    $page = ($this->invoicePage)([invoiceLineState('', '', '')]);

    $page->set('data.lines.0.catalog_item_id', $this->audit->id);

    expect(($this->money)($page->get('data.lines.0.quantity')))->toBe('1.00');
});

test('picking on the second line leaves the first alone', function () {
    $page = ($this->invoicePage)([invoiceLineState('Workshop', '2', '500'), invoiceLineState('', '1', '')]);

    $page->set('data.lines.1.catalog_item_id', $this->audit->id);

    expect(($this->lineOf)($page, 0))->toBe(['Workshop', '2.00', '500.00', '0.00'])
        ->and(($this->lineOf)($page, 1))->toBe(['Audit', '1.00', '1200.00', '20.00']);
});

test('saving stores a copy and later catalog changes do not touch the invoice or its PDF', function () {
    $page = ($this->invoicePage)([invoiceLineState('', '', '')]);
    $page->set('data.lines.0.catalog_item_id', $this->consulting->id)
        ->set('data.lines.0.quantity', '2')
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();
    $stored = fn (): array => $invoice->lines()->get()->map(fn ($line): array => [$line->description, $line->quantity, $line->unit_price, $line->tax_rate])->all();

    expect($stored())->toBe([['Senior IT consulting (day)', '2.00', '650.00', '0.00']])
        ->and($invoice->fresh()->amount)->toBe('1300.00');

    $this->consulting->update(['description' => 'Changed', 'unit_price' => '700.00', 'tax_rate' => '5.00']);
    $this->consulting->delete();

    $html = view('pdf.invoice', [
        'invoice' => Invoice::query()->findOrFail($invoice->id)->load(['contact', 'deal.pipelineStage', 'organization', 'lines']),
        'organization' => $this->org,
        'logoDataUri' => null,
    ])->render();

    expect($stored())->toBe([['Senior IT consulting (day)', '2.00', '650.00', '0.00']])
        ->and($invoice->fresh()->amount)->toBe('1300.00')
        ->and($html)->toContain('Senior IT consulting (day)')->toContain('650.00')->not->toContain('Changed')->not->toContain('700.00')
        ->and(BillingDocumentFields::catalogItemOptions())->not->toHaveKey($this->consulting->id);

    $edit = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    $key = array_key_first($edit->get('data.lines'));

    expect($edit->get("data.lines.{$key}.description"))->toBe('Senior IT consulting (day)')
        ->and(($this->money)($edit->get("data.lines.{$key}.unit_price")))->toBe('650.00');
});

test('the same on a quote', function () {
    $page = ($this->quotePage)([invoiceLineState('', '', '')]);
    $page->set('data.lines.0.catalog_item_id', $this->audit->id)->call('create')->assertHasNoFormErrors();

    $quote = Quote::query()->sole();
    $line = $quote->lines()->sole();

    expect([$line->description, $line->unit_price, $line->tax_rate])->toBe(['Audit', '1200.00', '20.00'])
        ->and($quote->amount)->toBe('1440.00');

    $this->audit->update(['unit_price' => '1.00']);

    $html = view('pdf.quote', QuotePdf::viewData(Quote::query()->findOrFail($quote->id)))->render();

    expect($quote->lines()->sole()->unit_price)->toBe('1200.00')
        ->and($html)->toContain('1,200.00')->not->toContain('$1.00');
});

test('editing a draft invoice can pick too', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->jane->id, 'status' => InvoiceStatus::Draft, 'amount' => '10.00', 'amount_paid' => 0, 'paid_at' => null]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Old', '1', '10.00')]);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    $key = array_key_first($page->get('data.lines'));

    $page->set("data.lines.{$key}.catalog_item_id", $this->audit->id)->call('save')->assertHasNoFormErrors();

    $line = $invoice->lines()->sole();

    expect([$line->description, $line->quantity, $line->unit_price, $line->tax_rate])->toBe(['Audit', '1.00', '1200.00', '20.00']);
});

test('a foreign currency still copies the number and warns', function (string $page, string $document) {
    $component = ($this->{$page})([invoiceLineState('', '', '')], ['currency' => 'EUR']);

    $component->set('data.lines.0.catalog_item_id', $this->consulting->id)
        ->assertNotified(Notification::make()->warning()->title('Check the unit price')->body("\"Consulting day\" costs 650.00 USD in the catalog. The number was copied as is to this EUR {$document}: change it if needed."))
        ->assertSee("Catalog prices are in USD. A price picked from the catalog is copied as is: check it for this EUR {$document}.");

    expect(($this->money)($component->get('data.lines.0.unit_price')))->toBe('650.00')
        ->and($component->get('data.lines.0.description'))->toBe('Senior IT consulting (day)');
})->with([
    'invoice' => ['invoicePage', 'invoice'],
    'quote' => ['quotePage', 'quote'],
]);

test('the warning uses the thousands separator', function () {
    ($this->invoicePage)([invoiceLineState('', '', '')], ['currency' => 'EUR'])
        ->set('data.lines.0.catalog_item_id', $this->audit->id)
        ->assertNotified(Notification::make()->warning()->title('Check the unit price')->body('"Audit" costs 1,200.00 USD in the catalog. The number was copied as is to this EUR invoice: change it if needed.'));
});

test('no warning in the home currency and no hint without a catalog', function () {
    $page = ($this->invoicePage)([invoiceLineState('', '', '')], ['currency' => 'USD']);

    $page->set('data.lines.0.catalog_item_id', $this->audit->id)
        ->assertNotNotified()
        ->assertDontSee('Catalog prices are in');

    CatalogItem::query()->get()->each->delete();

    ($this->invoicePage)([invoiceLineState('', '', '')], ['currency' => 'EUR'])->assertDontSee('Catalog prices are in');
});

test('the lock reason wins over the hint on a locked document', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->jane->id, 'status' => InvoiceStatus::Draft, 'currency' => Currency::Eur, 'exchange_rate' => '1.1', 'amount' => '10.00', 'amount_paid' => 0, 'paid_at' => null]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Old', '1', '10.00')]);
    $invoice->forceFill(['status' => InvoiceStatus::Sent])->save();

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertFormFieldIsDisabled('lines')
        ->assertDontSee('Catalog prices are in');
});
