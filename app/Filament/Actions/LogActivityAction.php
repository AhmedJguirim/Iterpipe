<?php

namespace App\Filament\Actions;

use App\Enums\ActivityOutcome;
use App\Enums\ActivityType;
use App\Enums\CallResult;
use App\Enums\EmailDirection;
use App\Enums\MeetingResult;
use App\Filament\Resources\Deals\Schemas\DealForm;
use App\Filament\Support\AbilityCheck;
use App\Filament\Support\CompletedTask;
use App\Filament\Support\RecordKeyField;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Task;
use App\Services\Deals\DealCompany;
use App\Services\Deals\DealStageMover;
use App\Services\Deals\DefaultPipeline;
use App\Support\LocalTime;
use App\Support\MoneyLimit;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

final class LogActivityAction
{
    /**
     * Logs an activity on the action's record (a deal), linked to the deal's contact when it has a live one, otherwise to the deal only.
     */
    public static function forDeal(string $name = 'logActivity'): Action
    {
        return self::base($name)
            ->visible(fn (?Deal $record): bool => $record !== null)
            ->modalHeading(fn (?Deal $record): string => $record === null ? 'Log Activity' : "Log Activity — {$record->title}")
            ->modalDescription(fn (?Deal $record): ?string => $record === null
                ? null
                : ($record->contact === null ? 'No contact' : "Contact: {$record->contact->name}"))
            ->fillForm(fn (Deal $record): array => [
                'occurred_at' => now(),
                'type' => self::rememberedType(),
                'deal_id' => $record->getKey(),
            ])
            ->schema(function (?Deal $record): array {
                if ($record === null) {
                    return [];
                }

                $contactId = $record->contact?->getKey();

                if ($contactId === null) {
                    return self::fields(
                        self::dealSelect(fn (): array => Deal::query()
                            ->where('organization_id', $record->organization_id)
                            ->whereKey($record->getKey())
                            ->pluck('title', 'id')
                            ->all())
                            ->required(),
                        false,
                    );
                }

                return self::fields(
                    self::inlineDealCreate(
                        self::dealSelect(self::contactDeals($record->organization_id, $contactId))->required(),
                        $record->organization_id,
                        $contactId,
                    ),
                    false,
                );
            })
            ->action(fn (array $data, Deal $record, Component $livewire) => self::store(
                $data,
                $record->contact?->getKey(),
                $data['deal_id'],
                null,
                $livewire,
            ));
    }

    /**
     * Logs an activity on the action's record (a company), optionally also linked to one of the company's deals.
     */
    public static function forCompany(string $name = 'logActivity'): Action
    {
        return self::base($name)
            ->visible(fn (?Company $record): bool => $record !== null && ! $record->trashed())
            ->modalHeading(fn (?Company $record): string => $record === null ? 'Log Activity' : "Log Activity — {$record->name}")
            ->fillForm(fn (): array => ['occurred_at' => now(), 'type' => self::rememberedType()])
            ->schema(fn (?Company $record): array => $record === null ? [] : self::fields(
                self::dealSelect(fn (): array => Deal::query()
                    ->where('organization_id', $record->organization_id)
                    ->where('company_id', $record->getKey())
                    ->orderBy('title')
                    ->pluck('title', 'id')
                    ->all())
                    ->nullable(),
                false,
            ))
            ->action(fn (array $data, Company $record, Component $livewire) => self::store(
                $data,
                null,
                $data['deal_id'] ?? null,
                $record->getKey(),
                $livewire,
            ));
    }

    /**
     * Logs an activity on the action's record (a contact), optionally also linked to one of the contact's deals (or a deal created on the spot).
     */
    public static function forContact(string $name = 'logActivity'): Action
    {
        return self::forContactRecord($name, false);
    }

    /**
     * Logs an activity from a contacts table row with the compact form: type, date, call result, meeting result or email direction, notes and deal.
     */
    public static function forContactRow(string $name = 'logActivity'): Action
    {
        return self::forContactRecord($name, true)
            ->label('Log')
            ->color('gray');
    }

    /**
     * Logs what happened on a completed task (id in the `task` argument): on its live contact, otherwise on its deal only.
     * Nothing is written when the task's title or contact changed since the window was opened; the window then stays open.
     */
    public static function forCompletedTask(string $name = 'logTaskActivity'): Action
    {
        return self::base($name)
            ->label('Log what happened')
            ->visible(fn (array $arguments): bool => CompletedTask::canLogActivity(CompletedTask::find($arguments['task'] ?? null)))
            ->modalHeading('Log what happened')
            ->modalDescription(function (array $arguments): ?string {
                $task = CompletedTask::find($arguments['task'] ?? null);

                return match (true) {
                    $task === null => null,
                    $task->contact !== null => "Contact: {$task->contact->name}",
                    default => 'No contact',
                };
            })
            ->fillForm(function (array $arguments): array {
                $task = CompletedTask::find($arguments['task'] ?? null);

                return [
                    'opened_version' => $task === null ? null : CompletedTask::version($task),
                    'occurred_at' => now(),
                    'type' => $task?->type->activityType() ?? self::rememberedType(),
                    'subject' => $task?->title,
                    'deal_id' => self::completedTaskDealId($task),
                ];
            })
            ->schema(function (array $arguments): array {
                $task = CompletedTask::find($arguments['task'] ?? null);

                if (! CompletedTask::canLogActivity($task)) {
                    return [];
                }

                if ($task->contact === null) {
                    return [
                        Hidden::make('opened_version'),
                        ...self::fields(
                            self::dealSelect(fn (): array => [$task->deal->getKey() => $task->deal->title])->required(),
                            false,
                        ),
                    ];
                }

                return [
                    Hidden::make('opened_version'),
                    ...self::fields(
                        self::inlineDealCreate(
                            self::dealSelect(self::contactDeals($task->organization_id, $task->contact->getKey()))->nullable(),
                            $task->organization_id,
                            $task->contact->getKey(),
                        ),
                        false,
                    ),
                ];
            })
            ->action(function (array $data, array $arguments, Component $livewire, Action $action): void {
                $task = CompletedTask::find($arguments['task'] ?? null);
                $openedVersion = is_string($data['opened_version'] ?? null) ? $data['opened_version'] : '';

                $logged = $task === null ? null : DB::transaction(function () use ($task, $openedVersion, $data): ?Task {
                    $locked = CompletedTask::lockUnchanged($task, $openedVersion);

                    if ($locked !== null) {
                        self::createActivity($data, $locked->contact?->getKey(), $data['deal_id'] ?? null, null);
                    }

                    return $locked;
                });

                if ($logged === null) {
                    Notification::make()
                        ->title('Activity not logged')
                        ->body('The task or its contact was changed or deleted after you opened this window. To log it, use Log Activity on the page of the contact or the deal.')
                        ->warning()
                        ->send();

                    $action->halt();
                }

                self::notifyLogged($livewire, $logged);
            });
    }

    /**
     * The task's deal, unless the deal was since moved to another contact than the task's live one.
     */
    private static function completedTaskDealId(?Task $task): ?int
    {
        if ($task?->deal === null) {
            return null;
        }

        return $task->contact === null || $task->deal->contact_id === $task->contact_id ? $task->deal_id : null;
    }

    private static function forContactRecord(string $name, bool $compact): Action
    {
        return self::base($name)
            ->visible(fn (?Contact $record): bool => $record !== null && ! $record->trashed() && ! $record->isMerged() && ! $record->isErased())
            ->modalHeading(fn (?Contact $record): string => $record === null ? 'Log Activity' : "Log Activity — {$record->name}")
            ->fillForm(fn (): array => ['occurred_at' => now(), 'type' => self::rememberedType()])
            ->schema(fn (?Contact $record): array => $record === null ? [] : self::fields(
                self::inlineDealCreate(
                    self::dealSelect(self::contactDeals($record->organization_id, $record->getKey()))->nullable(),
                    $record->organization_id,
                    $record->getKey(),
                ),
                $compact,
            ))
            ->action(fn (array $data, Contact $record, Component $livewire) => self::store(
                $data,
                $record->getKey(),
                $data['deal_id'] ?? null,
                null,
                $livewire,
            ));
    }

    /**
     * The type of the current user's most recently logged activity (by creation, not by occurrence), or null when there is none or the stored value is not an ActivityType.
     * It is remembered per user across all of the user's organizations (PO, 2026-11-10), so the organization scope is dropped on purpose.
     */
    private static function rememberedType(): ?ActivityType
    {
        $userId = auth()->id();

        if ($userId === null) {
            return null;
        }

        $type = Activity::query()
            ->withoutGlobalScope('organization')
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->toBase()
            ->value('type');

        return is_string($type) ? ActivityType::tryFrom($type) : null;
    }

    private static function base(string $name): Action
    {
        return Action::make($name)
            ->authorize(AbilityCheck::for('create', Activity::class))
            ->label('Log Activity')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('primary')
            ->extraModalWindowAttributes(['class' => 'log-activity-window']);
    }

    /**
     * The fields of the Log Activity windows, also used by the edit window of the feeds (no deal select, no Email).
     *
     * @return array<int, Grid|TextInput|Textarea|Select>
     */
    public static function fields(?Select $dealSelect, bool $compact, bool $offersEmail = true): array
    {
        $typeAndDate = Grid::make(2)->schema([
            Select::make('type')
                ->options($offersEmail ? ActivityType::class : collect(ActivityType::cases())
                    ->reject(fn (ActivityType $type): bool => $type === ActivityType::Email)
                    ->mapWithKeys(fn (ActivityType $type): array => [$type->value => $type->getLabel()])
                    ->all())
                ->enum(ActivityType::class)
                ->required()
                ->live(),

            DateTimePicker::make('occurred_at')
                ->label('Date & Time')
                ->required()
                ->native(false)
                ->afterOrEqual(LocalTime::EARLIEST_FILTER_DATE)
                ->beforeOrEqual(LocalTime::LATEST_FILTER_DATE.' 23:59:59')
                ->validationMessages([
                    'after_or_equal' => 'Choose a later date.',
                    'before_or_equal' => 'Choose an earlier date.',
                ]),
        ]);

        $callResult = Select::make('call_result')
            ->label('Call result')
            ->options(CallResult::class)
            ->live()
            ->visible(fn (Get $get): bool => $get('type') === ActivityType::Call);

        $meetingResult = Select::make('meeting_result')
            ->label('Meeting result')
            ->options(MeetingResult::class)
            ->live()
            ->visible(fn (Get $get): bool => $get('type') === ActivityType::Meeting);

        $emailDirection = Select::make('email_direction')
            ->label('Direction')
            ->options(EmailDirection::class)
            ->visible(fn (Get $get): bool => $get('type') === ActivityType::Email);

        if ($compact) {
            return [
                $typeAndDate,
                $callResult,
                $meetingResult,
                $emailDirection,
                Textarea::make('notes')->rows(3),
                $dealSelect,
            ];
        }

        return [
            $typeAndDate,

            $callResult,

            $meetingResult,

            $emailDirection,

            TextInput::make('duration_minutes')
                ->label('Duration (minutes)')
                ->integer()
                ->minValue(1)
                ->maxValue(1440)
                ->suffix('min')
                ->visible(function (Get $get): bool {
                    $type = $get('type');

                    if ($type instanceof ActivityType) {
                        return $type->hasDuration();
                    }

                    return ActivityType::tryFrom($type ?? '')?->hasDuration() ?? false;
                }),

            TextInput::make('subject')
                ->maxLength(255),

            Textarea::make('notes')
                ->rows(3),

            Select::make('outcome')
                ->options(ActivityOutcome::class)
                ->visible(fn (Get $get): bool => match ($get('type')) {
                    ActivityType::Call => in_array($get('call_result'), [null, CallResult::Connected], true),
                    ActivityType::Meeting => in_array($get('meeting_result'), [null, MeetingResult::Held], true),
                    default => true,
                }),

            ...array_filter([$dealSelect]),
        ];
    }

    /**
     * @param  Closure(): array<int|string, string>  $options
     */
    private static function dealSelect(Closure $options): Select
    {
        return RecordKeyField::select('deal_id')
            ->label('Deal')
            ->options($options)
            ->searchable()
            ->preload();
    }

    /**
     * @return Closure(): array<int|string, string>
     */
    private static function contactDeals(int $organizationId, int $contactId): Closure
    {
        return fn (): array => Deal::query()
            ->where('organization_id', $organizationId)
            ->where('contact_id', $contactId)
            ->orderBy('title')
            ->pluck('title', 'id')
            ->all();
    }

    private static function inlineDealCreate(Select $select, int $organizationId, int $contactId): Select
    {
        return $select
            ->createOptionForm([
                TextInput::make('title')
                    ->required()
                    ->maxLength(255),
                DealForm::stageSelect(),
                TextInput::make('value')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(MoneyLimit::MAX)
                    ->nullable(),
                Textarea::make('deal_notes')
                    ->rows(3)
                    ->nullable(),
            ])
            ->createOptionAction(fn (Action $action): Action => $action->extraModalWindowAttributes(['class' => 'new-deal-window']))
            ->createOptionUsing(fn (array $data): int => Deal::create([
                'organization_id' => $organizationId,
                'contact_id' => $contactId,
                'company_id' => DealCompany::defaultIdFor($contactId),
                'title' => $data['title'],
                ...DealStageMover::attributesFor(DefaultPipeline::stageById($organizationId, $data['pipeline_stage_id'])),
                'value' => $data['value'] ?? null,
                'notes' => $data['deal_notes'] ?? null,
                'created_by' => auth()->id(),
                'owner_id' => auth()->id(),
            ])->getKey());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function store(array $data, ?int $contactId, ?int $dealId, ?int $companyId, Component $livewire): void
    {
        self::createActivity($data, $contactId, $dealId, $companyId);
        self::notifyLogged($livewire);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function createActivity(array $data, ?int $contactId, ?int $dealId, ?int $companyId): void
    {
        Activity::create([
            'contact_id' => $contactId,
            'deal_id' => $dealId,
            'company_id' => $companyId,
            'user_id' => auth()->id(),
            'type' => $data['type'],
            'occurred_at' => $data['occurred_at'],
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'subject' => $data['subject'] ?? null,
            'notes' => $data['notes'] ?? null,
            'outcome' => $data['outcome'] ?? null,
            'call_result' => $data['call_result'] ?? null,
            'meeting_result' => $data['meeting_result'] ?? null,
            'email_direction' => $data['email_direction'] ?? null,
        ]);
    }

    /**
     * Tells the user and the page that an activity was logged, offering the next task after a completed one.
     */
    private static function notifyLogged(Component $livewire, ?Task $completedTask = null): void
    {
        $canContinue = CompletedTask::canScheduleNext($completedTask);

        Notification::make()
            ->title('Activity logged')
            ->success()
            ->seconds($canContinue ? 10 : 6)
            ->actions($canContinue ? [CompletedTask::scheduleNextOffer($completedTask)] : [])
            ->send();

        $livewire->dispatch('activityLogged');
    }
}
