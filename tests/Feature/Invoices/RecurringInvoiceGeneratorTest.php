<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceSequence;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Invoices\RecurringInvoiceGenerator;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);
    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);

    $this->template = function (array $attributes = [], ?array $lines = null): RecurringInvoice {
        $template = RecurringInvoice::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->ada->id,
            'default_tax_rate' => '19.00',
            'next_issue_on' => '2027-02-01',
            ...$attributes,
        ]);

        foreach ($lines ?? [['description' => 'Retainer', 'quantity' => '2.00', 'unit_price' => '500.00', 'tax_rate' => '19.00']] as $index => $line) {
            RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => $index + 1, ...$line]);
        }

        return $template;
    };

    $this->runAt = function (string $utc): string {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));

        $this->exitCode = Artisan::call('invoices:generate-recurring');

        return trim(Artisan::output());
    };

    $this->drafts = fn (RecurringInvoice $template) => Invoice::query()
        ->forOrganization($template->organization_id)
        ->where('recurring_invoice_id', $template->id)
        ->orderBy('issued_at')
        ->get();

    $this->state = fn (RecurringInvoice $template): array => (array) DB::table('recurring_invoices')->where('id', $template->id)->first();

    $this->dates = fn (RecurringInvoice $template): array => ($this->drafts)($template)
        ->map(fn (Invoice $invoice): array => [
            $invoice->issued_at->toDateString(),
            $invoice->due_at->toDateString(),
            $invoice->recurring_late,
        ])->all();
});

test('a due template makes one complete draft', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id]);
    $creator = User::factory()->create();
    $template = ($this->template)([
        'deal_id' => $deal->id,
        'notes' => 'Thanks',
        'tax_exempt_note' => 'Art. 5',
        'created_by' => $creator->id,
        'payment_terms' => 30,
    ], [
        ['description' => 'Retainer', 'quantity' => '2.00', 'unit_price' => '500.00', 'tax_rate' => '19.00'],
    ]);

    $output = ($this->runAt)('2027-02-01 09:10');

    $drafts = ($this->drafts)($template);
    $invoice = $drafts->sole();
    $line = InvoiceLine::query()->forOrganization($this->acme->id)->where('invoice_id', $invoice->id)->sole();

    expect($output)->toEndWith('Created 1 draft invoice, skipped 0, failed 0.')
        ->and(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(1)
        ->and($invoice->status)->toBe(InvoiceStatus::Draft)
        ->and($invoice->invoice_number)->toBe('INV-2027-001')
        ->and($invoice->issued_at->toDateString())->toBe('2027-02-01')
        ->and($invoice->due_at->toDateString())->toBe('2027-03-03')
        ->and($invoice->amount)->toBe('1190.00')
        ->and($invoice->tax_total)->toBe('190.00')
        ->and($invoice->amount_paid)->toBe('0.00')
        ->and($invoice->recurring_period->toDateString())->toBe('2027-02-01')
        ->and($invoice->recurring_late)->toBeFalse()
        ->and($invoice->exchange_rate)->toBeNull()
        ->and($invoice->contact_id)->toBe($this->ada->id)
        ->and($invoice->company_id)->toBeNull()
        ->and($invoice->deal_id)->toBe($deal->id)
        ->and($invoice->currency)->toBe(Currency::Usd)
        ->and($invoice->payment_terms)->toBe(30)
        ->and($invoice->notes)->toBe('Thanks')
        ->and($invoice->tax_exempt_note)->toBe('Art. 5')
        ->and($invoice->default_tax_rate)->toBe('19.00')
        ->and($invoice->created_by)->toBe($creator->id)
        ->and($line->description)->toBe('Retainer')
        ->and($line->quantity)->toBe('2.00')
        ->and($line->unit_price)->toBe('500.00')
        ->and($line->tax_rate)->toBe('19.00')
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-03-01')
        ->and(($this->state)($template)['invoices_created'])->toBe(1);
});

test('the lines keep the order of the template', function () {
    $template = ($this->template)([], []);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 2, 'description' => 'Second']);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $template->id, 'position' => 1, 'description' => 'First']);

    ($this->runAt)('2027-02-01 09:10');

    $invoice = ($this->drafts)($template)->sole();

    expect(InvoiceLine::query()->forOrganization($this->acme->id)->where('invoice_id', $invoice->id)->orderBy('position')->pluck('description')->all())
        ->toBe(['First', 'Second']);
});

test('the payment terms of the template set the due date', function () {
    $template = ($this->template)(['payment_terms' => 0]);

    ($this->runAt)('2027-02-01 09:10');

    expect(($this->drafts)($template)->sole()->due_at->toDateString())->toBe('2027-02-01');
});

test('running again makes nothing', function () {
    $template = ($this->template)();
    ($this->runAt)('2027-02-01 09:10');
    $after = ($this->state)($template);

    $output = ($this->runAt)('2027-02-01 10:10');

    expect($output)->toBe('Created 0 draft invoices, skipped 0, failed 0.')
        ->and(($this->drafts)($template))->toHaveCount(1)
        ->and(($this->state)($template))->toBe($after);
});

test('the wanted day exists in every month', function (int $day, string $month, string $date) {
    $template = new RecurringInvoice(['day_of_month' => $day]);

    expect($template->issueDateIn(CarbonImmutable::parse("{$month}-01"))->toDateString())->toBe($date);
})->with([
    [31, '2027-02', '2027-02-28'],
    [31, '2028-02', '2028-02-29'],
    [30, '2028-02', '2028-02-29'],
    [31, '2027-04', '2027-04-30'],
    [28, '2027-02', '2027-02-28'],
    [31, '2027-01', '2027-01-31'],
    [1, '2027-12', '2027-12-01'],
]);

test('day 31 comes back after February, also across a year', function () {
    $template = ($this->template)(['day_of_month' => 31, 'starts_on' => '2026-12-31', 'next_issue_on' => '2026-12-31']);

    foreach (['2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31'] as $day) {
        ($this->runAt)("{$day} 09:10");
    }

    expect(($this->drafts)($template)->map(fn (Invoice $invoice): string => $invoice->issued_at->toDateString())->all())
        ->toBe(['2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31'])
        ->and(($this->drafts)($template)->pluck('recurring_late')->all())->toBe([false, false, false, false])
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-04-30');
});

test('the day of the organization decides', function (string $timezone, string $before, string $after) {
    $this->acme->update(['timezone' => $timezone]);
    $template = ($this->template)();

    ($this->runAt)($before);

    expect(($this->drafts)($template))->toHaveCount(0);

    ($this->runAt)($after);

    $invoice = ($this->drafts)($template)->sole();

    expect($invoice->recurring_late)->toBeFalse()
        ->and($invoice->issued_at->toDateString())->toBe('2027-02-01');
})->with([
    'Tunis' => ['Africa/Tunis', '2027-01-31 22:10', '2027-01-31 23:10'],
    'New York' => ['America/New_York', '2027-02-01 04:10', '2027-02-01 05:10'],
    'Kolkata' => ['Asia/Kolkata', '2027-01-31 18:10', '2027-01-31 19:10'],
    'Kiritimati' => ['Pacific/Kiritimati', '2027-01-31 09:10', '2027-01-31 10:10'],
]);

test('missed months come one by one, flagged late', function () {
    $template = ($this->template)(['day_of_month' => 31, 'starts_on' => '2026-11-01', 'next_issue_on' => '2026-11-30']);

    ($this->runAt)('2027-01-31 09:10');

    expect(($this->dates)($template))->toBe([
        ['2026-11-30', '2026-12-30', true],
        ['2026-12-31', '2027-01-30', true],
        ['2027-01-31', '2027-03-02', false],
    ])
        ->and(($this->drafts)($template)->pluck('invoice_number')->all())->toBe(['INV-2027-001', 'INV-2027-002', 'INV-2027-003'])
        ->and(($this->state)($template)['invoices_created'])->toBe(3)
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-02-28');
});

test('a draft made one day after its date is late', function () {
    $template = ($this->template)();

    ($this->runAt)('2027-02-02 09:10');

    expect(($this->drafts)($template)->sole()->recurring_late)->toBeTrue();
});

test('one run handles at most twelve months of a template', function () {
    $template = ($this->template)(['starts_on' => '2026-01-01', 'next_issue_on' => '2026-01-01']);

    $output = ($this->runAt)('2027-02-01 09:10');

    expect($output)->toBe('Created 12 draft invoices, skipped 0, failed 0.')
        ->and(($this->drafts)($template))->toHaveCount(12)
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-01-01');

    ($this->runAt)('2027-02-01 10:10');

    expect(($this->drafts)($template))->toHaveCount(14)
        ->and(($this->drafts)($template)->map(fn (Invoice $invoice): string => $invoice->recurring_period->toDateString())->unique())->toHaveCount(14);
});

test('a template that must not generate is left alone', function (array $attributes) {
    $template = ($this->template)($attributes);
    $before = ($this->state)($template);

    $output = ($this->runAt)('2027-02-01 09:10');

    expect($output)->toBe('Created 0 draft invoices, skipped 0, failed 0.')
        ->and(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(0)
        ->and(($this->state)($template))->toBe($before);
})->with([
    'paused' => [['paused_at' => '2027-01-15 10:00:00']],
    'ended' => [['ends_on' => '2027-01-31']],
    'maximum reached' => [['max_invoices' => 2, 'invoices_created' => 2]],
]);

test('the end date is inclusive', function () {
    $template = ($this->template)(['ends_on' => '2027-02-01']);

    ($this->runAt)('2027-03-01 09:10');

    expect(($this->drafts)($template)->sole()->issued_at->toDateString())->toBe('2027-02-01')
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-03-01');
});

test('the maximum number of invoices is inclusive', function () {
    $template = ($this->template)(['max_invoices' => 2]);

    ($this->runAt)('2027-04-01 09:10');

    expect(($this->drafts)($template))->toHaveCount(2)
        ->and(($this->state)($template)['invoices_created'])->toBe(2);
});

test('a deleted draft is not made again', function () {
    $template = ($this->template)();
    ($this->runAt)('2027-02-01 09:10');
    ($this->drafts)($template)->sole()->delete();

    ($this->runAt)('2027-02-01 11:10');

    expect(($this->drafts)($template))->toHaveCount(0)
        ->and(($this->state)($template)['invoices_created'])->toBe(1);
});

test('a month that already has its invoice is passed over', function () {
    $template = ($this->template)();
    Invoice::factory()
        ->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'status' => InvoiceStatus::Draft])
        ->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => '2027-02-01'])
        ->save();

    $output = ($this->runAt)('2027-02-01 09:10');

    expect($output)->toBe('Created 0 draft invoices, skipped 0, failed 0.')
        ->and(($this->drafts)($template))->toHaveCount(1)
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-03-01')
        ->and(($this->state)($template)['invoices_created'])->toBe(0);
});

test('editing the template never changes a draft already made', function () {
    $template = ($this->template)();
    ($this->runAt)('2027-02-01 09:10');

    RecurringInvoiceLine::query()->withoutGlobalScope('organization')->where('recurring_invoice_id', $template->id)->sole()->update(['unit_price' => '900.00']);
    ($this->runAt)('2027-03-01 09:10');

    expect(($this->drafts)($template)->pluck('amount')->all())->toBe(['1190.00', '2142.00']);
});

test('another currency and a company only template', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = ($this->template)(['contact_id' => null, 'company_id' => $company->id, 'currency' => Currency::Eur]);

    ($this->runAt)('2027-02-01 09:10');

    $invoice = ($this->drafts)($template)->sole();

    expect($invoice->currency)->toBe(Currency::Eur)
        ->and($invoice->exchange_rate)->toBeNull()
        ->and($invoice->company_id)->toBe($company->id)
        ->and($invoice->contact_id)->toBeNull();
});

test('a blocked template is skipped with its reason and the others go on', function (string $cause, string $reason) {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $globex = Organization::factory()->create();
    $lines = match ($cause) {
        'no lines' => [],
        'total too big' => [
            ['quantity' => '1.00', 'unit_price' => '99999999.99'],
            ['quantity' => '1.00', 'unit_price' => '99999999.99'],
        ],
        default => null,
    };
    $blockedContact = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $blocked = ($this->template)([
        'contact_id' => $blockedContact->id,
        'company_id' => str_contains($cause, 'company') ? $company->id : null,
    ], $lines);
    $other = ($this->template)();

    match ($cause) {
        'contact deleted' => $blockedContact->delete(),
        'contact erased' => (function () use ($blockedContact): void {
            $admin = User::factory()->onboardingCompleted()->create();
            $this->acme->members()->attach($admin->id, ['role' => OrganizationRole::Admin->value]);

            expect(app(ContactEraser::class)->erase($blockedContact, $admin))->toBeTrue();
        })(),
        'contact marked erased' => DB::table('contacts')->where('id', $blockedContact->id)->update(['erased_at' => now()]),
        'contact of another organization' => DB::table('recurring_invoices')->where('id', $blocked->id)->update([
            'contact_id' => Contact::factory()->create(['organization_id' => $globex->id])->id,
        ]),
        'company deleted' => $company->delete(),
        'company of another organization' => DB::table('recurring_invoices')->where('id', $blocked->id)->update([
            'company_id' => Company::factory()->create(['organization_id' => $globex->id])->id,
        ]),
        default => null,
    };
    $before = ($this->state)($blocked);

    $output = ($this->runAt)('2027-02-01 09:10');

    expect($output)->toContain("Skipped template #{$blocked->id}: {$reason}")
        ->and($output)->toEndWith('Created 1 draft invoice, skipped 1, failed 0.')
        ->and($this->exitCode)->toBe(0)
        ->and(($this->drafts)($blocked))->toHaveCount(0)
        ->and(($this->state)($blocked))->toBe($before)
        ->and(($this->drafts)($other))->toHaveCount(1)
        ->and(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(1)
        ->and(InvoiceSequence::query()->forOrganization($this->acme->id)->sole()->last_sequence)->toBe(1);
})->with([
    ['contact deleted', 'The contact of this recurring invoice was deleted.'],
    ['contact erased', 'The contact of this recurring invoice was deleted.'],
    ['contact marked erased', 'The contact of this recurring invoice was deleted.'],
    ['contact of another organization', 'The contact of this recurring invoice was deleted.'],
    ['company deleted', 'The company of this recurring invoice was deleted.'],
    ['company of another organization', 'The company of this recurring invoice was deleted.'],
    ['no lines', 'This recurring invoice has no lines.'],
    ['total too big', "The invoice total can't be more than $99,999,999.99."],
]);

test('a blocked template catches up once fixed', function () {
    $template = ($this->template)();
    $this->ada->delete();

    ($this->runAt)('2027-02-01 09:10');

    expect(($this->drafts)($template))->toHaveCount(0);

    $this->ada->restore();
    ($this->runAt)('2027-03-01 09:10');

    expect(($this->dates)($template))->toBe([
        ['2027-02-01', '2027-03-03', true],
        ['2027-03-01', '2027-03-31', false],
    ]);
});

test('the draft and the move of its template are written together', function () {
    $template = ($this->template)();
    $before = ($this->state)($template);
    RecurringInvoice::updating(fn () => throw new RuntimeException('boom'));
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));

    $result = app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    expect($result)->toBe(['created' => 0, 'late' => 0, 'skipped' => [], 'failed' => [$template->id]])
        ->and(Invoice::query()->forOrganization($this->acme->id)->count())->toBe(0)
        ->and(InvoiceLine::query()->forOrganization($this->acme->id)->count())->toBe(0)
        ->and(InvoiceSequence::query()->forOrganization($this->acme->id)->count())->toBe(0)
        ->and(($this->state)($template))->toBe($before);
});

test('the contact and the company are locked before the template', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    ($this->template)(['company_id' => $company->id]);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    $first = function (string $table, string $lock) use (&$queries): int {
        foreach ($queries as $index => $sql) {
            if (str_contains($sql, "from \"{$table}\"") && str_ends_with($sql, $lock)) {
                return $index;
            }
        }

        return -1;
    };

    expect($first('contacts', 'for share'))->toBeGreaterThan(-1)
        ->and($first('companies', 'for share'))->toBeGreaterThan($first('contacts', 'for share'))
        ->and($first('recurring_invoices', 'for update'))->toBeGreaterThan($first('companies', 'for share'));
});

test('a template paused after the due list was read makes nothing', function () {
    $template = ($this->template)();
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));
    $paused = false;
    DB::listen(function (QueryExecuted $query) use (&$paused, $template): void {
        if ($paused || ! str_contains($query->sql, 'from "recurring_invoices"')) {
            return;
        }

        $paused = true;
        DB::table('recurring_invoices')->where('id', $template->id)->update(['paused_at' => now()]);
    });

    $result = app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    expect($paused)->toBeTrue()
        ->and($result)->toBe(['created' => 0, 'late' => 0, 'skipped' => [], 'failed' => []])
        ->and(($this->drafts)($template))->toHaveCount(0)
        ->and(($this->state)($template)['next_issue_on'])->toBe('2027-02-01');
});

test('a template moved to another billed party before its lock waits for the next run', function (string $column, string $table) {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $template = ($this->template)($column === 'company_id' ? ['contact_id' => null, 'company_id' => $company->id] : []);
    $new = $column === 'company_id'
        ? Company::factory()->create(['organization_id' => $this->acme->id])
        : Contact::factory()->create(['organization_id' => $this->acme->id]);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));
    $moved = false;
    DB::listen(function (QueryExecuted $query) use (&$moved, $template, $column, $table, $new): void {
        if ($moved || ! str_contains($query->sql, "from \"{$table}\"") || ! str_ends_with($query->sql, 'for share')) {
            return;
        }

        $moved = true;
        DB::table('recurring_invoices')->where('id', $template->id)->update([$column => $new->id]);
    });

    $result = app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    expect($moved)->toBeTrue()
        ->and($result)->toBe(['created' => 0, 'late' => 0, 'skipped' => [], 'failed' => []])
        ->and(($this->drafts)($template))->toHaveCount(0);

    app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    expect(($this->drafts)($template)->sole()->{$column})->toBe($new->id);
})->with([
    'another contact' => ['contact_id', 'contacts'],
    'another company' => ['company_id', 'companies'],
]);

test('generating for one organization leaves the templates of another alone', function () {
    $globex = Organization::factory()->create(['timezone' => 'UTC', 'currency' => Currency::Usd]);
    $theirs = RecurringInvoice::factory()->create(['organization_id' => $globex->id, 'next_issue_on' => '2027-02-01']);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $theirs->id]);
    $ours = ($this->template)();
    $before = ($this->state)($theirs);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));

    $result = app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    expect($result)->toBe(['created' => 1, 'late' => 0, 'skipped' => [], 'failed' => []])
        ->and(($this->drafts)($ours))->toHaveCount(1)
        ->and(($this->drafts)($theirs))->toHaveCount(0)
        ->and(($this->state)($theirs))->toBe($before);
});

test('hostile: the generator of one organization never touches another, whatever the panel tenant is', function () {
    $globex = Organization::factory()->create(['timezone' => 'UTC', 'currency' => Currency::Usd]);
    $theirs = RecurringInvoice::factory()->create(['organization_id' => $globex->id, 'next_issue_on' => '2027-02-01']);
    RecurringInvoiceLine::factory()->create(['recurring_invoice_id' => $theirs->id]);
    ($this->template)();
    $before = ($this->state)($theirs);
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:10', 'UTC'));
    Filament::setTenant($globex, true);

    app(RecurringInvoiceGenerator::class)->generateDue($this->acme);

    expect(Invoice::query()->withoutGlobalScope('organization')->where('organization_id', $globex->id)->count())->toBe(0)
        ->and(($this->state)($theirs))->toBe($before);
});

test('hostile: nothing is ever mailed or queued', function () {
    $template = ($this->template)(['starts_on' => '2027-01-01', 'next_issue_on' => '2027-01-01']);
    Mail::fake();
    Notification::fake();
    Queue::fake();

    ($this->runAt)('2027-03-01 09:10');

    expect(($this->drafts)($template))->toHaveCount(3)
        ->and(($this->drafts)($template)->map(fn (Invoice $invoice): InvoiceStatus => $invoice->status)->unique()->all())->toBe([InvoiceStatus::Draft])
        ->and(OutboundEmail::query()->withoutGlobalScope('organization')->count())->toBe(0);

    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});
