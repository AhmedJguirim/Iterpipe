<?php

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\RecurringInvoiceState;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\RecurringInvoices\Pages\ListRecurringInvoices;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Invoices\RecurringInvoiceGenerator;
use App\Services\Invoices\RecurringInvoices;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * FEAT-260: the recurring invoices list with pause, resume and delete, and what the invoice list and page show.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->admin = User::factory()->onboardingCompleted()->create();
    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);
    $this->acme->members()->attach($this->admin, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($this->admin);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);

    $this->template = fn (array $attributes = [], ?array $lines = null): RecurringInvoice => recurringTemplate($this->acme, [
        'contact_id' => $this->ada->id,
        ...$attributes,
    ], $lines);

    $this->invoice = fn (array $attributes = []): Invoice => recurringSourceInvoice($this->acme, [
        'contact_id' => $this->ada->id,
        ...$attributes,
    ]);

    $this->linked = function (Invoice $invoice, ?RecurringInvoice $template, bool $late = false, string $period = '2027-01-01'): Invoice {
        $invoice->forceFill(['recurring_invoice_id' => $template?->id, 'recurring_period' => $period, 'recurring_late' => $late])->save();

        return $invoice->fresh();
    };

    $this->row = fn (RecurringInvoice $template): ?object => DB::table('recurring_invoices')->where('id', $template->id)->first();

    $this->list = fn (): Testable => Livewire::test(ListRecurringInvoices::class);

    $this->tableAction = fn (string $name, RecurringInvoice $template): TestAction => TestAction::make($name === 'delete' ? DeleteAction::class : $name)->table($template);

    $this->sections = fn (Testable $page): array => collect($page->instance()->getSchema('infolist')->getFlatComponents())
        ->filter(fn ($component): bool => $component instanceof Section)
        ->keyBy(fn (Section $section): string => (string) $section->getHeading())
        ->all();

    $this->entries = fn (Testable $page): array => collect($page->instance()->getSchema('infolist')->getFlatComponents())
        ->filter(fn ($component): bool => $component instanceof TextEntry && str_starts_with((string) $component->getName(), 'recurring_'))
        ->keyBy(fn (TextEntry $entry): string => $entry->getName())
        ->all();
});

test('an empty list says how to start', function () {
    $table = ($this->list)()->instance()->getTable();

    expect($table->getEmptyStateHeading())->toBe('No recurring invoices yet')
        ->and($table->getEmptyStateDescription())->toBe('Open an invoice and choose Make recurring to create the same draft every month.');
});

test('the resource has no menu item, no global search and no create page', function () {
    expect(RecurringInvoiceResource::shouldRegisterNavigation())->toBeFalse()
        ->and(RecurringInvoiceResource::canGloballySearch())->toBeFalse()
        ->and(array_keys(RecurringInvoiceResource::getPages()))->toBe(['index', 'view', 'edit'])
        ->and(RecurringInvoiceResource::getModelLabel())->toBe('recurring invoice');
});

test('the columns show the content of the template', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Analytical Engines']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Big deal']);
    $template = ($this->template)([
        'company_id' => $company->id,
        'deal_id' => $deal->id,
        'day_of_month' => 31,
        'next_issue_on' => '2027-02-28',
        'max_invoices' => 12,
        'invoices_created' => 3,
    ]);
    $endless = ($this->template)(['ends_on' => '2027-12-31', 'invoices_created' => 3]);

    ($this->list)()
        ->assertCanSeeTableRecords([$template, $endless])
        ->assertTableColumnFormattedStateSet('company.name', 'Analytical Engines', $template)
        ->assertTableColumnFormattedStateSet('contact.name', 'Ada Lovelace', $template)
        ->assertTableColumnStateSet('deal.title', 'Big deal', $template)
        ->assertTableColumnFormattedStateSet('amount', '$1,190.00', $template)
        ->assertTableColumnFormattedStateSet('day_of_month', 'Day 31', $template)
        ->assertTableColumnFormattedStateSet('next_issue_on', 'Feb 28, 2027', $template)
        ->assertTableColumnStateSet('ends_on', null, $template)
        ->assertTableColumnFormattedStateSet('ends_on', 'Dec 31, 2027', $endless)
        ->assertTableColumnFormattedStateSet('invoices_created', '3 of 12', $template)
        ->assertTableColumnFormattedStateSet('invoices_created', '3', $endless);
});

test('the amount is in the currency of the template', function () {
    $template = ($this->template)(['currency' => Currency::Eur]);

    ($this->list)()->assertTableColumnFormattedStateSet('amount', '€1,190.00', $template);
});

test('a deleted contact and company are marked and searchable', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Analytical Engines']);
    $template = ($this->template)(['company_id' => $company->id]);
    $other = ($this->template)(['contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zed'])->id]);
    $this->ada->delete();
    $company->delete();

    ($this->list)()
        ->assertTableColumnFormattedStateSet('contact.name', 'Ada Lovelace (deleted)', $template)
        ->assertTableColumnFormattedStateSet('company.name', 'Analytical Engines (deleted)', $template);

    ($this->list)()->searchTable('Ada')->assertCanSeeTableRecords([$template])->assertCanNotSeeTableRecords([$other]);
    ($this->list)()->searchTable('Analytical')->assertCanSeeTableRecords([$template])->assertCanNotSeeTableRecords([$other]);
});

test('the templates are sorted by their next date, then by day when asked', function () {
    $later = ($this->template)(['next_issue_on' => '2027-03-05', 'day_of_month' => 5]);
    $sooner = ($this->template)(['next_issue_on' => '2027-02-09', 'day_of_month' => 9]);

    ($this->list)()
        ->assertCanSeeTableRecords([$sooner, $later], inOrder: true)
        ->sortTable('day_of_month')
        ->assertCanSeeTableRecords([$later, $sooner], inOrder: true);
});

test('the state badge, the next date and the reason follow the state', function (array $attributes, bool $contactDeleted, RecurringInvoiceState $state, bool $showsDate, ?string $reason) {
    $template = ($this->template)($attributes);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    $page = ($this->list)()->assertTableColumnStateSet('state', $state, $template);
    $column = $page->instance()->getTable()->getColumn('state')->record($page->instance()->getTableRecord((string) $template->id));

    expect($column->getDescriptionBelow())->toBe($reason)
        ->and($page->instance()->getTable()->getColumn('next_issue_on')->record($column->getRecord())->getState() !== null)->toBe($showsDate);
})->with([
    'active' => [[], false, RecurringInvoiceState::Active, true, null],
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], false, RecurringInvoiceState::Paused, false, null],
    'needs attention' => [[], true, RecurringInvoiceState::Blocked, true, 'The contact of this recurring invoice was deleted.'],
    'paused with a deleted contact' => [['paused_at' => '2027-01-09 10:00:00'], true, RecurringInvoiceState::Paused, false, 'The contact of this recurring invoice was deleted.'],
    'finished by the maximum' => [['max_invoices' => 2, 'invoices_created' => 2], false, RecurringInvoiceState::Finished, false, null],
    'finished by the end date' => [['next_issue_on' => '2027-04-05', 'ends_on' => '2027-03-31', 'paused_at' => '2027-01-09 10:00:00'], false, RecurringInvoiceState::Finished, false, null],
    'on the end date' => [['ends_on' => '2027-02-05'], false, RecurringInvoiceState::Active, true, null],
]);

test('pause and resume are offered by state', function (array $attributes, bool $contactDeleted, bool $pause, bool $resume) {
    $template = ($this->template)($attributes);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    $page = ($this->list)();

    $pause ? $page->assertActionVisible(($this->tableAction)('pause', $template)) : $page->assertActionHidden(($this->tableAction)('pause', $template));
    $resume ? $page->assertActionVisible(($this->tableAction)('resume', $template)) : $page->assertActionHidden(($this->tableAction)('resume', $template));
    $page->assertActionVisible(($this->tableAction)('delete', $template));
})->with([
    'active' => [[], false, true, false],
    'needs attention' => [[], true, true, false],
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], false, false, true],
    'finished' => [['max_invoices' => 1, 'invoices_created' => 1], false, false, false],
]);

test('pause and resume from the list say what happens next', function () {
    $template = ($this->template)();
    $page = ($this->list)();

    $pause = $page->mountAction(($this->tableAction)('pause', $template))->instance()->getMountedAction();

    expect($pause->getModalHeading())->toBe('Pause this recurring invoice?')
        ->and($pause->getModalDescription())->toBe('No draft is created while it is paused. The paused months are skipped when you resume.');

    $page->callMountedAction();

    expect(($this->row)($template)->paused_at)->not->toBeNull()
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Recurring invoice paused');

    $this->travelTo(CarbonImmutable::parse('2027-03-10 09:00', 'UTC'));
    $page = ($this->list)();
    $resume = $page->mountAction(($this->tableAction)('resume', $template))->instance()->getMountedAction();

    expect($resume->getModalHeading())->toBe('Resume this recurring invoice?')
        ->and($resume->getModalDescription())->toBe('The months it was paused are skipped. It continues with the next matching day.');

    $page->callMountedAction();
    $notification = sentFilamentNotifications()->sole();

    expect(($this->row)($template)->paused_at)->toBeNull()
        ->and($notification->getTitle())->toBe('Recurring invoice resumed')
        ->and($notification->getBody())->toBe('Next draft: Apr 5, 2027.');
});

test('resuming after the end date says no invoice is left', function () {
    $template = ($this->template)(['next_issue_on' => '2027-03-05', 'ends_on' => '2027-03-31', 'paused_at' => '2027-01-09 10:00:00']);
    $this->travelTo(CarbonImmutable::parse('2027-04-10 09:00', 'UTC'));

    ($this->list)()->callAction(($this->tableAction)('resume', $template));

    expect(sentFilamentNotifications()->sole()->getBody())->toBe('No invoice is left to create.')
        ->and(app(RecurringInvoices::class)->stateOf($template->fresh()))->toBe(RecurringInvoiceState::Finished);
});

test('resuming a blocked template says why it is blocked', function () {
    $template = ($this->template)(['paused_at' => '2027-01-09 10:00:00']);
    $this->ada->delete();

    ($this->list)()->callAction(($this->tableAction)('resume', $template));

    expect(sentFilamentNotifications()->sole()->getBody())->toBe('The contact of this recurring invoice was deleted.');
});

test('deleting keeps the invoices and frees the source invoice', function () {
    $log = fakeSecurityLog();
    $source = ($this->invoice)();
    $template = app(RecurringInvoices::class)->createFromInvoice($source, $this->admin, 28, '2027-02-01', null, null);
    $this->travelTo(CarbonImmutable::parse('2027-02-28 09:10', 'UTC'));
    Artisan::call('invoices:generate-recurring');
    $draft = Invoice::query()->whereDate('issued_at', '2027-02-28')->sole();

    $page = ($this->list)();
    $delete = $page->mountAction(($this->tableAction)('delete', $template))->instance()->getMountedAction();

    expect($delete->getModalHeading())->toBe('Delete this recurring invoice?')
        ->and($delete->getModalDescription())->toBe('No more drafts are created. The invoices already created are kept.');

    $page->callMountedAction();

    expect(($this->row)($template))->toBeNull()
        ->and(Invoice::query()->count())->toBe(2)
        ->and(sentFilamentNotifications()->sole()->getTitle())->toBe('Recurring invoice deleted')
        ->and(collect(securityLogEntries($log))->where('event', 'recurring_invoice.deleted'))->toHaveCount(1);

    Livewire::test(ViewInvoice::class, ['record' => $draft->id])->assertSee('The recurring invoice was deleted.');
    Livewire::test(ListInvoices::class)->filterTable('recurring')->assertCanSeeTableRecords([$draft, $source->fresh()]);
    Livewire::test(ViewInvoice::class, ['record' => $source->id])->assertActionVisible('makeRecurring');
});

test('a template deleted while its action runs is reported', function (string $action) {
    $template = ($this->template)($action === 'resume' ? ['paused_at' => '2027-01-09 10:00:00'] : []);
    $log = fakeSecurityLog();

    app()->bind(RecurringInvoices::class, fn (): RecurringInvoices => new class(app(RecurringInvoiceGenerator::class)) extends RecurringInvoices
    {
        public function pause(RecurringInvoice $template): bool
        {
            DB::table('recurring_invoices')->where('id', $template->id)->delete();

            return parent::pause($template);
        }

        public function resume(RecurringInvoice $template): RecurringInvoice
        {
            DB::table('recurring_invoices')->where('id', $template->id)->delete();

            return parent::resume($template);
        }

        public function delete(RecurringInvoice $template): bool
        {
            DB::table('recurring_invoices')->where('id', $template->id)->delete();

            return parent::delete($template);
        }
    });

    ($this->list)()->callAction(($this->tableAction)($action, $template));

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Recurring invoice not changed')
        ->and($notification->getBody())->toBe('This recurring invoice was deleted. Reload the page.')
        ->and($notification->getStatus())->toBe('danger')
        ->and(securityLogEntries($log))->toBe([]);
})->with(['pause', 'resume', 'delete']);

test('a template moved to another contact while its delete runs is reported and kept', function () {
    $template = ($this->template)();
    $other = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $log = fakeSecurityLog();
    $moved = false;
    DB::listen(function (QueryExecuted $query) use (&$moved, $template, $other): void {
        if (! $moved && str_contains($query->sql, 'from "contacts"') && str_contains($query->sql, 'for share')) {
            $moved = true;
            DB::table('recurring_invoices')->where('id', $template->id)->update(['contact_id' => $other->id]);
        }
    });

    ($this->list)()->callAction(($this->tableAction)('delete', $template));

    $notification = sentFilamentNotifications()->sole();

    expect($moved)->toBeTrue()
        ->and($notification->getTitle())->toBe('Recurring invoice not changed')
        ->and($notification->getBody())->toBe('This recurring invoice was changed. Reload the page and try again.')
        ->and($notification->getStatus())->toBe('danger')
        ->and(($this->row)($template))->not->toBeNull()
        ->and(securityLogEntries($log))->toBe([]);
});

test('a row deleted before the window is confirmed does nothing', function (string $action) {
    $template = ($this->template)($action === 'resume' ? ['paused_at' => '2027-01-09 10:00:00'] : []);
    $page = ($this->list)()->mountAction(($this->tableAction)($action, $template));
    DB::table('recurring_invoices')->where('id', $template->id)->delete();

    $page->callMountedAction()->assertOk();

    expect(sentFilamentNotifications())->toBeEmpty();
})->with(['pause', 'resume', 'delete']);

test('the invoice list offers the recurring invoices', function () {
    $page = Livewire::test(ListInvoices::class)->assertActionVisible('recurringInvoices');
    $action = $page->instance()->getAction('recurringInvoices');

    expect($action->getUrl())->toBe(RecurringInvoiceResource::getUrl('index'))
        ->and($action->getLabel())->toBe('Recurring invoices')
        ->and($action->getColor())->toBe('gray');
});

test('the invoice list shows which invoices are recurring and which drafts were late', function () {
    $template = ($this->template)();
    $normal = ($this->invoice)();
    $recurring = ($this->linked)(($this->invoice)(), $template, period: '2027-01-01');
    $lateDraft = ($this->linked)(($this->invoice)(), $template, late: true, period: '2027-02-01');
    $lateSent = ($this->linked)(($this->invoice)(), $template, late: true, period: '2027-03-01');
    $lateSent->update(['status' => InvoiceStatus::Sent]);
    $orphan = ($this->linked)(($this->invoice)(), null);

    $page = Livewire::test(ListInvoices::class)
        ->assertTableColumnStateSet('recurring', null, $normal)
        ->assertTableColumnStateSet('recurring', 'Recurring', $recurring)
        ->assertTableColumnStateSet('recurring', 'Created late', $lateDraft)
        ->assertTableColumnStateSet('recurring', 'Recurring', $lateSent)
        ->assertTableColumnStateSet('recurring', 'Recurring', $orphan);

    $column = $page->instance()->getTable()->getColumn('recurring');

    expect([$column->getColor('Created late'), $column->getColor('Recurring'), $column->getPlaceholder(), $column->isToggleable()])
        ->toBe(['warning', 'gray', '—', true]);

    $page->filterTable('recurring')
        ->assertCanSeeTableRecords([$recurring, $lateDraft, $lateSent, $orphan])
        ->assertCanNotSeeTableRecords([$normal]);
});

test('a normal invoice has no Recurring section', function () {
    $page = Livewire::test(ViewInvoice::class, ['record' => ($this->invoice)()->id]);

    expect(($this->sections)($page))->toHaveKey('Invoice Summary')->not->toHaveKey('Recurring')
        ->and(($this->entries)($page))->toBe([]);
});

test('the Recurring section follows the invoice summary and links to the list', function () {
    $template = ($this->template)();
    $invoice = ($this->linked)(($this->invoice)(), $template);

    $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id]);

    $sections = ($this->sections)($page);
    $entries = ($this->entries)($page);
    $headings = array_keys($sections);
    $links = collect($sections['Recurring']->getHeaderActions())->filter(fn ($action): bool => $action->isVisible())->values();

    expect($headings)->toContain('Invoice Summary', 'Recurring')
        ->and(array_search('Recurring', $headings, true))->toBe(array_search('Invoice Summary', $headings, true) + 1)
        ->and(array_keys($entries))->toBe(['recurring_state', 'recurring_next_draft'])
        ->and($entries['recurring_state']->getState())->toBe(RecurringInvoiceState::Active)
        ->and($entries['recurring_state']->isBadge())->toBeTrue()
        ->and($entries['recurring_next_draft']->getState()->toDateString())->toBe('2027-02-05')
        ->and($links)->toHaveCount(1)
        ->and($links[0]->getLabel())->toBe('Recurring invoices')
        ->and($links[0]->getUrl())->toBe(RecurringInvoiceResource::getUrl('index'));
});

test('the page shows the next date and the reason by state', function (array $attributes, bool $contactDeleted, array $shown) {
    $template = ($this->template)($attributes);
    $invoice = ($this->linked)(($this->invoice)(), $template);

    if ($contactDeleted) {
        $this->ada->delete();
    }

    $entries = ($this->entries)(Livewire::test(ViewInvoice::class, ['record' => $invoice->id]));

    expect(array_keys($entries))->toBe($shown);

    if (isset($entries['recurring_reason'])) {
        expect($entries['recurring_reason']->getState())->toBe('The contact of this recurring invoice was deleted.');
    }
})->with([
    'paused' => [['paused_at' => '2027-01-09 10:00:00'], false, ['recurring_state']],
    'finished' => [['max_invoices' => 1, 'invoices_created' => 1], false, ['recurring_state']],
    'needs attention' => [[], true, ['recurring_state', 'recurring_next_draft', 'recurring_reason']],
]);

test('the page of a deleted template says so, without the link', function () {
    $invoice = ($this->linked)(($this->invoice)(), null);

    $page = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertSee('The recurring invoice was deleted.');
    $links = collect(($this->sections)($page)['Recurring']->getHeaderActions())->filter(fn ($action): bool => $action->isVisible());

    expect(array_keys(($this->entries)($page)))->toBe(['recurring_state'])
        ->and(($this->entries)($page)['recurring_state']->isBadge())->toBeFalse()
        ->and($links)->toBeEmpty();
});

test('a late invoice says to check the dates while it is a draft', function (InvoiceStatus $status, string $text) {
    $invoice = ($this->linked)(($this->invoice)(), ($this->template)(), late: true);
    $invoice->update(['status' => $status]);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertSee($text);
})->with([
    [InvoiceStatus::Draft, 'This draft was created after its issue date. Check the dates before you send it.'],
    [InvoiceStatus::Sent, 'This invoice was created after its issue date.'],
]);

test('rendering the list runs the same number of queries for 2 and for 10 templates', function () {
    $make = function (): void {
        $contact = Contact::factory()->create(['organization_id' => $this->acme->id]);
        $company = Company::factory()->create(['organization_id' => $this->acme->id]);
        $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $contact->id]);
        ($this->template)(['contact_id' => $contact->id, 'company_id' => $company->id, 'deal_id' => $deal->id]);
    };

    $make();
    $make();
    ($this->list)();
    $two = queryCountOf(fn () => ($this->list)()->assertCountTableRecords(2));

    foreach (range(1, 8) as $index) {
        $make();
    }

    $ten = queryCountOf(fn () => ($this->list)()->assertCountTableRecords(10));

    expect($ten)->toBe($two);
});
