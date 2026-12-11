<?php

use App\Enums\QuoteStatus;
use App\Exceptions\QuoteStatusRefused;
use App\Filament\Resources\Quotes\Pages\EditQuote;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuoteStatuses;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

const QUOTE_STATUS_ACTIONS = ['markAsSent', 'markAsAccepted', 'markAsDeclined', 'markAsExpired', 'backToDraft'];
const QUOTE_CHANGED_MESSAGE = 'This quote was changed by someone else. Reload the page and try again.';

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00:00');
    Repeater::fake();

    $this->owner = User::factory()->onboardingCompleted()->withPersonalOrganization()->create();
    $this->org = $this->owner->personalOrganization();
    $this->actingAs($this->owner);
    Filament::setTenant($this->org);

    $this->jane = Contact::factory()->create(['organization_id' => $this->org->id, 'name' => 'Jane Roe']);
    $this->makeQuote = function (QuoteStatus $status = QuoteStatus::Draft, array $attributes = []): Quote {
        $quote = Quote::factory()->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->jane->id,
            'quote_number' => 'Q-2026-001',
            'created_by' => $this->owner->id,
            'notes' => 'Keep',
            'issued_at' => '2026-12-01',
            'valid_until' => '2026-12-31',
            ...$attributes,
        ]);
        app(QuoteLines::class)->replace($quote, [invoiceLineState('A', '1', '100.00')]);
        $quote->forceFill(['status' => $status])->save();

        return $quote->refresh();
    };
    $this->lastNotification = function () {
        $component = sentFilamentNotifications();

        return $component->last();
    };
});

test('the status map allows exactly the decided moves', function (QuoteStatus $from, QuoteStatus $to, bool $allowed) {
    expect($from->canMoveTo($to))->toBe($allowed);
})->with(function () {
    $allowed = [
        'draft' => ['sent'],
        'sent' => ['accepted', 'declined', 'expired', 'draft'],
        'accepted' => ['declined', 'draft'],
        'declined' => ['accepted', 'draft'],
        'expired' => ['accepted', 'declined', 'draft'],
    ];

    foreach (QuoteStatus::cases() as $from) {
        foreach (QuoteStatus::cases() as $to) {
            yield "{$from->value} to {$to->value}" => [$from, $to, in_array($to->value, $allowed[$from->value], true)];
        }
    }
});

test('the service moves the quote and changes nothing else', function (QuoteStatus $from, QuoteStatus $to) {
    $quote = ($this->makeQuote)($from);
    $raw = fn (Quote $quote): array => collect(['issued_at', 'valid_until', 'amount', 'tax_total', 'notes'])
        ->map(fn (string $column): ?string => $quote->getRawOriginal($column))
        ->all();
    $before = $raw($quote);

    app(QuoteStatuses::class)->change($quote, $to);

    $stored = Quote::query()->findOrFail($quote->id);

    expect($stored->status)->toBe($to)
        ->and($quote->status)->toBe($to)
        ->and($raw($stored))->toBe($before)
        ->and($stored->lines()->pluck('description')->all())->toBe(['A'])
        ->and($stored->lines()->sole()->line_total)->toBe('100.00');
})->with([
    'draft to sent' => [QuoteStatus::Draft, QuoteStatus::Sent],
    'sent to accepted' => [QuoteStatus::Sent, QuoteStatus::Accepted],
    'sent to expired' => [QuoteStatus::Sent, QuoteStatus::Expired],
    'accepted to draft' => [QuoteStatus::Accepted, QuoteStatus::Draft],
    'expired to declined' => [QuoteStatus::Expired, QuoteStatus::Declined],
]);

test('a move outside the map is refused and writes nothing', function (QuoteStatus $from, QuoteStatus $to) {
    $quote = ($this->makeQuote)($from);
    $updatedAt = $quote->updated_at;

    expect(fn () => app(QuoteStatuses::class)->change($quote, $to))
        ->toThrow(QuoteStatusRefused::class, QUOTE_CHANGED_MESSAGE);

    expect($quote->fresh()->status)->toBe($from)
        ->and($quote->fresh()->updated_at->equalTo($updatedAt))->toBeTrue();
})->with([
    'draft to accepted' => [QuoteStatus::Draft, QuoteStatus::Accepted],
    'sent to sent' => [QuoteStatus::Sent, QuoteStatus::Sent],
    'accepted to expired' => [QuoteStatus::Accepted, QuoteStatus::Expired],
    'declined to expired' => [QuoteStatus::Declined, QuoteStatus::Expired],
]);

test('a converted quote is frozen', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Accepted);
    $quote->forceFill(['converted_at' => '2026-12-08 09:00:00'])->save();

    expect(fn () => app(QuoteStatuses::class)->change($quote->refresh(), QuoteStatus::Draft))
        ->toThrow(QuoteStatusRefused::class, "This quote was converted to an invoice, so its status can't change.");

    expect($quote->fresh()->status)->toBe(QuoteStatus::Accepted);

    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    foreach (QUOTE_STATUS_ACTIONS as $action) {
        $page->assertActionHidden($action);
    }
});

test('a quote converted after it was read is refused on the locked row', function () {
    $stale = ($this->makeQuote)(QuoteStatus::Accepted);
    DB::table('quotes')->where('id', $stale->id)->update(['converted_at' => '2026-12-08 09:00:00']);

    expect(fn () => app(QuoteStatuses::class)->change($stale, QuoteStatus::Draft))
        ->toThrow(QuoteStatusRefused::class, "This quote was converted to an invoice, so its status can't change.");

    expect(Quote::query()->findOrFail($stale->id)->status)->toBe(QuoteStatus::Accepted);
});

test('a stale quote is refused even when the move would be allowed from the new status', function () {
    $stale = ($this->makeQuote)(QuoteStatus::Sent);
    DB::table('quotes')->where('id', $stale->id)->update(['status' => QuoteStatus::Declined->value]);

    expect(fn () => app(QuoteStatuses::class)->change($stale, QuoteStatus::Accepted))
        ->toThrow(QuoteStatusRefused::class, QUOTE_CHANGED_MESSAGE);

    expect(Quote::query()->findOrFail($stale->id)->status)->toBe(QuoteStatus::Declined);
});

test('the lock is taken before the status is written', function () {
    $quote = ($this->makeQuote)();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(QuoteStatuses::class)->change($quote, QuoteStatus::Sent);

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "quotes"') && str_contains($sql, 'for update'));
    $write = collect($queries)->search(fn (string $sql): bool => str_starts_with($sql, 'update "quotes"'));

    expect($lock)->not->toBeFalse()
        ->and($write)->not->toBeFalse()
        ->and($lock)->toBeLessThan($write);
});

test('a quote of another organization is not reachable through the service', function () {
    $foreign = Quote::factory()->create([
        'organization_id' => Organization::factory()->create()->id,
        'status' => QuoteStatus::Sent,
    ]);

    expect(fn () => app(QuoteStatuses::class)->change($foreign, QuoteStatus::Accepted))
        ->toThrow(ModelNotFoundException::class);

    expect(Quote::query()->withoutGlobalScopes()->findOrFail($foreign->id)->status)->toBe(QuoteStatus::Sent);
});

test('the header actions shown for each status', function (QuoteStatus $status, array $visible) {
    $quote = ($this->makeQuote)($status);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    foreach (QUOTE_STATUS_ACTIONS as $action) {
        in_array($action, $visible, true) ? $page->assertActionVisible($action) : $page->assertActionHidden($action);
    }
})->with([
    'draft' => [QuoteStatus::Draft, ['markAsSent']],
    'sent' => [QuoteStatus::Sent, ['markAsAccepted', 'markAsDeclined', 'markAsExpired', 'backToDraft']],
    'accepted' => [QuoteStatus::Accepted, ['markAsDeclined', 'backToDraft']],
    'declined' => [QuoteStatus::Declined, ['markAsAccepted', 'backToDraft']],
    'expired' => [QuoteStatus::Expired, ['markAsAccepted', 'markAsDeclined', 'backToDraft']],
]);

test('a draft quote is marked as sent from the view page', function () {
    $quote = ($this->makeQuote)();

    Livewire::test(ViewQuote::class, ['record' => $quote->id])
        ->callAction('markAsSent')
        ->assertRedirect(QuoteResource::getUrl('view', ['record' => $quote]));

    expect($quote->fresh()->status)->toBe(QuoteStatus::Sent)
        ->and(($this->lastNotification)()->getTitle())->toBe('Quote marked as sent');

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->assertFormFieldDisabled('lines')
        ->assertSee("The lines can't change once the quote is sent.");
});

test('each action applies its own status and title', function (string $action, QuoteStatus $from, QuoteStatus $to, string $title) {
    $quote = ($this->makeQuote)($from);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction($action);

    expect($quote->fresh()->status)->toBe($to)
        ->and(($this->lastNotification)()->getTitle())->toBe($title);
})->with([
    'accepted' => ['markAsAccepted', QuoteStatus::Sent, QuoteStatus::Accepted, 'Quote marked as accepted'],
    'declined' => ['markAsDeclined', QuoteStatus::Sent, QuoteStatus::Declined, 'Quote marked as declined'],
    'expired' => ['markAsExpired', QuoteStatus::Sent, QuoteStatus::Expired, 'Quote marked as expired'],
    'draft' => ['backToDraft', QuoteStatus::Sent, QuoteStatus::Draft, 'Quote moved back to Draft'],
]);

test('back to draft unlocks the lines again', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Accepted);

    Livewire::test(ViewQuote::class, ['record' => $quote->id])->callAction('backToDraft');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft)
        ->and(($this->lastNotification)()->getTitle())->toBe('Quote moved back to Draft');

    Livewire::test(EditQuote::class, ['record' => $quote->id])
        ->fillForm(['lines' => [invoiceLineState('B', '2', '10.00')]])
        ->call('save')
        ->assertHasNoFormErrors();

    $quote->refresh();

    expect($quote->lines()->pluck('description')->all())->toBe(['B'])
        ->and($quote->amount)->toBe('20.00');
});

test('a refusal from the service is shown as a message on the page', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Sent);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id]);

    $this->mock(QuoteStatuses::class, fn ($mock) => $mock->shouldReceive('change')->andThrow(new QuoteStatusRefused(QUOTE_CHANGED_MESSAGE)));

    $page->callAction('markAsAccepted')->assertNoRedirect();

    $notification = ($this->lastNotification)();

    expect($notification->getTitle())->toBe('Status not changed')
        ->and($notification->getBody())->toBe(QUOTE_CHANGED_MESSAGE)
        ->and($quote->fresh()->status)->toBe(QuoteStatus::Sent);
});

test('a status move made invalid under an open confirm modal is not applied', function () {
    $quote = ($this->makeQuote)(QuoteStatus::Sent);
    $page = Livewire::test(ViewQuote::class, ['record' => $quote->id])->mountAction('markAsAccepted');

    DB::table('quotes')->where('id', $quote->id)->update(['status' => QuoteStatus::Draft->value]);

    $page->call('callMountedAction');

    expect($quote->fresh()->status)->toBe(QuoteStatus::Draft);
});
