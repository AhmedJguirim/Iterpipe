<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ContactAttribute;
use App\Enums\DealStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationRole;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\CatalogItems\Pages\ManageCatalogItems;
use App\Filament\Resources\Companies\Pages\CreateCompany;
use App\Filament\Resources\Companies\Pages\EditCompany;
use App\Filament\Resources\Companies\Pages\ListCompanies;
use App\Filament\Resources\Companies\RelationManagers\DealsRelationManager;
use App\Filament\Resources\Companies\Widgets\CompanyActivityFeed;
use App\Filament\Resources\CompanyTypes\Pages\ManageCompanyTypes;
use App\Filament\Resources\Contacts\Pages\CreateContact;
use App\Filament\Resources\Contacts\Pages\EditContact;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Contacts\Widgets\ContactActivityFeed;
use App\Filament\Resources\Contacts\Widgets\ContactDetailsWidget;
use App\Filament\Resources\CustomFields\Pages\ListCustomFields;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\ListDeals;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\Deals\Widgets\DealActivityFeed;
use App\Filament\Resources\Deals\Widgets\DealDetailsWidget;
use App\Filament\Resources\Deals\Widgets\DealStageHistoryWidget;
use App\Filament\Resources\EmailTemplates\Pages\ManageEmailTemplates;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\LostReasons\Pages\ManageLostReasons;
use App\Filament\Resources\PipelineStages\Pages\ManagePipelineStages;
use App\Filament\Resources\Segments\Pages\ListSegments;
use App\Filament\Resources\Segments\Pages\SegmentRuleEngine;
use App\Filament\Resources\Segments\Pages\ViewSegment;
use App\Filament\Resources\Tags\Pages\ListTags;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Http\Controllers\LegalPageController;
use App\Models\Activity;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\EmailTemplate;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\LostReason;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use App\Services\Invoices\InvoiceLines;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Livewire\GlobalSearch;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\SecurityPayloads;

dataset('xssListPages', [
    'ListContacts' => [ListContacts::class],
    'ListCompanies' => [ListCompanies::class],
    'ListDeals' => [ListDeals::class],
    'ListTasks' => [ListTasks::class],
    'ListSegments' => [ListSegments::class],
    'ListTags' => [ListTags::class],
    'ListCustomFields' => [ListCustomFields::class],
    'ManageCompanyTypes' => [ManageCompanyTypes::class],
    'ManageLostReasons' => [ManageLostReasons::class],
    'ManageCatalogItems' => [ManageCatalogItems::class],
    'ManageEmailTemplates' => [ManageEmailTemplates::class],
]);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00:00', 'UTC'));

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Test Owner']);
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->contactNamed = fn (string $name): Contact => Contact::factory()->create(['organization_id' => $this->org->id, 'name' => $name]);
    $this->companyNamed = fn (string $name, array $attributes = []): Company => Company::factory()->create(['organization_id' => $this->org->id, 'name' => $name, ...$attributes]);
    $this->dealFor = fn (string $title, Contact $contact, ?Company $company = null): Deal => Deal::factory()->create([
        'organization_id' => $this->org->id,
        'contact_id' => $contact->id,
        'company_id' => $company?->id,
        'created_by' => $this->owner->id,
        'title' => $title,
    ]);
});

describe('list pages', function () {
    test('a name typed as markup is shown as text', function (string $page, string $payload) {
        $type = CompanyType::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        CatalogItem::factory()->create(['organization_id' => $this->org->id, 'name' => $payload, 'description' => $payload]);
        EmailTemplate::factory()->create(['organization_id' => $this->org->id, 'name' => $payload, 'subject' => $payload]);
        $company = ($this->companyNamed)($payload, ['company_type_id' => $type->id]);
        $contact = ($this->contactNamed)($payload);
        $tag = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        $contact->tags()->attach($tag->id);
        $contact->companies()->attach($company->id);
        ($this->dealFor)($payload, $contact, $company);
        Task::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $contact->id, 'created_by' => $this->owner->id, 'title' => $payload]);
        Segment::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => $payload, 'type' => 'text', 'unique' => false, 'order' => 1]);

        $html = Livewire::test($page)->assertSuccessful()->html();

        $visible = $page === ListCustomFields::class ? mb_substr($payload, 0, 50) : $payload;
        $visible = $page === ManageEmailTemplates::class ? mb_substr($payload, 0, 60) : $visible;

        SecurityPayloads::assertHtmlIsInert($html, $visible);
    })->with('xssListPages')->with(SecurityPayloads::xss());
});

describe('record pages', function () {
    test('a contact named as markup is shown as text in the possible-duplicate hint', function (string $payload) {
        Contact::factory()->create(['organization_id' => $this->org->id, 'name' => $payload, 'email' => null, 'phone' => '0612345678']);

        $page = Livewire::test(CreateContact::class)->fillForm(['name' => 'Other', 'phone' => '0612345678']);

        expect($page->instance()->getSchema('form')->getFlatFields()['phone']->getHint())->toBe('Same phone as: '.$payload);

        SecurityPayloads::assertHtmlIsInert($page->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('a company named as markup is shown as text in the same-name hint', function (string $payload) {
        ($this->companyNamed)($payload, ['website' => null]);

        $page = Livewire::test(CreateCompany::class)->fillForm(['name' => $payload]);

        expect($page->instance()->getSchema('form')->getFlatFields()['name']->getHint())->toBe('Same name as: '.$payload);

        SecurityPayloads::assertHtmlIsInert($page->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('a contact page shows custom field names, values and option labels as text', function (string $payload) {
        $text = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => $payload, 'type' => 'text', 'unique' => false, 'order' => 1]);
        $tier = CustomField::factory()->create([
            'organization_id' => $this->org->id,
            'name' => 'Tier',
            'type' => 'select',
            'unique' => false,
            'order' => 2,
            'options' => [['label' => $payload, 'value' => 'gold']],
        ]);
        $contact = ($this->contactNamed)($payload);
        $contact->update(['custom_field_values' => [$text->key => $payload, $tier->key => 'gold']]);
        $company = ($this->companyNamed)($payload);
        $contact->companies()->attach($company->id);
        $contact->tags()->attach(Tag::factory()->create(['organization_id' => $this->org->id, 'name' => $payload])->id);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(ViewContact::class, ['record' => $contact->id])->assertSuccessful()->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(ContactDetailsWidget::class, ['record' => $contact])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(EditContact::class, ['record' => $contact->id])->assertSuccessful()->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('a stored script URL in a custom field is never a link', function () {
        $url = 'javascript://x/%0aalert(1)';
        $contactField = CustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Link', 'type' => 'url', 'unique' => false, 'order' => 1]);
        $companyField = CompanyCustomField::factory()->create(['organization_id' => $this->org->id, 'name' => 'Link', 'type' => 'url', 'unique' => false, 'order' => 1]);
        $contact = ($this->contactNamed)('Ann');
        $contact->update(['custom_field_values' => [$contactField->key => $url]]);
        $company = ($this->companyNamed)('Acme', ['custom_field_values' => [$companyField->key => $url]]);
        $contact->companies()->attach($company->id);

        $pages = [
            'ViewContact' => Livewire::test(ViewContact::class, ['record' => $contact->id])->assertSuccessful()->html(),
            'ContactDetailsWidget' => Livewire::test(ContactDetailsWidget::class, ['record' => $contact])->html(),
            'EditContact' => Livewire::test(EditContact::class, ['record' => $contact->id])->assertSuccessful()->html(),
            'ListContacts' => Livewire::test(ListContacts::class)->assertSuccessful()->html(),
            'EditCompany' => Livewire::test(EditCompany::class, ['record' => $company->id])->assertSuccessful()->html(),
            'ListCompanies' => Livewire::test(ListCompanies::class)->assertSuccessful()->html(),
        ];

        foreach ($pages as $page => $html) {
            $this->assertDoesNotMatchRegularExpression('/(href|src|action|formaction)\s*=\s*["\']?\s*javascript:/i', $html, $page);
        }

        foreach (['ContactDetailsWidget', 'EditContact', 'EditCompany'] as $page) {
            expect($pages[$page])->toContain('alert(1)');
        }
    });

    test('a deal page shows its title, contact and company as text', function (string $payload) {
        $contact = ($this->contactNamed)($payload);
        $company = ($this->companyNamed)($payload);
        $deal = ($this->dealFor)($payload, $contact, $company);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(ViewDeal::class, ['record' => $deal->id])->assertSuccessful()->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(DealDetailsWidget::class, ['record' => $deal])->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('an invoice line description typed as markup is shown as text on the invoice page', function (string $payload) {
        $invoice = Invoice::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => ($this->contactNamed)('Ann')->id,
            'status' => InvoiceStatus::Draft,
            'amount' => '0.00',
            'amount_paid' => 0,
        ]);
        app(InvoiceLines::class)->replace($invoice, [['description' => $payload, 'quantity' => '1', 'unit_price' => '10']]);

        $html = Livewire::test(ViewInvoice::class, ['record' => $invoice->id])->assertSuccessful()->html();

        expect(InvoiceLine::query()->where('description', $payload)->count())->toBe(1);
        SecurityPayloads::assertHtmlIsInert($html, $payload);
    })->with(SecurityPayloads::xss());

    test('a lost reason and note typed as markup are shown as text on the deal page and in the move to lost form', function (string $payload) {
        $reason = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        $lost = ($this->dealFor)('Lost Retainer', ($this->contactNamed)('Ann'));
        $lost->update(['status' => DealStatus::Lost, 'lost_at' => now(), 'lost_reason_id' => $reason->id, 'lost_reason_note' => $payload]);
        $open = ($this->dealFor)('Open Retainer', ($this->contactNamed)('Bob'));

        Livewire::test(ViewDeal::class, ['record' => $lost->id])->assertSuccessful();
        SecurityPayloads::assertHtmlIsInert(Livewire::test(DealDetailsWidget::class, ['record' => $lost])->html(), $payload);
        Livewire::test(ViewDeal::class, ['record' => $open->id])
            ->mountAction('moveToLost')
            ->assertSchemaComponentExists('lost_reason_id', 'mountedActionSchema0', function (Select $field) use ($payload): bool {
                $html = $field->toHtml();

                expect($field->getOptions())->toContain($payload)
                    ->and(str_contains($payload, '<') ? $html : '')->not->toContain($payload);

                return true;
            });
    })->with(SecurityPayloads::xss());

    test('a lost reason and note typed as markup are shown as text in the board drawer and in the prompt after a drag into Lost', function (string $payload) {
        $reason = LostReason::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        $lost = ($this->dealFor)('Lost Retainer', ($this->contactNamed)('Ann'));
        $lost->update(['status' => DealStatus::Lost, 'lost_at' => now(), 'lost_reason_id' => $reason->id, 'lost_reason_note' => $payload]);
        $open = ($this->dealFor)('Open Retainer', ($this->contactNamed)('Bob'));

        $drawer = Livewire::test(DealPipeline::class)->call('mountAction', 'openDeal', [], ['recordKey' => (string) $lost->id]);
        SecurityPayloads::assertHtmlIsInert($drawer->getMountedActionModalHtml(), $payload);

        Livewire::test(DealPipeline::class)
            ->call('moveCard', (string) $open->id, (string) pipelineStageNamed($this->org->id, 'Lost')->id)
            ->assertSet('mountedActions.0.name', 'lostReason')
            ->assertSchemaComponentExists('lost_reason_id', 'mountedActionSchema0', function (Select $field) use ($payload): bool {
                $html = $field->toHtml();

                expect($field->getOptions())->toContain($payload)
                    ->and(str_contains($payload, '<') ? $html : '')->not->toContain($payload);

                return true;
            });
    })->with(SecurityPayloads::xss());

    test('a pipeline stage named as markup is shown as text in the deal list, tab, page and overview', function (string $payload) {
        $company = ($this->companyNamed)('Acme Ltd');
        $deal = ($this->dealFor)('Retainer', ($this->contactNamed)('Ann'), $company);
        $stage = pipelineStageNamed($this->org->id, 'Lead');
        $deal->update(['pipeline_stage_id' => $stage->id]);
        $stage->update(['name' => $payload]);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(ListDeals::class)->assertSuccessful()->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(DealsRelationManager::class, ['ownerRecord' => $company, 'pageClass' => EditCompany::class])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(DealDetailsWidget::class, ['record' => $deal])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(DealStageHistoryWidget::class, ['record' => $deal])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(ManagePipelineStages::class)->assertSuccessful()->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('a user named as markup is shown as text in the stage history of a deal', function (string $payload) {
        $mover = User::factory()->create(['name' => $payload]);
        $this->org->members()->attach($mover, ['role' => OrganizationRole::Member->value]);
        $deal = ($this->dealFor)('Retainer', ($this->contactNamed)('Ann'));
        $this->actingAs($mover);
        $origin = $deal->pipelineStage;
        DealStageMover::move($deal, pipelineStageNamed($this->org->id, 'Discovery'));
        $origin->update(['name' => $payload]);

        $html = Livewire::test(DealStageHistoryWidget::class, ['record' => $deal])->assertSee('Discovery')->html();

        SecurityPayloads::assertHtmlIsInert($html, $payload);
    })->with(SecurityPayloads::xss());

    test('a pipeline stage named as markup is shown as text in the delete modal, its heading and its target select', function (string $payload) {
        $company = ($this->companyNamed)('Acme Ltd');
        ($this->dealFor)('Retainer', ($this->contactNamed)('Ann'), $company)->update(['pipeline_stage_id' => pipelineStageNamed($this->org->id, 'Discovery')->id]);
        pipelineStageNamed($this->org->id, 'Lead')->update(['name' => $payload]);
        $delete = fn (string $name) => TestAction::make(DeleteAction::class)->table(pipelineStageNamed($this->org->id, $name));

        SecurityPayloads::assertHtmlIsInert(Livewire::test(ManagePipelineStages::class)->mountAction($delete('Discovery'))->assertSuccessful()->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(ManagePipelineStages::class)->mountAction($delete($payload))->assertSuccessful()->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('a segment page and its rule engine show names and values as text', function (string $payload) {
        $tag = Tag::factory()->create(['organization_id' => $this->org->id, 'name' => $payload]);
        $company = ($this->companyNamed)($payload);
        $wonStage = DefaultPipeline::stageOfType($this->org->id, DealStatus::Won);
        $wonStage->update(['name' => $payload]);
        $rule = new SegmentRuleData('rule-1', $payload, [
            new SegmentConditionData('condition-1', SegmentConditionType::Attribute, ContactAttribute::Name->value, SegmentOperator::Is, ['value' => $payload]),
            new SegmentConditionData('condition-2', SegmentConditionType::Tags, null, SegmentOperator::HasAnyOf, ['values' => [$tag->id]]),
            new SegmentConditionData('condition-3', SegmentConditionType::Company, null, SegmentOperator::BelongsToAnyOf, ['values' => [$company->id]]),
            new SegmentConditionData('condition-4', SegmentConditionType::Deal, null, SegmentOperator::HasDeal, ['deal_stages' => [$wonStage->id]]),
        ]);
        $segment = Segment::factory()->published()->withRules([$rule])->create(['organization_id' => $this->org->id, 'name' => $payload]);
        $segment->update(['draft_rules' => $segment->rules]);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(ViewSegment::class, ['record' => $segment->getRouteKey()])->assertSuccessful()->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(SegmentRuleEngine::class, ['record' => $segment->getRouteKey()])->assertSuccessful()->html(), $payload);
    })->with(SecurityPayloads::xss());
});

describe('activity feeds', function () {
    test('a subject, notes and author typed as markup are shown as text', function (string $payload) {
        $author = User::factory()->create(['name' => $payload]);
        $contact = ($this->contactNamed)('Ann Lee');
        $deal = ($this->dealFor)('Renewal', $contact);
        Activity::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $contact->id,
            'deal_id' => $deal->id,
            'user_id' => $author->id,
            'subject' => $payload,
            'notes' => $payload,
            'occurred_at' => now()->subHour(),
        ]);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(ContactActivityFeed::class, ['record' => $contact])->html(), $payload);
        SecurityPayloads::assertHtmlIsInert(Livewire::test(DealActivityFeed::class, ['record' => $deal])->html(), $payload);
    })->with(SecurityPayloads::xss());

    test('the company feed shows names and texts typed as markup as text', function (string $payload) {
        $author = User::factory()->create(['name' => $payload]);
        $company = ($this->companyNamed)('Initech');
        $contact = ($this->contactNamed)($payload);
        $company->contacts()->attach($contact);
        $deal = ($this->dealFor)($payload, $contact, $company);
        Activity::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $contact->id,
            'deal_id' => $deal->id,
            'user_id' => $author->id,
            'subject' => $payload,
            'notes' => $payload,
            'occurred_at' => now()->subHour(),
        ]);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(CompanyActivityFeed::class, ['record' => $company])->html(), $payload);
    })->with(SecurityPayloads::xss());
});

describe('global search', function () {
    test('results named like a script are shown as text', function () {
        $payload = '<script>alert(1)</script>';
        $contact = ($this->contactNamed)($payload);
        $company = ($this->companyNamed)($payload);
        ($this->dealFor)($payload, $contact, $company);
        Task::factory()->create(['organization_id' => $this->org->id, 'contact_id' => $contact->id, 'created_by' => $this->owner->id, 'title' => $payload]);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(GlobalSearch::class)->set('search', 'alert')->html(), $payload);
    });

    test('a result named like a styled link is shown as text', function () {
        $payload = '<a href="https://evil.example" style="position:fixed;inset:0">x</a>';
        ($this->contactNamed)($payload);

        SecurityPayloads::assertHtmlIsInert(Livewire::test(GlobalSearch::class)->set('search', 'evil')->html(), $payload);
    });
});

describe('the rule engine', function () {
    test('a forged rule id can not leave the JavaScript string', function () {
        $forged = "x');alert(5);('";
        $segment = Segment::factory()->for($this->org)->withRules([new SegmentRuleData($forged, 'VIP', [])])->create(['name' => 'Forged rules']);

        $page = Livewire::test(SegmentRuleEngine::class, ['record' => $segment->getRouteKey()]);

        expect($page->html())
            ->toContain("selectRule('x\\u0027);alert(5);(\\u0027')")
            ->not->toContain("selectRule('x&#039;);alert(5)")
            ->not->toContain("selectRule('x');alert(5)");

        $page->call('selectRule', $forged)->assertSet('selectedRuleId', $forged);
    });
});

describe('the invitation page', function () {
    test('the organization and inviter names are shown as text', function (string $payload) {
        $bob = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['email' => 'bob@example.com']);
        $invite = OrganizationInvite::factory()->withToken($token = Str::random(64))->create([
            'organization_id' => Organization::factory()->create(['name' => $payload])->id,
            'invited_by' => User::factory()->create(['name' => $payload])->id,
            'email' => 'bob@example.com',
        ]);

        $html = $this->actingAs($bob)->get(route('invite.accept', $token))->assertOk()->getContent();

        SecurityPayloads::assertHtmlIsInert($html, $payload);
    })->with(SecurityPayloads::xss());
});

describe('legal pages', function () {
    test('the markdown renderer drops raw html and unsafe links', function (string $markdown) {
        $html = LegalPageController::toHtml($markdown)->toHtml();

        expect($html)->not->toContain('<script')
            ->and($html)->not->toContain('onerror')
            ->and($html)->not->toContain('<img')
            ->and($html)->not->toContain('javascript:');
    })->with([
        'script tag' => ['<script>alert(1)</script>'],
        'image handler' => ['<img src=x onerror=alert(2)>'],
        'javascript link' => ['[x](javascript:alert(3))'],
        'data link' => ['[x](data:text/html;base64,PHNjcmlwdD4=)'],
    ]);

    test('the markdown renderer keeps placeholders and relative links', function () {
        expect(LegalPageController::toHtml('Text [OWNER: legal name] and [Terms](/terms)')->toHtml())
            ->toBe("<p>Text [OWNER: legal name] and <a href=\"/terms\">Terms</a></p>\n");
    });
});
