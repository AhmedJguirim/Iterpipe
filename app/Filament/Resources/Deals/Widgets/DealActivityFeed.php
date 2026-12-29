<?php

namespace App\Filament\Resources\Deals\Widgets;

use App\Filament\Support\Concerns\ChangesFeedActivities;
use App\Filament\Support\Concerns\FiltersActivityFeed;
use App\Models\Activity;
use App\Models\Deal;
use App\Models\Task;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;
use Livewire\WithPagination;

class DealActivityFeed extends Widget implements HasActions, HasSchemas
{
    use ChangesFeedActivities;
    use FiltersActivityFeed;
    use WithPagination;

    public ?Model $record = null;

    protected string $view = 'filament.resources.deals.widgets.deal-activity-feed';

    protected int|string|array $columnSpan = 2;

    protected int $perPage = 15;

    /**
     * Goes back to the first page, where a new entry (a logged activity, a move of the deal) shows.
     */
    #[On('activityLogged')]
    #[On('dealUpdated')]
    public function activityLogged(): void
    {
        $this->resetPage();
    }

    /**
     * @return Builder<Activity>
     */
    protected function feedQuery(): Builder
    {
        return Activity::query()->where('deal_id', $this->record?->getKey() ?? 0);
    }

    /**
     * @return Builder<Deal>
     */
    protected function timelineDeals(): Builder
    {
        return Deal::query()->whereKey($this->record?->getKey() ?? 0);
    }

    /**
     * @return Builder<Task>
     */
    protected function timelineTasks(): Builder
    {
        return Task::query()->where('deal_id', $this->record?->getKey() ?? 0);
    }

    /**
     * None of its own: the changes of the deal come with the deals of the page.
     */
    protected function timelineOwnerChanges(): ?Builder
    {
        return null;
    }

    protected function getViewData(): array
    {
        $activities = $this->timeline($this->feedQuery()->with(['user', 'linkedContact']))
            ->paginate($this->perPage, $this->feedPageName());

        return [
            ...$this->feedFilterViewData(),
            'activities' => $activities,
        ];
    }
}
