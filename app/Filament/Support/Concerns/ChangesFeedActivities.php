<?php

namespace App\Filament\Support\Concerns;

use App\Filament\Actions\ChangeActivityActions;
use App\Filament\Support\StateCasts\RecordKeyStateCast;
use App\Models\Activity;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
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
     * Every activity the feed lists, before its filters. System events are not activities: Edit and Delete never see them.
     *
     * @return Builder<Activity>
     */
    abstract protected function feedQuery(): Builder;

    public function editActivityAction(): Action
    {
        return ChangeActivityActions::configureEdit(
            $this->feedActivityAction('editActivity', 'update'),
            function (): void {
                $this->leaveEmptyFeedPage();
            },
        );
    }

    public function deleteActivityAction(): Action
    {
        return ChangeActivityActions::configureDelete(
            $this->feedActivityAction('deleteActivity', 'delete'),
            function (): void {
                $this->leaveEmptyFeedPage();
                $this->dispatch('activityDeleted');
            },
        );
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

    /**
     * Stays on the same page, or goes to the last one that still has rows.
     */
    private function leaveEmptyFeedPage(): void
    {
        $lastPage = max(1, (int) ceil($this->timeline($this->feedQuery())->total() / $this->perPage));

        if ($this->getPage($this->feedPageName()) > $lastPage) {
            $this->setPage($lastPage, $this->feedPageName());
        }
    }
}
