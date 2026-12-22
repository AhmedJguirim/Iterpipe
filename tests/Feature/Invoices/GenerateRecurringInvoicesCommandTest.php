<?php

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceSequence;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Services\Invoices\InvoiceNumbers;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));
    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis']);
    $this->globex = Organization::factory()->create(['timezone' => 'UTC']);

    $this->due = function (Organization $organization, array $attributes = []): RecurringInvoice {
        $template = RecurringInvoice::factory()->create([
            'organization_id' => $organization->id,
            'next_issue_on' => '2027-02-01',
            ...$attributes,
        ]);

        RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id]);

        return $template;
    };

    $this->run = function (): array {
        $code = Artisan::call('invoices:generate-recurring');

        return [$code, trim(Artisan::output())];
    };

    $this->invoicesOf = fn (Organization $organization) => Invoice::query()->forOrganization($organization->id)->get();
});

test('each organization gets its own numbers and contacts', function () {
    $ours = ($this->due)($this->acme);
    $theirs = ($this->due)($this->globex);

    [$code, $output] = ($this->run)();

    $ourInvoice = ($this->invoicesOf)($this->acme)->sole();
    $theirInvoice = ($this->invoicesOf)($this->globex)->sole();

    expect($code)->toBe(0)
        ->and($output)->toBe('Created 2 draft invoices, skipped 0, failed 0.')
        ->and($ourInvoice->invoice_number)->toBe('INV-2027-001')
        ->and($theirInvoice->invoice_number)->toBe('INV-2027-001')
        ->and($ourInvoice->contact_id)->toBe($ours->contact_id)
        ->and($theirInvoice->contact_id)->toBe($theirs->contact_id)
        ->and($ourInvoice->recurring_invoice_id)->toBe($ours->id)
        ->and($theirInvoice->recurring_invoice_id)->toBe($theirs->id);
});

test('hostile: a deleted organization gets nothing', function () {
    ($this->due)($this->acme);
    ($this->due)($this->globex);
    $this->globex->delete();

    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)
        ->and($output)->toBe('Created 1 draft invoice, skipped 0, failed 0.')
        ->and(($this->invoicesOf)($this->globex))->toHaveCount(0);
});

test('one failure does not stop the rest', function () {
    $broken = ($this->due)($this->acme);
    $next = ($this->due)($this->acme);
    ($this->due)($this->globex);
    Invoice::creating(function (Invoice $invoice) use ($broken): void {
        if ($invoice->recurring_invoice_id === $broken->id) {
            throw new RuntimeException('boom');
        }
    });
    Exceptions::fake();

    [$code, $output] = ($this->run)();

    expect($code)->toBe(1)
        ->and($output)->toContain("Template #{$broken->id} failed, see the log.")
        ->and($output)->toEndWith('Created 2 draft invoices, skipped 0, failed 1.')
        ->and($output)->not->toContain('boom')
        ->and(Invoice::query()->withoutGlobalScope('organization')->where('recurring_invoice_id', $broken->id)->count())->toBe(0)
        ->and(($this->invoicesOf)($this->acme)->sole()->recurring_invoice_id)->toBe($next->id)
        ->and(($this->invoicesOf)($this->acme)->sole()->invoice_number)->toBe('INV-2027-001')
        ->and(InvoiceLine::query()->forOrganization($this->acme->id)->count())->toBe(1)
        ->and(InvoiceSequence::query()->forOrganization($this->acme->id)->sole()->last_sequence)->toBe(1)
        ->and(InvoiceNumbers::preview($this->acme))->toBe('INV-2027-002')
        ->and($broken->next_issue_on->toDateString())->toBe(RecurringInvoice::query()->forOrganization($this->acme->id)->find($broken->id)->next_issue_on->toDateString())
        ->and(($this->invoicesOf)($this->globex))->toHaveCount(1);

    Exceptions::assertReported(RuntimeException::class);
});

test('hostile: user text never reaches the console', function (bool $blocked) {
    $hostile = '<error>Eve</error>';
    $contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => $hostile]);
    $template = RecurringInvoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $contact->id,
        'notes' => $hostile,
        'tax_exempt_note' => $hostile,
        'next_issue_on' => '2027-02-01',
    ]);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'description' => $hostile]);

    if ($blocked) {
        $contact->delete();
    }

    [, $output] = ($this->run)();

    expect($output)->not->toContain('Eve')
        ->and($output)->toEndWith($blocked ? 'skipped 1, failed 0.' : 'Created 1 draft invoice, skipped 0, failed 0.');
})->with(['generated' => false, 'skipped' => true]);

test('the command is scheduled', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'invoices:generate-recurring'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('10 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(60);
});
