<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Support\BillingDocumentFields;
use App\Models\CatalogItem;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\User;
use App\Services\Invoices\InvoiceLines;
use App\Support\NotificationText;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->update(['currency' => Currency::Usd, 'default_tax_rate' => '0']);
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->audit = CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => 'Audit', 'unit_price' => '1200.00', 'tax_rate' => '20.00']);
    $this->deleted = CatalogItem::factory()->trashed()->create(['organization_id' => $this->org->id, 'name' => 'Legacy support hour', 'unit_price' => '90.00']);
    $this->globex = Organization::factory()->create();
    $this->secret = CatalogItem::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex secret', 'unit_price' => '999.00']);

    $this->mine = invoiceLineState('Mine', '1', '10.00', '0');
    $this->lineState = fn ($page): array => [
        $page->get('data.lines.0.description'),
        $page->get('data.lines.0.quantity'),
        $page->get('data.lines.0.unit_price'),
        $page->get('data.lines.0.tax_rate'),
    ];
});

test('a forged item id fills nothing and says item not found', function (string $which) {
    $id = match ($which) {
        'other organization' => $this->secret->id,
        'deleted' => $this->deleted->id,
        default => 999999,
    };

    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => [$this->mine]])
        ->set('data.lines.0.catalog_item_id', $id)
        ->assertNotified(Notification::make()->danger()->title('Item not found')->body('This item is no longer in the catalog. Pick another one or type the line.'));

    expect(($this->lineState)($page))->toBe(['Mine', '1', '10.00', '0'])
        ->and($page->get('data.lines.0.catalog_item_id'))->toBeNull()
        ->and(Invoice::query()->count())->toBe(0)
        ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
})->with(['other organization', 'deleted', 'unknown']);

test('junk ids are ignored without an error', function (mixed $value) {
    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => [$this->mine]])
        ->set('data.lines.0.catalog_item_id', $value)
        ->assertNotNotified();

    expect(($this->lineState)($page))->toBe(['Mine', '1', '10.00', '0'])
        ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
})->with(['abc', '0', '-1', [['1']]]);

test('an item of another organization is never listed', function () {
    expect(BillingDocumentFields::catalogItemOptions())->not->toContain('Globex secret')
        ->and(array_keys(BillingDocumentFields::catalogItemOptions()))->not->toContain($this->secret->id);

    Livewire::test(CreateInvoice::class)->assertDontSee('Globex secret');
});

test('a forged pick on a sent invoice changes nothing stored', function () {
    $invoice = Invoice::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $this->jane->id, 'status' => InvoiceStatus::Draft, 'amount' => '10.00', 'amount_paid' => 0, 'paid_at' => null]);
    app(InvoiceLines::class)->replace($invoice, [invoiceLineState('Old', '1', '10.00', '0')]);
    $invoice->forceFill(['status' => InvoiceStatus::Sent])->save();

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);
    $key = array_key_first($page->get('data.lines'));

    $page->set("data.lines.{$key}.catalog_item_id", $this->audit->id)->call('save');

    $line = $invoice->lines()->sole();

    expect([$line->description, $line->quantity, $line->unit_price, $line->tax_rate])->toBe(['Old', '1.00', '10.00', '0.00'])
        ->and($invoice->fresh()->amount)->toBe('10.00');
});

test('an item name typed as markup is shown as text', function () {
    $payload = '<img src=x onerror=alert(1)>';
    CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => $payload, 'unit_price' => '5.00']);
    $item = CatalogItem::query()->where('name', $payload)->sole();

    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => [invoiceLineState('', '', '')], 'currency' => 'EUR'])
        ->assertDontSee($payload, false);

    $page->set('data.lines.0.catalog_item_id', $item->id)
        ->assertNotified(Notification::make()->warning()->title('Check the unit price')->body(NotificationText::plain("\"{$payload}\" costs 5.00 USD in the catalog. The number was copied as is to this EUR invoice: change it if needed.")));

    expect($page->get('data.lines.0.description'))->toBe($payload);
});

test('a junk value left in the picker is never validated or saved with the lines', function () {
    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => [$this->mine]])
        ->set('data.lines.0.catalog_item_id', 'abc')
        ->call('create')
        ->assertHasNoFormErrors();

    $line = Invoice::query()->sole()->lines()->sole();

    expect([$line->description, $line->quantity, $line->unit_price])->toBe(['Mine', '1.00', '10.00'])
        ->and(array_keys($line->getAttributes()))->not->toContain('catalog_item_id');
});
