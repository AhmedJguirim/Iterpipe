<?php

use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

const STALE_EDIT_TITLE = 'Status not changed';
const STALE_EDIT_BODY = 'This invoice was marked as Sent after you opened it, so its status stays Sent. Your other changes were saved.';

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();

    $this->carl = User::factory()->onboardingCompleted()->create(['name' => 'Carl']);
    $this->org->members()->attach($this->carl, ['role' => OrganizationRole::Member->value]);

    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia']);
    $this->org->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);

    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => Contact::factory()->create(['organization_id' => $this->org->id])->id,
        'created_by' => $this->carl->id,
        'invoice_number' => 'INV-2026-006',
        'amount' => '5600.00',
        'amount_paid' => 0,
        'status' => InvoiceStatus::Draft,
        'due_at' => '2026-02-26',
        'paid_at' => null,
    ]);

    $this->openAs = function (User $user) {
        $this->actingAs($user);
        Filament::setTenant($this->org);

        return Livewire::test(EditInvoice::class, ['record' => $this->invoice->id]);
    };

    $this->staleNotification = fn (): Notification => Notification::make()->warning()->title(STALE_EDIT_TITLE)->body(STALE_EDIT_BODY);
});

it('keeps the stored status, saves the other fields and warns when the owner saves a stale page', function () {
    $page = ($this->openAs)($this->owner);
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);

    $page->fillForm(['notes' => 'typo fix'])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(($this->staleNotification)())
        ->assertSchemaStateSet(['status' => 'sent']);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($this->invoice->notes)->toBe('typo fix');
});

it('does not warn again on a second save of the same page', function () {
    $page = ($this->openAs)($this->owner);
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);
    $page->fillForm(['notes' => 'typo fix'])->call('save');
    sentFilamentNotificationData();

    $page->fillForm(['notes' => 'second fix'])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(STALE_EDIT_TITLE);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($this->invoice->notes)->toBe('second fix');
});

it('applies a status the user picked on a stale page and logs the true transition', function () {
    $log = fakeSecurityLog();
    $page = ($this->openAs)($this->owner);
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);

    $page->fillForm(['status' => InvoiceStatus::Cancelled->value])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(STALE_EDIT_TITLE);

    $entries = securityLogEntries($log);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Cancelled)
        ->and($entries)->toHaveCount(1)
        ->and($entries[0]['event'])->toBe('invoice.cancelled')
        ->and($entries[0]['level'])->toBe('warning')
        ->and($entries[0]['context'])->toMatchArray(['invoice_id' => $this->invoice->id, 'from_status' => 'sent', 'source' => 'edit_form']);
});

it('still applies an ordinary status change', function () {
    $page = ($this->openAs)($this->owner);

    $page->fillForm(['status' => InvoiceStatus::Sent->value])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(STALE_EDIT_TITLE);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent);
});

it('does not refuse a member who edits the notes on a stale page', function () {
    $page = ($this->openAs)($this->mia);
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);

    $page->fillForm(['notes' => 'call first'])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(($this->staleNotification)());

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($this->invoice->notes)->toBe('call first');
});

it('still refuses a member who picks another status on a stale page', function () {
    $page = ($this->openAs)($this->mia);
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);

    $page->fillForm(['status' => InvoiceStatus::Cancelled->value, 'notes' => 'nope'])->call('save')
        ->assertHasFormErrors(['status']);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($this->invoice->notes)->not->toBe('nope');
});

it('refuses a forged baseline from the browser', function () {
    $page = ($this->openAs)($this->owner);

    expect(fn () => $page->set('statusWhenOpened', 'sent'))->toThrow(CannotUpdateLockedPropertyException::class);
    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Draft);
});

it('does not touch the status of an unchanged page', function () {
    $page = ($this->openAs)($this->owner);

    $page->fillForm(['notes' => 'plain'])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotNotified(STALE_EDIT_TITLE);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Draft)
        ->and($this->invoice->notes)->toBe('plain');
});

it('compares a second save with what the page last saved', function () {
    $page = ($this->openAs)($this->owner);
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);
    $page->fillForm(['notes' => 'first'])->call('save');

    $this->invoice->fresh()->update(['status' => InvoiceStatus::Cancelled]);
    $page->fillForm(['notes' => 'second'])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(Notification::make()->warning()->title(STALE_EDIT_TITLE)->body('This invoice was marked as Cancelled after you opened it, so its status stays Cancelled. Your other changes were saved.'));

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Cancelled)
        ->and($this->invoice->notes)->toBe('second');
});

it('warns on the retry when a stale save failed validation first', function (string $who) {
    $page = ($this->openAs)($this->{$who});
    $this->invoice->fresh()->update(['status' => InvoiceStatus::Sent]);

    $page->fillForm(['notes' => 'kept', 'due_at' => null])->call('save')
        ->assertHasFormErrors(['due_at'])
        ->assertNotNotified(STALE_EDIT_TITLE)
        ->assertSchemaStateSet(['status' => 'draft']);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($this->invoice->notes)->not->toBe('kept');

    $page->fillForm(['due_at' => '2026-02-26'])->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified(($this->staleNotification)())
        ->assertSchemaStateSet(['status' => 'sent']);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Sent)
        ->and($this->invoice->notes)->toBe('kept');
})->with(['owner' => 'owner', 'member' => 'mia']);

it('still reports a validation error to the panel hook', function () {
    $reported = 0;
    EditInvoice::$reportValidationErrorUsing = function () use (&$reported): void {
        $reported++;
    };

    try {
        ($this->openAs)($this->owner)->fillForm(['due_at' => null])->call('save')->assertHasFormErrors(['due_at']);
    } finally {
        EditInvoice::$reportValidationErrorUsing = null;
    }

    expect($reported)->toBe(1);
});

it('keeps the status the user picked in the form when a non-stale save fails validation', function () {
    ($this->openAs)($this->owner)
        ->fillForm(['status' => InvoiceStatus::Cancelled->value, 'due_at' => null])->call('save')
        ->assertHasFormErrors(['due_at'])
        ->assertSchemaStateSet(['status' => 'cancelled']);

    expect($this->invoice->refresh()->status)->toBe(InvoiceStatus::Draft);
});
