<?php

use App\Enums\Currency;
use App\Enums\OrganizationRole;
use App\Filament\Resources\RecurringInvoices\Pages\EditRecurringInvoice;
use App\Filament\Resources\RecurringInvoices\RecurringInvoiceResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

/*
 * FEAT-261: who can reach the view and edit pages of a recurring invoice, and what a hostile browser can't do with them.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 09:00', 'UTC'));

    $this->acme = Organization::factory()->create(['timezone' => 'Africa/Tunis', 'currency' => Currency::Usd]);
    $this->globex = Organization::factory()->create(['name' => 'Globex']);

    $this->member = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($this->member, ['role' => OrganizationRole::Member->value]);
    $this->actingAs($this->member);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada Lovelace']);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Website care plan']);
    $this->template = recurringTemplate($this->acme, ['contact_id' => $this->ada->id, 'deal_id' => $this->deal->id, 'starts_on' => '2027-02-01']);

    $this->snapshot = fn (): array => [
        (array) DB::table('recurring_invoices')->where('id', $this->template->id)->first(),
        DB::table('recurring_invoice_lines')->where('recurring_invoice_id', $this->template->id)->orderBy('position')->get()
            ->map(fn (object $line): array => Arr::only((array) $line, ['position', 'description', 'quantity', 'unit_price', 'tax_rate']))
            ->all(),
    ];

    $this->edit = fn (): Testable => Livewire::test(EditRecurringInvoice::class, ['record' => $this->template->id]);
});

test('a template of another organization is not found', function (string $page) {
    $theirs = recurringTemplate($this->globex, ['contact_id' => Contact::factory()->create(['organization_id' => $this->globex->id])->id]);

    $this->get(RecurringInvoiceResource::getUrl($page, ['record' => $theirs->id]))->assertNotFound();
})->with(['view', 'edit']);

test('a key that is not a number is not found', function (string $page, string $key) {
    $url = str_replace('987654321', $key, RecurringInvoiceResource::getUrl($page, ['record' => 987654321]));

    $this->get($url)->assertNotFound();
})->with(['view', 'edit'])->with(['abc', '9999999999999999999', '-1']);

test('a forged id of another organization is refused and its name is never shown', function (string $field) {
    $contact = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Secret Person']);
    $company = Company::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Globex Secret Company']);
    $contact->companies()->attach($company);
    $deal = Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $contact->id, 'title' => 'Globex Secret Deal']);
    $before = ($this->snapshot)();

    $page = ($this->edit)()
        ->set("data.{$field}", ['deal_id' => $deal->id, 'contact_id' => $contact->id, 'company_id' => $company->id][$field])
        ->call('save')
        ->assertHasFormErrors([$field])
        ->assertDontSee('Globex Secret');

    expect(($this->snapshot)())->toBe($before)
        ->and(json_encode($page->get('data')))->not->toContain('Globex Secret');
})->with(['deal_id', 'contact_id', 'company_id']);

test('extra keys in the form are ignored', function () {
    DB::table('recurring_invoices')->where('id', $this->template->id)->update(['invoices_created' => 2, 'paused_at' => '2027-01-09 10:00:00', 'created_by' => $this->member->id]);
    $columns = ['organization_id', 'created_by', 'currency', 'starts_on', 'next_issue_on', 'invoices_created', 'paused_at'];
    $before = Arr::only(($this->snapshot)()[0], $columns);

    ($this->edit)()
        ->set('data.organization_id', $this->globex->id)
        ->set('data.created_by', 999999)
        ->set('data.currency', 'EUR')
        ->set('data.starts_on', '2020-01-01')
        ->set('data.next_issue_on', '2020-01-01')
        ->set('data.invoices_created', 0)
        ->set('data.paused_at', null)
        ->set('data.notes', 'Saved')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Arr::only(($this->snapshot)()[0], $columns))->toBe($before)
        ->and(($this->snapshot)()[0]['notes'])->toBe('Saved');
});

test('a template that already points to a deal of another organization shows nothing of it', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->ada->id, 'title' => 'Globex Secret Deal']);
    DB::table('recurring_invoices')->where('id', $this->template->id)->update(['deal_id' => $deal->id]);

    $this->get(RecurringInvoiceResource::getUrl('view', ['record' => $this->template]))->assertOk()->assertDontSee('Globex Secret')->assertSee('No deal linked');
    $this->get(RecurringInvoiceResource::getUrl('edit', ['record' => $this->template]))->assertOk()->assertDontSee('Globex Secret');

    ($this->edit)()->assertSchemaStateSet(['deal_id' => null])->assertDontSee('Globex Secret');
});

test('a role lost while the edit page is open saves nothing', function (string $loss) {
    $before = ($this->snapshot)();
    $page = ($this->edit)()->set('data.notes', 'Changed');

    $loss === 'demoted'
        ? $this->acme->members()->updateExistingPivot($this->member->id, ['role' => OrganizationRole::Viewer->value])
        : $this->acme->members()->detach($this->member->id);
    $this->member->forgetRoles();

    $page->call('save')->assertForbidden();

    expect(($this->snapshot)())->toBe($before);
})->with(['demoted', 'removed']);

test('garbage in the form is refused, never a crash', function (string $field, mixed $value) {
    $before = ($this->snapshot)();

    $page = ($this->edit)()->set("data.{$field}", $value);
    $page->call('save');

    $page->errors()->isEmpty() ? $page->assertStatus(419) : $page->assertOk();

    expect(($this->snapshot)())->toBe($before);
})->with(['day_of_month', 'max_invoices', 'ends_on', 'deal_id', 'lines'])->with([
    'an array' => [['x']],
    'text' => ['abc'],
    'an exponent' => ['1e1'],
    'a 300-character text' => [str_repeat('9', 300)],
]);

test('garbage inside a line is refused', function (string $key, mixed $value) {
    $before = ($this->snapshot)();
    $page = ($this->edit)();
    $line = array_key_first($page->get('data.lines'));

    $page->set("data.lines.{$line}.{$key}", $value)->call('save')->assertOk()->assertHasFormErrors();

    expect(($this->snapshot)())->toBe($before);
})->with([
    'a 300-character description' => ['description', str_repeat('a', 300)],
    'a quantity of text' => ['quantity', 'abc'],
    'a quantity too large' => ['quantity', '100000000'],
    'a price as an exponent' => ['unit_price', '1e10'],
    'a tax rate above 100' => ['tax_rate', '101'],
]);

test('markup stays text on the view and edit pages', function (string $payload) {
    $this->ada->update(['name' => $payload]);
    DB::table('recurring_invoices')->where('id', $this->template->id)->update(['notes' => $payload, 'tax_exempt_note' => $payload]);
    DB::table('recurring_invoice_lines')->where('recurring_invoice_id', $this->template->id)->update(['description' => $payload]);

    $view = $this->get(RecurringInvoiceResource::getUrl('view', ['record' => $this->template]))->assertOk()->getContent();
    $edit = $this->get(RecurringInvoiceResource::getUrl('edit', ['record' => $this->template]))->assertOk()->getContent();

    SecurityPayloads::assertHtmlIsInert($view, $payload);
    expect(substr_count(html_entity_decode(strip_tags($view), ENT_QUOTES | ENT_HTML5), $payload))->toBeGreaterThanOrEqual(4)
        ->and($edit)->not->toContain('<script>alert(1)')
        ->and($edit)->not->toContain('<img src=x onerror=alert(2)')
        ->and($edit)->not->toContain('<svg onload=alert(3)')
        ->and($edit)->not->toContain('<a href="https://evil.example"');
})->with(SecurityPayloads::xss());

test('a template deleted while its edit page is open is not found, and nothing comes back', function () {
    $page = ($this->edit)()->set('data.notes', 'Changed');
    DB::table('recurring_invoices')->where('id', $this->template->id)->delete();

    $page->call('save')->assertNotFound();

    expect(DB::table('recurring_invoices')->count())->toBe(0)
        ->and(DB::table('recurring_invoice_lines')->count())->toBe(0);
});
