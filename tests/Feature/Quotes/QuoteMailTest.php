<?php

use App\Enums\ActivityType;
use App\Enums\EmailDirection;
use App\Enums\MailPriority;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Mail\QuoteMail;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use App\Services\Contacts\ContactEraser;
use App\Services\Quotes\QuoteEmails;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\MailBudget;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * FEAT-231: the queued quote mail, its ledger row and its delivery checks.
 */
function quoteMailSent(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

function quoteMailLedger(Organization $organization): Collection
{
    return OutboundEmail::forOrganization($organization->id)->get();
}

function quoteMailQueuedRow(object $t): OutboundEmail
{
    return OutboundEmail::factory()->create([
        'organization_id' => $t->acme->id,
        'sender_id' => $t->mia->id,
        'quote_id' => $t->quote->id,
        'invoice_id' => null,
        'kind' => OutboundEmailKind::Quote,
        'contact_id' => $t->zoe->id,
        'recipient_email' => 'zoe@client.test',
    ]);
}

beforeEach(function () {
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->olga = User::factory()->onboardingCompleted()->create(['email' => 'olga@example.com', 'name' => 'Olga Owner']);
    $this->mia = User::factory()->onboardingCompleted()->create(['email' => 'mia@example.com', 'name' => 'Mia Member']);

    $this->acme = Organization::factory()->timezone('UTC')->create(['name' => 'Acme Studio', 'created_by' => $this->olga->id]);
    $this->acme->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);
    $this->acme->members()->attach($this->mia->id, ['role' => OrganizationRole::Member->value]);

    $this->globex = Organization::factory()->timezone('UTC')->create(['name' => 'Globex', 'created_by' => $this->olga->id]);
    $this->globex->members()->attach($this->olga->id, ['role' => OrganizationRole::Owner->value]);

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);
    $this->quote = Quote::factory()->create([
        'organization_id' => $this->acme->id,
        'contact_id' => $this->zoe->id,
        'created_by' => $this->mia->id,
        'quote_number' => 'Q-0001',
        'valid_until' => '2027-01-09',
    ]);
    app(QuoteLines::class)->replace($this->quote, [invoiceLineState('Design', '2', '150.00')]);
    $this->quote->forceFill(['status' => QuoteStatus::Sent])->save();
    $this->quote->refresh();
});

it('queues the quote mail and sends it with the PDF', function () {
    $row = app(QuoteEmails::class)->queue(
        $this->quote,
        $this->mia,
        ' Zoe@Client.test ',
        'Quote Q-0001',
        "Hello Zoé,\n\nPlease find the quote attached.\n\nMia",
    );

    $ledger = quoteMailLedger($this->acme);
    $sent = quoteMailSent();

    expect($ledger)->toHaveCount(1)
        ->and($row->is($ledger->first()))->toBeTrue()
        ->and($ledger->first()->kind)->toBe(OutboundEmailKind::Quote)
        ->and($ledger->first()->quote_id)->toBe($this->quote->id)
        ->and($ledger->first()->invoice_id)->toBeNull()
        ->and($ledger->first()->recipient_email)->toBe('zoe@client.test')
        ->and($ledger->first()->contact_id)->toBe($this->zoe->id)
        ->and($ledger->first()->status)->toBe(OutboundEmailStatus::Sent)
        ->and($ledger->first()->provider_message_id)->not->toBeEmpty()
        ->and($sent)->toHaveCount(1);

    $message = $sent[0];
    $attachments = $message->getAttachments();

    expect($message->getFrom()[0]->getAddress())->toBe('no-reply@iterpipe.test')
        ->and($message->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($message->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and(collect($message->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($message->getCc())->toBe([])
        ->and($message->getBcc())->toBe([])
        ->and($message->getSubject())->toBe('Quote Q-0001')
        ->and($message->getHtmlBody())->toContain('Please find the quote attached.')
        ->and($message->getHtmlBody())->toContain('Quote Q-0001 from Acme Studio is attached as a PDF.')
        ->and($attachments)->toHaveCount(1)
        ->and($attachments[0]->getFilename())->toBe('Q-0001.pdf')
        ->and($attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype())->toBe('application/pdf')
        ->and($attachments[0]->getBody())->toStartWith('%PDF-');
});

it('sends an Accepted quote too', function () {
    $this->quote->forceFill(['status' => QuoteStatus::Accepted])->save();

    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'zoe@client.test', 'Quote', 'Hi');

    expect(quoteMailLedger($this->acme)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(quoteMailSent())->toHaveCount(1);
});

it('refuses a recipient, subject or message that is not valid, and a sender who is not a member, writing nothing', function (string $recipient, string $subject, string $message) {
    expect(fn () => app(QuoteEmails::class)->queue($this->quote, $this->mia, $recipient, $subject, $message))
        ->toThrow(InvalidArgumentException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
        ->and(quoteMailSent())->toBe([]);
})->with([
    'two addresses' => ['a@b.test, c@d.test', 'Quote', 'Hi'],
    'display name' => ['<x@y.test>', 'Quote', 'Hi'],
    'multi-line subject' => ['zoe@client.test', "Quote\r\nBcc: eve@evil.test", 'Hi'],
    'empty subject' => ['zoe@client.test', '  ', 'Hi'],
    'subject too long' => ['zoe@client.test', str_repeat('a', 201), 'Hi'],
    'message too long' => ['zoe@client.test', 'Quote', str_repeat('a', 5001)],
]);

it('refuses a sender who is not a member of the quote organization', function () {
    $stranger = User::factory()->onboardingCompleted()->create();

    expect(fn () => app(QuoteEmails::class)->queue($this->quote, $stranger, 'zoe@client.test', 'Quote', 'Hi'))
        ->toThrow(AuthorizationException::class);

    expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0);
});

it('finds a soft-deleted contact of the organization but never one of another organization', function () {
    $old = Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => 'old@client.test']);
    $old->delete();
    Contact::factory()->create(['organization_id' => $this->globex->id, 'email' => 'other@client.test']);

    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'old@client.test', 'Quote', 'Hi');
    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'other@client.test', 'Quote', 'Hi');

    $rows = quoteMailLedger($this->acme)->sortBy('id')->values();

    expect($rows[0]->contact_id)->toBe($old->id)
        ->and($rows[1]->contact_id)->toBeNull();
});

it('cancels the delivery when something changed after queueing', function (string $reason, Closure $change) {
    $row = quoteMailQueuedRow($this);

    $change($this);

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    $row = $row->fresh();

    expect(quoteMailSent())->toBe([])
        ->and($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe($reason)
        ->and($row->sent_at)->toBeNull()
        ->and($row->provider_message_id)->toBeNull()
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'the quote was moved back to Draft' => [OutboundEmail::REASON_QUOTE_CLOSED, fn ($t) => $t->quote->forceFill(['status' => QuoteStatus::Draft])->save()],
    'the quote was declined' => [OutboundEmail::REASON_QUOTE_CLOSED, fn ($t) => $t->quote->forceFill(['status' => QuoteStatus::Declined])->save()],
    'the quote expired' => [OutboundEmail::REASON_QUOTE_CLOSED, fn ($t) => $t->quote->forceFill(['status' => QuoteStatus::Expired])->save()],
    'the organization was deleted' => [OutboundEmail::REASON_ORGANIZATION_DELETED, fn ($t) => $t->acme->delete()],
    'the sender left' => [OutboundEmail::REASON_SENDER_NOT_MEMBER, fn ($t) => $t->acme->members()->detach($t->mia->id)],
    'the contact is marked do not email' => [OutboundEmail::REASON_SUPPRESSED, fn ($t) => $t->zoe->update(['do_not_email' => true])],
    'the daily budget is spent' => [OutboundEmail::REASON_BUDGET, function () {
        config(['mail.budget.daily' => 1]);
        MailBudget::claim(MailPriority::Standard);
    }],
]);

it('cancels with quote_missing when the quote was deleted and keeps the row', function () {
    $row = quoteMailQueuedRow($this);
    $this->quote->delete();

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    $row = $row->fresh();

    expect($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_QUOTE_MISSING)
        ->and($row->quote_id)->toBeNull()
        ->and(quoteMailSent())->toBe([]);
});

it('cancels when the quote PDF is over 5 MB and sends nothing', function () {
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

    $row = quoteMailQueuedRow($this);

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    $row = $row->fresh();

    expect(quoteMailSent())->toBe([])
        ->and($row->status)->toBe(OutboundEmailStatus::Cancelled)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_QUOTE_ATTACHMENT_TOO_LARGE);
});

it('never sends a row that already left queued, nor the same row twice', function (OutboundEmailStatus $status) {
    $row = OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'quote_id' => $this->quote->id,
        'recipient_email' => 'zoe@client.test',
        'status' => $status,
        'status_reason' => $status === OutboundEmailStatus::Cancelled ? 'suppressed' : null,
    ]);
    $before = $row->fresh()->toArray();

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    expect(quoteMailSent())->toBe([])
        ->and($row->fresh()->toArray())->toBe($before);
})->with([OutboundEmailStatus::Sent, OutboundEmailStatus::Cancelled, OutboundEmailStatus::Failed]);

it('a retry after a successful send sends nothing more', function () {
    $row = app(QuoteEmails::class)->queue($this->quote, $this->mia, 'zoe@client.test', 'Quote', 'Hi');

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    expect(quoteMailSent())->toHaveCount(1);
});

it('marks the row failed after the last attempt, without any tenant context and without the address', function () {
    $row = OutboundEmail::factory()->create(['organization_id' => $this->acme->id, 'recipient_email' => 'zoe@client.test']);
    $other = OutboundEmail::factory()->create(['organization_id' => $this->globex->id]);

    (new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'))->failed(new RuntimeException('550 zoe@client.test rejected'));

    $row = $row->fresh();

    expect($row->status)->toBe(OutboundEmailStatus::Failed)
        ->and($row->status_reason)->toBe(OutboundEmail::REASON_TRANSPORT)
        ->and(json_encode($row->toArray()))->not->toContain('rejected')
        ->and($other->fresh()->status)->toBe(OutboundEmailStatus::Queued);
});

it('does not turn a row that already left queued into failed', function () {
    $row = OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id]);

    (new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'))->failed(new RuntimeException('late'));

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent);
});

it('carries only ids and text in its payload and sits in the budget list as Standard', function () {
    $mail = new QuoteMail(7, $this->acme->id, 'Quote', 'Hi');

    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($mail)->toBeInstanceOf(ShouldQueueAfterCommit::class)
        ->and(serialize($mail))->not->toContain('Acme Studio')
        ->and(MailBudget::priorityOf(QuoteMail::class))->toBe(MailPriority::Standard)
        ->and($mail->middleware())->toHaveCount(1);
});

it('keeps the ledger rows with a null quote_id when the quote is deleted', function () {
    $row = OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'quote_id' => $this->quote->id,
        'kind' => OutboundEmailKind::Quote,
    ]);

    $this->quote->delete();

    expect($row->fresh())->not->toBeNull()
        ->and($row->fresh()->quote_id)->toBeNull()
        ->and($row->fresh()->kind)->toBe(OutboundEmailKind::Quote);
});

it('logs one Email activity on the contact and the deal when the mail is delivered', function () {
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);
    $this->quote->update(['deal_id' => $deal->id]);

    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'Billing@Client.test', 'Quote', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->type)->toBe(ActivityType::Email)
        ->and($activity->email_direction)->toBe(EmailDirection::Sent)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->deal_id)->toBe($deal->id)
        ->and($activity->company_id)->toBeNull()
        ->and($activity->user_id)->toBe($this->mia->id)
        ->and($activity->subject)->toBe('Quote Q-0001 sent by email')
        ->and($activity->notes)->toBe('Sent to billing@client.test with the quote PDF attached.');
});

it('logs the activity on the company for a company-only quote without a deal', function () {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $this->quote->update(['company_id' => $company->id, 'contact_id' => null]);

    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'billing@client.test', 'Quote', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->contact_id)->toBeNull()
        ->and($activity->deal_id)->toBeNull()
        ->and($activity->company_id)->toBe($company->id);
});

it('logs the Email activity without the deleted contact, on what is left (BUG-127)', function (string $link) {
    $company = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex SA']);
    $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id]);
    $this->quote->update($link === 'company' ? ['company_id' => $company->id] : ['deal_id' => $deal->id]);
    $this->zoe->delete();

    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'billing@client.test', 'Quote', 'Hi');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect(quoteMailLedger($this->acme)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(quoteMailSent())->toHaveCount(1)
        ->and($activity->type)->toBe(ActivityType::Email)
        ->and($activity->contact_id)->toBeNull()
        ->and($activity->company_id)->toBe($link === 'company' ? $company->id : null)
        ->and($activity->deal_id)->toBe($link === 'deal' ? $deal->id : null);
})->with(['company', 'deal']);

it('writes no activity and reports nothing when the deleted contact was the only link (BUG-127)', function () {
    $this->zoe->delete();
    Exceptions::fake();

    app(QuoteEmails::class)->queue($this->quote, $this->mia, 'billing@client.test', 'Quote', 'Hi');

    expect(quoteMailLedger($this->acme)->sole()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(quoteMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);

    Exceptions::assertNothingReported();
});

it('keeps the sent ledger row when the activity cannot be written', function () {
    Activity::creating(fn () => throw new RuntimeException('boom'));

    $row = app(QuoteEmails::class)->queue($this->quote, $this->mia, 'zoe@client.test', 'Quote', 'Hi');

    expect($row->fresh()->status)->toBe(OutboundEmailStatus::Sent)
        ->and(quoteMailSent())->toHaveCount(1)
        ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
});

it('tells the sender once when the delivery is cancelled, without the address', function (Closure $change, string $title, string $body, bool $withAction) {
    $row = quoteMailQueuedRow($this);
    $quoteUrl = QuoteResource::getUrl('view', ['record' => $this->quote], tenant: $this->acme);

    $change($this);

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    $notifications = $this->mia->notifications()->get();
    $data = $notifications->first()->data;

    expect($notifications)->toHaveCount(1)
        ->and($data['title'])->toBe($title)
        ->and($data['body'])->toBe($body)
        ->and($data['status'])->toBe('warning')
        ->and(json_encode($data))->not->toContain('zoe@client.test')
        ->and($this->olga->notifications()->count())->toBe(0);

    if ($withAction) {
        expect($data['actions'])->toHaveCount(1)
            ->and($data['actions'][0]['label'])->toBe('View quote')
            ->and($data['actions'][0]['url'])->toBe($quoteUrl);

        return;
    }

    expect($data['actions'])->toBe([]);
})->with([
    'moved back to Draft' => [fn ($t) => $t->quote->forceFill(['status' => QuoteStatus::Draft])->save(), 'Quote Q-0001 was not emailed', 'The quote was moved back to Draft, declined or marked expired before the email left.', true],
    'declined' => [fn ($t) => $t->quote->forceFill(['status' => QuoteStatus::Declined])->save(), 'Quote Q-0001 was not emailed', 'The quote was moved back to Draft, declined or marked expired before the email left.', true],
    'expired' => [fn ($t) => $t->quote->forceFill(['status' => QuoteStatus::Expired])->save(), 'Quote Q-0001 was not emailed', 'The quote was moved back to Draft, declined or marked expired before the email left.', true],
    'do not email' => [fn ($t) => $t->zoe->update(['do_not_email' => true]), 'Quote Q-0001 was not emailed', 'The address is marked "Do not email" on a contact.', true],
    'deleted' => [fn ($t) => $t->quote->delete(), 'A quote was not emailed', 'The quote was deleted before the email left.', false],
]);

it('tells nobody when the sender has no access left', function () {
    $row = quoteMailQueuedRow($this);
    $this->acme->members()->detach($this->mia->id);

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    expect($row->fresh()->status_reason)->toBe(OutboundEmail::REASON_SENDER_NOT_MEMBER)
        ->and($this->mia->notifications()->count())->toBe(0);
});

it('tells the sender when the delivery failed, without the address', function () {
    $row = quoteMailQueuedRow($this);

    (new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'))->failed(new RuntimeException('550 zoe@client.test rejected'));

    $data = $this->mia->notifications()->get()->first()->data;

    expect($data['title'])->toBe('Quote Q-0001 was not emailed')
        ->and($data['status'])->toBe('danger')
        ->and($data['actions'][0]['label'])->toBe('View quote')
        ->and(json_encode($data))->not->toContain('zoe@client.test')->not->toContain('rejected');
});

it('shows a quote number written as markup as text in the bell', function () {
    $this->quote->update(['quote_number' => '<b>Q</b>']);
    $row = quoteMailQueuedRow($this);
    $this->quote->forceFill(['status' => QuoteStatus::Declined])->save();

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    expect($this->mia->notifications()->first()->data['title'])->toBe('Quote &lt;b&gt;Q&lt;/b&gt; was not emailed');
});

it('lists the emails of a quote on its View page, and nothing when there are none', function () {
    Livewire::test(ViewQuote::class, ['record' => $this->quote->id])
        ->assertDontSee('Sent by');

    OutboundEmail::factory()->sent()->create([
        'organization_id' => $this->acme->id,
        'sender_id' => $this->mia->id,
        'quote_id' => $this->quote->id,
        'kind' => OutboundEmailKind::Quote,
        'recipient_email' => 'zoe@client.test',
    ]);
    OutboundEmail::factory()->create([
        'organization_id' => $this->acme->id,
        'quote_id' => $this->quote->id,
        'kind' => OutboundEmailKind::Quote,
        'recipient_email' => 'other-row@client.test',
        'status' => OutboundEmailStatus::Cancelled,
        'status_reason' => OutboundEmail::REASON_QUOTE_CLOSED,
    ]);

    Livewire::test(ViewQuote::class, ['record' => $this->quote->id])
        ->assertSee('Sent by')
        ->assertSee('zoe@client.test')
        ->assertSee('Mia Member')
        ->assertSee('The quote was moved back to Draft, declined or marked expired before the email left.');
});

it('has the quote_id column and the Quote relation', function () {
    $row = OutboundEmail::factory()->sent()->create(['organization_id' => $this->acme->id, 'quote_id' => $this->quote->id]);

    expect($this->quote->outboundEmails()->pluck('id')->all())->toBe([$row->id])
        ->and($row->quote->is($this->quote))->toBeTrue()
        ->and(OutboundEmailKind::Quote->getLabel())->toBe('Quote');
});

it('never delivers a quote mail queued before the contact was erased', function () {
    $row = quoteMailQueuedRow($this);

    expect(app(ContactEraser::class)->erase($this->zoe, $this->olga))->toBeTrue();

    Mail::queue(new QuoteMail($row->id, $this->acme->id, 'Quote', 'Hi'));

    expect(quoteMailSent())->toBe([])
        ->and(OutboundEmail::withoutGlobalScopes()->whereKey($row->id)->exists())->toBeFalse()
        ->and(Quote::withoutGlobalScopes()->find($this->quote->id)->contact_id)->toBe($this->zoe->id);
});
