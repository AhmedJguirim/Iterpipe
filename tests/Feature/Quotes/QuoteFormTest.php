<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->bob = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Poe']);
    $this->deal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->jane->id,
        'created_by' => $this->owner->id,
        'title' => 'Website redesign',
    ]);
    $this->bobDeal = Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $this->bob->id,
        'created_by' => $this->owner->id,
        'title' => 'Bob deal',
    ]);

    $this->otherOrg = Organization::factory()->create();
    $this->foreignContact = Contact::factory()->create(['organization_id' => $this->otherOrg->id]);
    $this->foreignCompany = Company::factory()->create(['organization_id' => $this->otherOrg->id]);
    $this->foreignDeal = Deal::factory()->create(['organization_id' => $this->otherOrg->id, 'contact_id' => $this->foreignContact->id]);

    $this->createPage = fn (array $lines, array $state = []): Testable => Livewire::test(CreateQuote::class)
        ->fillForm(['contact_id' => $this->jane->id, 'lines' => $lines, ...$state]);
    $this->makeDraft = function (?array $lines = null, array $attributes = []): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->jane->id,
            'amount' => '100.00',
            'notes' => null,
            ...$attributes,
        ]);
        app(QuoteLines::class)->replace($quote, $lines ?? [invoiceLineState('A', '1', '100.00')]);

        return $quote->refresh();
    };
    $this->lastNotification = function () {
        $component = sentFilamentNotifications();

        return $component->last();
    };
    $this->nothingWritten = function (): void {
        expect(Quote::query()->count())->toBe(0)
            ->and(QuoteLine::query()->withoutGlobalScopes()->count())->toBe(0);
    };
});

afterEach(function () {
    Carbon::setTestNow();
});

test('creating a quote stores the number, Draft, the creator and the lines', function () {
    ($this->createPage)([
        invoiceLineState('Discovery workshop', '1.5', '33.33'),
        invoiceLineState('Hosting', '3', '1200'),
        invoiceLineState('Rounding check', '0.33', '0.15'),
    ])->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $quote = Quote::query()->sole();

    expect($quote->quote_number)->toBe('Q-2026-001')
        ->and($quote->status)->toBe(QuoteStatus::Draft)
        ->and($quote->created_by)->toBe($this->owner->id)
        ->and($quote->currency)->toBe(Currency::Usd)
        ->and($quote->issued_at->toDateString())->toBe('2026-12-09')
        ->and($quote->valid_until->toDateString())->toBe('2027-01-08')
        ->and($quote->amount)->toBe('3650.05')
        ->and($quote->tax_total)->toBe('0.00')
        ->and($quote->lines->pluck('line_total')->all())->toBe(['50.00', '3600.00', '0.05'])
        ->and($quote->lines->pluck('position')->all())->toBe([1, 2, 3]);
});

test('the create page redirects to the view page of the new quote', function () {
    $page = ($this->createPage)([invoiceLineState()])->call('create');

    $page->assertRedirect(QuoteResource::getUrl('view', ['record' => Quote::query()->sole()], tenant: $this->org));
});

test('tax per line', function () {
    ($this->createPage)([invoiceLineState('Audit', '2', '500.00', '19')])->call('create')->assertHasNoFormErrors();

    $quote = Quote::query()->sole();

    expect($quote->amount)->toBe('1190.00')->and($quote->tax_total)->toBe('190.00');
});

test('the form shows the totals while typing', function () {
    ($this->createPage)([invoiceLineState('A', '1.5', '33.33'), invoiceLineState('B', '3', '1200')])
        ->assertSee('$3,650.00')
        ->fillForm(['currency' => 'EUR'])
        ->assertSee('€3,650.00');
});

test('the form has no status, amount or exchange rate field', function () {
    $schema = Livewire::test(CreateQuote::class)->instance()->getSchema('form');

    foreach (['status', 'amount', 'tax_total', 'exchange_rate'] as $field) {
        expect($schema->getFlatFields(withHidden: true))->not->toHaveKey($field);
    }
});

test('changing the issue date moves the validity', function (string $issued, string $validUntil) {
    Livewire::test(CreateQuote::class)
        ->set('data.issued_at', $issued)
        ->assertFormSet(['valid_until' => $validUntil]);
})->with([
    'a month with 31 days' => ['2027-01-31', '2027-03-02'],
    'the default' => ['2026-12-09', '2027-01-08'],
]);

test('an impossible issue date does not move the validity and does not throw', function (mixed $junk) {
    Livewire::test(CreateQuote::class)
        ->set('data.issued_at', $junk)
        ->assertFormSet(['valid_until' => '2027-01-08']);
})->with(['impossible day' => '2026-02-31', 'zero' => '0000-00-00']);

test('a validity before the issue date is refused', function () {
    $page = ($this->createPage)([invoiceLineState()], ['issued_at' => '2026-12-09', 'valid_until' => '2026-12-08'])->call('create');

    expect($page->errors()->get('data.valid_until'))->toBe(["The valid until date can't be before the issue date."]);

    ($this->nothingWritten)();
});

test('a validity before an issue date on the first day of 1970 is refused, never a database error', function () {
    $page = ($this->createPage)([invoiceLineState()], ['issued_at' => '1970-01-01', 'valid_until' => '1969-12-01'])->call('create');

    expect($page->errors()->get('data.valid_until'))->toBe(["The valid until date can't be before the issue date."]);

    ($this->nothingWritten)();
});

test('a validity on the issue date is accepted', function () {
    ($this->createPage)([invoiceLineState()], ['issued_at' => '2026-12-09', 'valid_until' => '2026-12-09'])->call('create')->assertHasNoFormErrors();

    expect(Quote::query()->sole()->valid_until->toDateString())->toBe('2026-12-09');
});

test('a company-only quote', function () {
    $globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex SA']);

    ($this->createPage)([invoiceLineState()], ['company_id' => $globex->id, 'contact_id' => null])->call('create')->assertHasNoFormErrors();

    $quote = Quote::query()->sole();

    expect($quote->company_id)->toBe($globex->id)->and($quote->contact_id)->toBeNull();
});

test('neither a company nor a contact is refused', function () {
    $page = ($this->createPage)([invoiceLineState()], ['contact_id' => null, 'company_id' => null])->call('create');

    expect($page->errors()->get('data.contact_id'))->toBe(['Pick a contact, or a company in "Bill to".']);

    ($this->nothingWritten)();
});

test('editing a Draft quote replaces the lines and the total', function () {
    $quote = ($this->makeDraft)();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->assertFormSet(['lines.0.description' => 'A', 'lines.0.unit_price' => '100.00', 'quote_number' => $quote->quote_number])
        ->fillForm(['lines' => [invoiceLineState('B', '2', '10.00')], 'notes' => 'Call first'])
        ->call('save')
        ->assertHasNoFormErrors();

    $quote->refresh();

    expect($quote->lines->pluck('description')->all())->toBe(['B'])
        ->and($quote->lines->first()->line_total)->toBe('20.00')
        ->and($quote->amount)->toBe('20.00')
        ->and($quote->notes)->toBe('Call first');
});

test('a quote that left Draft keeps its lines, currency, company and VAT note', function (QuoteStatus $status) {
    $quote = ($this->makeDraft)();
    $quote->forceFill(['status' => $status])->save();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->assertFormFieldDisabled('lines')
        ->assertFormFieldDisabled('currency')
        ->assertFormFieldDisabled('company_id')
        ->assertFormFieldDisabled('tax_exempt_note')
        ->assertSee("The lines can't change once the quote is sent.")
        ->assertSee("The currency can't change once the quote is sent.")
        ->assertSee("The VAT exempt note can't change once the quote is sent.");
})->with([
    'sent' => QuoteStatus::Sent,
    'accepted' => QuoteStatus::Accepted,
    'declined' => QuoteStatus::Declined,
    'expired' => QuoteStatus::Expired,
]);

test('forged locked fields on a quote that left Draft are not saved while the notes are', function (QuoteStatus $status) {
    $quote = ($this->makeDraft)(attributes: ['currency' => Currency::Usd, 'tax_exempt_note' => 'Original note', 'default_tax_rate' => '5.00']);
    $quote->forceFill(['status' => $status])->save();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->set('data.currency', 'EUR')
        ->set('data.tax_exempt_note', 'Forged note')
        ->set('data.default_tax_rate', '25')
        ->set('data.lines', [['description' => 'X', 'quantity' => '1', 'unit_price' => '1']])
        ->set('data.notes', 'ok')
        ->call('save')
        ->assertHasNoFormErrors();

    $quote->refresh();

    expect($quote->status)->toBe($status)
        ->and($quote->notes)->toBe('ok')
        ->and($quote->currency)->toBe(Currency::Usd)
        ->and($quote->tax_exempt_note)->toBe('Original note')
        ->and($quote->default_tax_rate)->toBe('5.00')
        ->and($quote->lines->pluck('description')->all())->toBe(['A'])
        ->and($quote->amount)->toBe('100.00');
})->with([
    'sent' => QuoteStatus::Sent,
    'accepted' => QuoteStatus::Accepted,
    'declined' => QuoteStatus::Declined,
    'expired' => QuoteStatus::Expired,
]);

test('a forged currency, VAT note or default tax rate alone is not saved on a quote that left Draft', function (string $field, string $forged, string $column) {
    $quote = ($this->makeDraft)(attributes: ['currency' => Currency::Usd, 'tax_exempt_note' => 'Original note', 'default_tax_rate' => '5.00']);
    $quote->forceFill(['status' => QuoteStatus::Sent])->save();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->set("data.{$field}", $forged)
        ->set('data.notes', 'ok')
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = DB::table('quotes')->where('id', $quote->id)->first();

    expect($fresh->notes)->toBe('ok')
        ->and($fresh->{$column})->toBe(['currency' => 'USD', 'tax_exempt_note' => 'Original note', 'default_tax_rate' => '5.00'][$column]);
})->with([
    'currency' => ['currency', 'EUR', 'currency'],
    'VAT note' => ['tax_exempt_note', 'Forged note', 'tax_exempt_note'],
    'default tax rate' => ['default_tax_rate', '25', 'default_tax_rate'],
]);

test('a forged company on a quote that left Draft is not saved when the contact is linked to it', function (QuoteStatus $status) {
    $globex = Company::factory()->create(['organization_id' => $this->org->id, 'name' => 'Globex SA']);
    $this->jane->companies()->attach($globex);
    $quote = ($this->makeDraft)();
    $quote->forceFill(['status' => $status])->save();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->set('data.company_id', $globex->id)
        ->set('data.notes', 'ok')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($quote->fresh()->company_id)->toBeNull()
        ->and($quote->fresh()->notes)->toBe('ok');
})->with([
    'sent' => QuoteStatus::Sent,
    'declined' => QuoteStatus::Declined,
]);

test('a draft keeps those fields enabled', function () {
    $quote = ($this->makeDraft)();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->assertFormFieldEnabled('lines')
        ->assertFormFieldEnabled('currency')
        ->assertFormFieldEnabled('tax_exempt_note');
});

test('a member forging the number, status, totals and creator', function () {
    $member = User::factory()->onboardingCompleted()->create();
    $this->org->members()->attach($member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($member);
    Filament::setTenant($this->org);

    ($this->createPage)([invoiceLineState('A', '1', '100.00')])
        ->set('data.quote_number', 'Q-2026-999')
        ->set('data.status', 'accepted')
        ->set('data.amount', '1.00')
        ->set('data.tax_total', '0.50')
        ->set('data.created_by', $this->owner->id)
        ->set('data.organization_id', $this->otherOrg->id)
        ->call('create');

    $quote = Quote::query()->sole();

    expect($quote->quote_number)->toBe('Q-2026-001')
        ->and($quote->status)->toBe(QuoteStatus::Draft)
        ->and($quote->amount)->toBe('100.00')
        ->and($quote->tax_total)->toBe('0.00')
        ->and($quote->created_by)->toBe($member->id)
        ->and($quote->organization_id)->toBe($this->org->id);
});

test('forging a line tax', function () {
    ($this->createPage)([[...invoiceLineState('A', '1', '100.00', '0'), 'line_tax' => '999', 'line_total' => '1.00', 'organization_id' => $this->otherOrg->id]])
        ->call('create');

    $line = QuoteLine::query()->sole();

    expect($line->line_tax)->toBe('0.00')
        ->and($line->line_total)->toBe('100.00')
        ->and($line->organization_id)->toBe($this->org->id)
        ->and(Quote::query()->sole()->amount)->toBe('100.00');
});

test('forging another organization record or a bad value', function (string $field, string $value) {
    $value = str_starts_with($value, 'this:') ? (string) $this->{substr($value, 5)}->id : $value;
    $value = str_starts_with($value, 'padded:') ? ' '.$this->{substr($value, 7)}->id : $value;

    $page = ($this->createPage)([invoiceLineState()])->set("data.{$field}", $value)->call('create');

    expect($page->errors()->has("data.{$field}"))->toBeTrue();

    ($this->nothingWritten)();
})->with([
    'foreign contact' => ['contact_id', 'this:foreignContact'],
    'foreign company' => ['company_id', 'this:foreignCompany'],
    'foreign deal' => ['deal_id', 'this:foreignDeal'],
    'a deal of another contact' => ['deal_id', 'this:bobDeal'],
    'unknown currency' => ['currency', 'XYZ'],
    'junk validity' => ['valid_until', 'not-a-date'],
    'padded contact id' => ['contact_id', 'padded:jane'],
]);

test('a page opened before the quote was sent saves no lines and keeps the quote as it is', function () {
    $quote = ($this->makeDraft)();

    $page = Livewire::test(EditQuote::class, ['record' => $quote->id]);

    $quote->forceFill(['status' => QuoteStatus::Sent])->save();

    $page->fillForm(['lines' => [invoiceLineState('B', '1', '5.00')]])->call('save')->assertHasNoFormErrors();

    $quote->refresh();

    expect($quote->lines->pluck('description')->all())->toBe(['A'])
        ->and($quote->amount)->toBe('100.00')
        ->and($quote->status)->toBe(QuoteStatus::Sent);
});

test('a quote sent between the validation and the write is refused and writes nothing', function () {
    $quote = ($this->makeDraft)();

    $page = Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->fillForm(['lines' => [invoiceLineState('B', '1', '5.00')], 'notes' => 'late']);

    $sent = false;

    DB::beforeExecuting(function (string $query) use (&$sent, $quote): void {
        if ($sent || ! str_contains($query, 'from "contacts"')) {
            return;
        }

        $sent = true;
        DB::table('quotes')->where('id', $quote->id)->update(['status' => QuoteStatus::Sent->value]);
    });

    $page->call('save');

    $notification = ($this->lastNotification)();
    $quote->refresh();

    expect($sent)->toBeTrue()
        ->and($notification->getTitle())->toBe('Quote not saved')
        ->and($notification->getBody())->toBe("The lines can't change once the quote is sent.")
        ->and($quote->status)->toBe(QuoteStatus::Sent)
        ->and($quote->lines->pluck('description')->all())->toBe(['A'])
        ->and($quote->amount)->toBe('100.00')
        ->and($quote->notes)->toBeNull();
});

test('forged lines on a sent quote are ignored', function () {
    $quote = ($this->makeDraft)();
    $quote->forceFill(['status' => QuoteStatus::Sent])->save();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->set('data.lines', [['description' => 'X', 'quantity' => '1', 'unit_price' => '1']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($quote->fresh()->lines->pluck('description')->all())->toBe(['A'])
        ->and($quote->fresh()->amount)->toBe('100.00');
});

test('a forged non-array lines state is refused, never a 500', function (mixed $forged) {
    config(['app.debug' => true]);

    $page = Livewire::test(CreateQuote::class)
        ->fillForm(['contact_id' => $this->jane->id])
        ->set('data.lines', $forged)
        ->call('create');

    expect($page->errors()->all())->not->toBe([]);

    ($this->nothingWritten)();
})->with(['a string' => 'oops', 'an integer' => 5, 'a line that is a string' => [['oops']]]);

test('a forged status or total on edit is ignored', function () {
    $quote = ($this->makeDraft)();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->set('data.status', 'accepted')
        ->set('data.amount', '1.00')
        ->set('data.tax_total', '1.00')
        ->set('data.created_by', $this->owner->id)
        ->fillForm(['lines' => [invoiceLineState('B', '1', '5.00')]])
        ->call('save');

    $quote->refresh();

    expect($quote->status)->toBe(QuoteStatus::Draft)
        ->and($quote->amount)->toBe('5.00')
        ->and($quote->tax_total)->toBe('0.00');
});

test('an edit cannot move a quote to another organization', function () {
    $quote = ($this->makeDraft)();

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->set('data.organization_id', $this->otherOrg->id)
        ->call('save');

    expect($quote->fresh()->organization_id)->toBe($this->org->id);
});

test('101 lines are refused', function () {
    $page = ($this->createPage)(array_fill(0, 101, invoiceLineState()))->call('create');

    expect($page->errors()->get('data.lines'))->toBe(['A quote can have at most 100 lines.']);

    ($this->nothingWritten)();
});

test('a total above the limit gives a notification and leaves no gap', function () {
    ($this->createPage)([invoiceLineState('A', '1', '60000000.00'), invoiceLineState('B', '1', '60000000.00')])
        ->call('create');

    $notification = ($this->lastNotification)();

    expect($notification->getBody())->toBe("The quote total can't be more than \$99,999,999.99.");

    ($this->nothingWritten)();

    ($this->createPage)([invoiceLineState()])->call('create')->assertHasNoFormErrors();

    expect(Quote::query()->sole()->quote_number)->toBe('Q-2026-001');
});

test('a quote without lines is refused', function () {
    $page = ($this->createPage)([])->call('create');

    expect($page->errors()->get('data.lines'))->toBe(['A quote needs at least one line.']);

    ($this->nothingWritten)();
});

test('a user text in a notification is shown as plain text', function () {
    $page = ($this->createPage)([invoiceLineState('<b>x</b>', '1', '5')])->call('create');

    expect(Quote::query()->sole()->lines->first()->description)->toBe('<b>x</b>');
});
