<?php

use App\Data\Segments\SegmentConditionData;
use App\Data\Segments\SegmentRuleData;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\ContactStatus;
use App\Enums\DealStatus;
use App\Enums\EmailDirection;
use App\Enums\InvoiceStatus;
use App\Enums\LeadSource;
use App\Enums\MeetingResult;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\QuoteStatus;
use App\Enums\SegmentConditionType;
use App\Enums\SegmentOperator;
use App\Filament\Resources\Contacts\ContactResource;
use App\Filament\Resources\Contacts\Pages\ListContacts;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Jobs\ResyncContactSegments;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Contacts\ContactMerger;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuotePdf;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * FEAT-217: erase a contact's personal data from its page.
 */
function erasureBillToHtml(Invoice $invoice): string
{
    $organization = $invoice->organization()->first();

    return view('pdf.invoice', [
        'invoice' => $invoice->load(['contact', 'company', 'deal.pipelineStage', 'organization']),
        'organization' => $organization,
        'logoDataUri' => null,
    ])->render();
}

beforeEach(function () {
    $this->olga = User::factory()->onboardingCompleted()->create(['name' => 'Olga Owner']);
    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->userWith = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name]);
        $this->acme->members()->attach($user->id, ['role' => $role->value]);

        return $user;
    };
    $this->ann = ($this->userWith)(OrganizationRole::Admin, 'Ann Admin');
    $this->bob = ($this->userWith)(OrganizationRole::Member, 'Bob Member');
    $this->vera = ($this->userWith)(OrganizationRole::Viewer, 'Vera Viewer');

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->ada = Contact::factory()->create([
        'organization_id' => $this->acme->id,
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'phone' => '+33 6 12 34 56 78',
        'status' => ContactStatus::Lead,
        'lead_source' => LeadSource::Website,
        'custom_field_values' => ['nickname' => 'Countess'],
    ]);
    $this->tag = Tag::factory()->for($this->acme)->create(['name' => 'VIP']);
    $this->company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Analytical Engines']);
    $this->ada->tags()->attach($this->tag);
    $this->ada->companies()->attach($this->company);
    $this->deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Engine for Ada Lovelace', 'value' => 5000.00]);
    $this->activity = Activity::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'Call with Ada Lovelace', 'notes' => 'Ada prefers mornings']);
    $this->task = Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'title' => 'Send Ada the proposal', 'notes' => 'ada@example.test']);
    $this->sent = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'amount' => 1200, 'status' => InvoiceStatus::Sent]);
    $this->draft = Invoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'amount' => 300, 'status' => InvoiceStatus::Draft]);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoe Other', 'email' => 'zoe@example.test']);
    $this->adaMail = OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'ada@example.test']);
    $this->zoeMail = OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'kind' => OutboundEmailKind::Contact, 'recipient_email' => 'zoe@example.test']);
    $this->adaCc = OutboundEmailCc::factory()->create(['organization_id' => $this->acme->id, 'outbound_email_id' => $this->zoeMail->id, 'contact_id' => $this->ada->id, 'recipient_email' => 'ada@example.test']);

    $this->segment = Segment::factory()->for($this->acme)->published()->withRules([
        new SegmentRuleData('rule-1', 'VIP', [
            SegmentConditionData::make(SegmentConditionType::Tags, null, SegmentOperator::HasAnyOf, ['values' => [$this->tag->id]]),
        ]),
    ])->create();
    $this->segment->contacts()->attach($this->ada);

    $this->globex = Organization::factory()->create(['name' => 'Globex']);
    $this->globexAda = Contact::factory()->create(['organization_id' => $this->globex->id, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $this->globexActivity = Activity::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->globexAda->id, 'subject' => 'Call with Ada Lovelace']);

    $this->makeQuote = fn (Contact $contact, string $number, QuoteStatus $status = QuoteStatus::Draft): Quote => Quote::factory()->create([
        'organization_id' => $contact->organization_id,
        'contact_id' => $contact->id,
        'quote_number' => $number,
        'status' => $status,
        'notes' => 'Thanks Ada',
    ]);

    $this->erase = function (User $user, Contact $contact, string $name = 'Ada Lovelace') {
        $this->actingAs($user);

        return Livewire::test(ViewContact::class, ['record' => $contact->id])->callAction('erase', ['confirmation' => $name]);
    };
});

it('erases the contact for the owner and an admin', function (string $who) {
    $log = fakeSecurityLog();

    ($this->erase)($this->{$who}, $this->ada, ' ada lovelace ')->assertHasNoActionErrors()->assertRedirect(ContactResource::getUrl('view', ['record' => $this->ada->id]));

    $ada = Contact::withTrashed()->forOrganization($this->acme->id)->findOrFail($this->ada->id);

    expect($ada->name)->toBe("Erased contact #{$this->ada->id}")
        ->and($ada->email)->toBeNull()
        ->and($ada->phone)->toBeNull()
        ->and($ada->status)->toBeNull()
        ->and($ada->lead_source)->toBeNull()
        ->and($ada->custom_field_values)->toBe([])
        ->and($ada->merge_snapshot)->toBeNull()
        ->and($ada->erased_by_id)->toBe($this->{$who}->id)
        ->and($ada->erased_at)->not->toBeNull()
        ->and($ada->trashed())->toBeTrue()
        ->and($ada->owner_id)->toBe($this->ada->owner_id)
        ->and($ada->tags()->count())->toBe(0)
        ->and($ada->companies()->count())->toBe(0)
        ->and($this->activity->fresh()->subject)->toBeNull()
        ->and($this->activity->fresh()->notes)->toBeNull()
        ->and($this->activity->fresh()->contact_id)->toBe($this->ada->id)
        ->and($this->task->fresh()->title)->toBe('Task of an erased contact')
        ->and($this->task->fresh()->notes)->toBeNull()
        ->and($this->deal->fresh()->title)->toBe('Engine for Ada Lovelace')
        ->and($this->deal->fresh()->value)->toBe('5000.00')
        ->and(OutboundEmail::withoutGlobalScopes()->whereKey($this->adaMail->id)->exists())->toBeFalse()
        ->and(OutboundEmailCc::withoutGlobalScopes()->whereKey($this->adaCc->id)->exists())->toBeFalse()
        ->and(OutboundEmail::withoutGlobalScopes()->whereKey($this->zoeMail->id)->exists())->toBeTrue()
        ->and($this->segment->contacts()->whereKey($this->ada->id)->exists())->toBeFalse()
        ->and($this->globexAda->fresh()->email)->toBe('ada@example.test')
        ->and($this->globexAda->fresh()->name)->toBe('Ada Lovelace')
        ->and($this->globexActivity->fresh()->subject)->toBe('Call with Ada Lovelace');

    $notification = sentFilamentNotifications();

    expect($notification->last()->getTitle())->toBe('Contact erased')
        ->and($notification->last()->getBody())->toBe("The personal data of contact #{$this->ada->id} was erased.");
})->with(['owner' => 'olga', 'admin' => 'ann']);

it('keeps the call result of an erased contact', function () {
    $call = Activity::factory()->withCallResult(CallResult::NoAnswer)->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'S', 'notes' => 'N']);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect($call->fresh()->subject)->toBeNull()
        ->and($call->fresh()->notes)->toBeNull()
        ->and($call->fresh()->call_result)->toBe(CallResult::NoAnswer);
});

it('keeps the meeting result and the email direction of an erased contact', function () {
    $meeting = Activity::factory()->withMeetingResult(MeetingResult::NoShow)->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'S', 'notes' => 'N']);
    $email = Activity::factory()->withEmailDirection(EmailDirection::Received)->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'subject' => 'S', 'notes' => 'N']);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect([$meeting->fresh()->subject, $meeting->fresh()->notes, $email->fresh()->subject, $email->fresh()->notes])->toBe([null, null, null, null])
        ->and($meeting->fresh()->meeting_result)->toBe(MeetingResult::NoShow)
        ->and($email->fresh()->email_direction)->toBe(EmailDirection::Received);
});

it('leaves none of the name, email, phone or custom value in any row of the contact', function () {
    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $ids = [$this->ada->id];
    $dump = json_encode([
        DB::table('contacts')->whereIn('id', $ids)->get(),
        DB::table('contact_activities')->whereIn('contact_id', $ids)->get(),
        DB::table('tasks')->whereIn('contact_id', $ids)->get(),
        DB::table('contact_tag')->whereIn('contact_id', $ids)->get(),
        DB::table('company_contact')->whereIn('contact_id', $ids)->get(),
        DB::table('outbound_emails')->whereIn('contact_id', $ids)->get(),
        DB::table('outbound_email_ccs')->whereIn('contact_id', $ids)->get(),
    ]);

    expect($dump)->not->toContain('Lovelace')->not->toContain('ada@example.test')->not->toContain('12 34 56 78')->not->toContain('Countess')
        ->and(DB::table('outbound_emails')->where('recipient_email', 'ada@example.test')->count())->toBe(0)
        ->and(DB::table('outbound_email_ccs')->where('recipient_email', 'ada@example.test')->count())->toBe(0);
});

it('keeps the original bill-to on the issued invoice and not on the draft', function () {
    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $sent = Invoice::withoutGlobalScopes()->find($this->sent->id);
    $draft = Invoice::withoutGlobalScopes()->find($this->draft->id);

    $html = erasureBillToHtml($sent);

    expect($sent->billing_contact_name)->toBe('Ada Lovelace')
        ->and($sent->billing_contact_email)->toBe('ada@example.test')
        ->and($sent->billing_contact_phone)->toBe('+33 6 12 34 56 78')
        ->and($sent->amount)->toBe('1200.00')
        ->and($html)->toContain('Ada Lovelace')->toContain('ada@example.test')
        ->and($sent->contactLabel())->toBe('Ada Lovelace (deleted)')
        ->and($draft->billing_contact_name)->toBeNull()
        ->and($draft->contactLabel())->toBe("Erased contact #{$this->ada->id} (deleted)")
        ->and(erasureBillToHtml($draft))->toContain("Erased contact #{$this->ada->id}")->not->toContain('ada@example.test');
});

it('never overwrites a copy already on the invoice', function () {
    Invoice::withoutGlobalScopes()->whereKey($this->sent->id)->update(['billing_contact_name' => 'Kept Name']);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect(Invoice::withoutGlobalScopes()->find($this->sent->id)->billing_contact_name)->toBe('Kept Name');
});

it('shows the live contact on an invoice with no copy', function () {
    $invoice = Invoice::withoutGlobalScopes()->find($this->sent->id);

    expect($invoice->billToContact())->toBe(['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'phone' => '+33 6 12 34 56 78'])
        ->and($invoice->contactLabel())->toBe('Ada Lovelace');

    $invoice->contact_id = null;

    expect($invoice->unsetRelation('contact')->billToContact())->toBeNull();
});

it('erases a merge survivor together with the contacts merged into it, down a chain', function () {
    $log = fakeSecurityLog();
    $adaL = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.', 'email' => 'ada.l@example.test', 'phone' => '+33 6 99 99 99 99']);
    $aLovelace = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'A. Lovelace', 'email' => 'a.lovelace@example.test']);
    $merger = app(ContactMerger::class);
    $merger->merge($adaL, $aLovelace, [], $this->olga);
    $merger->merge($this->ada, $adaL, [], $this->olga);

    expect(json_encode(Contact::withTrashed()->find($aLovelace->id)->merge_snapshot))->toContain('a.lovelace@example.test')
        ->and(json_encode(Contact::withTrashed()->find($adaL->id)->merge_snapshot))->toContain('+33 6 99 99 99 99');

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $rows = Contact::withTrashed()->forOrganization($this->acme->id)->whereKey([$this->ada->id, $adaL->id, $aLovelace->id])->get();

    expect($rows)->toHaveCount(3);

    foreach ($rows as $row) {
        expect($row->name)->toBe("Erased contact #{$row->id}")
            ->and($row->email)->toBeNull()
            ->and($row->phone)->toBeNull()
            ->and($row->merge_snapshot)->toBeNull()
            ->and($row->erased_at)->not->toBeNull()
            ->and($row->trashed())->toBeTrue();
    }

    expect(Contact::withTrashed()->find($adaL->id)->merged_into_id)->toBe($this->ada->id)
        ->and(Contact::withTrashed()->find($aLovelace->id)->merged_into_id)->toBe($adaL->id)
        ->and(json_encode(DB::table('contacts')->whereIn('id', $rows->modelKeys())->get()))->not->toContain('99 99 99')->not->toContain('a.lovelace');

    $entries = collect(securityLogEntries($log))->where('event', 'contact.erased');

    expect($entries)->toHaveCount(1)
        ->and($entries->first()['context']['merged_contacts_erased'])->toBe(2);
});

it('names what is kept in the modal and the contact name to type', function () {
    $this->actingAs($this->olga);
    $other = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada B.']);
    $merged = Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada M.']);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->assertActionMounted('erase')
        ->assertMountedActionModalSee([
            '1 issued invoice is kept for your accounting records and still shows the original name, email and phone.',
            '1 contact merged into this one is erased too.',
            "This replaces the name with \"Erased contact #{$this->ada->id}\"",
            "To confirm, type the contact's name: Ada Lovelace",
        ]);

    Livewire::test(ViewContact::class, ['record' => $other->id])
        ->mountAction('erase')
        ->assertMountedActionModalDontSee(['issued invoice', 'merged into this one']);
});

it('erases an archived contact and keeps it in the trash', function () {
    $this->ada->delete();

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $ada = Contact::withTrashed()->find($this->ada->id);

    expect($ada->name)->toBe("Erased contact #{$this->ada->id}")
        ->and($ada->trashed())->toBeTrue()
        ->and($ada->erased_at)->not->toBeNull();
});

it('makes the erased record read-only', function () {
    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $this->actingAs($this->olga);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->assertSee('This contact\'s personal data was erased. This record is read-only.')
        ->assertActionHidden(EditAction::class)
        ->assertActionHidden('quickTask')
        ->assertActionHidden('logActivity')
        ->assertActionHidden('sendEmail')
        ->assertActionHidden('erase');

    $this->get(ContactResource::getUrl('edit', ['record' => $this->ada->id]))->assertForbidden();

    $erased = Contact::withTrashed()->find($this->ada->id);

    expect($this->olga->can('restore', $erased))->toBeFalse()
        ->and($this->olga->can('update', $erased))->toBeFalse();

    Livewire::test(ListContacts::class)
        ->filterTable('trashed', true)
        ->selectTableRecords([$this->ada->id])
        ->callAction(TestAction::make(RestoreBulkAction::class)->table()->bulk());

    expect(Contact::withTrashed()->find($this->ada->id)->trashed())->toBeTrue();
});

it('logs who erased which contact id and nothing else', function () {
    $log = fakeSecurityLog();

    ($this->erase)($this->ann, $this->ada)->assertHasNoActionErrors();

    $entries = collect(securityLogEntries($log))->where('event', 'contact.erased');

    expect($entries)->toHaveCount(1)
        ->and($entries->first()['context']['contact_id'])->toBe($this->ada->id)
        ->and($entries->first()['context']['merged_contacts_erased'])->toBe(0)
        ->and($entries->first()['context']['invoices_kept'])->toBe(1)
        ->and($entries->first()['context']['user_id'])->toBe($this->ann->id)
        ->and(json_encode($entries->all()))->not->toContain('Lovelace')->not->toContain('ada@example.test');
});

it('queues one segment resync per erased contact', function () {
    $adaL = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.', 'email' => 'ada.l@example.test']);
    app(ContactMerger::class)->merge($this->ada, $adaL, [], $this->olga);

    Queue::fake();

    expect(app(ContactEraser::class)->erase($this->ada, $this->olga))->toBeTrue();

    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $this->ada->id);
    Queue::assertPushed(ResyncContactSegments::class, fn (ResyncContactSegments $job): bool => $job->contactId === $adaL->id);
});

it('clears the copy of the erased contact when the issued invoice is moved to another contact', function () {
    $bob = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Bob Builder', 'email' => 'bob@example.test']);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    Livewire::test(EditInvoice::class, ['record' => $this->sent->id])
        ->fillForm(['contact_id' => $bob->id])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice = Invoice::withoutGlobalScopes()->find($this->sent->id);
    $html = erasureBillToHtml($invoice);

    expect($invoice->contact_id)->toBe($bob->id)
        ->and($invoice->billing_contact_name)->toBeNull()
        ->and($invoice->billing_contact_email)->toBeNull()
        ->and($invoice->billing_contact_phone)->toBeNull()
        ->and($invoice->contactLabel())->toBe('Bob Builder')
        ->and($html)->toContain('Bob Builder')->toContain('bob@example.test')->not->toContain('Ada Lovelace')->not->toContain('ada@example.test');
});

it('keeps the copy when the issued invoice is saved without changing its contact', function () {
    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    Livewire::test(EditInvoice::class, ['record' => $this->sent->id])
        ->fillForm(['notes' => 'Thanks'])
        ->call('save')
        ->assertHasNoFormErrors();

    $invoice = Invoice::withoutGlobalScopes()->find($this->sent->id);

    expect($invoice->notes)->toBe('Thanks')
        ->and($invoice->billing_contact_name)->toBe('Ada Lovelace')
        ->and($invoice->billing_contact_email)->toBe('ada@example.test')
        ->and($invoice->billing_contact_phone)->toBe('+33 6 12 34 56 78');

    $invoice->amount_paid = 100;
    $invoice->status = InvoiceStatus::Partial;
    $invoice->save();

    expect(Invoice::withoutGlobalScopes()->find($this->sent->id)->billing_contact_name)->toBe('Ada Lovelace');
});

it('keeps the quotes of the contact and shows the erased name on their PDF', function () {
    $sentQuote = ($this->makeQuote)($this->ada, 'Q-2026-0001');
    $draftQuote = ($this->makeQuote)($this->ada, 'Q-2026-0002');
    app(QuoteLines::class)->replace($sentQuote, [invoiceLineState('Design', '2', '150.00')]);
    $sentQuote->forceFill(['status' => QuoteStatus::Sent])->save();
    $sentQuote->refresh();
    $globexQuote = ($this->makeQuote)($this->globexAda, 'Q-GLOBEX');
    $before = [
        'amount' => $sentQuote->amount,
        'lines' => $sentQuote->lines()->pluck('description')->all(),
    ];

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $sentQuote->refresh();
    $draftQuote->refresh();
    $html = view('pdf.quote', QuotePdf::viewData($sentQuote))->render();

    expect($sentQuote->contact_id)->toBe($this->ada->id)
        ->and($sentQuote->status)->toBe(QuoteStatus::Sent)
        ->and($sentQuote->amount)->toBe($before['amount'])
        ->and($sentQuote->lines()->pluck('description')->all())->toBe($before['lines'])
        ->and($sentQuote->notes)->toBe('Thanks Ada')
        ->and($draftQuote->contact_id)->toBe($this->ada->id)
        ->and($draftQuote->status)->toBe(QuoteStatus::Draft)
        ->and($draftQuote->notes)->toBe('Thanks Ada')
        ->and($html)->toContain("Erased contact #{$this->ada->id}")
        ->not->toContain('Ada Lovelace')->not->toContain('ada@example.test')->not->toContain('12 34 56 78')
        ->and(Quote::withoutGlobalScopes()->find($globexQuote->id)->contact_id)->toBe($this->globexAda->id)
        ->and(Contact::withoutGlobalScopes()->find($this->globexAda->id)->name)->toBe('Ada Lovelace');
});

it('keeps the recurring invoice templates of the contact pointing at the erased contact', function () {
    $template = RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id, 'notes' => 'Monthly retainer']);
    $globexTemplate = RecurringInvoice::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->globexAda->id]);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $template->refresh();

    expect($template->contact_id)->toBe($this->ada->id)
        ->and($template->contact->name)->toBe("Erased contact #{$this->ada->id}")
        ->and($template->notes)->toBe('Monthly retainer')
        ->and(Contact::withoutGlobalScopes()->find(RecurringInvoice::withoutGlobalScopes()->find($globexTemplate->id)->contact_id)->name)->toBe('Ada Lovelace');
});

it('says in the modal what happens to the recurring invoices', function (int $own, bool $merged, bool $foreign, string $sentence) {
    $template = fn (Contact $contact, int $organizationId): RecurringInvoice => RecurringInvoice::factory()->create(['organization_id' => $organizationId, 'contact_id' => $contact->id]);

    for ($i = 0; $i < $own; $i++) {
        $template($this->ada, $this->acme->id);
    }

    if ($merged) {
        $template(Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada M.']), $this->acme->id);
    }

    if ($foreign) {
        $template($this->globexAda, $this->globex->id);
        $template($this->ada, $this->globex->id);
    }

    $description = (string) Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->instance()
        ->getMountedAction()
        ->getModalDescription();

    if ($sentence === '') {
        expect($description)->not->toContain('recurring');

        return;
    }

    expect($description)->toContain($sentence)
        ->and(substr_count($description, 'recurring invoice'))->toBe(1);
})->with([
    'none' => [0, false, false, ''],
    'one' => [1, false, false, '1 recurring invoice is kept with its lines and notes, and creates no draft until you pick another contact.'],
    'one and one of a merged contact' => [1, true, false, '2 recurring invoices are kept with their lines and notes, and create no draft until you pick another contact.'],
    'one and others of Globex' => [1, false, true, '1 recurring invoice is kept with its lines and notes, and creates no draft until you pick another contact.'],
]);

it('names the recurring invoices after the quotes and before the merged contacts', function () {
    ($this->makeQuote)($this->ada, 'Q-2026-0001');
    RecurringInvoice::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->ada->id]);
    Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada M.']);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->assertMountedActionModalSeeHtml('instead of the name. 1 recurring invoice is kept with its lines and notes, and creates no draft until you pick another contact. 1 contact merged into this one is erased too.');
});

it('counts the quotes in the modal', function (int $count, string $text) {
    for ($i = 1; $i <= $count; $i++) {
        ($this->makeQuote)($this->ada, "Q-COUNT-{$i}");
    }
    ($this->makeQuote)($this->globexAda, 'Q-GLOBEX');

    $modal = Livewire::test(ViewContact::class, ['record' => $this->ada->id])->mountAction('erase');

    if ($count === 0) {
        $modal->assertMountedActionModalDontSee(['quote is kept', 'quotes are kept']);

        return;
    }

    $modal->assertMountedActionModalSee(str_replace('<id>', (string) $this->ada->id, $text));
})->with([
    'one' => [1, '1 quote is kept and shows "Erased contact #<id>" instead of the name.'],
    'two' => [2, '2 quotes are kept and show "Erased contact #<id>" instead of the name.'],
    'none' => [0, ''],
]);

it('counts and keeps the quote of a contact merged into the survivor', function () {
    ($this->makeQuote)($this->ada, 'Q-2026-0001', QuoteStatus::Sent);
    ($this->makeQuote)($this->ada, 'Q-2026-0002');
    $adaL = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.', 'email' => 'ada.l@example.test']);
    $adaLQuote = ($this->makeQuote)($adaL, 'Q-ADAL');
    app(ContactMerger::class)->merge($this->ada, $adaL, [], $this->olga);

    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->assertMountedActionModalSee('3 quotes are kept and show "Erased contact #'.$this->ada->id.'" instead of the name.');

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect($adaLQuote->fresh()->contact_id)->toBe($this->ada->id)
        ->and(Contact::withTrashed()->find($this->ada->id)->erased_at)->not->toBeNull();
});

it('reports the quotes of the organization of the contact only in the preview', function () {
    ($this->makeQuote)($this->globexAda, 'Q-GLOBEX');
    ($this->makeQuote)($this->ada, 'Q-2026-0001', QuoteStatus::Accepted);

    expect(app(ContactEraser::class)->preview($this->ada)['quotes'])->toBe(1);
});

it('counts a quote still pointing at a merged contact and ignores a forged quote of another organization', function () {
    $merged = Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada M.']);
    ($this->makeQuote)($merged, 'Q-MERGED');
    Quote::factory()->create(['organization_id' => $this->globex->id, 'contact_id' => $this->ada->id, 'quote_number' => 'Q-FORGED']);

    expect(app(ContactEraser::class)->preview($this->ada)['quotes'])->toBe(1);
});

/**
 * BUG-152: the activities without a contact on the deals of an erased contact.
 */
function erasureDealActivity(Deal $deal, ActivityType $type = ActivityType::Call, string $subject = 'Call text', string $notes = 'Call notes'): Activity
{
    return Activity::factory()->onlyOnDeal($deal)->type($type)->create(['subject' => $subject, 'notes' => $notes]);
}

it('blanks a call logged on the deal before it had a contact', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => null, 'company_id' => $this->company->id]);
    $call = Activity::factory()->onlyOnDeal($deal)->withCallResult(CallResult::NoAnswer)->create([
        'user_id' => $this->bob->id,
        'occurred_at' => '2026-03-04 10:00:00',
        'subject' => 'Jane call text',
        'notes' => 'Asked about her surgery',
    ]);
    $deal->update(['contact_id' => $this->ada->id]);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $call = $call->fresh();

    expect($call->subject)->toBeNull()
        ->and($call->notes)->toBeNull()
        ->and($call->deal_id)->toBe($deal->id)
        ->and($call->contact_id)->toBeNull()
        ->and($call->user_id)->toBe($this->bob->id)
        ->and($call->occurred_at->toDateTimeString())->toBe('2026-03-04 10:00:00')
        ->and($call->call_result)->toBe(CallResult::NoAnswer);
});

it('blanks a contactless email that has a deal and a company and keeps its links', function () {
    $email = erasureDealActivity($this->deal, ActivityType::Email, 'Invoice INV-1', 'Sent to ada@example.test with the invoice PDF attached.');
    $email->update(['company_id' => $this->company->id]);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect($email->fresh()->subject)->toBeNull()
        ->and($email->fresh()->notes)->toBeNull()
        ->and($email->fresh()->deal_id)->toBe($this->deal->id)
        ->and($email->fresh()->company_id)->toBe($this->company->id);
});

it('blanks a contactless activity logged while the contact was archived', function () {
    $this->ada->delete();
    $activity = erasureDealActivity($this->deal, subject: 'Ada called again');

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect($activity->fresh()->subject)->toBeNull()
        ->and($activity->fresh()->notes)->toBeNull();
});

it('blanks a contactless activity on a deal that still points at a merged contact, whatever the deal status', function (DealStatus $status) {
    $merged = Contact::factory()->mergedInto($this->ada)->create(['name' => 'Ada M.']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $merged->id, 'status' => $status]);
    $activity = erasureDealActivity($deal);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect($activity->fresh()->subject)->toBeNull()
        ->and($activity->fresh()->notes)->toBeNull();
})->with(['open' => DealStatus::Open, 'won' => DealStatus::Won, 'lost' => DealStatus::Lost]);

it('keeps the text of the rows that are not contactless rows on a deal of the erased contact', function () {
    $zoeDeal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);
    $emptyDeal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => null]);

    $rows = [
        'zoe on the deal of ada' => Activity::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'deal_id' => $this->deal->id, 'subject' => 'Zoe text', 'notes' => 'Zoe notes']),
        'on the deal of zoe' => erasureDealActivity($zoeDeal),
        'on a deal without a contact' => erasureDealActivity($emptyDeal),
        'only on the company' => Activity::factory()->onlyOnCompany($this->company)->create(['subject' => 'Company text', 'notes' => 'Company notes']),
    ];
    $before = array_map(fn (Activity $activity): array => [$activity->subject, $activity->notes], $rows);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect(array_map(fn (Activity $activity): array => [$activity->fresh()->subject, $activity->fresh()->notes], $rows))->toBe($before);
});

it('follows the current contact of the deal', function () {
    $activity = erasureDealActivity($this->deal);
    $this->deal->update(['contact_id' => $this->zoe->id]);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect($activity->fresh()->subject)->toBe('Call text')
        ->and($activity->fresh()->notes)->toBe('Call notes');

    ($this->erase)($this->olga, $this->zoe, 'Zoe Other')->assertHasNoActionErrors();

    expect($activity->fresh()->subject)->toBeNull()
        ->and($activity->fresh()->notes)->toBeNull();
});

it('blanks the tasks without a contact on its deals, deleted ones included', function () {
    $zoeDeal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);
    $task = fn (array $attributes): Task => Task::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => null, 'title' => 'Call Ada', 'notes' => 'Ada prefers mornings', ...$attributes]);
    $blanked = [$task(['deal_id' => $this->deal->id]), $task(['deal_id' => $this->deal->id, 'deleted_at' => now()])];
    $kept = [
        $task(['deal_id' => $zoeDeal->id]),
        $task(['deal_id' => null]),
        $task(['deal_id' => $this->deal->id, 'contact_id' => $this->zoe->id]),
    ];

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    $textOf = fn (Task $row): array => [Task::withTrashed()->findOrFail($row->id)->title, Task::withTrashed()->findOrFail($row->id)->notes];

    expect(array_map($textOf, $blanked))->each->toBe(['Task of an erased contact', null])
        ->and(array_map($textOf, $kept))->each->toBe(['Call Ada', 'Ada prefers mornings']);
});

it('says in the modal that the activities and tasks without a contact on its deals are blanked', function () {
    Livewire::test(ViewContact::class, ['record' => $this->ada->id])
        ->mountAction('erase')
        ->assertMountedActionModalSee('blanks the text of its activities and tasks, blanks the text of the activities and tasks without a contact on its deals, deletes its sent-email history');
});

it('deletes the bell messages that name the contact, of every user, read or not', function () {
    $adaL = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Ada L.', 'email' => 'ada.l@example.test']);
    app(ContactMerger::class)->merge($this->ada, $adaL, [], $this->olga);
    $task = fn (array $attributes): Task => Task::factory()->create(['organization_id' => $this->acme->id, 'title' => 'Call Ada', ...$attributes]);
    $trashed = $task(['contact_id' => $this->ada->id, 'deleted_at' => now()]);
    $onDeal = $task(['contact_id' => null, 'deal_id' => $this->deal->id]);
    $trashedOnDeal = $task(['contact_id' => null, 'deal_id' => $this->deal->id, 'deleted_at' => now()]);
    $zoeTask = $task(['contact_id' => $this->zoe->id]);
    $tell = fn (User $user, string $name, array $data, bool $isRead = false) => DB::table('notifications')->insert([
        'id' => Str::uuid()->toString(),
        'type' => 'test',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id,
        'data' => json_encode(['title' => $name, ...$data]),
        'read_at' => $isRead ? now() : null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $tell($this->bob, 'ada', ['contact_id' => $this->ada->id]);
    $tell($this->ann, 'ada read', ['contact_id' => $this->ada->id], true);
    $tell($this->bob, 'merged', ['contact_id' => $adaL->id]);
    $tell($this->bob, 'task', ['task_id' => $this->task->id]);
    $tell($this->bob, 'trashed task', ['task_id' => $trashed->id]);
    $tell($this->ann, 'task of her deal', ['task_id' => $onDeal->id]);
    $tell($this->bob, 'trashed task of her deal', ['task_id' => $trashedOnDeal->id]);
    $tell($this->bob, 'deal', ['deal_id' => $this->deal->id]);
    $tell($this->bob, 'other contact', ['contact_id' => $this->zoe->id]);
    $tell($this->bob, 'other task', ['task_id' => $zoeTask->id]);

    ($this->erase)($this->olga, $this->ada)->assertHasNoActionErrors();

    expect(DB::table('notifications')->pluck('data')->map(fn (string $data): string => json_decode($data, true)['title'])->sort()->values()->all())
        ->toBe(['deal', 'other contact', 'other task']);
});
