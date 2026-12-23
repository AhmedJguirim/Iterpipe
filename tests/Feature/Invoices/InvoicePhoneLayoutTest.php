<?php

use App\Enums\InvoiceStatus;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Widgets\OverdueInvoicesWidget;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo('2026-02-21 12:00:00');

    $user = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $organization = $user->personalOrganization();
    $this->actingAs($user);
    Filament::setTenant($organization);

    $contact = Contact::factory()->create(['organization_id' => $organization->id, 'name' => 'Ingrid Svensson']);
    $company = Company::factory()->create(['organization_id' => $organization->id, 'name' => 'Nordic Security']);

    $invoice = fn (string $number, ?Company $billedCompany): Invoice => Invoice::factory()->create([
        'organization_id' => $organization->id,
        'contact_id' => $contact->id,
        'company_id' => $billedCompany?->id,
        'invoice_number' => $number,
        'status' => InvoiceStatus::Sent,
        'amount' => 100,
        'amount_paid' => 0,
        'paid_at' => null,
        'due_at' => '2026-02-12',
    ]);

    $this->withCompany = $invoice('INV-A', $company);
    $this->withoutCompany = $invoice('INV-B', null);
});

test('a phone card keeps the invoice name and four fields', function (string $host, array $shown, array $hidden) {
    $table = Livewire::test($host)
        ->assertCanSeeTableRecords([$this->withCompany, $this->withoutCompany])
        ->instance()
        ->getTable();

    $visibleFrom = fn (string $column, Invoice $invoice): ?string => $table->getColumn($column)->record($invoice)->getVisibleFrom();

    expect($table->isStackedOnMobile())->toBeTrue();

    foreach ([$this->withCompany, $this->withoutCompany] as $invoice) {
        foreach ($shown as $column) {
            expect($visibleFrom($column, $invoice))->toBeNull("{$column} is hidden on {$invoice->invoice_number}");
        }

        foreach ($hidden as $column) {
            expect($visibleFrom($column, $invoice))->toBe('sm', "{$column} is shown on {$invoice->invoice_number}");
        }
    }

    expect($visibleFrom('company.name', $this->withCompany))->toBeNull()
        ->and($visibleFrom('contact.name', $this->withCompany))->toBe('sm')
        ->and($visibleFrom('company.name', $this->withoutCompany))->toBe('sm')
        ->and($visibleFrom('contact.name', $this->withoutCompany))->toBeNull();
})->with([
    'invoice list' => [ListInvoices::class, ['invoice_number', 'amount', 'status', 'due_at'], ['deal.title', 'recurring', 'issued_at', 'paid_at']],
    'overdue invoices widget' => [OverdueInvoicesWidget::class, ['invoice_number', 'balance', 'due_at', 'days_late'], []],
]);

test('the payment window carries the class the phone theme rules target', function (Closure $mount) {
    $component = $mount->call($this);

    expect($component->instance()->getMountedAction()->getExtraModalWindowAttributes()['class'] ?? null)->toBe('record-payment-window')
        ->and(file_get_contents(resource_path('css/filament/admin/theme.css')))->toContain('.record-payment-window');
})->with([
    'invoice page' => [fn (): Testable => Livewire::test(ViewInvoice::class, ['record' => $this->withoutCompany->id])->mountAction('recordPayment')],
    'list row' => [fn (): Testable => Livewire::test(ListInvoices::class)->mountAction(TestAction::make('recordPayment')->table($this->withoutCompany))],
]);
