<?php

use App\Enums\ActivityType;
use App\Enums\OrganizationRole;
use App\Enums\OutboundEmailKind;
use App\Enums\OutboundEmailStatus;
use App\Enums\QuoteStatus;
use App\Filament\Resources\Quotes\Actions\SendQuoteAction;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\Pages\ListQuotes;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use App\Support\Mail\EmailSuppression;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

const QUOTE_LEFT_PAID = 'You have 30 of 30 quote emails left today across your paid organizations (resets at midnight UTC).';

/**
 * FEAT-231: the "Send" action on View quote.
 */
function quoteSentMessages(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->values()
        ->all();
}

/**
 * @return array{recipient: string, subject: string, message: string}
 */
function sendQuoteData(string $recipient = 'zoe@client.test'): array
{
    return ['recipient' => $recipient, 'subject' => 'Quote Q-0001 from Acme Studio', 'message' => "Hello,\n\nHere it is."];
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00:00');
    Cache::flush();
    Repeater::fake();
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->paid()->timezone('UTC')->create(['name' => 'Acme Studio']);

    $this->member = function (OrganizationRole $role, string $name): User {
        $user = User::factory()->onboardingCompleted()->create(['name' => $name, 'email' => strtolower($name).'@example.com']);
        $this->acme->members()->attach($user, ['role' => $role->value]);

        return $user;
    };

    $this->olga = ($this->member)(OrganizationRole::Owner, 'Olga');
    $this->adam = ($this->member)(OrganizationRole::Admin, 'Adam');
    $this->mia = ($this->member)(OrganizationRole::Member, 'Mia');
    $this->max = ($this->member)(OrganizationRole::Member, 'Max');
    $this->vic = ($this->member)(OrganizationRole::Viewer, 'Vic');

    $this->actingAs($this->olga);
    Filament::setTenant($this->acme);

    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Client', 'email' => 'zoe@client.test']);

    $this->makeQuote = function (QuoteStatus $status = QuoteStatus::Draft, array $attributes = []): Quote {
        $quote = Quote::factory()->create($attributes + [
            'organization_id' => $this->acme->id,
            'contact_id' => $this->zoe->id,
            'created_by' => $this->mia->id,
            'quote_number' => 'Q-0001',
            'issued_at' => '2026-12-01',
            'valid_until' => '2027-01-09',
        ]);
        app(QuoteLines::class)->replace($quote, [invoiceLineState('Design', '2', '150.00')]);
        $quote->forceFill(['status' => $status])->save();

        return $quote->refresh();
    };

    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setTenant($this->acme);
    };

    $this->page = fn (Quote $quote) => Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $this->snapshot = fn (Quote $quote): array => [
        $quote->fresh()->status,
        OutboundEmail::forOrganization($this->acme->id)->count(),
        count(quoteSentMessages()),
        Activity::forOrganization($this->acme->id)->count(),
        (int) RateLimiter::attempts('quote-mails:2026-12-10:organization:'.$this->acme->id),
        (int) RateLimiter::attempts('quote-mails:2026-12-10:user:'.$this->adam->id.':paid'),
    ];
});

it('prefills the form, marks a Draft as Sent and queues one mail', function () {
    $quote = ($this->makeQuote)();
    ($this->as)($this->mia);

    $page = ($this->page)($quote)
        ->mountAction('sendQuote')
        ->assertActionDataSet([
            'recipient' => 'zoe@client.test',
            'subject' => 'Quote Q-0001 from Acme Studio',
            'message' => "Hello Zoé Client,\n\nPlease find attached quote Q-0001, valid until Jan 9, 2027.\n\nKind regards,\nMia",
        ]);

    expect($page->instance()->getMountedAction()->getModalDescription())
        ->toBe('The PDF of the quote is attached. Replies go to your email address. The quote is marked as sent. '.QUOTE_LEFT_PAID);

    $page->setActionData(sendQuoteData('Zoe@Client.test'))->callMountedAction()->assertHasNoActionErrors();

    $row = OutboundEmail::forOrganization($this->acme->id)->sole();
    $messages = quoteSentMessages();

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and($row->kind)->toBe(OutboundEmailKind::Quote)
        ->and($row->quote_id)->toBe($quote->id)
        ->and($row->invoice_id)->toBeNull()
        ->and($row->recipient_email)->toBe('zoe@client.test')
        ->and($row->contact_id)->toBe($this->zoe->id)
        ->and($row->sender_id)->toBe($this->mia->id)
        ->and($row->status)->toBe(OutboundEmailStatus::Sent)
        ->and($messages)->toHaveCount(1)
        ->and(collect($messages[0]->getTo())->map->getAddress()->all())->toBe(['zoe@client.test'])
        ->and($messages[0]->getFrom()[0]->getName())->toBe('Acme Studio')
        ->and($messages[0]->getReplyTo()[0]->getAddress())->toBe('mia@example.com')
        ->and($messages[0]->getAttachments())->toHaveCount(1)
        ->and($messages[0]->getAttachments()[0]->getFilename())->toBe('Q-0001.pdf')
        ->and($messages[0]->getAttachments()[0]->getMediaType().'/'.$messages[0]->getAttachments()[0]->getMediaSubtype())->toBe('application/pdf')
        ->and($messages[0]->getAttachments()[0]->getBody())->toStartWith('%PDF-')
        ->and($messages[0]->getHtmlBody())->toContain('Quote Q-0001 from Acme Studio is attached as a PDF.');

    $activity = Activity::forOrganization($this->acme->id)->sole();

    expect($activity->type)->toBe(ActivityType::Email)
        ->and($activity->contact_id)->toBe($this->zoe->id)
        ->and($activity->subject)->toBe('Quote Q-0001 sent by email')
        ->and($activity->notes)->toBe('Sent to zoe@client.test with the quote PDF attached.');

    $page->assertNotified(Notification::make()->success()->title('Quote sent')->body('It is on its way to zoe@client.test.'));
});

it('resends without changing the status, each send with its own row', function (QuoteStatus $status, bool $converted) {
    $quote = ($this->makeQuote)($status);

    if ($converted) {
        $quote->forceFill(['converted_at' => '2026-12-09 09:00:00'])->save();
    }

    ($this->as)($this->adam);

    $page = ($this->page)($quote);
    $page->callAction('sendQuote', sendQuoteData())->assertHasNoActionErrors();
    $page->callAction('sendQuote', sendQuoteData())->assertHasNoActionErrors();

    expect($quote->fresh()->status)->toBe($status)
        ->and(OutboundEmail::forOrganization($this->acme->id)->count())->toBe(2)
        ->and(quoteSentMessages())->toHaveCount(2);
})->with([
    'sent' => [QuoteStatus::Sent, false],
    'accepted' => [QuoteStatus::Accepted, false],
    'accepted and converted' => [QuoteStatus::Accepted, true],
]);

it('shows Send to the owner, admins and the creator only, and only on the View page', function (string $who, bool $visible) {
    $quote = ($this->makeQuote)();
    ($this->as)($this->{$who});

    $page = ($this->page)($quote);
    $visible ? $page->assertActionVisible('sendQuote') : $page->assertActionHidden('sendQuote');
})->with([
    'owner' => ['olga', true],
    'admin' => ['adam', true],
    'creator' => ['mia', true],
    'member who did not create it' => ['max', false],
    'viewer' => ['vic', false],
]);

it('hides Send on a Declined and an Expired quote', function (QuoteStatus $status) {
    $quote = ($this->makeQuote)($status);
    ($this->as)($this->olga);

    ($this->page)($quote)->assertActionHidden('sendQuote');
})->with([QuoteStatus::Declined, QuoteStatus::Expired]);

it('has no Send on the list or on the edit page', function () {
    $quote = ($this->makeQuote)();
    ($this->as)($this->olga);

    Livewire::test(EditQuote::class, ['record' => $quote->id])->assertActionDoesNotExist('sendQuote');
    Livewire::test(ListQuotes::class)->assertTableActionDoesNotExist('sendQuote');
});

describe('refusals write nothing and count nothing', function () {
    it('refuses', function (string $title, string $body, Closure $setup) {
        $quote = ($this->makeQuote)();
        ($this->as)($this->adam);
        $page = ($this->page)($quote)->mountAction('sendQuote');
        $setup($this, $quote);
        $before = ($this->snapshot)($quote);

        $page->setActionData(sendQuoteData())->callMountedAction();

        $page->assertNotified(Notification::make()->danger()->title($title)->body($body));

        expect(($this->snapshot)($quote))->toEqual($before)
            ->and($quote->fresh()->status)->toBe(QuoteStatus::Draft);
    })->with([
        'total of 0' => ['Quote not sent', 'This quote has a total of 0. Add a priced line before sending it.', function ($test, Quote $quote) {
            $quote->forceFill(['amount' => '0.00'])->save();
        }],
        'do not email' => ['Quote not sent', 'zoe@client.test is marked "Do not email" on the contact Zoé Client.', function ($test) {
            $test->zoe->update(['do_not_email' => true]);
        }],
        'user cap' => ['Too many quote emails', 'You have used your 30 quote emails for today across your paid organizations. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', function ($test) {
            RateLimiter::increment('quote-mails:2026-12-10:user:'.$test->adam->id.':paid', 172800, 30);
        }],
        'organization cap' => ['Too many quote emails', 'Your organization has used its quote emails for today. You can send more after midnight UTC. To send it now, use Download PDF, email it yourself, then click Mark as Sent.', function ($test) {
            RateLimiter::increment('quote-mails:2026-12-10:organization:'.$test->acme->id, 172800, 50);
        }],
    ]);

    it('refuses a quote that is no longer sendable inside the send itself, for the status it has now', function (QuoteStatus $status) {
        $quote = ($this->makeQuote)($status);
        ($this->as)($this->adam);
        $before = ($this->snapshot)($quote);

        (new ReflectionMethod(SendQuoteAction::class, 'send'))->invoke(null, $quote, sendQuoteData(), Action::make('sendQuote'));

        $component = sentFilamentNotifications();
        $notification = $component->last();

        expect($notification->getTitle())->toBe('Quote not sent')
            ->and($notification->getBody())->toBe('This quote is '.mb_strtolower($status->getLabel()).'. Move it back to Draft before sending it.')
            ->and(($this->snapshot)($quote))->toEqual($before);
    })->with([QuoteStatus::Declined, QuoteStatus::Expired]);

    it('uses the suppression refusal text of the contact', function () {
        $quote = ($this->makeQuote)();
        $this->zoe->update(['do_not_email' => true]);
        ($this->as)($this->adam);

        ($this->page)($quote)->callAction('sendQuote', sendQuoteData('ZOE@client.test'))
            ->assertNotified(Notification::make()->danger()->title('Quote not sent')->body(EmailSuppression::refusalMessage(EmailSuppression::suppressingContact($this->acme->id, 'zoe@client.test'))));
    });

    it('gives the counters back and writes nothing when a Draft was moved by someone else between the read and the lock', function () {
        $quote = ($this->makeQuote)();
        ($this->as)($this->adam);
        $page = ($this->page)($quote)->mountAction('sendQuote');
        $page->setActionData(sendQuoteData());
        $before = ($this->snapshot)($quote);
        $fired = false;
        $contactQueries = 0;

        DB::listen(function ($query) use ($quote, &$fired, &$contactQueries): void {
            if ($fired || ! str_contains($query->sql, 'from "contacts"') || ++$contactQueries < 2) {
                return;
            }

            $fired = true;
            DB::table('quotes')->where('id', $quote->id)->update(['status' => QuoteStatus::Sent->value]);
        });

        $page->callMountedAction();

        expect($fired)->toBeTrue();
        $page->assertNotified(Notification::make()->danger()->title('Quote not sent')->body('This quote was changed by someone else. Reload the page and try again.'));

        $after = ($this->snapshot)($quote);
        $before[0] = QuoteStatus::Sent;

        expect($after)->toEqual($before);
    });

    it('gives the counters back when queuing fails after they were counted', function () {
        $quote = ($this->makeQuote)();
        ($this->as)($this->adam);
        Quote::updating(fn () => throw new RuntimeException('boom'));
        $before = ($this->snapshot)($quote);

        expect(fn () => ($this->page)($quote)->callAction('sendQuote', sendQuoteData()))->toThrow(RuntimeException::class);

        expect(($this->snapshot)($quote))->toEqual($before);
    });
});

describe('form validation', function () {
    it('refuses', function (string $field, mixed $value) {
        $quote = ($this->makeQuote)();
        ($this->as)($this->adam);
        $before = ($this->snapshot)($quote);

        ($this->page)($quote)
            ->callAction('sendQuote', [$field => $value] + sendQuoteData())
            ->assertHasActionErrors([$field]);

        expect(($this->snapshot)($quote))->toEqual($before);
    })->with([
        'empty recipient' => ['recipient', ''],
        'two addresses' => ['recipient', 'zoe@client.test, eve@evil.test'],
        'display name' => ['recipient', 'Zoe <zoe@client.test>'],
        'empty subject' => ['subject', ''],
        'subject too long' => ['subject', str_repeat('a', 201)],
        'message too long' => ['message', str_repeat('a', 5001)],
    ]);

    it('names the one-address and one-line problems', function () {
        $quote = ($this->makeQuote)();
        ($this->as)($this->adam);

        $page = ($this->page)($quote)->callAction('sendQuote', ['recipient' => 'a@b.test, c@d.test', 'subject' => "A\r\nB"] + sendQuoteData());

        expect($page->errors()->get('mountedActions.0.data.recipient'))->toContain('Enter one email address.')
            ->and($page->errors()->get('mountedActions.0.data.subject'))->toContain('The subject must be one line.');
    });

    it('accepts the longest subject and message', function () {
        $quote = ($this->makeQuote)();
        ($this->as)($this->adam);

        ($this->page)($quote)
            ->callAction('sendQuote', ['subject' => str_repeat('a', 200), 'message' => str_repeat('b', 5000)] + sendQuoteData())
            ->assertHasNoActionErrors();

        expect(quoteSentMessages())->toHaveCount(1);
    });
});

describe('prefill', function () {
    it('uses the billing email of the company and no greeting name when there is no contact', function () {
        $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex', 'billing_email' => 'billing@globex.test']);
        $quote = ($this->makeQuote)(QuoteStatus::Sent, ['contact_id' => null, 'company_id' => $globex->id, 'quote_number' => 'Q-0002']);
        ($this->as)($this->olga);

        $page = ($this->page)($quote)->mountAction('sendQuote')->assertActionDataSet(['recipient' => 'billing@globex.test']);

        $page->assertActionDataSet(['message' => "Hello,\n\nPlease find attached quote Q-0002, valid until ".$quote->valid_until->format('M j, Y').".\n\nKind regards,\nOlga"]);
        expect($page->instance()->getMountedAction()->getModalDescription())
            ->toBe('The PDF of the quote is attached. Replies go to your email address. '.QUOTE_LEFT_PAID);
    });

    it('asks for a billing email when neither the contact nor the company has one', function () {
        $globex = Company::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Globex', 'billing_email' => null]);
        $quote = ($this->makeQuote)(QuoteStatus::Sent, ['contact_id' => null, 'company_id' => $globex->id, 'quote_number' => 'Q-0002']);
        ($this->as)($this->olga);

        $page = ($this->page)($quote)->mountAction('sendQuote')->assertActionDataSet(['recipient' => null]);

        expect($page->instance()->getMountedAction()->getModalDescription())
            ->toBe('The PDF of the quote is attached. Replies go to your email address. Add a billing email on the company to fill in the To field next time. '.QUOTE_LEFT_PAID);
    });
});
