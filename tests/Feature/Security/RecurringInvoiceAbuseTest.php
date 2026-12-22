<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Exceptions\RecurringInvoiceRefused;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\RecurringInvoices\Pages\ListRecurringInvoices;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Models\User;
use App\Services\Invoices\RecurringInvoices;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/*
 * FEAT-260: who can reach the recurring invoices, and what a hostile browser can't do with them.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);

    $this->join = function (OrganizationRole $role): User {
        $user = User::factory()->onboardingCompleted()->create();
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->owner = ($this->join)(OrganizationRole::Owner);
    ($this->as)($this->owner);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);
    $this->invoice = recurringSourceInvoice($this->acme, ['contact_id' => $this->ada->id, 'deal_id' => $this->deal->id]);

    $this->page = fn () => Livewire::test(ViewInvoice::class, ['record' => $this->invoice->id]);
    $this->list = fn () => Livewire::test(ListRecurringInvoices::class);
    $this->row = fn (RecurringInvoice $template): ?object => DB::table('recurring_invoices')->where('id', $template->id)->first();

    $this->forged = fn ($page, string $action, array $context = []) => $page
        ->call('mountAction', $action, [], $context)
        ->assertActionNotMounted()
        ->call('callMountedAction');

    $this->assertNoTemplate = function (): void {
        $row = DB::table('invoices')->where('id', $this->invoice->id)->first();

        expect(RecurringInvoice::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(RecurringInvoiceLine::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and($row->recurring_invoice_id)->toBeNull();
    };
});

test('each role reaches only what it may', function (OrganizationRole $role, bool $canEdit, bool $canDelete) {
    $active = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $paused = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'paused_at' => '2027-01-09 10:00:00']);
    ($this->as)($role === OrganizationRole::Owner ? $this->owner : ($this->join)($role));

    $list = ($this->list)()->assertOk()->assertCanSeeTableRecords([$active, $paused]);
    $view = ($this->page)();

    $canEdit ? $view->assertActionVisible('makeRecurring') : $view->assertActionHidden('makeRecurring');
    $pause = TestAction::make('pause')->table($active);
    $resume = TestAction::make('resume')->table($paused);
    $delete = TestAction::make(DeleteAction::class)->table($active);
    $canEdit ? $list->assertActionVisible($pause)->assertActionVisible($resume) : $list->assertActionHidden($pause)->assertActionHidden($resume);
    $canDelete ? $list->assertActionVisible($delete) : $list->assertActionHidden($delete);

    $before = [(array) ($this->row)($active), (array) ($this->row)($paused)];
    $context = fn (RecurringInvoice $template): array => ['table' => true, 'recordKey' => (string) $template->id];

    if (! $canEdit) {
        ($this->forged)(($this->list)(), 'pause', $context($active));
        ($this->forged)(($this->list)(), 'resume', $context($paused));
        ($this->forged)(($this->page)(), 'makeRecurring');
    }

    if (! $canDelete) {
        ($this->forged)(($this->list)(), 'delete', $context($active));
    }

    expect([(array) ($this->row)($active), (array) ($this->row)($paused)])->toBe($before)
        ->and(RecurringInvoice::query()->count())->toBe(2)
        ->and(DB::table('invoices')->where('id', $this->invoice->id)->value('recurring_invoice_id'))->toBeNull();
})->with([
    'viewer' => [OrganizationRole::Viewer, false, false],
    'member' => [OrganizationRole::Member, true, false],
    'admin' => [OrganizationRole::Admin, true, true],
    'owner' => [OrganizationRole::Owner, true, true],
]);

test('a member demoted to viewer while the window is open creates nothing', function () {
    $mia = ($this->join)(OrganizationRole::Member);
    ($this->as)($mia);
    $page = ($this->page)()->mountAction('makeRecurring')->assertActionMounted('makeRecurring');

    $this->acme->members()->updateExistingPivot($mia->id, ['role' => OrganizationRole::Viewer->value]);
    ($this->as)($mia->fresh());

    $page->callMountedAction();

    ($this->assertNoTemplate)();
});

test('a role lost while a list window is open changes nothing', function (string $action, OrganizationRole $to) {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'paused_at' => $action === 'resume' ? '2027-01-09 10:00:00' : null]);
    $admin = ($this->join)(OrganizationRole::Admin);
    ($this->as)($admin);
    $before = (array) ($this->row)($template);
    $page = ($this->list)()->mountAction(TestAction::make($action === 'delete' ? DeleteAction::class : $action)->table($template));

    $this->acme->members()->updateExistingPivot($admin->id, ['role' => $to->value]);
    ($this->as)($admin->fresh());

    $page->callMountedAction();

    expect((array) ($this->row)($template))->toBe($before);
})->with([
    ['pause', OrganizationRole::Viewer],
    ['resume', OrganizationRole::Viewer],
    ['delete', OrganizationRole::Member],
]);

test('the deal of another organization is refused and never shown', function () {
    $globex = Organization::factory()->create();
    $secret = Deal::factory()->create(['organization_id' => $globex->id, 'title' => 'Globex Secret Deal']);
    DB::table('invoices')->where('id', $this->invoice->id)->update(['deal_id' => $secret->id]);

    $page = ($this->page)()->callAction('makeRecurring');

    $notification = sentFilamentNotifications()->sole();

    expect($notification->getTitle())->toBe('Invoice not made recurring')
        ->and($notification->getBody())->toBe('The deal of this invoice can\'t be used. Pick another deal on the invoice, then try again.')
        ->and($page->html())->not->toContain('Globex Secret Deal');

    ($this->assertNoTemplate)();
});

test('a contact or company of another organization on the invoice is refused', function (string $column, string $message) {
    $globex = Organization::factory()->create();
    $theirs = $column === 'contact_id'
        ? Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Globex Secret'])
        : Company::factory()->create(['organization_id' => $globex->id, 'name' => 'Globex Secret']);
    DB::table('invoices')->where('id', $this->invoice->id)->update([$column => $theirs->id]);

    expect(fn () => app(RecurringInvoices::class)->createFromInvoice($this->invoice->fresh(), $this->owner, 31, '2027-02-01', null, null))
        ->toThrow(RecurringInvoiceRefused::class, $message);

    ($this->assertNoTemplate)();
})->with([
    ['contact_id', 'The contact of this recurring invoice was deleted.'],
    ['company_id', 'The company of this recurring invoice was deleted.'],
]);

test('extra keys in the form are ignored', function () {
    $globex = Organization::factory()->create();
    $gus = User::factory()->create();
    $mia = ($this->join)(OrganizationRole::Member);
    ($this->as)($mia);
    $otherContact = Contact::factory()->create(['organization_id' => $this->acme->id]);

    ($this->page)()->mountAction('makeRecurring')
        ->set('mountedActions.0.data', [
            'day_of_month' => 31,
            'starts_on' => '2027-02-01',
            'ends_on' => null,
            'max_invoices' => null,
            'contact_id' => $otherContact->id,
            'company_id' => 999999,
            'deal_id' => 999999,
            'organization_id' => $globex->id,
            'created_by' => $gus->id,
            'next_issue_on' => '2030-01-01',
            'invoices_created' => 7,
            'paused_at' => '2027-01-01 00:00:00',
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $template = RecurringInvoice::query()->withoutGlobalScopes()->sole();

    expect([$template->organization_id, $template->contact_id, $template->company_id, $template->deal_id, $template->created_by])
        ->toBe([$this->acme->id, $this->ada->id, null, $this->deal->id, $mia->id])
        ->and([$template->next_issue_on->toDateString(), $template->invoices_created, $template->paused_at])
        ->toBe(['2027-02-28', 0, null]);
});

test('the same invoice can not be made recurring twice', function () {
    $first = Invoice::query()->findOrFail($this->invoice->id);
    $second = Invoice::query()->findOrFail($this->invoice->id);
    $make = fn (Invoice $invoice) => app(RecurringInvoices::class)->createFromInvoice($invoice, $this->owner, 31, '2027-02-01', null, null);

    $make($first);

    expect(fn () => $make($second))->toThrow(RecurringInvoiceRefused::class, 'This invoice is already recurring.')
        ->and(RecurringInvoice::query()->count())->toBe(1);
});

test('the templates of another organization can not be seen or changed', function () {
    $globex = Organization::factory()->create();
    $secret = Contact::factory()->create(['organization_id' => $globex->id, 'name' => 'Globex Secret']);
    $theirs = recurringTemplate($globex, ['contact_id' => $secret->id]);
    $theirsPaused = recurringTemplate($globex, ['contact_id' => $secret->id, 'paused_at' => '2027-01-09 10:00:00']);
    $before = [(array) ($this->row)($theirs), (array) ($this->row)($theirsPaused)];

    $list = ($this->list)()->assertCanNotSeeTableRecords([$theirs, $theirsPaused])->assertDontSee('Globex Secret');

    foreach ([['pause', $theirs], ['resume', $theirsPaused], ['delete', $theirs]] as [$action, $template]) {
        ($this->forged)(($this->list)(), $action, ['table' => true, 'recordKey' => (string) $template->id]);
    }

    expect([(array) ($this->row)($theirs), (array) ($this->row)($theirsPaused)])->toBe($before);

    $this->get(RecurringInvoiceResource::getUrl('index', tenant: $globex))->assertNotFound();
});

test('a forged record key is refused with a 419', function (string $action) {
    $template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id]);
    $log = fakeSecurityLog();

    ($this->list)()
        ->call('mountAction', $action, [], ['table' => true, 'recordKey' => 'abc'])
        ->assertStatus(419);

    expect((array) ($this->row)($template))->not->toBeEmpty()
        ->and(($this->row)($template)->paused_at)->toBeNull()
        ->and(collect(securityLogEntries($log))->pluck('context.guard')->all())->toBe(['table_record_key']);
})->with(['pause', 'delete']);

test('garbage in the form is a validation error, never a crash', function (string $field, mixed $value) {
    ($this->page)()->mountAction('makeRecurring')
        ->set('mountedActions.0.data.'.$field, $value)
        ->callMountedAction()
        ->assertOk()
        ->assertHasActionErrors([$field]);

    ($this->assertNoTemplate)();
})->with([
    'start as an array' => ['starts_on', ['x']],
    'start as text' => ['starts_on', 'abc'],
    'start as a number' => ['starts_on', 99999999999999999],
    'start as a day that does not exist' => ['starts_on', '2027-02-30'],
    'end as an array' => ['ends_on', ['x']],
    'day as an array' => ['day_of_month', ['x']],
    'maximum as an array' => ['max_invoices', ['x']],
    'day as text' => ['day_of_month', 'abc'],
    'maximum as text' => ['max_invoices', '1e3'],
]);

test('a path below a form field is refused', function () {
    ($this->page)()->mountAction('makeRecurring')
        ->set('mountedActions.0.data.starts_on.x', 'y')
        ->assertStatus(419);

    ($this->assertNoTemplate)();
});

test('a whole form replaced by a text creates nothing', function () {
    ($this->page)()->mountAction('makeRecurring')
        ->set('mountedActions.0.data', 'abc')
        ->callMountedAction();

    ($this->assertNoTemplate)();
});

test('an invoice dated at the edge of the calendar does not crash the window', function () {
    DB::table('invoices')->where('id', $this->invoice->id)->update(['issued_at' => '9999-12-15']);

    ($this->page)()->mountAction('makeRecurring')->assertOk()->callMountedAction()->assertOk();

    ($this->assertNoTemplate)();
});

test('markup in names stays text on the list and the invoice page', function (string $payload) {
    $this->ada->update(['name' => $payload]);
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => $payload]);
    $this->deal->update(['title' => $payload]);
    $template = app(RecurringInvoices::class)->createFromInvoice($this->invoice->fresh(), $this->owner, 31, '2027-02-01', null, null);
    $template->forceFill(['company_id' => $company->id])->save();

    SecurityPayloads::assertHtmlIsInert(($this->list)()->assertCanSeeTableRecords([$template])->html(), $payload);
    SecurityPayloads::assertHtmlIsInert(($this->page)()->html(), $payload);
})->with(SecurityPayloads::xss());

test('nothing is mailed or queued', function () {
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $service = app(RecurringInvoices::class);

    $template = $service->createFromInvoice($this->invoice, $this->owner, 31, '2027-02-01', null, null);
    $service->pause($template);
    $service->resume($template);
    $service->delete($template);

    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});
