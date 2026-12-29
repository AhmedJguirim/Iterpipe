<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\InvoiceStatus;
use App\Enums\QuoteStatus;
use App\Exceptions\QuoteConversionRefused;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\Invoice;
use App\Models\InvoiceSequence;
use App\Models\LostReason;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\Task;
use App\Models\User;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use App\Services\Quotes\QuoteConversion;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuoteStatuses;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

const QUOTE_NOT_CONVERTIBLE = 'Only an accepted quote can be converted. Reload the page and try again.';
const QUOTE_ALREADY_CONVERTED = 'This quote was already converted to an invoice.';

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->org->forceFill(['timezone' => 'UTC'])->save();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->jane->id,
        'title' => 'Website redesign',
        'created_by' => $this->owner->id,
    ]);

    $this->makeQuote = function (QuoteStatus $status = QuoteStatus::Accepted, array $attributes = [], ?array $lines = null): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->jane->id,
            'deal_id' => $this->deal->id,
            'quote_number' => 'Q-2026-001',
            'currency' => Currency::Eur,
            'default_tax_rate' => '19.00',
            'tax_exempt_note' => null,
            'notes' => 'Thanks',
            'created_by' => $this->owner->id,
            'issued_at' => '2026-12-01',
            'valid_until' => '2026-12-31',
            ...$attributes,
        ]);
        app(QuoteLines::class)->replace($quote, $lines ?? [
            invoiceLineState('Design', '2', '50.00', '19'),
            invoiceLineState('Hosting', '1', '33.33', '7'),
        ]);
        $quote->forceFill(['status' => $status])->save();

        return $quote->refresh();
    };
    $this->lastNotification = function () {
        $component = sentFilamentNotifications();

        return $component->last();
    };
    $this->invoiceCount = fn (): int => Invoice::query()->withoutGlobalScopes()->count();
});

test('the service creates a Draft invoice equal to the quote', function () {
    $quote = ($this->makeQuote)();
    $before = $quote->only(['amount', 'tax_total', 'notes', 'status']);

    $result = app(QuoteConversion::class)->convert($quote, false);

    $invoice = Invoice::query()->sole();

    expect($result['invoice']->is($invoice))->toBeTrue()
        ->and($result['dealWon'])->toBeFalse()
        ->and($invoice->invoice_number)->toBe('INV-2026-001')
        ->and($invoice->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->contact_id)->toBe($this->jane->id)
        ->and($invoice->company_id)->toBeNull()
        ->and($invoice->deal_id)->toBe($this->deal->id)
        ->and($invoice->currency)->toBe(Currency::Eur)
        ->and($invoice->exchange_rate)->toBeNull()
        ->and($invoice->default_tax_rate)->toBe('19.00')
        ->and($invoice->notes)->toBe('Thanks')
        ->and($invoice->issued_at->toDateString())->toBe('2026-12-09')
        ->and($invoice->payment_terms)->toBe(30)
        ->and($invoice->due_at->toDateString())->toBe('2027-01-08')
        ->and($invoice->created_by)->toBe($this->owner->id)
        ->and($invoice->amount)->toBe('154.66')
        ->and($invoice->tax_total)->toBe('21.33')
        ->and($invoice->lines->map(fn ($line): array => [
            $line->position, $line->description, $line->quantity, $line->unit_price, $line->line_total, $line->tax_rate, $line->line_tax,
        ])->all())->toBe([
            [1, 'Design', '2.00', '50.00', '100.00', '19.00', '19.00'],
            [2, 'Hosting', '1.00', '33.33', '33.33', '7.00', '2.33'],
        ]);

    $stored = Quote::query()->findOrFail($quote->id);

    expect($stored->converted_invoice_id)->toBe($invoice->id)
        ->and($stored->converted_at->toDateTimeString())->toBe('2026-12-09 10:00:00')
        ->and($stored->status)->toBe(QuoteStatus::Accepted)
        ->and($stored->only(['amount', 'tax_total', 'notes']))->toBe(['amount' => $before['amount'], 'tax_total' => $before['tax_total'], 'notes' => 'Thanks'])
        ->and($stored->lines()->pluck('description')->all())->toBe(['Design', 'Hosting'])
        ->and($quote->converted_invoice_id)->toBe($invoice->id)
        ->and($this->deal->fresh()->status)->toBe(DealStatus::Open);
});

test('a company-only quote in USD converts with the company and no rate', function () {
    $globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex']);
    $quote = ($this->makeQuote)(QuoteStatus::Accepted, ['contact_id' => null, 'company_id' => $globex->id, 'deal_id' => null, 'currency' => Currency::Usd]);

    app(QuoteConversion::class)->convert($quote, false);

    $invoice = Invoice::query()->sole();

    expect($invoice->company_id)->toBe($globex->id)
        ->and($invoice->contact_id)->toBeNull()
        ->and($invoice->currency)->toBe(Currency::Usd)
        ->and($invoice->exchange_rate)->toBeNull()
        ->and($invoice->status)->toBe(InvoiceStatus::Draft);
});

test('ticking mark deal as won wins the open deal through model events', function () {
    $quote = ($this->makeQuote)();

    $result = app(QuoteConversion::class)->convert($quote, true);

    $deal = $this->deal->fresh();
    $wonStage = DefaultPipeline::stageOfType($this->org->id, DealStatus::Won);
    $change = DealStageChange::query()->where('deal_id', $deal->id)->where('to_pipeline_stage_id', $wonStage->id)->sole();

    expect($result['dealWon'])->toBeTrue()
        ->and($deal->status)->toBe(DealStatus::Won)
        ->and($deal->won_at->toDateTimeString())->toBe('2026-12-09 10:00:00')
        ->and($change->changed_by)->toBe($this->owner->id);
});

test('a Lost deal moved to Won loses its lost reason', function () {
    $reason = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => 'Too expensive']);
    DealStageMover::moveToLost($this->deal, $reason->id, 'Budget');
    expect($this->deal->fresh()->lost_reason_id)->toBe($reason->id);

    $result = app(QuoteConversion::class)->convert(($this->makeQuote)(), true);

    $deal = $this->deal->fresh();

    expect($result['dealWon'])->toBeTrue()
        ->and($deal->status)->toBe(DealStatus::Won)
        ->and($deal->lost_at)->toBeNull()
        ->and($deal->lost_reason_id)->toBeNull()
        ->and($deal->lost_reason_note)->toBeNull();
});

test('the deal is left alone when it should be', function (string $setup, bool $flag) {
    $quote = ($this->makeQuote)();

    if ($setup === 'won') {
        Carbon::setTestNow('2026-12-01 09:00:00');
        DealStageMover::move($this->deal, DefaultPipeline::stageOfType($this->org->id, DealStatus::Won));
        Carbon::setTestNow('2026-12-09 10:00:00');
    }

    if ($setup === 'no deal') {
        $quote->forceFill(['deal_id' => null])->save();
    }

    $changes = DealStageChange::query()->count();

    $result = app(QuoteConversion::class)->convert($quote->refresh(), $flag);

    $deal = $this->deal->fresh();

    expect($result['dealWon'])->toBeFalse()
        ->and(Invoice::query()->count())->toBe(1)
        ->and(DealStageChange::query()->count())->toBe($changes)
        ->and($deal->status)->toBe($setup === 'won' ? DealStatus::Won : DealStatus::Open);

    if ($setup === 'won') {
        expect($deal->won_at->toDateTimeString())->toBe('2026-12-01 09:00:00');
    }
})->with([
    'open deal, box unticked' => ['open', false],
    'already won deal' => ['won', true],
    'quote without a deal' => ['no deal', true],
]);

test('a refused conversion writes nothing', function (string $setup, string $message) {
    $quote = ($this->makeQuote)();
    $globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex']);

    match ($setup) {
        'sent' => $quote->forceFill(['status' => QuoteStatus::Sent])->save(),
        'declined' => $quote->forceFill(['status' => QuoteStatus::Declined])->save(),
        'converted' => $quote->forceFill(['converted_at' => '2026-12-08 09:00:00'])->save(),
        'contact deleted' => $this->jane->delete(),
        'company deleted' => tap($globex, function (Company $company) use ($quote): void {
            $quote->forceFill(['company_id' => $company->id])->save();
            $company->delete();
        }),
    };

    expect(fn () => app(QuoteConversion::class)->convert($quote->refresh(), true))
        ->toThrow(QuoteConversionRefused::class, $message);

    $stored = Quote::query()->findOrFail($quote->id);

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceSequence::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and($stored->converted_invoice_id)->toBeNull()
        ->and($stored->converted_at?->toDateTimeString())->toBe($setup === 'converted' ? '2026-12-08 09:00:00' : null)
        ->and($this->deal->fresh()->status)->toBe(DealStatus::Open);
})->with([
    'sent' => ['sent', QUOTE_NOT_CONVERTIBLE],
    'declined' => ['declined', QUOTE_NOT_CONVERTIBLE],
    'converted' => ['converted', QUOTE_ALREADY_CONVERTED],
    'contact deleted' => ['contact deleted', 'The contact of this quote was deleted. Pick another contact on the quote, then convert it.'],
    'company deleted' => ['company deleted', 'The company of this quote was deleted. Move the quote back to Draft, pick another company, then convert it.'],
]);

test('a quote converted after it was read is refused on the locked row', function () {
    $stale = ($this->makeQuote)();
    DB::table('quotes')->where('id', $stale->id)->update(['converted_at' => '2026-12-08 09:00:00']);

    expect(fn () => app(QuoteConversion::class)->convert($stale, false))
        ->toThrow(QuoteConversionRefused::class, QUOTE_ALREADY_CONVERTED);

    expect(Invoice::query()->count())->toBe(0);
});

test('a quote moved back to Draft after it was read is refused', function () {
    $stale = ($this->makeQuote)();
    app(QuoteStatuses::class)->change(Quote::query()->findOrFail($stale->id), QuoteStatus::Draft);

    expect(fn () => app(QuoteConversion::class)->convert($stale, false))
        ->toThrow(QuoteConversionRefused::class, QUOTE_NOT_CONVERTIBLE);

    expect(Invoice::query()->count())->toBe(0);
});

test('a quote deleted after it was read is refused', function () {
    $stale = ($this->makeQuote)();
    Quote::query()->whereKey($stale->id)->delete();

    expect(fn () => app(QuoteConversion::class)->convert($stale, false))
        ->toThrow(QuoteConversionRefused::class, 'This quote was deleted. Reload the page.');

    expect(Invoice::query()->count())->toBe(0);
});

test('the quote row is locked before the invoice is written', function () {
    $quote = ($this->makeQuote)();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(QuoteConversion::class)->convert($quote, false);

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "quotes"') && str_contains($sql, 'for update'));
    $write = collect($queries)->search(fn (string $sql): bool => str_starts_with($sql, 'insert into "invoices"'));

    expect($lock)->not->toBeFalse()
        ->and($write)->not->toBeFalse()
        ->and($lock)->toBeLessThan($write);
});

test('a refusal from the invoice lines rolls everything back', function () {
    $quote = ($this->makeQuote)();
    QuoteLine::query()->where('quote_id', $quote->id)->delete();

    expect(fn () => app(QuoteConversion::class)->convert($quote->refresh(), true))
        ->toThrow(QuoteConversionRefused::class, 'An invoice needs at least one line.');

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceSequence::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Quote::query()->findOrFail($quote->id)->converted_at)->toBeNull()
        ->and($this->deal->fresh()->status)->toBe(DealStatus::Open);
});

test('the view page converts and redirects', function () {
    $quote = ($this->makeQuote)();

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->assertActionVisible('convertToInvoice')
        ->assertActionHidden('viewConvertedInvoice')
        ->mountAction('convertToInvoice')
        ->assertActionDataSet(['mark_deal_won' => true])
        ->callMountedAction();

    $invoice = Invoice::query()->sole();
    $notification = ($this->lastNotification)();

    $page->assertRedirect(InvoiceResource::getUrl('view', ['record' => $invoice]));

    expect($notification->getTitle())->toBe('Invoice created')
        ->and($notification->getBody())->toBe('Draft invoice INV-2026-001 was created from quote Q-2026-001. The deal was moved to Won.')
        ->and($this->deal->fresh()->status)->toBe(DealStatus::Won);
});

test('unticking the box keeps the deal open', function () {
    $quote = ($this->makeQuote)();

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->mountAction('convertToInvoice')
        ->setActionData(['mark_deal_won' => false])
        ->callMountedAction();

    expect(($this->lastNotification)()->getBody())->toBe('Draft invoice INV-2026-001 was created from quote Q-2026-001.')
        ->and($this->deal->fresh()->status)->toBe(DealStatus::Open)
        ->and(Invoice::query()->count())->toBe(1);
});

test('the checkbox follows the deal', function () {
    $quote = ($this->makeQuote)();
    DealStageMover::moveToLost($this->deal, null, null);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->mountAction('convertToInvoice')
        ->assertActionDataSet(['mark_deal_won' => false]);

    $quote->forceFill(['deal_id' => null])->save();

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->mountAction('convertToInvoice')
        ->tap(fn ($page) => expect($page->get('mountedActions.0.data'))->not->toHaveKey('mark_deal_won'))
        ->callMountedAction();

    expect(Invoice::query()->count())->toBe(1);
});

test('a won deal shows no checkbox and the call still converts', function () {
    $quote = ($this->makeQuote)();
    DealStageMover::move($this->deal, DefaultPipeline::stageOfType($this->org->id, DealStatus::Won));

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->mountAction('convertToInvoice')
        ->tap(fn ($page) => expect($page->get('mountedActions.0.data'))->not->toHaveKey('mark_deal_won'))
        ->callMountedAction();

    expect(Invoice::query()->count())->toBe(1);
});

test('the convert action is shown for an accepted quote only', function (QuoteStatus $status, bool $visible) {
    $quote = ($this->makeQuote)($status);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $visible ? $page->assertActionVisible('convertToInvoice') : $page->assertActionHidden('convertToInvoice');
})->with([
    'draft' => [QuoteStatus::Draft, false],
    'sent' => [QuoteStatus::Sent, false],
    'accepted' => [QuoteStatus::Accepted, true],
    'declined' => [QuoteStatus::Declined, false],
    'expired' => [QuoteStatus::Expired, false],
]);

test('after conversion the page shows the link, not the action', function () {
    $quote = ($this->makeQuote)();
    app(QuoteConversion::class)->convert($quote, false);
    $invoice = Invoice::query()->sole();

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->assertActionHidden('convertToInvoice')
        ->assertActionVisible('viewConvertedInvoice')
        ->assertActionHasUrl('viewConvertedInvoice', InvoiceResource::getUrl('view', ['record' => $invoice]));

    foreach (['markAsSent', 'markAsAccepted', 'markAsDeclined', 'markAsExpired', 'backToDraft'] as $action) {
        $page->assertActionHidden($action);
    }

    $invoice->delete();

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->assertActionHidden('viewConvertedInvoice')
        ->assertActionHidden('convertToInvoice');
});

test('a service refusal on the page shows a notification and does not redirect', function () {
    $quote = ($this->makeQuote)();

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('convertToInvoice');

    $this->jane->delete();

    $page->callMountedAction()->assertNoRedirect();

    $notification = ($this->lastNotification)();

    expect($notification->getTitle())->toBe('Quote not converted')
        ->and($notification->getBody())->toBe('The contact of this quote was deleted. Pick another contact on the quote, then convert it.')
        ->and(Invoice::query()->count())->toBe(0)
        ->and(Quote::query()->findOrFail($quote->id)->converted_at)->toBeNull();
});

test('a quote converted under an open modal creates no second invoice', function () {
    $quote = ($this->makeQuote)();

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('convertToInvoice');

    app(QuoteConversion::class)->convert(Quote::query()->findOrFail($quote->id), false);

    $page->callMountedAction()->assertNoRedirect();

    expect(Invoice::query()->count())->toBe(1);
});

test('a quote that wins its deal creates the task of the won stage', function () {
    $wonStage = DefaultPipeline::stageOfType($this->org->id, DealStatus::Won);
    $wonStage->update(['task_title' => 'Kick off']);

    app(QuoteConversion::class)->convert(($this->makeQuote)(), true);

    $task = Task::query()->sole();

    expect($task->title)->toBe('Kick off')
        ->and($task->deal_id)->toBe($this->deal->id)
        ->and($task->created_by_stage_id)->toBe($wonStage->id);
});
