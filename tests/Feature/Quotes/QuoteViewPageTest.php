<?php

use App\Enums\Currency;
use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Quotes\Pages\CreateQuote;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteConversion;
use App\Services\Quotes\QuoteLines;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/*
 * FEAT-230: the read-only View page of a quote.
 */

beforeEach(function () {
    Repeater::fake();

    $this->olga = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'olga@example.com', 'name' => 'Olga']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->contact = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin']);

    $this->makeQuote = function (array $attributes = [], ?array $lines = null): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->acme->id,
            'contact_id' => $this->contact->id,
            'quote_number' => 'Q-2026-001',
            'status' => QuoteStatus::Draft,
            'amount' => '0.00',
            'issued_at' => '2026-12-09',
            'valid_until' => '2027-01-08',
            'created_by' => $this->olga->id,
            'tax_exempt_note' => null,
            'notes' => null,
            ...$attributes,
        ]);

        if ($lines !== null) {
            app(QuoteLines::class)->replace($quote, $lines);
        }

        return $quote->refresh();
    };

    $this->quote = ($this->makeQuote)([], [
        ['description' => 'Discovery workshop', 'quantity' => '1.5', 'unit_price' => '33.33'],
        ['description' => 'Hosting', 'quantity' => '3', 'unit_price' => '1200'],
        ['description' => 'Rounding check', 'quantity' => '0.33', 'unit_price' => '0.15'],
    ]);
});

function quoteViewText(string $html): string
{
    $html = preg_replace('#<(style|script)\b.*?</\1>#s', '', $html);

    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
}

function quoteViewPageText(Quote $quote): string
{
    return quoteViewText(Livewire::test(ViewQuote::class, ['record' => $quote->getRouteKey()])->assertSuccessful()->html());
}

test('the page shows the lines in position order then the stored totals', function () {
    $text = quoteViewPageText($this->quote);

    expect($text)->toMatch('/Lines Description Quantity Unit price Tax rate Total/')
        ->toMatch('/Description Discovery workshop Quantity 1\.5 Unit price \$33\.33 Tax rate 0% Line total \$50\.00 Description Hosting Quantity 3 Unit price \$1,200\.00 Tax rate 0% Line total \$3,600\.00 Description Rounding check Quantity 0\.33 Unit price \$0\.15 Tax rate 0% Line total \$0\.05 Subtotal \$3,650\.05 Tax \$0\.00 Total \$3,650\.05/')
        ->and(strpos($text, 'Quote Summary'))->toBeLessThan(strpos($text, 'Lines Description'));
});

test('a taxed EUR quote shows the rates and euros', function () {
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-002', 'currency' => Currency::Eur], [
        invoiceLineState('Audit', '1', '100.00', '20'),
        invoiceLineState('Books', '2', '25.00', '5.5'),
        invoiceLineState('Exempt fee', '1', '10.00', '0'),
    ]);

    $text = quoteViewPageText($quote);

    expect($text)->toContain('Description Audit Quantity 1 Unit price €100.00 Tax rate 20% Line total €100.00')
        ->toContain('Subtotal €160.00 Tax €22.75 Total €182.75');
});

test('a quote without lines says so', function () {
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-003']);

    expect(quoteViewPageText($quote))->toContain('No lines yet.');
});

test('the summary shows the quote data', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->contact->id, 'title' => 'Website redesign']);
    $this->quote->update(['deal_id' => $deal->id, 'notes' => 'Valid for the 2027 budget', 'tax_exempt_note' => 'VAT exempt, art. 262']);

    $text = quoteViewPageText($this->quote);

    foreach (['Quote # Q-2026-001', 'Draft', 'Bill to', 'Contact Zoé Martin', 'Website redesign', 'Currency', 'Issued', 'Valid until', 'Created by Olga', 'Valid for the 2027 budget', 'VAT exempt note VAT exempt, art. 262'] as $expected) {
        expect($text)->toContain($expected);
    }

    expect($text)->not->toContain('Converted');
});

test('a quote without a deal or a company shows the placeholders', function () {
    $text = quoteViewPageText($this->quote);

    expect($text)->toContain('Deal No deal linked')
        ->not->toContain('VAT exempt note');
});

test('a deleted contact and company are labelled', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SARL']);
    $ana = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ana Ruiz']);
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-004', 'company_id' => $company->id, 'contact_id' => $ana->id]);

    $company->delete();
    $ana->delete();

    expect(quoteViewPageText($quote))->toContain('Globex SARL (deleted)')->toContain('Ana Ruiz (deleted)');
});

test('a converted quote shows when, and the link instead of the actions', function () {
    $this->travelTo('2026-12-09 14:30:00');
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-005'], [invoiceLineState('Work', '1', '10.00')]);
    $quote->forceFill(['status' => QuoteStatus::Accepted])->save();
    $result = app(QuoteConversion::class)->convert($quote, false);

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    expect(quoteViewText($page->html()))->toContain('Converted Dec 9, 2026 2:30 PM');

    $page->assertActionVisible('viewConvertedInvoice')
        ->assertActionHasUrl('viewConvertedInvoice', InvoiceResource::getUrl('view', ['record' => $result['invoice']]))
        ->assertActionHidden('convertToInvoice')
        ->assertActionHidden('markAsDeclined')
        ->assertActionHidden('backToDraft');
});

test('every role opens the view page and only some see the actions', function (OrganizationRole $role, bool $status, bool $edit) {
    $this->quote->forceFill(['status' => QuoteStatus::Sent])->save();
    $user = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($user, ['role' => $role->value]);
    $this->actingAs($user);
    Filament::setTenant($this->acme);

    $this->get(QuoteResource::getUrl('view', ['record' => $this->quote], tenant: $this->acme))->assertOk();

    $page = Livewire::test(ViewQuote::class, ['record' => $this->quote->id]);

    $status ? $page->assertActionVisible('markAsAccepted') : $page->assertActionHidden('markAsAccepted');
    $edit ? $page->assertActionVisible(EditAction::class) : $page->assertActionHidden(EditAction::class);
})->with([
    'owner' => [OrganizationRole::Owner, true, true],
    'admin' => [OrganizationRole::Admin, true, true],
    'member' => [OrganizationRole::Member, false, true],
    'viewer' => [OrganizationRole::Viewer, false, false],
]);

test('the view page has no delete action', function () {
    Livewire::test(ViewQuote::class, ['record' => $this->quote->id])->assertActionDoesNotExist(DeleteAction::class);
});

test('the list rows lead to the view page for an owner and for a viewer', function () {
    $viewer = User::factory()->onboardingCompleted()->create();
    $this->acme->members()->attach($viewer, ['role' => OrganizationRole::Viewer->value]);

    foreach ([$this->olga, $viewer] as $user) {
        $this->actingAs($user);
        Filament::setTenant($this->acme);

        $table = Livewire::test(ListQuotes::class)->assertCanSeeTableRecords([$this->quote])->instance()->getTable();

        expect($table->getRecordUrl($this->quote))->toBe(QuoteResource::getUrl('view', ['record' => $this->quote]));
    }
});

test('the list has a View row action', function () {
    Livewire::test(ListQuotes::class)->assertTableActionExists(ViewAction::class);
});

test('creating a quote redirects to its view page', function () {
    Livewire::test(CreateQuote::class)
        ->fillForm([
            'contact_id' => $this->contact->id,
            'currency' => Currency::Usd->value,
            'issued_at' => '2026-12-09',
            'valid_until' => '2027-01-08',
            'lines' => [invoiceLineState('Work', '1', '10.00')],
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertRedirect(QuoteResource::getUrl('view', ['record' => Quote::query()->where('quote_number', '!=', 'Q-2026-001')->sole()]));
});

test('the edit page keeps only View and Delete', function () {
    $this->quote->forceFill(['status' => QuoteStatus::Sent])->save();

    $page = Livewire::test(EditQuote::class, ['record' => $this->quote->id])
        ->assertActionVisible(ViewAction::class)
        ->assertActionVisible(DeleteAction::class);

    foreach (['markAsSent', 'markAsAccepted', 'markAsDeclined', 'markAsExpired', 'backToDraft', 'convertToInvoice', 'viewConvertedInvoice'] as $name) {
        $page->assertActionDoesNotExist($name);
    }
});

test('a status action on the view page redirects to the view page', function () {
    Livewire::test(ViewQuote::class, ['record' => $this->quote->id])
        ->callAction('markAsSent')
        ->assertRedirect(QuoteResource::getUrl('view', ['record' => $this->quote]));

    $notification = sentFilamentNotifications();

    expect($this->quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($notification->last()->getTitle())->toBe('Quote marked as sent');
});

test('the confirm modals no longer talk about unsaved changes', function (QuoteStatus $status, string $name, string $description) {
    $this->quote->forceFill(['status' => $status])->save();

    $page = Livewire::test(ViewQuote::class, ['record' => $this->quote->id])->mountAction($name);

    expect($page->instance()->getMountedAction()->getModalDescription())->toBe($description);
})->with([
    'sent' => [QuoteStatus::Draft, 'markAsSent', "The lines, currency, company and VAT exempt note can't change once the quote is sent."],
    'accepted' => [QuoteStatus::Sent, 'markAsAccepted', 'Use this when the client accepted the quote.'],
    'declined' => [QuoteStatus::Sent, 'markAsDeclined', 'Use this when the client declined the quote.'],
    'expired' => [QuoteStatus::Sent, 'markAsExpired', 'Use this when the quote is no longer valid.'],
    'draft' => [QuoteStatus::Sent, 'backToDraft', 'The quote can be edited again. Mark it as sent when it is ready.'],
    'convert' => [QuoteStatus::Accepted, 'convertToInvoice', 'A Draft invoice is created with the lines, currency, VAT and bill-to of this quote. A quote can be converted only once.'],
]);

test('a user of another organization opening the view URL gets a 404', function () {
    $gus = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->actingAs($gus);
    Filament::setTenant($gus->personalOrganization());

    $response = $this->get(QuoteResource::getUrl('view', ['record' => $this->quote], tenant: $gus->personalOrganization()));

    $response->assertNotFound();

    expect($response->getContent())->not->toContain('Q-2026-001');
});

test('a malformed record id on the view page answers 404', function (string $key) {
    $this->get(QuoteResource::getUrl('view', ['record' => $key], tenant: $this->acme))->assertNotFound();
})->with(['abc', '-1', '9999999999999999999', '99999999999999999999']);

test('user text is escaped', function () {
    $evil = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => '<script>alert(1)</script>']);
    $quote = ($this->makeQuote)(['quote_number' => 'Q-2026-006', 'contact_id' => $evil->id, 'notes' => '<img src=x onerror=alert(1)>'], [
        invoiceLineState('<b>Bold</b>', '1', '10.00'),
    ]);

    $html = Livewire::test(ViewQuote::class, ['record' => $quote->id])->assertSuccessful()->html();

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->toContain('&lt;b&gt;Bold&lt;/b&gt;')
        ->not->toContain('<script>alert(1)')
        ->not->toContain('<img src=x')
        ->not->toContain('<b>Bold</b>');
});

test('a deal that is not won stays unchanged by only opening the page', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->contact->id]);
    $this->quote->update(['deal_id' => $deal->id]);

    quoteViewPageText($this->quote);

    expect($deal->fresh()->status)->toBe(DealStatus::Open)
        ->and($this->quote->fresh()->status)->toBe(QuoteStatus::Draft);
});
