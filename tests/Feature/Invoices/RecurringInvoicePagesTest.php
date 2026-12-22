<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\RecurringInvoices\Pages\EditRecurringInvoice;
use App\Filament\Resources\RecurringInvoices\Pages\ListRecurringInvoices;
use App\Filament\Resources\RecurringInvoices\Pages\ViewRecurringInvoice;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * FEAT-261: the view and edit pages of a recurring invoice template.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);

    $this->join = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => "{$role->value} person"]);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->admin = ($this->join)(OrganizationRole::Admin);
    $this->actingAs($this->admin);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);
    $this->bob = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Bob Stone']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Website care plan']);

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

    $this->snapshot = fn (RecurringInvoice $template): array => [($this->row)($template), ($this->lines)($template)];

    $this->view = fn (RecurringInvoice $template): Testable => Livewire::test(ViewRecurringInvoice::class, ['record' => $template->id]);
    $this->edit = fn (RecurringInvoice $template): Testable => Livewire::test(EditRecurringInvoice::class, ['record' => $template->id]);

    $this->saved = function (): array {
        $notification = sentFilamentNotifications()->sole();

        return [$notification->getTitle(), $notification->getBody()];
    };

    $this->invoiceOf = function (RecurringInvoice $template, string $number, string $period): Invoice {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->ada->id,
            'invoice_number' => $number,
            'currency' => Currency::Usd,
            'amount' => '1190.00',
            'issued_at' => $period,
        ]);
        $invoice->forceFill(['recurring_invoice_id' => $template->id, 'recurring_period' => $period])->save();

        return $invoice;
    };
});

test('each role opens the view page, and all but a viewer the edit page', function (OrganizationRole $role, bool $canEdit) {
    $template = ($this->template)();
    $this->actingAs($role === OrganizationRole::Admin ? $this->admin : ($this->join)($role));

    $this->get(RecurringInvoiceResource::getUrl('view', ['record' => $template]))->assertOk();
    $this->get(RecurringInvoiceResource::getUrl('edit', ['record' => $template]))->assertStatus($canEdit ? 200 : 403);

    $view = ($this->view)($template);
    $canEdit ? $view->assertActionVisible('edit') : $view->assertActionHidden('edit');

    $list = Livewire::test(ListRecurringInvoices::class)
        ->assertActionVisible(TestAction::make(ViewAction::class)->table($template));
    $edit = TestAction::make(EditAction::class)->table($template);
    $canEdit ? $list->assertActionVisible($edit) : $list->assertActionHidden($edit);
})->with([
    'viewer' => [OrganizationRole::Viewer, false],
    'member' => [OrganizationRole::Member, true],
    'admin' => [OrganizationRole::Admin, true],
    'owner' => [OrganizationRole::Owner, true],
]);

test('the list opens the view page on a row, and offers view and edit before pause', function () {
    $template = ($this->template)();

    $table = Livewire::test(ListRecurringInvoices::class)->instance()->getTable();

    expect($table->getRecordUrl($template))->toBe(RecurringInvoiceResource::getUrl('view', ['record' => $template]))
        ->and(array_slice(array_keys($table->getFlatActions()), 0, 3))->toBe(['view', 'edit', 'pause']);
});

test('the edit page links to the view page', function () {
    ($this->edit)(($this->template)())->assertActionVisible('view');
});

test('the view page shows the template, its lines, its totals and its invoices', function () {
    $template = ($this->template)([
        'max_invoices' => 12,
        'invoices_created' => 3,
        'notes' => 'Retainer notes',
        'tax_exempt_note' => 'Art. 293 B',
        'created_by' => $this->admin->id,
    ]);
    $invoices = collect(['2027-01-01', '2027-02-01', '2027-03-01'])
        ->map(fn (string $period, int $index): Invoice => ($this->invoiceOf)($template, 'REC-000'.($index + 1), $period));

    $page = ($this->view)($template)->assertSee([
        'Ada Lovelace', 'Website care plan', 'Day 5', '3 of 12', 'Active', 'Retainer', '19%', '1,000.00', '190.00', '1,190.00',
        'Net 30', 'Feb 1, 2027', 'Feb 5, 2027', 'Retainer notes', 'Art. 293 B', 'admin person', 'USD', 'Invoice #',
    ])->assertSeeInOrder(['REC-0003', 'REC-0002', 'REC-0001'])
        ->assertDontSee(['most recent invoices', 'Reason']);

    foreach ($invoices as $invoice) {
        $page->assertSee(InvoiceResource::getUrl('view', ['record' => $invoice]), false);
    }
});

test('the view page writes every amount in the currency of the template, not of the organization', function () {
    $template = ($this->template)(['currency' => Currency::Tnd]);

    $text = html_entity_decode(strip_tags(($this->view)($template)->html()), ENT_QUOTES | ENT_HTML5);
    preg_match_all('/TND\x{A0}([\d,]+\.\d+)/u', $text, $amounts);

    expect($amounts[1])->toBe(['500.00', '1,000.00', '1,000.00', '190.00', '1,190.00'])
        ->and(preg_match('/\$\s*\d/u', $text))->toBe(0);
});

test('only the 12 most recent invoices are shown, and it says so', function () {
    $template = ($this->template)();

    foreach (range(1, 13) as $month) {
        ($this->invoiceOf)($template, sprintf('REC-%04d', $month), sprintf('%d-%02d-01', $month <= 12 ? 2027 : 2028, $month <= 12 ? $month : 1));
    }

    ($this->view)($template)
        ->assertSee(['The 12 most recent invoices are shown.', 'REC-0013', 'REC-0002'])
        ->assertDontSee('REC-0001');
});

test('a template without invoices has no invoices section', function () {
    ($this->view)(($this->template)())->assertDontSee(['Invoice #', 'most recent invoices']);
});

test('the view page follows the state', function (array $attributes, bool $contactDeleted, array $shown, array $hidden) {
    $template = ($this->template)($attributes);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    ($this->view)($template)->assertSee($shown)->assertDontSee($hidden);
})->with([
    'deleted contact' => [[], true, ['Ada Lovelace (deleted)', 'Needs attention', 'The contact of this recurring invoice was deleted.', 'Next draft'], []],
    'paused and blocked' => [['paused_at' => '2027-01-09 10:00:00'], true, ['Paused', 'Reason', 'The contact of this recurring invoice was deleted.'], ['Next draft']],
    'finished' => [['ends_on' => '2027-02-01'], false, ['Finished'], ['Next draft', 'Reason']],
    'no deal and no end' => [['deal_id' => null], false, ['No deal linked', 'Active'], ['Reason']],
    'terms outside the list' => [['payment_terms' => 21], false, ['Net 21'], []],
    'due on receipt' => [['payment_terms' => 0], false, ['Due on Receipt'], ['Net 0']],
]);

test('the edit page is filled with the stored values and an unchanged save changes nothing', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $this->ada->companies()->attach($company);
    $template = ($this->template)([
        'company_id' => $company->id,
        'default_tax_rate' => '19.00',
        'notes' => 'Thanks',
        'tax_exempt_note' => 'Exempt',
        'ends_on' => '2027-12-31',
        'max_invoices' => 12,
        'invoices_created' => 3,
    ]);
    $before = ($this->snapshot)($template);
    $this->travelTo(CarbonImmutable::parse('2027-01-11 09:00', 'UTC'));

    $page = ($this->edit)($template)->assertSchemaStateSet([
        'contact_id' => $this->ada->id,
        'company_id' => $company->id,
        'deal_id' => $this->deal->id,
        'currency' => 'USD',
        'day_of_month' => 5,
        'max_invoices' => 12,
    ])->assertSee([
        'Changes apply to the next drafts.',
        'The currency can\'t change.',
        '3 created so far.',
        'In a shorter month',
    ]);

    expect(array_values($page->get('data.lines'))[0]['description'])->toBe('Retainer');

    $page->call('save')->assertHasNoFormErrors();

    expect(($this->snapshot)($template))->toBe($before);
});

test('a save stores the changed fields and lines', function () {
    $template = ($this->template)();

    $page = ($this->edit)($template);
    $key = array_key_first($page->get('data.lines'));

    $page->set('data.payment_terms', 7)
        ->set('data.notes', 'New notes')
        ->set('data.tax_exempt_note', '  Exempt  ')
        ->set('data.day_of_month', 20)
        ->set('data.ends_on', '2027-12-31')
        ->set('data.max_invoices', 6)
        ->set("data.lines.{$key}.quantity", '3')
        ->call('save')
        ->assertHasNoFormErrors();

    $row = ($this->row)($template);

    expect(Arr::only($row, ['payment_terms', 'notes', 'tax_exempt_note', 'day_of_month', 'ends_on', 'max_invoices', 'next_issue_on']))->toEqual([
        'payment_terms' => 7,
        'day_of_month' => 20,
        'ends_on' => '2027-12-31',
        'max_invoices' => 6,
        'next_issue_on' => '2027-02-20',
        'tax_exempt_note' => 'Exempt',
        'notes' => 'New notes',
    ])->and(($this->lines)($template)[0]['quantity'])->toBe('3.00');
});

test('the end date and the maximum can be cleared', function () {
    $template = ($this->template)(['ends_on' => '2027-12-31', 'max_invoices' => 12]);

    ($this->edit)($template)
        ->set('data.ends_on', null)
        ->set('data.max_invoices', '')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->row)($template)['ends_on'])->toBeNull()
        ->and(($this->row)($template)['max_invoices'])->toBeNull();
});

test('saving says what happens next', function (array $attributes, bool $contactDeleted, string $now, array $changes, string $body) {
    $template = ($this->template)($attributes);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));
    $page = ($this->edit)($template);

    foreach ($changes as $field => $value) {
        $page->set("data.{$field}", $value);
    }

    $page->call('save')->assertHasNoFormErrors();

    expect(($this->saved)())->toBe(['Recurring invoice saved', $body]);
})->with([
    'day kept' => [[], false, '2027-01-10 09:00', ['notes' => 'x'], 'Next draft: Feb 5, 2027.'],
    'date now past' => [['day_of_month' => 31, 'next_issue_on' => '2027-02-28'], false, '2027-02-10 09:00', ['day_of_month' => 5], 'Next draft: Feb 5, 2027. This date is past: the draft is created within the hour and marked late.'],
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], false, '2027-01-10 09:00', ['notes' => 'x'], 'It is paused: no draft is created until you resume it.'],
    'finished' => [[], false, '2027-01-10 09:00', ['ends_on' => '2027-02-01'], 'No invoice is left to create.'],
    'deleted contact' => [[], true, '2027-01-10 09:00', ['notes' => 'x'], 'The contact of this recurring invoice was deleted.'],
]);

test('a field that breaks a rule says so and nothing is written', function (string $field, mixed $value, ?string $message) {
    $template = ($this->template)();
    $before = ($this->snapshot)($template);

    $page = ($this->edit)($template)->set("data.{$field}", $value)->call('save')->assertHasFormErrors([$field]);

    if ($message !== null) {
        expect($page->errors()->get("data.{$field}"))->toBe([$message]);
    }

    expect(($this->snapshot)($template))->toBe($before);
})->with([
    'end before the start' => ['ends_on', '2027-01-31', 'The end date can\'t be before the start date.'],
    'end far away' => ['ends_on', '2101-01-01', 'Choose an earlier end date.'],
    'day 0' => ['day_of_month', 0, null],
    'day 32' => ['day_of_month', 32, null],
    'day empty' => ['day_of_month', '', null],
    'maximum 0' => ['max_invoices', 0, null],
    'maximum 121' => ['max_invoices', 121, null],
    'terms 8' => ['payment_terms', 8, null],
    'terms empty' => ['payment_terms', '', null],
    'VAT note too long' => ['tax_exempt_note', str_repeat('a', 501), null],
    'no lines' => ['lines', [], 'An invoice needs at least one line.'],
]);

test('the limits of the schedule fields are accepted', function (string $field, mixed $value) {
    $template = ($this->template)();

    ($this->edit)($template)->set("data.{$field}", $value)->call('save')->assertHasNoFormErrors();
})->with([
    'day 1' => ['day_of_month', 1],
    'day 31' => ['day_of_month', 31],
    'maximum 1' => ['max_invoices', 1],
    'maximum 120' => ['max_invoices', 120],
    'end on the start date' => ['ends_on', '2027-02-01'],
    'last end date' => ['ends_on', '2100-12-31'],
    'VAT note at the column size' => ['tax_exempt_note', str_repeat('a', 500)],
]);

test('a stored deal that no longer fits is left empty, and saving stores none', function () {
    $template = ($this->template)();
    DB::table('deals')->where('id', $this->deal->id)->update(['contact_id' => $this->bob->id]);

    ($this->edit)($template)
        ->assertSchemaStateSet(['deal_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->row)($template)['deal_id'])->toBeNull();
});

test('a template billed to a company only drops a deal that has no contact, and can be saved', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id]);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => null]);
    $template = ($this->template)(['contact_id' => null, 'company_id' => $company->id, 'deal_id' => $deal->id]);

    ($this->edit)($template)
        ->assertSchemaStateSet(['deal_id' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->row)($template)['deal_id'])->toBeNull()
        ->and(($this->row)($template)['company_id'])->toBe($company->id);
});

test('a refusal by the service is shown on the page and nothing is written', function () {
    $template = ($this->template)();
    $before = ($this->snapshot)($template);
    $page = ($this->edit)($template)->set('data.contact_id', $this->bob->id);

    Event::listen(TransactionBeginning::class, function (): void {
        DB::table('contacts')->where('id', $this->bob->id)->whereNull('deleted_at')->update(['deleted_at' => now()]);
    });

    $page->call('save')->assertHasNoFormErrors();

    expect(($this->saved)())->toBe(['Recurring invoice not saved', 'This contact can\'t be used. Pick another contact, then try again.'])
        ->and(($this->snapshot)($template))->toBe($before);
});
