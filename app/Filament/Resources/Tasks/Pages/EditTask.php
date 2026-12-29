<?php

namespace App\Filament\Resources\Tasks\Pages;

use App\Enums\TaskStatus;
use App\Filament\Resources\Tasks\Schemas\TaskForm;
use App\Filament\Resources\Tasks\TaskResource;
use App\Filament\Support\CompletedTask;
use App\Filament\Support\Concerns\ContinuesCompletedTasks;
use App\Models\Task;
use App\Support\NotificationText;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * @method Task getRecord()
 */
class EditTask extends EditRecord
{
    use ContinuesCompletedTasks;

    protected static string $resource = TaskResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    /**
     * The fields of the task form. A save is refused when one of them changed in the database since the page read it.
     *
     * @var list<string>
     */
    private const array COMPARED = ['title', 'due_at', 'contact_id', 'deal_id', 'owner_id', 'type', 'priority', 'notes', 'status'];

    /**
     * One hash per compared field, of the stored value the form was last filled with. Server-owned: a browser update is refused.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $contentWhenOpened = [];

    protected function afterFill(): void
    {
        $this->contentWhenOpened = self::contentOf($this->getRecord());
    }

    /**
     * The Deal field is hidden without a contact, and a hidden field is not saved: clearing the contact must also clear the deal.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (blank($data['contact_id'] ?? null) && filled($this->getRecord()->contact_id)) {
            $data['deal_id'] = null;
        }

        return $data;
    }

    /**
     * Writes nothing, and says why, when the locked row no longer holds what the page was opened with (an erasure, a colleague,
     * another tab) or is gone. After a save, the hashes are renewed from the row while it is still locked.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $isSaved = DB::transaction(function () use ($record, $data): bool {
            $locked = Task::query()->whereKey($record->getKey())->lockForUpdate()->first();

            if ($locked === null || self::contentOf($locked) !== $this->contentWhenOpened) {
                return false;
            }

            parent::handleRecordUpdate($record, $data);
            $this->contentWhenOpened = self::contentOf($locked->refresh());

            return true;
        });

        if (! $isSaved) {
            Notification::make()
                ->title('Task not saved')
                ->body('It was changed or deleted after you opened this page. Reload the page to see the current version, then make your change again.')
                ->warning()
                ->send();

            throw new Halt;
        }

        return $record;
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('snooze1Day')
                    ->authorize('update')
                    ->label('+1 day')
                    ->action(function (): void {
                        $this->snoozeTask(1, 'Task snoozed for 1 day');
                    }),

                Action::make('snooze3Days')
                    ->authorize('update')
                    ->label('+3 days')
                    ->action(function (): void {
                        $this->snoozeTask(3, 'Task snoozed for 3 days');
                    }),

                Action::make('snooze1Week')
                    ->authorize('update')
                    ->label('+1 week')
                    ->action(function (): void {
                        $this->snoozeTask(7, 'Task snoozed for 1 week');
                    }),

                Action::make('snoozeCustom')
                    ->authorize('update')
                    ->label('Custom')
                    ->schema([TaskForm::snoozeDueAtPicker()])
                    ->extraModalWindowAttributes(['class' => 'snooze-window'])
                    ->action(function (array $data): void {
                        $this->getRecord()->update([
                            'due_at' => $data['due_at'],
                        ]);

                        $this->refreshField('due_at');

                        Notification::make()
                            ->title('Task rescheduled successfully')
                            ->success()
                            ->send();
                    }),
            ])
                ->label('Snooze')
                ->icon(Heroicon::OutlinedClock)
                ->color('gray')
                ->visible(fn (): bool => $this->getRecord()->status !== TaskStatus::Done),

            Action::make('markDone')
                ->authorize('update')
                ->label('Mark Done')
                ->icon(Heroicon::OutlinedCheck)
                ->color('success')
                ->visible(fn (): bool => $this->getRecord()->status !== TaskStatus::Done)
                ->action(function (): void {
                    CompletedTask::complete($this->getRecord());

                    $this->refreshField('status');
                }),

            DeleteAction::make()
                ->requiresConfirmation()
                ->modalHeading('Delete Task')
                ->modalDescription('Are you sure you want to delete this task? This action cannot be undone.')
                ->modalSubmitActionLabel('Yes, delete task'),
        ];
    }

    private function snoozeTask(int $days, string $message): void
    {
        $record = $this->getRecord();
        $baseDueDate = $record->due_at?->isFuture() ? $record->due_at->copy() : now();

        $record->update([
            'due_at' => $baseDueDate->addDays($days),
        ]);

        $this->refreshField('due_at');

        Notification::make()
            ->title(NotificationText::plain($message))
            ->success()
            ->send();
    }

    /**
     * Shows a field an action just wrote, and accepts its new value for the next save. The other fields keep the value
     * they were opened with, so a change made to them meanwhile is still refused.
     */
    private function refreshField(string $column): void
    {
        $this->refreshFormData([$column]);
        $this->contentWhenOpened[$column] = self::contentOf($this->getRecord())[$column];
    }

    /**
     * @return array<string, string>
     */
    private static function contentOf(Task $task): array
    {
        return collect(self::COMPARED)
            ->mapWithKeys(fn (string $column): array => [$column => hash('sha256', json_encode($task->getRawOriginal($column), JSON_THROW_ON_ERROR))])
            ->all();
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Task updated successfully';
    }
}
