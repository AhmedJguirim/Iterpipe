<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * FEAT-260: the "Make recurring" action of the invoice page.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->member = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);
    $this->acme->members()->attach($this->member, ['role' => OrganizationRole::Member->value]);

    $this->actingAs($this->member);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);
    $this->invoice = recurringSourceInvoice($this->acme, ['contact_id' => $this->ada->id, 'deal_id' => $this->deal->id]);

    $this->page = fn (?Invoice $invoice = null) => Livewire::test(ViewInvoice::class, ['record' => ($invoice ?? $this->invoice)->id]);

    $this->assertNothingWritten = function (): void {
        $row = DB::table('invoices')->where('id', $this->invoice->id)->first();

        expect(RecurringInvoice::query()->count())->toBe(0)
            ->and(RecurringInvoiceLine::query()->count())->toBe(0)
            ->and($row->recurring_invoice_id)->toBeNull()
            ->and($row->recurring_period)->toBeNull();
    };
});

test('the modal opens with the day of the invoice and the earliest start', function () {
    $page = ($this->page)()->mountAction('makeRecurring')
        ->assertActionDataSet(['day_of_month' => 31, 'starts_on' => '2027-02-01', 'ends_on' => null, 'max_invoices' => null]);

    $action = $page->instance()->getMountedAction();

    expect($action->getModalHeading())->toBe('Make this invoice recurring?')
        ->and($action->getModalDescription())->toBe('A draft invoice with the same lines, tax and bill-to is created every month. Drafts are never sent automatically.')
        ->and($action->getModalSubmitActionLabel())->toBe('Make recurring');
});

test('the action stands before Edit on the invoice page', function () {
    $names = collect(($this->page)()->instance()->getCachedHeaderActions())->map(fn ($action) => $action->getName())->values()->all();

    expect($names)->toContain('makeRecurring', 'edit')
        ->and(array_search('makeRecurring', $names, true))->toBe(array_search('edit', $names, true) - 1);
});

test('submitting the defaults stores a copy of the invoice and links it', function () {
    $page = ($this->page)()->callAction('makeRecurring')->assertHasNoActionErrors();

    $template = RecurringInvoice::query()->sole();
    $line = RecurringInvoiceLine::query()->sole();
    $invoice = Invoice::query()->findOrFail($this->invoice->id);
    $notification = sentFilamentNotifications()->sole();

    expect([$template->contact_id, $template->deal_id, $template->currency, $template->payment_terms, $template->notes, $template->day_of_month])
        ->toBe([$this->ada->id, $this->deal->id, Currency::Usd, 15, 'Thanks', 31])
        ->and([$template->starts_on->toDateString(), $template->next_issue_on->toDateString(), $template->invoices_created, $template->paused_at, $template->created_by])
        ->toBe(['2027-02-01', '2027-02-28', 0, null, $this->member->id])
        ->and([$line->position, $line->description, $line->quantity, $line->unit_price, $line->tax_rate])
        ->toBe([1, 'Retainer', '2.00', '500.00', '19.00'])
        ->and($invoice->recurring_invoice_id)->toBe($template->id)
        ->and($invoice->recurring_period->toDateString())->toBe('2027-01-01')
        ->and($invoice->recurring_late)->toBeFalse()
        ->and([$invoice->status, $invoice->amount, $invoice->lines()->count()])->toBe([InvoiceStatus::Draft, '1190.00', 1])
        ->and($notification->getTitle())->toBe('Recurring invoice created')
        ->and($notification->getBody())->toBe('First draft: Feb 28, 2027. Drafts are never sent automatically.');

    $page->assertActionHidden('makeRecurring');
    ($this->page)()->assertActionHidden('makeRecurring');
});

test('the chosen day, start, end and maximum are stored', function () {
    ($this->page)()->callAction('makeRecurring', ['day_of_month' => 5, 'starts_on' => '2027-02-10', 'ends_on' => '2027-12-31', 'max_invoices' => 120])
        ->assertHasNoActionErrors();

    $template = RecurringInvoice::query()->sole();

    expect([$template->day_of_month, $template->starts_on->toDateString(), $template->next_issue_on->toDateString(), $template->ends_on->toDateString(), $template->max_invoices])
        ->toBe([5, '2027-02-10', '2027-03-05', '2027-12-31', 120]);
});

test('the form refuses an out of range value', function (array $values, string $field, ?string $message) {
    $page = ($this->page)()->callAction('makeRecurring', $values)->assertHasActionErrors([$field]);

    if ($message !== null) {
        expect($page->errors()->get('mountedActions.0.data.'.$field))->toBe([$message]);
    }

    ($this->assertNothingWritten)();
})->with([
    'day 0' => [['day_of_month' => 0], 'day_of_month', null],
    'day 32' => [['day_of_month' => 32], 'day_of_month', null],
    'day 1.5' => [['day_of_month' => '1.5'], 'day_of_month', null],
    'no day' => [['day_of_month' => ''], 'day_of_month', null],
    'start too early' => [['starts_on' => '2027-01-31'], 'starts_on', 'Choose a start date on or after Feb 1, 2027.'],
    'start too late' => [['starts_on' => '2029-02-02'], 'starts_on', 'Choose a start date on or before Feb 1, 2029.'],
    'no start' => [['starts_on' => null], 'starts_on', null],
    'end before start' => [['starts_on' => '2027-02-10', 'ends_on' => '2027-02-09'], 'ends_on', 'The end date can\'t be before the start date.'],
    'end too far' => [['ends_on' => '2101-01-01'], 'ends_on', 'Choose an earlier end date.'],
    'maximum 0' => [['max_invoices' => 0], 'max_invoices', null],
    'maximum 121' => [['max_invoices' => 121], 'max_invoices', null],
    'maximum 1.5' => [['max_invoices' => '1.5'], 'max_invoices', null],
]);

test('the form accepts the last allowed values', function () {
    ($this->page)()->callAction('makeRecurring', ['day_of_month' => 1, 'starts_on' => '2029-02-01', 'ends_on' => '2100-12-31', 'max_invoices' => 1])
        ->assertHasNoActionErrors();

    expect(RecurringInvoice::query()->count())->toBe(1);
});

test('an end date before the first invoice keeps the window open', function () {
    ($this->page)()
        ->callAction('makeRecurring', ['day_of_month' => 31, 'starts_on' => '2027-02-01', 'ends_on' => '2027-02-15'])
        ->assertActionMounted('makeRecurring')
        ->assertActionDataSet(['ends_on' => '2027-02-15']);

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Invoice not made recurring')
        ->and($notification->getBody())->toBe('No invoice would be created before the end date. Choose a later end date.')
        ->and($notification->getStatus())->toBe('danger');

    ($this->assertNothingWritten)();
});

test('a sent, paid or partly paid invoice can be made recurring, a cancelled or recurring one not', function (InvoiceStatus $status, bool $visible) {
    $this->invoice->update(['status' => $status]);

    $page = ($this->page)();

    $visible ? $page->assertActionVisible('makeRecurring') : $page->assertActionHidden('makeRecurring');
})->with([
    [InvoiceStatus::Sent, true],
    [InvoiceStatus::Paid, true],
    [InvoiceStatus::Partial, true],
    [InvoiceStatus::Overdue, true],
    [InvoiceStatus::Cancelled, false],
]);

test('the action is hidden on an invoice that already has a template', function () {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $this->invoice->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => '2027-01-01'])->save();

    ($this->page)()->assertActionHidden('makeRecurring');
});
