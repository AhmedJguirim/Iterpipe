<?php

use App\Enums\DealStatus;
use App\Enums\OrganizationRole;
use App\Enums\QuoteStatus;
use App\Enums\TaskType;
use App\Filament\Resources\Contacts\Pages\ViewContact;
use App\Filament\Resources\Deals\Pages\CreateDeal;
use App\Filament\Resources\Deals\Pages\DealPipeline;
use App\Filament\Resources\Deals\Pages\EditDeal;
use App\Filament\Resources\Deals\Pages\ViewDeal;
use App\Filament\Resources\PipelineStages\Pages\ManagePipelineStages;
use App\Filament\Resources\Quotes\Pages\ViewQuote;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\PipelineStage;
use App\Models\Quote;
use App\Models\Task;
use App\Models\User;
use App\Services\Quotes\QuoteLines;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * FEAT-284: the person whose action created a stage's task is told, in the panel and only after the commit.
 */
beforeEach(function () {
    $this->travelTo('2026-12-29 10:00:00');
    Repeater::fake();

    $this->stage = fn (string $name): PipelineStage => pipelineStageNamed($this->org->id, $name)->refresh();
    $this->giveTask = fn (string $stage) => ($this->stage)($stage)->update(['task_title' => 'Send the proposal', 'task_type' => TaskType::Email, 'task_due_in_days' => 2]);

    /**
     * Olivia's organization with Sam as a member, the deal "Engine" of Sam in "Lead" and the task of "Proposal Sent".
     */
    $this->setUpWorkspace = function (): void {
        $this->olivia = User::factory()->onboardingCompleted()->withPersonalOrganization()->create(['name' => 'Olivia Owner']);
        $this->org = $this->olivia->personalOrganization();
        $this->org->forceFill(['timezone' => 'Europe/Paris'])->save();
        $this->sam = User::factory()->onboardingCompleted()->create(['name' => 'Sam']);
        $this->org->members()->attach($this->sam, ['role' => OrganizationRole::Member->value]);
        $this->actingAs($this->olivia);
        Filament::setTenant($this->org);

        $this->contact = Contact::factory()->create(['organization_id' => $this->org->id]);
        $this->engine = Deal::factory()->inStage('Lead')->create([
            'organization_id' => $this->org->id,
            'contact_id' => $this->contact->id,
            'title' => 'Engine',
            'owner_id' => $this->sam->id,
            'created_by' => $this->olivia->id,
        ]);
        ($this->giveTask)('Proposal Sent');
    };

    $this->drag = fn (string $stage) => Livewire::test(DealPipeline::class)
        ->call('moveCard', (string) $this->engine->id, (string) ($this->stage)($stage)->id);

    /**
     * @return array<int, string>
     */
    $this->titles = fn (): array => sentFilamentNotifications()->map(fn ($notification): string => (string) $notification->getTitle())->sort()->values()->all();

    /**
     * @return Collection<int, array<string, mixed>>
     */
    $this->stageTaskMessages = fn (): Collection => collect(sentFilamentNotificationData())->where('title', 'Task created automatically')->values();

    $this->drawer = fn (string $action) => Livewire::test(DealPipeline::class)
        ->call('mountAction', 'openDeal', [], ['recordKey' => (string) $this->engine->id])
        ->call('mountAction', $action, [], ['recordKey' => (string) $this->engine->id])
        ->fillForm(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id])
        ->call('callMountedAction')
        ->assertHasNoFormErrors();

    $this->inlineData = fn (): array => ['title' => 'Inline deal', 'pipeline_stage_id' => ($this->stage)('Proposal Sent')->id];
});

afterEach(function () {
    $this->travelBack();
});

it('tells who the task of a dragged card is for and when it is due', function () {
    ($this->setUpWorkspace)();

    ($this->drag)('Proposal Sent');

    $messages = sentFilamentNotificationData();

    expect($messages)->toHaveCount(1)
        ->and($messages[0]['title'])->toBe('Task created automatically')
        ->and($messages[0]['body'])->toBe('"Send the proposal" is due Dec 31, 2026 11:00 AM and is assigned to Sam.')
        ->and($messages[0]['status'])->toBe('success')
        ->and($messages[0]['actions'])->toBe([]);
});

it('words the assignee for the reader', function (string $owner, string $ending) {
    ($this->setUpWorkspace)();
    $this->engine->update(['owner_id' => $owner === 'reader' ? $this->olivia->id : null]);
    sentFilamentNotificationData();

    ($this->drag)('Proposal Sent');

    expect(($this->stageTaskMessages)()->sole()['body'])->toBe('"Send the proposal" is due Dec 31, 2026 11:00 AM '.$ending);
})->with([
    'the reader' => ['reader', 'and is assigned to you.'],
    'nobody' => ['nobody', 'and is not assigned to anyone.'],
]);

it('tells it once, next to the usual message, whatever the way in', function (Closure $use, array $usual) {
    ($this->setUpWorkspace)();

    Closure::bind($use, $this)();

    $titles = ($this->titles)();
    $expected = collect([...$usual, 'Task created automatically'])->sort()->values()->all();

    expect($titles)->toBe($expected)
        ->and(Task::query()->count())->toBe(1);
})->with([
    'move stage in the board drawer' => [
        function () {
            ($this->drawer)('moveStage');
        },
        ['Deal moved to Proposal Sent'],
    ],
    'edit in the board drawer' => [
        function () {
            ($this->drawer)('editDeal');
        },
        ['Saved'],
    ],
    'new deal on the board' => [
        function () {
            Livewire::test(DealPipeline::class)->callAction('create', ($this->inlineData)())->assertHasNoFormErrors();
        },
        ['Deal created successfully'],
    ],
    'deal create page' => [
        function () {
            Livewire::test(CreateDeal::class)->fillForm(($this->inlineData)())->call('create')->assertHasNoFormErrors();
        },
        ['Deal created successfully'],
    ],
    'create and create another' => [
        function () {
            Livewire::test(CreateDeal::class)->fillForm(($this->inlineData)())->call('create', true)->assertHasNoFormErrors();
        },
        ['Deal created successfully'],
    ],
    'deal edit page' => [
        function () {
            Livewire::test(EditDeal::class, ['record' => $this->engine->id])
                ->fillForm(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id])
                ->call('save')
                ->assertHasNoFormErrors();
        },
        ['Saved'],
    ],
    'move to won' => [
        function () {
            ($this->giveTask)('Won');
            Livewire::test(ViewDeal::class, ['record' => $this->engine->id])->callAction('moveToWon');
        },
        ['Deal moved to Won'],
    ],
    'move to lost' => [
        function () {
            ($this->giveTask)('Lost');
            Livewire::test(ViewDeal::class, ['record' => $this->engine->id])->callAction('moveToLost');
        },
        ['Deal moved to Lost'],
    ],
    'new deal inside the task create page' => [
        function () {
            Livewire::test(CreateTask::class)
                ->fillForm(['contact_id' => $this->contact->id])
                ->callAction(TestAction::make('createOption')->schemaComponent('deal_id'), data: ($this->inlineData)())
                ->assertHasNoActionErrors();
        },
        [],
    ],
    'new deal inside quick task' => [
        function () {
            Livewire::test(ViewContact::class, ['record' => $this->contact->id])
                ->mountAction('quickTask')
                ->callAction(TestAction::make('createOption')->schemaComponent('deal_id'), data: ($this->inlineData)())
                ->assertHasNoActionErrors();
        },
        [],
    ],
    'new deal inside log activity' => [
        function () {
            Livewire::test(ViewContact::class, ['record' => $this->contact->id])
                ->callAction([TestAction::make('logActivity'), TestAction::make('createOption')->schemaComponent('deal_id')], data: ($this->inlineData)())
                ->assertHasNoActionErrors();
        },
        [],
    ],
    'converting a quote with mark deal as won' => [
        function () {
            ($this->giveTask)('Won');
            $quote = Quote::factory()->create([
                'organization_id' => $this->org->id,
                'contact_id' => $this->contact->id,
                'deal_id' => $this->engine->id,
                'created_by' => $this->olivia->id,
            ]);
            app(QuoteLines::class)->replace($quote, [invoiceLineState('Design', '2', '50.00', '19')]);
            $quote->forceFill(['status' => QuoteStatus::Accepted])->save();
            sentFilamentNotificationData();

            Livewire::test(ViewQuote::class, ['record' => $quote->id])
                ->mountAction('convertToInvoice')
                ->callMountedAction()
                ->assertHasNoActionErrors();

            expect($this->engine->fresh()->status)->toBe(DealStatus::Won);
        },
        ['Invoice created'],
    ],
]);

it('says nothing when the stage has no task', function () {
    ($this->setUpWorkspace)();

    ($this->drag)('Negotiating');

    expect($this->engine->fresh()->pipeline_stage_id)->toBe(($this->stage)('Negotiating')->id)
        ->and(sentFilamentNotificationData())->toBe([]);
});

it('says nothing when a card is reordered inside its column', function () {
    ($this->setUpWorkspace)();
    $other = Deal::factory()->inStage('Lead')->create(['organization_id' => $this->org->id, 'position' => '5000.0000000000']);
    ($this->giveTask)('Lead');
    sentFilamentNotificationData();
    $before = $this->engine->fresh()->position;

    Livewire::test(DealPipeline::class)
        ->call('moveCard', (string) $this->engine->id, (string) ($this->stage)('Lead')->id, (string) $other->id);

    expect($this->engine->fresh()->position)->not->toBe($before)
        ->and(Task::query()->count())->toBe(0)
        ->and(sentFilamentNotificationData())->toBe([]);
});

it('says only saved when the edit page changes the title alone', function () {
    ($this->setUpWorkspace)();

    Livewire::test(EditDeal::class, ['record' => $this->engine->id])
        ->fillForm(['title' => 'Engine v2'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(($this->titles)())->toBe(['Saved']);
});

it('says nothing while the earlier task of the stage is still open', function () {
    ($this->setUpWorkspace)();
    ($this->drag)('Proposal Sent');
    ($this->drag)('Lead');
    sentFilamentNotificationData();

    ($this->drag)('Proposal Sent');

    expect($this->engine->fresh()->pipeline_stage_id)->toBe(($this->stage)('Proposal Sent')->id)
        ->and(sentFilamentNotificationData())->toBe([])
        ->and(Task::query()->count())->toBe(1);
});

it('waits for the move to be saved, and says nothing when it is rolled back', function () {
    ($this->setUpWorkspace)();
    ($this->giveTask)('Won');
    $armed = true;
    $sentBeforeRollback = null;

    Deal::saving(function (Deal $saving) use (&$armed, &$sentBeforeRollback): void {
        if ($armed && $saving->status === DealStatus::Won) {
            expect(Task::query()->count())->toBe(1);
            $sentBeforeRollback = sentFilamentNotificationData();

            throw new RuntimeException('Boom');
        }
    });

    try {
        expect(fn () => ($this->drag)('Won'))->toThrow(RuntimeException::class, 'Boom');
    } finally {
        $armed = false;
    }

    expect($sentBeforeRollback)->toBe([])
        ->and(sentFilamentNotificationData())->toBe([])
        ->and($this->engine->fresh()->pipeline_stage_id)->toBe(($this->stage)('Lead')->id)
        ->and(Task::query()->count())->toBe(0);
});

/**
 * Outside the test's transaction, with Laravel's own transactions manager: the one of the test treats the first
 * transaction specially.
 */
it('follows the real commit and rollback of the move', function () {
    DB::rollBack();

    try {
        $manager = new DatabaseTransactionsManager;
        app()->instance('db.transactions', $manager);
        DB::connection()->setTransactionManager($manager);
        ($this->setUpWorkspace)();
        ($this->giveTask)('Won');
        sentFilamentNotificationData();
        $armed = true;
        $levels = [];
        $sentBeforeCommit = [];

        Deal::saving(function (Deal $saving) use (&$armed, &$levels, &$sentBeforeCommit): void {
            if ($saving->status === DealStatus::Won) {
                $levels[] = DB::transactionLevel();
                $sentBeforeCommit = [...$sentBeforeCommit, ...sentFilamentNotificationData()];

                if ($armed) {
                    throw new RuntimeException('Boom');
                }
            }
        });

        expect(fn () => ($this->drag)('Won'))->toThrow(RuntimeException::class, 'Boom')
            ->and(sentFilamentNotificationData())->toBe([])
            ->and(Task::query()->count())->toBe(0);

        $armed = false;
        ($this->drag)('Won');

        expect($levels)->toBe([1, 1])
            ->and($sentBeforeCommit)->toBe([])
            ->and(DB::transactionLevel())->toBe(0)
            ->and(($this->stageTaskMessages)())->toHaveCount(1)
            ->and(Task::query()->count())->toBe(1);
    } finally {
        RefreshDatabaseState::$migrated = false;
        DB::beginTransaction();
    }
});

it('says nothing outside a page', function () {
    ($this->setUpWorkspace)();

    $this->engine->update(['pipeline_stage_id' => ($this->stage)('Proposal Sent')->id]);

    expect(Task::query()->count())->toBe(1)
        ->and(sentFilamentNotificationData())->toBe([]);
});

it('says nothing when a deleted stage moves its deals to a stage with a task', function () {
    ($this->setUpWorkspace)();
    $this->engine->update(['pipeline_stage_id' => ($this->stage)('Discovery')->id]);
    sentFilamentNotificationData();

    Livewire::test(ManagePipelineStages::class)->callAction(
        TestAction::make(DeleteAction::class)->table(($this->stage)('Discovery')),
        ['target_stage_id' => ($this->stage)('Proposal Sent')->id],
    )->assertHasNoActionErrors();

    expect($this->engine->fresh()->pipeline_stage_id)->toBe(($this->stage)('Proposal Sent')->id)
        ->and(Task::query()->count())->toBe(0)
        ->and(($this->titles)())->not->toContain('Task created automatically');
});
