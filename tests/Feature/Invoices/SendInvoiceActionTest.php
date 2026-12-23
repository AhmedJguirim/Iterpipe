<?php

use App\Enums\ActivityType;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\OrganizationPlan;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;

/**
 * FEAT-114: the "Send" action on View invoice.
 *
 * @return list<Email>
 */
function sentInvoiceMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

/**
 * @return array{recipient: string, subject: string, message: string}
 */
function sendInvoiceData(string $recipient = 'zoe@client.test'): array
{
    return ['recipient' => $recipient, 'subject' => 'Invoice INV-2026-001 from Acme Studio', 'message' => "Hello,\n\nHere it is."];
}

beforeEach(function () {
    Carbon::setTestNow('2026-02-21 12:00:00');
    Cache::flush();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->paid()->timezone('UTC')->create(['name' => 'Acme Studio']);

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower($name).'@example.com']);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga');
    $this->ada = ($this->member)(OrganizationRole::Admin, 'Ada');
    $this->carl = ($this->member)(OrganizationRole::Member, 'Carl');
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->makeInvoice = function (InvoiceStatus $status = InvoiceStatus::Draft, array $attributes = []): Invoice {
        $invoice = Invoice::factory()->create($attributes + [
            'organization_id' => $this->acme->id,
            'contact_id' => $this->zoe->id,
            'created_by' => $this->carl->id,
            'invoice_number' => 'INV-2026-001',
            'status' => $status,
            'amount' => '3600.00',
            'amount_paid' => $status === InvoiceStatus::Paid ? '3600.00' : '0.00',
            'paid_at' => $status === InvoiceStatus::Paid ? '2026-02-20' : null,
        ]);
        InvoiceLine::factory()->create([
            'invoice_id' => $invoice->id,
            'description' => 'Hosting',
            'quantity' => '3.00',
            'unit_price' => '1200.00',
            'line_total' => '3600.00',
        ]);

        return $invoice;
    };

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->page = fn (Invoice $invoice) => Livewire::test(ViewInvoice::class, ['record' => $invoice->id]);

    $this->snapshot = fn (Invoice $invoice): array => [
        $invoice->fresh()->status,
        $invoice->fresh()->exchange_rate,
        OutboundEmail::forOrganization($this->acme->id)->count(),
        count(sentInvoiceMessages()),
        Activity::forOrganization($this->acme->id)->count(),
        (int) RateLimiter::attempts('invoice-mails:2026-02-21:organization:'.$this->acme->id),
        (int) RateLimiter::attempts('invoice-mails:2026-02-21:user:'.$this->olga->id.':paid'),
    ];
});

describe('sending', function () {
    it('lets the creator send a draft, with the prefilled modal', function () {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->carl);

        ($this->page)($invoice)
            ->mountAction('sendInvoice')
            ->assertActionDataSet([
                'recipient' => 'zoe@client.test',
                'subject' => 'Invoice INV-2026-001 from Acme Studio',
                'message' => "Hello Zoé Martin,\n\nPlease find attached invoice INV-2026-001.\n\nKind regards,\nCarl",
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()->success()->title('Invoice sent')->body('It is on its way to zoe@client.test.'));

        $ledger = OutboundEmail::forOrganization($this->acme->id)->get();
        $messages = sentInvoiceMessages();
        $activity = Activity::forOrganization($this->acme->id)->sole();

        expect($invoice->fresh()->status)->toBe(InvoiceStatus::Sent)
            ->and($ledger)->toHaveCount(1)
            ->and($ledger->first()->recipient_email)->toBe('zoe@client.test')
            ->and($ledger->first()->sender_id)->toBe($this->carl->id)
            ->and($ledger->first()->status)->toBe(OutboundEmailStatus::Sent)
            ->and($ledger->first()->kind)->toBe(OutboundEmailKind::Invoice)
            ->and($messages)->toHaveCount(1)
            ->and($messages[0]->getTo()[0]->getAddress())->toBe('zoe@client.test')
            ->and($messages[0]->getSubject())->toBe('Invoice INV-2026-001 from Acme Studio')
            ->and($messages[0]->getReplyTo()[0]->getAddress())->toBe('carl@example.com')
            ->and($messages[0]->getAttachments())->toHaveCount(1)
            ->and($messages[0]->getAttachments()[0]->getMediaType().'/'.$messages[0]->getAttachments()[0]->getMediaSubtype())->toBe('application/pdf')
            ->and($activity->type)->toBe(ActivityType::Email)
            ->and($activity->contact_id)->toBe($this->zoe->id)
            ->and($activity->user_id)->toBe($this->carl->id)
            ->and($activity->subject)->toBe('Invoice INV-2026-001 sent by email')
            ->and($activity->notes)->toBe('Sent to zoe@client.test with the invoice PDF attached.')
            ->and($activity->occurred_at->toDateTimeString())->toBe('2026-02-21 12:00:00')
            ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:organization:'.$this->acme->id))->toBe(1)
            ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:user:'.$this->carl->id.':paid'))->toBe(1);
    });

    it('prefills an empty recipient when the contact has no email', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => null])->id]);
        ($this->as)($this->olga);

        ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => null]);
    });

    it('prefills the company billing email for a company-only invoice and sends to it', function () {
        $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex', 'billing_email' => 'billing@globex.fr']);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $globex->id, 'contact_id' => null]);
        ($this->as)($this->carl);

        $page = ($this->page)($invoice)
            ->mountAction('sendInvoice')
            ->assertActionDataSet([
                'recipient' => 'billing@globex.fr',
                'subject' => 'Invoice INV-2026-001 from Acme Studio',
                'message' => "Hello,\n\nPlease find attached invoice INV-2026-001.\n\nKind regards,\nCarl",
            ]);

        expect($page->instance()->getMountedAction()->getModalDescription())->toBe('The PDF of the invoice is attached. Replies go to your email address. You have 30 of 30 invoice emails left today across your paid organizations (resets at midnight UTC).');

        $page->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()->success()->title('Invoice sent')->body('It is on its way to billing@globex.fr.'));

        $ledger = OutboundEmail::forOrganization($this->acme->id)->sole();
        $activity = Activity::forOrganization($this->acme->id)->sole();

        expect($ledger->recipient_email)->toBe('billing@globex.fr')
            ->and($ledger->contact_id)->toBeNull()
            ->and($activity->company_id)->toBe($globex->id)
            ->and($activity->contact_id)->toBeNull()
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Sent);
    });

    it('keeps the contact email over the company billing email', function () {
        $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'billing_email' => 'billing@globex.fr']);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $globex->id]);
        ($this->as)($this->carl);

        ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => 'zoe@client.test']);
    });

    it('falls back to the billing email when the contact has no email', function () {
        $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'billing_email' => 'billing@globex.fr']);
        $noEmail = Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => null]);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $globex->id, 'contact_id' => $noEmail->id]);
        ($this->as)($this->carl);

        $page = ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => 'billing@globex.fr']);

        expect($page->instance()->getMountedAction()->getModalDescription())->toBe('The PDF of the invoice is attached. Replies go to your email address. You have 30 of 30 invoice emails left today across your paid organizations (resets at midnight UTC).');
    });

    it('still gives the billing email of a deleted billed company', function () {
        $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'billing_email' => 'billing@globex.fr']);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $globex->id, 'contact_id' => null]);
        $globex->delete();
        ($this->as)($this->carl);

        ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => 'billing@globex.fr']);
    });

    it('leaves To empty and says where to add a billing email when a billed company has none', function (bool $withContactWithoutEmail) {
        $initech = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Initech', 'billing_email' => null]);
        $contactId = $withContactWithoutEmail ? Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => null])->id : null;
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $initech->id, 'contact_id' => $contactId]);
        ($this->as)($this->carl);
        $before = ($this->snapshot)($invoice);

        $page = ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => null]);

        expect($page->instance()->getMountedAction()->getModalDescription())
            ->toBe('The PDF of the invoice is attached. Replies go to your email address. Add a billing email on the company to fill in the To field next time. You have 30 of 30 invoice emails left today across your paid organizations (resets at midnight UTC).');

        $page->setActionData(['recipient' => null] + sendInvoiceData())
            ->callMountedAction()
            ->assertHasActionErrors(['recipient' => 'required']);

        expect(($this->snapshot)($invoice))->toEqual($before);
    })->with([
        'no contact' => false,
        'a contact without email' => true,
    ]);

    it('puts the hint after the exchange-rate sentence for a foreign-currency draft', function () {
        $initech = Company::factory()->create(['organization_id' => $this->acme->id, 'billing_email' => null]);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $initech->id, 'contact_id' => null, 'currency' => Currency::Eur, 'exchange_rate' => null]);
        ($this->as)($this->carl);

        $page = ($this->page)($invoice)->mountAction('sendInvoice');

        expect($page->instance()->getMountedAction()->getModalDescription())
            ->toBe('The PDF of the invoice is attached. Replies go to your email address. The exchange rate is frozen once the invoice is sent. Add a billing email on the company to fill in the To field next time. You have 30 of 30 invoice emails left today across your paid organizations (resets at midnight UTC).');
    });

    it('has no hint when the contact has an email, even if the company has no billing email', function () {
        $initech = Company::factory()->create(['organization_id' => $this->acme->id, 'billing_email' => null]);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['company_id' => $initech->id]);
        ($this->as)($this->carl);

        $page = ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => 'zoe@client.test']);

        expect($page->instance()->getMountedAction()->getModalDescription())->toBe('The PDF of the invoice is attached. Replies go to your email address. You have 30 of 30 invoice emails left today across your paid organizations (resets at midnight UTC).');
    });

    it('has no hint for a contact-only invoice', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['contact_id' => Contact::factory()->create(['organization_id' => $this->acme->id, 'email' => null])->id]);
        ($this->as)($this->carl);

        $page = ($this->page)($invoice)->mountAction('sendInvoice');

        expect($page->instance()->getMountedAction()->getModalDescription())->toBe('The PDF of the invoice is attached. Replies go to your email address. You have 30 of 30 invoice emails left today across your paid organizations (resets at midnight UTC).');
    });

    it('puts the invoice deal on the activity and no company', function () {
        $deal = Deal::factory()->create(['organization_id' => $this->acme->id, 'contact_id' => $this->zoe->id, 'title' => 'Website redesign']);
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['deal_id' => $deal->id]);
        ($this->as)($this->olga);

        ($this->page)($invoice)->callAction('sendInvoice', sendInvoiceData())->assertHasNoActionErrors();

        $activity = Activity::forOrganization($this->acme->id)->sole();

        expect($activity->deal_id)->toBe($deal->id)
            ->and($activity->company_id)->toBeNull();
    });

    it('sends the invoice of a deleted billing contact without an activity', function () {
        $invoice = ($this->makeInvoice)();
        $this->zoe->delete();
        ($this->as)($this->olga);

        ($this->page)($invoice)->callAction('sendInvoice', sendInvoiceData('billing@client.test'))->assertHasNoActionErrors();

        expect(OutboundEmail::forOrganization($this->acme->id)->sole()->status)->toBe(OutboundEmailStatus::Sent)
            ->and(sentInvoiceMessages())->toHaveCount(1)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0);
    });

    it('resends without changing the status, each send with its own row and activity', function (InvoiceStatus $status) {
        $invoice = ($this->makeInvoice)($status);
        ($this->as)($this->olga);

        $page = ($this->page)($invoice);
        $page->callAction('sendInvoice', sendInvoiceData('billing@client.test'))->assertHasNoActionErrors();
        $page->callAction('sendInvoice', sendInvoiceData('billing@client.test'))->assertHasNoActionErrors();

        expect($invoice->fresh()->status)->toBe($status)
            ->and(OutboundEmail::forOrganization($this->acme->id)->count())->toBe(2)
            ->and(Activity::forOrganization($this->acme->id)->count())->toBe(2)
            ->and(sentInvoiceMessages())->toHaveCount(2);
    })->with([InvoiceStatus::Sent, InvoiceStatus::Partial, InvoiceStatus::Overdue, InvoiceStatus::Paid]);

    it('asks a foreign-currency draft for the rate and freezes it', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['currency' => Currency::Eur, 'exchange_rate' => null]);
        ($this->as)($this->olga);

        ($this->page)($invoice)->callAction('sendInvoice', sendInvoiceData() + ['exchange_rate' => '3.25'])->assertHasNoActionErrors();

        expect($invoice->fresh()->status)->toBe(InvoiceStatus::Sent)
            ->and($invoice->fresh()->exchange_rate)->toBe('3.25000000');
    });

    it('refuses a foreign-currency draft without a rate and writes nothing', function (?string $rate) {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Draft, ['currency' => Currency::Eur, 'exchange_rate' => null]);
        ($this->as)($this->olga);
        $before = ($this->snapshot)($invoice);

        ($this->page)($invoice)
            ->callAction('sendInvoice', sendInvoiceData() + ['exchange_rate' => $rate])
            ->assertHasActionErrors(['exchange_rate']);

        expect(($this->snapshot)($invoice))->toEqual($before)
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Draft);
    })->with([null, '', '0']);

    it('does not ask for a rate on a sent foreign-currency invoice and keeps its rate', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Sent, ['currency' => Currency::Eur, 'exchange_rate' => '3.1']);
        ($this->as)($this->olga);

        ($this->page)($invoice)->callAction('sendInvoice', sendInvoiceData())->assertHasNoActionErrors();

        expect($invoice->fresh()->exchange_rate)->toBe('3.10000000');
    });
});

describe('who sees Send', function () {
    it('shows it to the owner, admins and the creator only', function (string $who, bool $visible) {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->{$who});

        $page = ($this->page)($invoice);

        $visible ? $page->assertActionVisible('sendInvoice') : $page->assertActionHidden('sendInvoice');
    })->with([
        'owner' => ['olga', true],
        'admin' => ['ada', true],
        'creator' => ['carl', true],
        'other member' => ['mia', false],
        'viewer' => ['vic', false],
    ]);

    it('hides it on a cancelled invoice', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Cancelled);
        ($this->as)($this->olga);

        ($this->page)($invoice)->assertActionHidden('sendInvoice');
    });

    it('shows it on every other status', function (InvoiceStatus $status) {
        $invoice = ($this->makeInvoice)($status);
        ($this->as)($this->olga);

        ($this->page)($invoice)->assertActionVisible('sendInvoice');
    })->with([InvoiceStatus::Draft, InvoiceStatus::Sent, InvoiceStatus::Partial, InvoiceStatus::Overdue, InvoiceStatus::Paid]);
});

describe('refusals write nothing', function () {
    it('refuses', function (string $title, string $body, Closure $setup) {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->olga);
        $page = ($this->page)($invoice)->mountAction('sendInvoice');
        $setup($this, $invoice);
        $before = ($this->snapshot)($invoice);

        $page->setActionData(sendInvoiceData())->callMountedAction();

        $page->assertNotified(Notification::make()->danger()->title($title)->body($body));

        expect(($this->snapshot)($invoice))->toEqual($before)
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Draft)
            ->and(sentInvoiceMessages())->toBeEmpty();
    })->with([
        'total of 0' => ['Invoice not sent', 'This invoice has a total of 0. Add a priced line before sending it.', function ($test, Invoice $invoice) {
            $invoice->forceFill(['amount' => '0.00'])->save();
        }],
        'do not email' => ['Invoice not sent', 'zoe@client.test is marked "Do not email" on the contact Zoé Martin.', function ($test) {
            $test->zoe->update(['do_not_email' => true]);
        }],
        'do not email on a deleted contact' => ['Invoice not sent', 'zoe@client.test is marked "Do not email" on the contact Old Zoé.', function ($test) {
            $test->zoe->update(['email' => 'zoe.moved@client.test']);
            $old = Contact::factory()->create(['organization_id' => $test->acme->id, 'name' => 'Old Zoé', 'email' => 'zoe@client.test', 'do_not_email' => true]);
            $old->delete();
        }],
        'organization cap' => ['Too many invoice emails', 'Your organization has used its invoice emails for today. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', function ($test) {
            RateLimiter::increment('invoice-mails:2026-02-21:organization:'.$test->acme->id, 172800, 50);
        }],
        'user cap across organizations' => ['Too many invoice emails', 'You have used your 30 invoice emails for today across your paid organizations. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', function ($test) {
            RateLimiter::increment('invoice-mails:2026-02-21:user:'.$test->olga->id.':paid', 172800, 30);
        }],
        'global daily budget' => ['Too many invoice emails', 'The app has reached its email limit for today. Try again after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', function () {
            config(['mail.budget.daily' => 1]);
            RateLimiter::increment('mail-budget:daily:2026-02-21', 172800);
        }],
    ]);

    it('refuses a suppressed address typed in another case', function () {
        $invoice = ($this->makeInvoice)();
        $this->zoe->update(['do_not_email' => true]);
        ($this->as)($this->olga);
        $before = ($this->snapshot)($invoice);

        ($this->page)($invoice)
            ->callAction('sendInvoice', sendInvoiceData('ZOE@Client.test'))
            ->assertNotified(Notification::make()->danger()->title('Invoice not sent')->body('zoe@client.test is marked "Do not email" on the contact Zoé Martin.'));

        expect(($this->snapshot)($invoice))->toEqual($before);
    });

    it('does nothing for an invoice cancelled while the modal was open', function () {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->olga);
        $page = ($this->page)($invoice)->mountAction('sendInvoice');
        $invoice->forceFill(['status' => InvoiceStatus::Cancelled])->saveQuietly();
        $before = ($this->snapshot)($invoice);

        $page->setActionData(sendInvoiceData())->callMountedAction();

        expect(($this->snapshot)($invoice))->toEqual($before);
    });

    it('still refuses a cancelled invoice inside the send itself', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Cancelled);
        ($this->as)($this->olga);
        $page = ($this->page)($invoice);
        $before = ($this->snapshot)($invoice);

        (new ReflectionMethod(ViewInvoice::class, 'sendInvoice'))->invoke($page->instance(), sendInvoiceData());

        $page->assertNotified(Notification::make()->danger()->title('Invoice not sent')->body('This invoice is cancelled. Reopen it before sending it.'));
        expect(($this->snapshot)($invoice))->toEqual($before);
    });

    it('gives the counters back when queuing fails after they were counted', function () {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->olga);
        Invoice::updating(fn () => throw new RuntimeException('boom'));
        $before = ($this->snapshot)($invoice);

        expect(fn () => ($this->page)($invoice)->callAction('sendInvoice', sendInvoiceData()))->toThrow(RuntimeException::class);

        expect(($this->snapshot)($invoice))->toEqual($before)
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Draft);
    });
});

describe('form validation', function () {
    it('refuses', function (string $field, mixed $value) {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->olga);
        $before = ($this->snapshot)($invoice);

        ($this->page)($invoice)
            ->callAction('sendInvoice', [$field => $value] + sendInvoiceData())
            ->assertHasActionErrors([$field]);

        expect(($this->snapshot)($invoice))->toEqual($before);
    })->with([
        'empty recipient' => ['recipient', ''],
        'not an address' => ['recipient', 'not-an-address'],
        'two addresses' => ['recipient', 'zoe@client.test, eve@evil.test'],
        'display name' => ['recipient', 'Zoe <zoe@client.test>'],
        'recipient too long' => ['recipient', str_repeat('a', 250).'@client.test'],
        'empty subject' => ['subject', ''],
        'subject too long' => ['subject', str_repeat('a', 201)],
        'multi-line subject' => ['subject', "Invoice\nBcc: eve@evil.test"],
        'message too long' => ['message', str_repeat('a', 5001)],
    ]);

    it('names the one-address and one-line problems', function () {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->olga);

        $page = ($this->page)($invoice)->callAction('sendInvoice', ['recipient' => 'a@b.test; c@d.test', 'subject' => "A\r\nB"] + sendInvoiceData());

        expect($page->errors()->get('mountedActions.0.data.recipient'))->toContain('Enter one email address.')
            ->and($page->errors()->get('mountedActions.0.data.subject'))->toContain('The subject must be one line.');
    });

    it('accepts the longest subject and message', function () {
        $invoice = ($this->makeInvoice)();
        ($this->as)($this->olga);

        ($this->page)($invoice)
            ->callAction('sendInvoice', ['subject' => str_repeat('a', 200), 'message' => str_repeat('b', 5000)] + sendInvoiceData())
            ->assertHasNoActionErrors();

        expect(sentInvoiceMessages())->toHaveCount(1);
    });
});

describe('the daily limit shown in the window (FEAT-242)', function () {
    beforeEach(function () {
        Organization::query()->whereKey($this->acme->id)->update(['plan' => OrganizationPlan::Free->value]);
    });

    it('shows how many invoice emails are left on a free organization and counts nothing by opening', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Sent);
        ($this->as)($this->carl);

        $page = ($this->page)($invoice)->mountAction('sendInvoice');
        $action = $page->instance()->getMountedAction();

        expect($action->getModalDescription())->toBe('The PDF of the invoice is attached. Replies go to your email address. Your organization has 20 of 20 invoice emails left today (resets at midnight UTC).')
            ->and($action->getModalSubmitAction())->not->toBeNull()
            ->and($action->getModalCancelActionLabel())->toBe('Cancel')
            ->and((int) RateLimiter::attempts('invoice-mails:2026-02-21:organization:'.$this->acme->id))->toBe(0);
    });

    it('replaces the description and removes the submit button when none are left, keeping the fields', function (InvoiceStatus $status, string $advice) {
        $invoice = ($this->makeInvoice)($status);
        ($this->as)($this->carl);
        RateLimiter::increment('invoice-mails:2026-02-21:organization:'.$this->acme->id, 172800, 20);

        $page = ($this->page)($invoice)->mountAction('sendInvoice')->assertActionDataSet(['recipient' => 'zoe@client.test', 'subject' => 'Invoice INV-2026-001 from Acme Studio']);
        $action = $page->instance()->getMountedAction();

        expect($action->getModalDescription())->toBe('Your organization has used its invoice emails for today. You can send more after midnight UTC. '.$advice)
            ->and($action->getModalSubmitAction())->toBeNull()
            ->and($action->getModalCancelActionLabel())->toBe('Close');

        $page->callMountedAction()->assertNotified(Notification::make()->danger()->title('Too many invoice emails')->body('Your organization has used its invoice emails for today. You can send more after midnight UTC. '.$advice));

        expect(sentInvoiceMessages())->toBe([])
            ->and($invoice->fresh()->status)->toBe($status);
    })->with([
        'draft' => [InvoiceStatus::Draft, 'To send it now, use Download PDF, email it yourself, then click Mark as Sent.'],
        'sent' => [InvoiceStatus::Sent, 'To send it now, use Download PDF and email it yourself.'],
    ]);

    it('counts invoices apart from quotes: a spent quote count leaves invoices open', function () {
        $invoice = ($this->makeInvoice)(InvoiceStatus::Sent);
        ($this->as)($this->carl);
        RateLimiter::increment('quote-mails:2026-02-21:organization:'.$this->acme->id, 172800, 3);

        $page = ($this->page)($invoice)->mountAction('sendInvoice');

        expect($page->instance()->getMountedAction()->getModalDescription())->toEndWith('Your organization has 20 of 20 invoice emails left today (resets at midnight UTC).');
    });
});
