<?php

use App\Enums\InvoicePaymentKind;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\Invoices\InvoiceLedger;
use App\Services\Invoices\InvoiceLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-03-10 12:00:00');

    $this->user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->user->personalOrganization();
    $this->actingAs($this->user);
    Filament::setTenant($this->org);

    $this->contact = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->contact->id,
        'created_by' => $this->user->id,
        'title' => 'TechCorp Infra Expansion',
        'value' => '85000.00',
    ]);

    $this->makeFormInvoice = function (InvoiceStatus $status = InvoiceStatus::Draft, array $lines = [], array $attributes = []): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->contact->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '100.00',
            'amount_paid' => 0,
            'paid_at' => null,
            'due_at' => '2026-03-20',
            ...$attributes,
        ]);

        if ($lines !== []) {
            app(InvoiceLines::class)->replace($invoice, $lines);
        }

        if ($status !== InvoiceStatus::Draft) {
            $invoice->forceFill(['status' => $status])->save();
        }

        return $invoice->refresh();
    };
    $this->oneLineA = [invoiceLineState('A', '1', '100.00')];
    $this->createPage = fn (array $lines): Testable => Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => $lines]);
    $this->lastNotification = function (): Notification {
        $component = sentFilamentNotifications();

        return $component->last();
    };
    $this->nothingWritten = function (): void {
        expect(Invoice::query()->count())->toBe(0)
            ->and(InvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('creating an invoice stores the lines and their rounded sum', function () {
    Repeater::fake();

    ($this->createPage)([
        invoiceLineState('Discovery workshop', '1.5', '33.33'),
        invoiceLineState('Hosting', '3', '1200'),
        invoiceLineState('Rounding check', '0.33', '0.15'),
    ])->call('create')->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->amount)->toBe('3650.05')
        ->and($invoice->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->invoice_number)->toBe('INV-2026-001')
        ->and($invoice->lines->pluck('position')->all())->toBe([1, 2, 3])
        ->and($invoice->lines->pluck('line_total')->all())->toBe(['50.00', '3600.00', '0.05']);
});

test('the total and the line totals follow the typed values', function () {
    Repeater::fake();

    $page = ($this->createPage)([invoiceLineState('A', '1.5', '33.33'), invoiceLineState('B', '3', '1200')])
        ->assertSee('$3,650.00')
        ->assertSee('50.00')
        ->assertSee('3,600.00');

    $page->fillForm(['currency' => 'EUR'])->assertSee('€3,650.00');

    $page->fillForm(['lines' => [invoiceLineState('A', '2', '10'), invoiceLineState('B', 'abc', '5')]])
        ->assertSee('20.00')
        ->assertSee('€20.00')
        ->assertSee('—');
});

test('the edit page shows the net total of each stored line', function () {
    Repeater::fake();

    $invoice = ($this->makeFormInvoice)(InvoiceStatus::Draft, [
        invoiceLineState('A', '2', '1234.50', '0'),
        invoiceLineState('B', '3', '7.25', '0'),
    ]);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertSee('2,469.00')
        ->assertSee('21.75')
        ->assertSee('$2,490.75');
});

test('the lines for the service turn ints and floats into strings and keep absent keys absent', function () {
    expect(BillingDocumentFields::linesForService([['description' => 'A', 'quantity' => 2, 'unit_price' => 1500.0, 'line_tax' => 5]]))
        ->toBe([['description' => 'A', 'quantity' => '2', 'unit_price' => '1500']]);
});

test('the form starts with one empty line of quantity 1', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->assertFormSet(['lines.0.description' => null, 'lines.0.quantity' => '1', 'lines.0.unit_price' => null]);
});

test('line validation messages', function (array $change, string $field, string $message) {
    Repeater::fake();

    $page = ($this->createPage)([[...invoiceLineState(), ...$change]])->call('create');

    expect($page->errors()->get("data.lines.0.{$field}"))->toBe([$message]);

    ($this->nothingWritten)();
})->with([
    'no description' => [['description' => ''], 'description', 'Enter a description.'],
    '256 characters' => [['description' => str_repeat('a', 256)], 'description', "The description can't be longer than 255 characters."],
    'quantity 0' => [['quantity' => '0'], 'quantity', 'Enter a quantity above 0 with at most 2 decimals.'],
    'quantity 3 decimals' => [['quantity' => '1.505'], 'quantity', 'Enter a quantity above 0 with at most 2 decimals.'],
    'no quantity' => [['quantity' => ''], 'quantity', 'Enter a quantity above 0 with at most 2 decimals.'],
    'negative unit price' => [['unit_price' => '-5'], 'unit_price', 'Enter a unit price of 0 or more with at most 2 decimals.'],
    'unit price 3 decimals' => [['unit_price' => '10.999'], 'unit_price', 'Enter a unit price of 0 or more with at most 2 decimals.'],
    'unit price too large' => [['unit_price' => '100000000'], 'unit_price', "The unit price can't be more than 99,999,999.99."],
]);

test('an invoice without any line is refused', function () {
    ($this->createPage)([])->call('create');

    ($this->nothingWritten)();

    $page = ($this->createPage)([])->call('create');

    expect($page->errors()->get('data.lines'))->toBe(['An invoice needs at least one line.']);
});

test('more than 100 lines are refused', function () {
    $page = ($this->createPage)(array_fill(0, 101, invoiceLineState()))->call('create');

    expect($page->errors()->get('data.lines'))->toBe(['An invoice can have at most 100 lines.']);

    ($this->nothingWritten)();
});

test('a total above the limit is refused by the service with a notification and leaves no gap', function () {
    Repeater::fake();

    ($this->createPage)([invoiceLineState('A', '1', '60000000.00'), invoiceLineState('B', '1', '60000000.00')])
        ->call('create')
        ->assertNotified('Invoice not created');

    ($this->nothingWritten)();

    ($this->createPage)($this->oneLineA)->call('create')->assertHasNoFormErrors();

    expect(Invoice::query()->sole()->invoice_number)->toBe('INV-2026-001');
});

test('the refusal notification carries the service message', function () {
    Repeater::fake();

    ($this->createPage)([invoiceLineState('A', '1', '60000000.00'), invoiceLineState('B', '1', '60000000.00')])
        ->call('create');

    $notification = ($this->lastNotification)();

    expect($notification->getTitle())->toBe('Invoice not created')
        ->and($notification->getBody())->toBe("The invoice total can't be more than \$99,999,999.99.");
});

test('the deal fills the first empty line in the home currency only', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'currency' => 'EUR'])
        ->set('data.deal_id', $this->deal->id)
        ->assertFormSet(['lines.0.unit_price' => null, 'lines.0.description' => null])
        ->fillForm(['currency' => 'USD'])
        ->set('data.deal_id', null)
        ->set('data.deal_id', $this->deal->id)
        ->assertFormSet(['lines.0.description' => 'TechCorp Infra Expansion', 'lines.0.unit_price' => '85000.00']);
});

test('the deal does not overwrite a typed line', function () {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [invoiceLineState('My own text', '1', '10')]])
        ->set('data.deal_id', $this->deal->id)
        ->assertFormSet(['lines.0.description' => 'My own text', 'lines.0.unit_price' => '10']);
});

test('the deal leaves a line alone when only one half of it is typed', function (?string $description, ?string $unitPrice) {
    Repeater::fake();

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id, 'lines' => [['description' => $description, 'quantity' => '1', 'unit_price' => $unitPrice]]])
        ->set('data.deal_id', $this->deal->id)
        ->assertFormSet(['lines.0.description' => $description, 'lines.0.unit_price' => $unitPrice]);
})->with([
    'only a unit price' => [null, '10'],
    'only a description' => ['My own text', null],
]);

test('a deal without a value fills the title only', function () {
    Repeater::fake();

    $this->deal->update(['value' => null]);

    Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id])
        ->set('data.deal_id', $this->deal->id)
        ->assertFormSet(['lines.0.description' => 'TechCorp Infra Expansion', 'lines.0.unit_price' => null]);
});

test('changing the contact keeps the lines and clears the deal', function () {
    Repeater::fake();

    $other = Contact::factory()->create(['organization_id' => $this->org->id]);

    ($this->createPage)([invoiceLineState('Workshop', '2', '500')])
        ->set('data.deal_id', $this->deal->id)
        ->set('data.contact_id', $other->id)
        ->assertFormSet(['deal_id' => null, 'lines.0.description' => 'Workshop', 'lines.0.quantity' => '2', 'lines.0.unit_price' => '500']);
});

test('the ?deal= link prefills one line', function () {
    Repeater::fake();

    Livewire::withQueryParams(['deal' => (string) $this->deal->id])->test(CreateInvoice::class)
        ->assertFormSet(['lines.0.description' => 'TechCorp Infra Expansion', 'lines.0.quantity' => '1', 'lines.0.unit_price' => '85000.00'])
        ->call('create')
        ->assertHasNoFormErrors();

    $invoice = Invoice::query()->sole();

    expect($invoice->amount)->toBe('85000.00')
        ->and($invoice->lines)->toHaveCount(1);
});

test('editing a draft rewrites its lines and amount', function () {
    Repeater::fake();

    $invoice = ($this->makeFormInvoice)(lines: [invoiceLineState('A', '1', '100.00'), invoiceLineState('B', '2', '50.00')]);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertFormSet([
            'lines.0.description' => 'A', 'lines.0.quantity' => '1.00', 'lines.0.unit_price' => '100.00',
            'lines.1.description' => 'B', 'lines.1.quantity' => '2.00', 'lines.1.unit_price' => '50.00',
        ])
        ->fillForm(['lines' => [invoiceLineState('C', '3', '10.00')]])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->amount)->toBe('30.00')
        ->and($invoice->lines->pluck('description')->all())->toBe(['C'])
        ->and($invoice->lines->first()->line_total)->toBe('30.00');
});

test('a draft without lines shows one line built from its amount', function () {
    Repeater::fake();

    $invoice = ($this->makeFormInvoice)(attributes: ['amount' => '5600.00', 'deal_id' => $this->deal->id]);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->assertFormSet(['lines.0.description' => 'TechCorp Infra Expansion', 'lines.0.quantity' => '1.00', 'lines.0.unit_price' => '5600.00'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoice->refresh()->amount)->toBe('5600.00')
        ->and($invoice->lines)->toHaveCount(1);

    $plain = ($this->makeFormInvoice)(attributes: ['amount' => '70.00', 'invoice_number' => 'INV-2026-007']);

    Livewire::test(EditInvoice::class, ['record' => $plain->id])
        ->assertFormSet(['lines.0.description' => 'Invoice INV-2026-007', 'lines.0.unit_price' => '70.00']);
});

test('a draft moved to sent in the same save keeps the new lines', function () {
    Repeater::fake();

    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['lines' => [invoiceLineState('A', '2', '100.00')], 'status' => InvoiceStatus::Sent->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoice->refresh()->amount)->toBe('200.00')
        ->and($invoice->status)->toBe(InvoiceStatus::Sent);
});

test('locked invoices show their lines read-only', function (string $state, string $message) {
    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    match ($state) {
        'sent' => $invoice->forceFill(['status' => InvoiceStatus::Sent])->save(),
        'cancelled' => $invoice->forceFill(['status' => InvoiceStatus::Cancelled])->save(),
        'partial' => (function () use ($invoice): void {
            $invoice->forceFill(['status' => InvoiceStatus::Sent])->save();
            app(InvoiceLedger::class)->record($invoice->refresh(), InvoicePaymentKind::Payment, '40.00', '2026-03-10', null, null, $this->user);
        })(),
        'draft with payment' => InvoicePayment::factory()->create(['invoice_id' => $invoice->id, 'amount' => '40.00']),
    };

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])->assertFormFieldIsDisabled('lines');

    $field = $page->instance()->getSchema('form')->getComponent('lines');
    $helper = collect($field->getChildComponents($field::BELOW_CONTENT_SCHEMA_KEY))->map(fn ($component): string => (string) $component->getContent())->implode(' ');

    expect($helper)->toBe($message);

    $page->assertSee('$100.00');
})->with([
    'sent' => ['sent', "The lines can't change once the invoice is issued."],
    'partial' => ['partial', "The lines can't change once the invoice is issued."],
    'cancelled' => ['cancelled', "The lines can't change once the invoice is issued."],
    'draft with payment' => ['draft with payment', "The lines can't change once a payment is recorded."],
]);

test('a draft is editable', function () {
    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])->assertFormFieldIsEnabled('lines');

    $field = $page->instance()->getSchema('form')->getComponent('lines');

    expect($field->getChildSchema($field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [])->toBe([]);
});

test('a member edits the lines of a draft', function () {
    Repeater::fake();

    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($member);

    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['lines' => [invoiceLineState('M', '1', '10.00')]])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoice->refresh()->amount)->toBe('10.00');
});

test('a forged amount is never stored', function () {
    Repeater::fake();

    ($this->createPage)($this->oneLineA)->set('data.amount', 1)->call('create')->assertHasNoFormErrors();

    expect(Invoice::query()->sole()->amount)->toBe('100.00');

    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.amount', 1)
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoice->refresh()->amount)->toBe('100.00');
});

test('forged lines on an issued invoice are ignored', function () {
    $invoice = ($this->makeFormInvoice)(InvoiceStatus::Sent, $this->oneLineA);

    Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->set('data.lines', [['description' => 'X', 'quantity' => '1', 'unit_price' => '1']])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->amount)->toBe('100.00')
        ->and($invoice->lines->pluck('description')->all())->toBe(['A']);
});

test('a page opened before the invoice was sent saves no lines and keeps the invoice as it is', function () {
    Repeater::fake();

    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id]);

    $invoice->fresh()->update(['status' => InvoiceStatus::Sent]);

    $page->fillForm(['lines' => [invoiceLineState('B', '1', '5.00')]])->call('save')->assertHasNoFormErrors();

    $invoice->refresh();

    expect($invoice->amount)->toBe('100.00')
        ->and($invoice->lines->pluck('description')->all())->toBe(['A']);
});

test('an invoice issued between the validation and the write is refused and writes nothing', function () {
    Repeater::fake();

    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])
        ->fillForm(['lines' => [invoiceLineState('B', '1', '5.00')], 'notes' => 'changed']);

    $issued = false;

    DB::beforeExecuting(function (string $query) use (&$issued, $invoice): void {
        if ($issued || ! str_contains($query, 'from "contacts"')) {
            return;
        }

        $issued = true;
        DB::table('invoices')->where('id', $invoice->id)->update(['status' => InvoiceStatus::Sent->value]);
    });

    $page->call('save');

    $notification = ($this->lastNotification)();
    $invoice->refresh();

    expect($issued)->toBeTrue()
        ->and($notification->getTitle())->toBe('Invoice not saved')
        ->and($notification->getBody())->toBe("The lines can't change once the invoice is issued.")
        ->and($invoice->status)->toBe(InvoiceStatus::Sent)
        ->and($invoice->notes)->not->toBe('changed')
        ->and($invoice->amount)->toBe('100.00')
        ->and($invoice->lines->pluck('description')->all())->toBe(['A']);
});

test('a forged non-array lines state is refused, never a 500', function (mixed $forged) {
    config(['app.debug' => true]);

    $page = Livewire::test(CreateInvoice::class)
        ->fillForm(['contact_id' => $this->contact->id])
        ->set('data.lines', $forged)
        ->call('create');

    expect($page->errors()->all())->not->toBe([]);

    ($this->nothingWritten)();
})->with(['a string' => 'oops', 'an integer' => 5, 'a line that is a string' => [['oops']]]);

test('the edit page drops a typed amount before writing', function () {
    $invoice = ($this->makeFormInvoice)(lines: $this->oneLineA);

    $page = Livewire::test(EditInvoice::class, ['record' => $invoice->id])->instance();

    (new ReflectionMethod($page, 'handleRecordUpdate'))->invoke($page, $invoice, [
        'amount' => 1,
        'lines' => [invoiceLineState('B', '2', '10.00')],
        'notes' => 'kept',
    ]);

    $invoice->refresh();

    expect($invoice->amount)->toBe('20.00')
        ->and($invoice->notes)->toBe('kept');
});
