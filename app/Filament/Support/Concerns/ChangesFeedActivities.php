<?php

namespace App\Filament\Support\Concerns;

use App\Filament\Actions\LogActivityAction;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Activity;
use App\Services\Activities\ActivityChanges;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The Edit and Delete windows of the contact, deal and company activity feeds (used with FiltersActivityFeed).
 */
trait ChangesFeedActivities
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /**
     * Every activity the feed lists, before its filters.
     *
     * @return Builder<Activity>
     */
    abstract protected function feedQuery(): Builder;

    public function editActivityAction(): Action
    {
        return $this->feedActivityAction('editActivity', 'update')
            ->modalHeading('Edit activity')
            ->modalDescription(fn (?Activity $record): ?string => $record === null ? null : self::linksOf($record))
            ->modalSubmitActionLabel('Save changes')
            ->extraModalWindowAttributes(['class' => 'log-activity-window'])
            ->fillForm(fn (?Activity $record): array => $record === null ? [] : $record->only(ActivityChanges::EDITABLE))
            ->schema(LogActivityAction::fields(null, false, offersEmail: false))
            ->action(function (array $data, ?Activity $record): void {
                if ($record === null || ! app(ActivityChanges::class)->update($record, $data, Auth::user())) {
                    $this->refuseActivityChange();

                    return;
                }

                Notification::make()->title('Activity updated')->success()->send();

                $this->leaveEmptyFeedPage();
            });
    }

    public function deleteActivityAction(): Action
    {
        return $this->feedActivityAction('deleteActivity', 'delete')
            ->color('danger')
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedTrash)
            ->modalHeading('Delete activity')
            ->modalDescription('It disappears from every page and report that shows it. This cannot be undone.')
            ->modalSubmitActionLabel('Yes, delete activity')
            ->action(function (?Activity $record): void {
                if ($record === null || ! app(ActivityChanges::class)->delete($record, Auth::user())) {
                    $this->refuseActivityChange();

                    return;
                }

                Notification::make()->title('Activity deleted')->success()->send();

                $this->leaveEmptyFeedPage();
                $this->dispatch('activityDeleted');
            });
    }

    private function feedActivityAction(string $name, string $ability): Action
    {
        return Action::make($name)
            ->record(fn (array $arguments): ?Activity => $this->feedActivity($arguments['activity'] ?? null))
            ->authorize(fn (?Activity $record): bool => $record !== null && (Auth::user()?->can($ability, $record) ?? false))
            ->authorizationMessage('This activity can no longer be changed')
            ->authorizationNotification();
    }

    /**
     * The activity a browser-sent id points to, only when this feed lists it.
     */
    private function feedActivity(mixed $key): ?Activity
    {
        $key = RecordKeyStateCast::toKey($key);

        return $key === null ? null : $this->feedQuery()->with(['linkedContact', 'deal', 'company'])->find($key);
    }

    private static function linksOf(Activity $activity): string
    {
        $contact = $activity->linkedContact;

        return implode(' · ', array_filter([
            $contact === null ? null : "Contact: {$contact->name}".($contact->trashed() ? ' (deleted)' : ''),
            $activity->deal === null ? null : "Deal: {$activity->deal->title}",
            $activity->company === null ? null : "Company: {$activity->company->name}",
        ]));
    }

    private function refuseActivityChange(): void
    {
        Notification::make()->title('This activity can no longer be changed')->warning()->send();
    }

    /**
     * Stays on the same page, or goes to the last one that still has rows.
     */
    private function leaveEmptyFeedPage(): void
    {
        $lastPage = max(1, (int) ceil($this->applyFeedFilters($this->feedQuery())->count() / $this->perPage));

        if ($this->getPage($this->feedPageName()) > $lastPage) {
            $this->setPage($lastPage, $this->feedPageName());
        }
    }
}
