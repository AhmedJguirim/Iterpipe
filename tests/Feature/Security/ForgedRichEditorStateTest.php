<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Support\GuardedRichEditor;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\OutboundEmail;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/*
 * FEAT-190: a forged state in a rich-text editor is refused and logged, never a 500 (app.debug on shows the 500).
 */

beforeEach(function () {
    config(['app.debug' => true]);
    $this->travelTo('2026-12-04 10:00:00');
    config(['mail.from.address' => 'no-reply@iterpipe.test']);

    $this->acme = Organization::factory()->timezone('UTC')->paid()->create(['name' => 'Acme Studio']);
    $this->mia = User::factory()->onboardingCompleted()->create(['name' => 'Mia Member', 'email' => 'mia@example.com']);
    $this->acme->members()->attach($this->mia, ['role' => OrganizationRole::Member->value]);
    $this->zoe = Contact::factory()->create(['organization_id' => $this->acme->id, 'name' => 'Zoé Martin', 'email' => 'zoe@client.test']);

    $this->actingAs($this->mia);
    Filament::setTenant($this->acme);

    $this->log = fakeSecurityLog();
    $this->forgedLines = fn (): array => collect(securityLogEntries($this->log))
        ->where('event', 'request.forged_value')
        ->where('context.guard', GuardedRichEditor::GUARD)
        ->values()
        ->all();
    $this->nothingWritten = function (): void {
        expect(OutboundEmail::withoutGlobalScopes()->count())->toBe(0)
            ->and(Activity::withoutGlobalScopes()->count())->toBe(0)
            ->and(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount(0);
    };
});

test('a forged message state is refused, logged once and writes nothing', function (mixed $forged) {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.message', $forged)
        ->set('mountedActions.0.data.subject', 'Hi')
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.message'))->toBe(['Write a message before sending.'])
        ->and(($this->forgedLines)())->toHaveCount(1);

    ($this->nothingWritten)();
})->with([
    'an integer' => 5,
    'true' => true,
    'a list that is no document' => [[1, 2]],
    'a float' => 1.5,
]);

test('a forged sub-key inside the document is refused the same way', function () {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.message.content', 5)
        ->set('mountedActions.0.data.subject', 'Hi')
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.message'))->toBe(['Write a message before sending.'])
        ->and(($this->forgedLines)())->toHaveCount(1);

    ($this->nothingWritten)();
});

test('a forged message state sent through a parent path is refused, logged once and writes nothing', function (string $path, mixed $forged) {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');
    $data = ['subject' => 'Hi', 'message' => $forged, 'cc_contact_ids' => []];

    $page->set($path, $path === 'mountedActions.0' ? ['name' => 'sendEmail', 'arguments' => [], 'context' => [], 'data' => $data] : $data)
        ->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.message'))->toBe(['Write a message before sending.'])
        ->and($page->get('mountedActions.0.data.message'))->toBeNull()
        ->and(($this->forgedLines)())->toHaveCount(1)
        ->and(json_encode(securityLogEntries($this->log)))->not->toContain('Hi');

    ($this->nothingWritten)();
})->with(['mountedActions.0.data', 'mountedActions.0'])->with([
    'an integer' => 5,
    'true' => true,
    'a list that is no document' => [[1, 2]],
    'content that is no list' => [['type' => 'doc', 'content' => 5]],
]);

test('a null message gets the field error through the field path and through a parent path, without a log line', function (string $path) {
    $page = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])->mountAction('sendEmail');

    $path === 'mountedActions.0.data.message'
        ? $page->set('mountedActions.0.data.subject', 'Hi')->set($path, null)
        : $page->set($path, ['subject' => 'Hi', 'message' => null, 'cc_contact_ids' => []]);

    $page->callMountedAction();

    expect($page->errors()->get('mountedActions.0.data.message'))->toBe(['Write a message before sending.'])
        ->and(($this->forgedLines)())->toBe([]);

    ($this->nothingWritten)();
})->with(['mountedActions.0.data.message', 'mountedActions.0.data']);

test('the log line carries the guard and the component, never the value', function () {
    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.message', 987654321);

    $lines = ($this->forgedLines)();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['component'])->toBeString()
        ->and(json_encode($lines))->not->toContain('987654321');
});

test('a readable state is not logged', function (mixed $state) {
    Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->set('mountedActions.0.data.message', $state);

    expect(($this->forgedLines)())->toBe([]);
})->with([
    'typed text' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]]]],
    'html' => '<p>Hello</p>',
    'null' => null,
]);

test('isReadable() tells what the editor can read', function (mixed $state, bool $readable) {
    $editor = Livewire::test(ViewContact::class, ['record' => $this->zoe->getRouteKey()])
        ->mountAction('sendEmail')
        ->instance()
        ->getSchema('mountedActionSchema0')
        ->getComponent('message');

    expect($editor)->toBeInstanceOf(GuardedRichEditor::class)
        ->and(GuardedRichEditor::isReadable($editor, $state))->toBe($readable);
})->with([
    'null' => [null, true],
    'html' => ['<p>Hi</p>', true],
    'document' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]]], true],
    'empty document' => [['type' => 'doc', 'content' => []], true],
    'integer' => [5, false],
    'bool' => [true, false],
    'list' => [[1, 2], false],
    'object' => [new stdClass, false],
    'content that is no list' => [['type' => 'doc', 'content' => 5], false],
    'paragraph content that is no list' => [['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => 5]]], false],
    'document without content' => [['type' => 'doc'], false],
]);
