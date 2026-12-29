<?php

use App\Enums\ActivityType;
use App\Enums\EmailDirection;
use App\Enums\InvoiceStatus;
use App\Enums\MailPriority;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Mail\InvoiceMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\Invoices\InvoiceEmails;
use App\Services\Invoices\InvoicePdf;
use App\Support\Mail\MailBudget;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * FEAT-186: the sent-mail ledger and the queued invoice mail.
 */
function invoiceMailSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function invoiceMailLedger(Organization $organization): Collection
{
    return OutboundEmail::forOrganization($organization->id)->get();
}

beforeEach(function () {
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com', 'name' => 'Olga Owner']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->invoice = Invoice::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'invoice_number' => 'INV-2026-001',
        'status' => InvoiceStatus::Draft,
        'amount' => '3600.00',
    ]);
    InvoiceLine::factory()->create([
        'invoice_id' => $this->invoice->id,
        'description' => 'Hosting',
        'quantity' => '3.00',
        'unit_price' => '1200.00',
        'line_total' => '3600.00',
    ]);
});

it('queues the invoice mail and sends it with the PDF', function () {
    $row = app(InvoiceEmails::class)->queue(
        $this->invoice,
        $this->mia,
        ' Zoe@Client.test ',
        'Invoice INV-2026-001',
        "Hello Zoé,\n\nPlease find the invoice attached.\n\nMia",
    );

    $ledger = invoiceMailLedger($this->acme);
    $sent = invoiceMailSent();

    expect($ledger)->toHaveCount(1)
        ->and($row->is($ledger->first()))->toBeTrue()
        ->and($ledger->first()->organization_id)->toBe($this->acme->id)
        ->and($ledger->first()->kind)->toBe(OutboundEmailKind::Invoice)
        ->and($ledger->first()->recipient_email)->toBe('zoe@client.test')
        ->and($ledger->first()->sender_id)->toBe($this->mia->id)
        ->and($ledger->first()->contact_id)->toBe($this->zoe->id)
        ->and($ledger->first()->invoice_id)->toBe($this->invoice->id)
        ->and($ledger->first()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($ledger->first()->status_reason)->toBeNull()
        ->and($ledger->first()->sent_at)->not->toBeNull()
        ->and($sent)->toHaveCount(1);

    $message = $sent[0];
    $attachments = $message->getAttachments();

    expect($ledger->first()->provider_message_id)->toBe(Mail::mailer()->getSymfonyTransport()->messages()->first()->getMessageId())
        ->and($ledger->first()->provider_message_id)->not->toBeEmpty()
        ->and($message->getFrom())->toHaveCount(1)
        ->and($message->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test')
        ->and($message->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($message->getReplyTo())->toHaveCount(1)
        ->and($message->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and($message->getReplyTo()[0]->getName())->toBe('Mia Member')
        ->and(collect($message->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($message->getCc())->toBe([])
        ->and($message->getBcc())->toBe([])
        ->and($message->getSubject())->toBe('Invoice INV-2026-001')
        ->and($message->getHtmlBody())->toContain('Please find the invoice attached.')
        ->and($message->getHtmlBody())->toContain('Invoice INV-2026-001 from Acme Studio is attached as a PDF.')
        ->and($attachments)->toHaveCount(1)
        ->and($attachments[0]->getFilename())->toBe('INV-2026-001.pdf')
        ->and($attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype())->toBe('application/pdf')
        ->and($attachments[0]->getBody())->toStartWith('%PDF-');
});

it('sends to an address that belongs to no contact', function () {
    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'accounts@client.test', 'Invoice', 'Hi');

    $row = invoiceMailLedger($this->acme)->sole();

    expect($row->status)->toBe(OutboundEmailStatus::Sent)
        ->and($row->contact_id)->toBeNull()
        ->and(invoiceMailSent())->toHaveCount(1);
});

it('finds a soft-deleted contact of the organization but never one of another organization', function () {
    $old = Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => 'old@client.test']);
    $old->delete();
    Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'other@client.test']);

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'old@client.test', 'Invoice', 'Hi');
    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'other@client.test', 'Invoice', 'Hi');

    $rows = invoiceMailLedger($this->acme)->sortBy('id')->values();

    expect($rows[0]->contact_id)->toBe($old->id)
        ->and($rows[1]->contact_id)->toBeNull();
});

it('still sends the invoice with its PDF when the contact was deleted', function () {
    $this->zoe->delete();

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice INV-2026-001', 'Hi');

    $row = invoiceMailLedger($this->acme)->sole();
    $sent = invoiceMailSent();

    expect($row->status)->toBe(OutboundEmailStatus::Sent)
        ->and($row->status_reason)->toBeNull()
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->getAttachments())->toHaveCount(1)
        ->and($sent[0]->getAttachments()[0]->getFilename())->toBe('INV-2026-001.pdf')
        ->and($sent[0]->getAttachments()[0]->getBody())->toStartWith('%PDF-');
});

it('reads the attachment through the same code as the download', function () {
    expect(InvoicePdf::fileName($this->invoice))->toBe('INV-2026-001.pdf');

    $this->actingAs($this->olga)->get(route('invoices.pdf', $this->invoice))
        ->assertOk()
        ->assertDownload('INV-2026-001.pdf');
});

it('cancels the delivery when something changed after queueing', function (string $reason, Closure $change) {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $this->invoice->id,
        'contact_id' => $this->zoe->id,
        'recipient_email' => 'zoe@client.test',
    ]);

    $change($this);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    $row = $row->fresh();

    expect(invoiceMailSent())->toBe([])
        ->and($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe($reason)
        ->and($row->sent_at)->toBeNull()
        ->and($row->provider_message_id)->toBeNull();
})->with([
    'the invoice was deleted' => [OutboundEmail::REASON_INVOICE_MISSING, fn ($t) => $t->invoice->delete()],
    'the invoice was cancelled' => [OutboundEmail::REASON_INVOICE_CANCELLED, fn ($t) => $t->invoice->update(['status' => InvoiceStatus::Cancelled])],
    'the organization was deleted' => [OutboundEmail::REASON_ORGANIZATION_DELETED, fn ($t) => $t->acme->delete()],
    'the sender left' => [OutboundEmail::REASON_SENDER_NOT_MEMBER, fn ($t) => $t->acme->members()->detach($t->mia->id)],
    'the contact is marked do not email' => [OutboundEmail::REASON_SUPPRESSED, fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'the deleted contact is marked do not email' => [OutboundEmail::REASON_SUPPRESSED, function ($t) {
        $t->zoe->update(['do_not_email' => true]);
        $t->zoe->delete();
    }],
    'the daily budget is spent' => [OutboundEmail::REASON_BUDGET, function () {
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);
    }],
]);

it('cancels when the invoice PDF is over 5 MB and sends nothing', function () {
    Storage::fake('local');
    $width = 1800;
    $height = 1100;
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $raw = '';
    for ($row = 0; $row < $height; $row++) {
        $raw .= "\0".random_bytes($width * 3);
    }
    $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress($raw, 0)).$chunk('IEND', '');
    Storage::disk('local')->put('organization-logos/huge.png', $png);
    $this->acme->update(['logo_path' => 'organization-logos/huge.png']);

    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $this->invoice->id,
        'recipient_email' => 'zoe@client.test',
    ]);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    $row = $row->fresh();

    expect(invoiceMailSent())->toBe([])
        ->and($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_ATTACHMENT_TOO_LARGE);
});

it('never sends a row that already left queued, nor the same row twice', function (OutboundEmailStatus $status) {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $this->invoice->id,
        'recipient_email' => 'zoe@client.test',
        'status' => $status,
        'status_reason' => $status === OutboundEmailStatus::Cancelled ? 'suppressed' : null,
    ]);
    $before = $row->fresh()->toArray();

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect(invoiceMailSent())->toBe([])
        ->and($row->fresh()->toArray())->toBe($before);
})->with([OutboundEmailStatus::Sent, OutboundEmailStatus::Cancelled, OutboundEmailStatus::Failed]);

it('a retry after a successful send sends nothing more', function () {
    $row = app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice', 'Hi');

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect(invoiceMailSent())->toHaveCount(1);
});

it('marks the row failed after the last attempt, without any tenant context and without the address', function () {
    $row = OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'recipient_email' => 'zoe@client.test']);
    $other = OutboundEmail::factory()->create(['organization_id' => $this->globex->id]);

    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('550 zoe@client.test rejected'));

    $row = $row->fresh();

    expect($row->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and(json_encode($row->toArray()))->not->toContain('rejected')
        ->and($other->fresh()->status)->toBe(OutboundEmailStatus::Queued);
});

it('does not turn a row that already left queued into failed', function () {
    $row = OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id]);

    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('late'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent);
});

it('carries only ids and text in its payload and sits in the budget list as Standard', function () {
    $mail = new InvoiceMail(7, $this->acme->id, 'Invoice', 'Hi');

    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and(MailBudget::priorityOf(InvoiceMail::class))->toBe(MailPriority::Standard)
        ->and($mail->middleware())->toHaveCount(1);
});

it('has the ledger columns and the cascades the ticket names', function () {
    $gone = Contact::factory()->create(['organization_id' => $this->acme->id]);
    $row = OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'contact_id' => $gone->id,
        'invoice_id' => $this->invoice->id,
    ]);

    $this->invoice->delete();
    $this->mia->delete();
    DB::table('contacts')->where('id', $gone->id)->delete();

    $row = $row->fresh();

    expect($row)->not->toBeNull()
        ->and($row->invoice_id)->toBeNull()
        ->and($row->sender_id)->toBeNull()
        ->and($row->contact_id)->toBeNull();

    $this->acme->forceDelete();

    expect(DB::table('outbound_emails')->where('id', $row->id)->exists())->toBeFalse();
});

it('keeps no subject or body column in the ledger', function () {
    expect(Schema::getColumnListing('outbound_emails'))->toBe([
        'id', 'organization_id', 'sender_id', 'contact_id', 'invoice_id', 'kind', 'recipient_email', 'status',
        'status_reason', 'provider_message_id', 'sent_at', 'created_at', 'updated_at', 'quote_id',
    ]);
});

it('logs one Email activity on the contact and the deal when the mail is delivered (FEAT-114)', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);
    $this->invoice->update(['deal_id' => $deal->id]);

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'Billing@Client.test', 'Invoice', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->organization_id)->toBe($this->acme->id)
        ->and($activity->type)->toBe(ActivityType::Email)
        ->and($activity->email_direction)->toBe(EmailDirection::Sent)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->deal_id)->toBe($deal->id)
        ->and($activity->company_id)->toBeNull()
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->subject)->toBe('Invoice INV-2026-001 sent by email')
        ->and($activity->notes)->toBe('Sent to billing@client.test with the invoice PDF attached.');
});

it('logs the Email activity on the company billed too (FEAT-202)', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $this->invoice->update(['company_id' => $company->id]);

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'billing@client.test', 'Invoice', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->company_id)->toBe($company->id)
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->subject)->toBe('Invoice INV-2026-001 sent by email');
});

it('logs an Email activity for a company-only invoice without a deal (FEAT-202)', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $this->invoice->update(['company_id' => $company->id, 'contact_id' => null]);

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'billing@client.test', 'Invoice', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->contact_id)->toBeNull()
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->company_id)->toBe($company->id)
        ->and($activity->notes)->toBe('Sent to billing@client.test with the invoice PDF attached.');
});

it('logs no activity when the delivery is cancelled or fails', function (Closure $change) {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'invoice_id' => $this->invoice->id,
        'contact_id' => $this->zoe->id,
        'recipient_email' => 'zoe@client.test',
    ]);

    $change($this);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));
    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('boom'));

    expect(Activity::withoutGlobalScopes()->count())->toBe(0)
        ->and(invoiceMailSent())->toBe([]);
})->with([
    'the address is marked do not email' => [fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'the invoice was cancelled' => [fn ($t) => $t->invoice->update(['status' => InvoiceStatus::Cancelled])],
    'the sender left' => [fn ($t) => $t->acme->members()->detach($t->mia->id)],
]);

it('logs the Email activity without the deleted contact, on what is left (BUG-127)', function (string $link) {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);
    $this->invoice->update($link === 'company' ? ['company_id' => $company->id] : ['deal_id' => $deal->id]);
    $this->zoe->delete();

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'billing@client.test', 'Invoice', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect(invoiceMailLedger($this->acme)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(invoiceMailSent())->toHaveCount(1)
        ->and($activity->type)->toBe(ActivityType::Email)
        ->and($activity->contact_id)->toBeNull()
        ->and($activity->company_id)->toBe($link === 'company' ? $company->id : null)
        ->and($activity->deal_id)->toBe($link === 'deal' ? $deal->id : null);
})->with(['company', 'deal']);

it('writes no activity and reports nothing when the deleted contact was the only link (BUG-127)', function () {
    $this->zoe->delete();
    Exceptions::fake();

    app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'billing@client.test', 'Invoice', 'Hi');

    expect(invoiceMailLedger($this->acme)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(invoiceMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);

    Exceptions::assertNothingReported();
});

it('keeps the sent ledger row when the activity cannot be written', function () {
    Activity::creating(fn () => throw new RuntimeException('boom'));

    $row = app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice', 'Hi');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(invoiceMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

/*
 * FEAT-188: the sender is told in the bell when a delivery ends not sent or failed.
 */
function invoiceMailQueuedRow(object $t): OutboundEmail
{
    return OutboundEmail::factory()->create([
        'organization_id' => $t->acme->id,
        'sender_id' => $t->mia->id,
        'invoice_id' => $t->invoice->id,
        'contact_id' => $t->zoe->id,
        'recipient_email' => 'zoe@client.test',
    ]);
}

it('tells the sender once when the delivery is cancelled, without the address', function (Closure $change, string $title, string $body, bool $withAction) {
    $row = invoiceMailQueuedRow($this);
    $invoiceUrl = InvoiceResource::getUrl('view', ['record' => $this->invoice], tenant: $this->acme);

    $change($this);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    $notifications = $this->mia->notifications()->get();
    $data = $notifications->first()->data;

    expect($notifications)->toHaveCount(1)
        ->and($data['title'])->toBe($title)
        ->and($data['body'])->toBe($body)
        ->and($data['status'])->toBe('warning')
        ->and(json_encode($data))->not->toContain('zoe@client.test')
        ->and($this->olga->notifications()->count())->toBe(0)
        ->and(invoiceMailSent())->toBe([]);

    if ($withAction) {
        expect($data['actions'])->toHaveCount(1)
            ->and($data['actions'][0]['label'])->toBe('View invoice')
            ->and($data['actions'][0]['url'])->toBe($invoiceUrl);

        return;
    }

    expect($data['actions'])->toBe([]);
})->with([
    'the invoice was cancelled' => [fn ($t) => $t->invoice->update(['status' => InvoiceStatus::Cancelled]), 'Invoice INV-2026-001 was not emailed', 'The invoice was cancelled before the email left.', true],
    'the contact is marked do not email' => [fn ($t) => $t->zoe->update(['do_not_email' => true]), 'Invoice INV-2026-001 was not emailed', 'The address is marked "Do not email" on a contact.', true],
    'the daily budget is spent' => [function () {
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);
    }, 'Invoice INV-2026-001 was not emailed', 'The app had reached its email limit. Send it again later.', true],
    'the invoice was deleted' => [fn ($t) => $t->invoice->delete(), 'An invoice was not emailed', 'The invoice was deleted before the email left.', false],
]);

it('tells nobody when the sender has no access left', function (Closure $change, string $reason) {
    $row = invoiceMailQueuedRow($this);

    $change($this);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe($reason)
        ->and($this->mia->notifications()->count())->toBe(0)
        ->and($this->olga->notifications()->count())->toBe(0);
})->with([
    'the sender was removed' => [fn ($t) => $t->acme->members()->detach($t->mia->id), OutboundEmail::REASON_SENDER_NOT_MEMBER],
    'the organization was deleted' => [fn ($t) => $t->acme->delete(), OutboundEmail::REASON_ORGANIZATION_DELETED],
]);

it('tells nobody when the sender account is gone', function () {
    $row = invoiceMailQueuedRow($this);
    $row->update(['sender_id' => null]);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_SENDER_NOT_MEMBER)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('tells the sender when the delivery failed, without any tenant context and without the address', function () {
    $row = invoiceMailQueuedRow($this);

    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('550 zoe@client.test rejected'));

    $data = $this->mia->notifications()->get()->first()->data;

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and($this->mia->notifications()->count())->toBe(1)
        ->and($data['title'])->toBe('Invoice INV-2026-001 was not emailed')
        ->and($data['body'])->toBe('The mail server did not accept it. Check the address and send it again.')
        ->and($data['status'])->toBe('danger')
        ->and($data['actions'][0]['label'])->toBe('View invoice')
        ->and($data['actions'][0]['url'])->toBe(InvoiceResource::getUrl('view', ['record' => $this->invoice], tenant: $this->acme))
        ->and(json_encode($data))->not->toContain('zoe@client.test')->not->toContain('rejected');
});

it('tells nobody when a failed delivery had no queued row left, or a sender no longer a member', function () {
    $sent = OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id, 'sender_id' => $this->mia->id, 'invoice_id' => $this->invoice->id]);
    (new InvoiceMail($sent->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('late'));
    (new InvoiceMail(999999, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('none'));

    $row = invoiceMailQueuedRow($this);
    $this->acme->members()->detach($this->mia->id);
    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('boom'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Failed)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('tells nobody when the mail is delivered', function () {
    $row = app(InvoiceEmails::class)->queue($this->invoice, $this->mia, 'zoe@client.test', 'Invoice', 'Hi');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('does not fail the job nor change the ledger row when the notification cannot be written', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('bell down'));

    $row = invoiceMailQueuedRow($this);
    $this->invoice->update(['status' => InvoiceStatus::Cancelled]);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_INVOICE_CANCELLED)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('does not fail the job when the notification cannot be written after the last attempt', function () {
    Event::listen(NotificationSending::class, fn () => throw new RuntimeException('bell down'));

    $row = invoiceMailQueuedRow($this);

    (new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'))->failed(new RuntimeException('boom'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Failed);
});

it('shows an invoice number written as markup as text in the bell', function () {
    $this->invoice->update(['invoice_number' => '<b>INV</b>']);
    $row = invoiceMailQueuedRow($this);
    $this->invoice->update(['status' => InvoiceStatus::Cancelled]);

    Mail::queue(new InvoiceMail($row->id, $this->acme->id, 'Invoice', 'Hi'));

    expect($this->mia->notifications()->first()->data['title'])->toBe('Invoice &lt;b&gt;INV&lt;/b&gt; was not emailed');
});
