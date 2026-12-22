<?php

use App\Enums\Currency;
use App\Enums\RecurringInvoiceState;
use App\Exceptions\RecurringInvoiceRefused;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Invoices\RecurringInvoices;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * FEAT-261: the only write path of an edited recurring invoice template, `RecurringInvoices::update()`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);

    $this->actingAs(User::factory()->onboardingCompleted()->create());
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);
    $this->bob = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Bob Stone']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);

    $this->template = fn (array $attributes = []): RecurringInvoice => recurringTemplate($this->acme, [
        'contact_id' => $this->ada->id,
        'deal_id' => $this->deal->id,
        'starts_on' => '2027-02-01',
        ...$attributes,
    ]);

    $this->row = fn (RecurringInvoice $template): array => (array) DB::table('recurring_invoices')->where('id', $template->id)->first();

    $this->lines = fn (RecurringInvoice $template): array => DB::table('recurring_invoice_lines')
        ->where('recurring_invoice_id', $template->id)
        ->orderBy('position')
        ->get()
        ->map(fn (object $line): array => Arr::only((array) $line, ['organization_id', 'position', 'description', 'quantity', 'unit_price', 'tax_rate']))
        ->all();

    $this->data = fn (RecurringInvoice $template, array $changes = []): array => [
        ...Arr::only(($this->row)($template), [
            'contact_id', 'company_id', 'deal_id', 'payment_terms', 'default_tax_rate', 'tax_exempt_note', 'notes',
            'day_of_month', 'ends_on', 'max_invoices',
        ]),
        ...$changes,
    ];

    $this->oneLine = [invoiceLineState('Retainer', '2', '500.00', '19')];

    $this->update = fn (RecurringInvoice $template, array $changes = [], ?array $lines = null): RecurringInvoice => app(RecurringInvoices::class)
        ->update($template, ($this->data)($template, $changes), $lines ?? $this->oneLine);
});

test('the content and the lines are replaced, and nothing the server owns moves', function () {
    $template = ($this->template)(['invoices_created' => 2]);
    $before = ($this->row)($template);

    $updated = ($this->update)($template, ['payment_terms' => 7, 'notes' => 'New', 'default_tax_rate' => '5.50', 'tax_exempt_note' => 'Exempt'], [
        invoiceLineState('A', '1', '100.00', '0'),
        invoiceLineState('B', '3', '10.00', '19'),
    ]);

    $after = ($this->row)($template);

    expect($updated->id)->toBe($template->id)
        ->and($after['payment_terms'])->toBe(7)
        ->and($after['notes'])->toBe('New')
        ->and($after['default_tax_rate'])->toBe('5.50')
        ->and($after['tax_exempt_note'])->toBe('Exempt')
        ->and(($this->lines)($template))->toBe([
            ['organization_id' => $this->acme->id, 'position' => 1, 'description' => 'A', 'quantity' => '1.00', 'unit_price' => '100.00', 'tax_rate' => '0.00'],
            ['organization_id' => $this->acme->id, 'position' => 2, 'description' => 'B', 'quantity' => '3.00', 'unit_price' => '10.00', 'tax_rate' => '19.00'],
        ])
        ->and($updated->load('lines')->totalCents())->toBe(13570)
        ->and($after['next_issue_on'])->toBe('2027-02-05')
        ->and(Arr::only($after, ['invoices_created', 'paused_at', 'starts_on', 'currency', 'created_by', 'organization_id']))
        ->toBe(Arr::only($before, ['invoices_created', 'paused_at', 'starts_on', 'currency', 'created_by', 'organization_id']));
});

test('columns the server owns are ignored when they are part of the data', function () {
    $template = ($this->template)(['paused_at' => '2027-01-09 10:00:00', 'invoices_created' => 3]);
    $before = ($this->row)($template);

    ($this->update)($template, [
        'organization_id' => $this->globex->id,
        'created_by' => 999999,
        'currency' => 'EUR',
        'starts_on' => '2020-01-01',
        'next_issue_on' => '2020-01-01',
        'invoices_created' => 0,
        'paused_at' => null,
    ]);

    $columns = ['organization_id', 'created_by', 'currency', 'starts_on', 'next_issue_on', 'invoices_created', 'paused_at'];

    expect(Arr::only(($this->row)($template), $columns))->toBe(Arr::only($before, $columns));
});

test('the invoices already created do not change and the next one has the new content', function () {
    $template = ($this->template)();

    $this->travelTo(CarbonImmutable::parse('2027-02-05 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');
    $first = Invoice::query()->forOrganization($this->acme->id)->where('recurring_invoice_id', $template->id)->sole();
    $snapshot = fn (): array => [
        (array) DB::table('invoices')->where('id', $first->id)->first(),
        DB::table('invoice_lines')->where('invoice_id', $first->id)->orderBy('position')->get()->map(fn (object $line): array => (array) $line)->all(),
    ];
    $before = $snapshot();

    expect($first->amount)->toBe('1190.00');

    ($this->update)($template, ['contact_id' => $this->bob->id, 'deal_id' => null, 'notes' => 'New notes'], [invoiceLineState('Hosting', '1', '10.00', '0')]);

    expect($snapshot())->toBe($before);

    $this->travelTo(CarbonImmutable::parse('2027-03-05 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');
    $second = Invoice::query()->forOrganization($this->acme->id)->where('recurring_invoice_id', $template->id)->whereKeyNot($first->id)->sole();

    expect($second->contact_id)->toBe($this->bob->id)
        ->and($second->notes)->toBe('New notes')
        ->and($second->amount)->toBe('10.00')
        ->and($second->displayLines()->pluck('description')->all())->toBe(['Hosting']);
});

test('the next date keeps its month and never skips one', function (int $day, string $starts, string $next, ?string $ends, string $now, int $newDay, ?string $newEnds, string $result) {
    $template = ($this->template)(['day_of_month' => $day, 'starts_on' => $starts, 'next_issue_on' => $next, 'ends_on' => $ends]);
    $this->travelTo(CarbonImmutable::parse("{$now} 09:00", 'UTC'));

    ($this->update)($template, ['day_of_month' => $newDay, 'ends_on' => $newEnds]);

    expect(($this->row)($template)['next_issue_on'])->toBe($result);
})->with([
    'day kept' => [5, '2027-02-01', '2027-02-05', null, '2027-01-10', 5, null, '2027-02-05'],
    'short month' => [5, '2027-02-01', '2027-02-05', null, '2027-01-10', 31, null, '2027-02-28'],
    'past date kept, no month skipped' => [31, '2027-02-01', '2027-02-28', null, '2027-02-10', 5, null, '2027-02-05'],
    'never before starts_on' => [31, '2027-02-10', '2027-02-28', null, '2027-02-10', 5, null, '2027-03-05'],
    'overdue but not finished: kept' => [5, '2027-02-01', '2027-02-05', null, '2027-04-10', 5, '2027-12-31', '2027-02-05'],
    'finished then reopened' => [5, '2027-02-01', '2027-04-05', '2027-03-31', '2027-06-10', 5, '2027-12-31', '2027-07-05'],
    'reopened with a new day' => [5, '2027-02-01', '2027-04-05', '2027-03-31', '2027-06-10', 20, '2027-12-31', '2027-06-20'],
    'reopened before the date' => [5, '2027-02-01', '2027-04-05', '2027-03-31', '2027-03-10', 5, '2027-12-31', '2027-04-05'],
    'finished and still finished: kept' => [5, '2027-02-01', '2027-04-05', '2027-03-31', '2027-06-10', 5, '2027-03-31', '2027-04-05'],
    'reopened on its own day: kept' => [5, '2027-02-01', '2027-04-05', '2027-03-31', '2027-04-05', 5, '2027-12-31', '2027-04-05'],
]);

test('a template reopened by a higher maximum skips the months it was finished', function () {
    $template = ($this->template)(['max_invoices' => 2, 'invoices_created' => 2, 'next_issue_on' => '2027-04-05']);
    $this->travelTo(CarbonImmutable::parse('2027-06-10 09:00', 'UTC'));

    ($this->update)($template, ['max_invoices' => 4]);

    expect(($this->row)($template)['next_issue_on'])->toBe('2027-07-05')
        ->and(($this->row)($template)['invoices_created'])->toBe(2);
});

test('today is the day in the organization timezone', function () {
    $template = ($this->template)(['next_issue_on' => '2027-04-05', 'ends_on' => '2027-03-31']);
    $this->travelTo(CarbonImmutable::parse('2027-07-05 23:30', 'UTC'));

    ($this->update)($template, ['ends_on' => '2027-12-31']);

    expect(($this->row)($template)['next_issue_on'])->toBe('2027-08-05');
});

test('ending the template early is accepted and finishes it', function (array $changes) {
    $template = ($this->template)(['invoices_created' => 2]);

    $updated = ($this->update)($template, $changes);

    expect(app(RecurringInvoices::class)->stateOf($updated->load('lines')))->toBe(RecurringInvoiceState::Finished)
        ->and(($this->row)($template)['next_issue_on'])->toBe('2027-02-05');
})->with([
    'an end date before the next date' => [['ends_on' => '2027-02-01']],
    'a maximum already made' => [['max_invoices' => 2]],
    'a maximum below the number made' => [['max_invoices' => 1]],
]);

test('a refusal writes nothing', function (Closure $arrange, string $message) {
    $template = ($this->template)();
    [$changes, $lines] = $arrange($this, $template) + [1 => null];
    $snapshot = fn (): array => [($this->row)($template), ($this->lines)($template)];
    $before = $snapshot();

    expect(fn () => ($this->update)($template, ['notes' => 'Changed', ...$changes], $lines))
        ->toThrow(RecurringInvoiceRefused::class, $message)
        ->and($snapshot())->toBe($before);
})->with([
    'no contact, no company' => [
        fn () => [['contact_id' => null, 'company_id' => null, 'deal_id' => null]],
        'Pick a contact, or a company in "Bill to".',
    ],
    'another contact, deleted' => [
        function (object $test): array {
            $test->bob->delete();

            return [['contact_id' => $test->bob->id, 'deal_id' => null]];
        },
        'This contact can\'t be used. Pick another contact, then try again.',
    ],
    'a contact of Globex' => [
        fn (object $test) => [['contact_id' => Contact::factory()->create(['organization_id' => $test->globex->id])->id, 'deal_id' => null]],
        'This contact can\'t be used. Pick another contact, then try again.',
    ],
    'a company of Globex' => [
        fn (object $test) => [['company_id' => Company::factory()->create(['organization_id' => $test->globex->id])->id]],
        'This company can\'t be used. Pick another company, then try again.',
    ],
    'another company, deleted' => [
        function (object $test): array {
            $company = Company::factory()->create(['organization_id' => $test->acme->id]);
            $company->delete();

            return [['company_id' => $company->id]];
        },
        'This company can\'t be used. Pick another company, then try again.',
    ],
    'a deal of Globex' => [
        fn (object $test) => [['deal_id' => Deal::factory()->create(['organization_id' => $test->globex->id])->id]],
        'This deal can\'t be used. Pick another deal, then try again.',
    ],
    'a deal of Globex already stored and submitted again' => [
        function (object $test, RecurringInvoice $template): array {
            $globexDeal = Deal::factory()->create(['organization_id' => $test->globex->id]);
            DB::table('recurring_invoices')->where('id', $template->id)->update(['deal_id' => $globexDeal->id]);

            return [[]];
        },
        'This deal can\'t be used. Pick another deal, then try again.',
    ],
    'a contact of Globex already stored and submitted again' => [
        function (object $test, RecurringInvoice $template): array {
            $globexContact = Contact::factory()->create(['organization_id' => $test->globex->id]);
            DB::table('recurring_invoices')->where('id', $template->id)->update(['contact_id' => $globexContact->id, 'deal_id' => null]);

            return [[]];
        },
        'This contact can\'t be used. Pick another contact, then try again.',
    ],
    'a company of Globex already stored and submitted again' => [
        function (object $test, RecurringInvoice $template): array {
            $globexCompany = Company::factory()->create(['organization_id' => $test->globex->id]);
            DB::table('recurring_invoices')->where('id', $template->id)->update(['company_id' => $globexCompany->id]);

            return [[]];
        },
        'This company can\'t be used. Pick another company, then try again.',
    ],
    'a deal that does not exist' => [
        fn () => [['deal_id' => 999999999]],
        'This deal can\'t be used. Pick another deal, then try again.',
    ],
    'a deal of another Acme contact' => [
        fn (object $test) => [['deal_id' => Deal::factory()->create(['organization_id' => $test->acme->id, 'contact_id' => $test->bob->id])->id]],
        'This deal can\'t be used. Pick another deal, then try again.',
    ],
    'a deal without a contact when none is submitted' => [
        fn (object $test) => [[
            'contact_id' => null,
            'company_id' => Company::factory()->create(['organization_id' => $test->acme->id])->id,
            'deal_id' => Deal::factory()->create(['organization_id' => $test->acme->id, 'contact_id' => null])->id,
        ]],
        'This deal can\'t be used. Pick another deal, then try again.',
    ],
    'no lines' => [
        fn () => [[], []],
        'An invoice needs at least one line.',
    ],
    'a second line with a quantity of 0' => [
        fn () => [[], [invoiceLineState('A'), invoiceLineState('B', '0')]],
        'The quantity of line 2 must be a number above 0 with at most 2 decimals.',
    ],
    'a total above the limit' => [
        fn () => [[], [invoiceLineState('A', '99999999', '99999999.99')]],
        'The total of line 1 can\'t be more than $99,999,999.99.',
    ],
]);

test('the limit in a refusal is written in the currency of the template, not of the organization', function () {
    $template = ($this->template)(['currency' => Currency::Tnd]);
    $before = [($this->row)($template), ($this->lines)($template)];

    expect(fn () => ($this->update)($template, [], [invoiceLineState('A', '99999999', '99999999.99')]))
        ->toThrow(RecurringInvoiceRefused::class, "The total of line 1 can't be more than TND\u{A0}99,999,999.99.")
        ->and([($this->row)($template), ($this->lines)($template)])->toBe($before);
});

test('a template deleted meanwhile is reported', function () {
    $template = ($this->template)();
    DB::table('recurring_invoices')->where('id', $template->id)->delete();

    expect(fn () => app(RecurringInvoices::class)->update($template, ['contact_id' => $this->ada->id, 'notes' => 'x'], $this->oneLine))
        ->toThrow(RecurringInvoiceRefused::class, 'This recurring invoice was deleted. Reload the page.')
        ->and(DB::table('recurring_invoices')->count())->toBe(0)
        ->and(DB::table('recurring_invoice_lines')->count())->toBe(0);
});

test('every lookup names the organization of the template, whatever the current tenant is', function (string $field, string $message) {
    $template = ($this->template)();
    $foreign = match ($field) {
        'contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id,
        'company_id' => Company::factory()->create(['organization_id' => $this->globex->id])->id,
        'deal_id' => Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->ada->id])->id,
    };
    $before = ($this->row)($template);
    Filament::setTenant($this->globex);

    expect(fn () => ($this->update)($template, [$field => $foreign, ...($field === 'contact_id' ? ['deal_id' => null] : [])]))
        ->toThrow(RecurringInvoiceRefused::class, $message)
        ->and(($this->row)($template))->toBe($before);
})->with([
    'contact' => ['contact_id', 'This contact can\'t be used.'],
    'company' => ['company_id', 'This company can\'t be used.'],
    'deal carrying the contact\'s id' => ['deal_id', 'This deal can\'t be used.'],
]);

test('the lines of the template are replaced whatever the current tenant is', function () {
    $template = ($this->template)();
    Filament::setTenant($this->globex);

    ($this->update)($template, [], [invoiceLineState('Hosting', '1', '10.00', '0')]);

    expect(array_column(($this->lines)($template), 'description'))->toBe(['Hosting']);
});

test('a template whose contact was deleted can be saved, and repaired with a live contact', function () {
    $template = ($this->template)();
    $this->ada->delete();

    $saved = ($this->update)($template, ['notes' => 'Still Ada']);

    expect(($this->row)($template)['notes'])->toBe('Still Ada')
        ->and(($this->row)($template)['contact_id'])->toBe($this->ada->id)
        ->and(app(RecurringInvoices::class)->stateOf($saved->load(['contact', 'company', 'lines'])))->toBe(RecurringInvoiceState::Blocked);

    $repaired = ($this->update)($template, ['contact_id' => $this->bob->id, 'deal_id' => null]);

    expect($repaired->contact_id)->toBe($this->bob->id)
        ->and(app(RecurringInvoices::class)->stateOf($repaired->load(['contact', 'company', 'lines'])))->toBe(RecurringInvoiceState::Active);
});

test('a template keeps its own deleted company', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = ($this->template)(['company_id' => $company->id]);
    $company->delete();

    ($this->update)($template, ['notes' => 'Kept']);

    expect(($this->row)($template)['company_id'])->toBe($company->id)
        ->and(($this->row)($template)['notes'])->toBe('Kept');
});

test('the rows are locked in order: contact, company, deal, then the template', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = ($this->template)(['company_id' => $company->id]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    ($this->update)($template, ['notes' => 'New']);

    $position = fn (string $needle, string $part): int|false => collect($queries)
        ->search(fn (string $sql): bool => str_contains($sql, $needle) && str_contains($sql, $part));

    $contact = $position('from "contacts"', 'for share');
    $party = $position('from "companies"', 'for share');
    $deal = $position('from "deals"', 'for share');
    $locked = $position('from "recurring_invoices"', 'for update');
    $written = $position('update "recurring_invoices"', 'set');

    expect($contact)->toBeInt()
        ->and($party)->toBeInt()->toBeGreaterThan($contact)
        ->and($deal)->toBeInt()->toBeGreaterThan($party)
        ->and($locked)->toBeInt()->toBeGreaterThan($deal)
        ->and($written)->toBeInt()->toBeGreaterThan($locked);
});

test('what happens next is said for each state', function (array $attributes, bool $contactDeleted, string $now, string $text) {
    $template = ($this->template)($attributes);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    expect(app(RecurringInvoices::class)->nextStepText($template->fresh(['contact', 'company', 'lines'])))->toBe($text);
})->with([
    'active' => [[], false, '2027-01-10 09:00', 'Next draft: Feb 5, 2027.'],
    'due today in the organization' => [[], false, '2027-02-04 23:30', 'Next draft: Feb 5, 2027.'],
    'past in the organization' => [[], false, '2027-02-05 23:30', 'Next draft: Feb 5, 2027. This date is past: the draft is created within the hour and marked late.'],
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], false, '2027-01-10 09:00', 'It is paused: no draft is created until you resume it.'],
    'blocked' => [[], true, '2027-01-10 09:00', 'The contact of this recurring invoice was deleted.'],
    'finished' => [['ends_on' => '2027-02-01'], false, '2027-01-10 09:00', 'No invoice is left to create.'],
]);
