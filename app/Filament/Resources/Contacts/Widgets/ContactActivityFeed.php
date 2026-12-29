<?php

namespace App\Filament\Resources\Contacts\Widgets;

use App\Filament\Support\Concerns\ChangesFeedActivities;
use App\Filament\Support\Concerns\FiltersActivityFeed;
use App\Models\Activity;
use App\Models\Deal;
use App\Models\OwnerChange;
use App\Models\Task;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;
use Livewire\WithPagination;

class ContactActivityFeed extends Widget implements HasActions, HasSchemas
{
    use ChangesFeedActivities;
    use FiltersActivityFeed;
    use WithPagination;

    public ?Model $record = null;

    protected string $view = 'filament.resources.contacts.widgets.contact-activity-feed';

    protected int|string|array $columnSpan = 2;

    protected int $perPage = 15;

    #[On('activityLogged')]
    public function activityLogged(): void
    {
        $this->resetPage();
    }

    /**
     * @return Builder<Activity>
     */
    protected function feedQuery(): Builder
    {
        return Activity::query()->where('contact_id', $this->record?->getKey() ?? 0);
    }

    /**
     * @return Builder<Deal>
     */
    protected function timelineDeals(): Builder
    {
        return Deal::query()->where('contact_id', $this->record?->getKey() ?? 0);
    }

    /**
     * @return Builder<Task>
     */
    protected function timelineTasks(): Builder
    {
        return Task::query()->where('contact_id', $this->record?->getKey() ?? 0);
    }

    /**
     * @return Builder<OwnerChange>
     */
    protected function timelineOwnerChanges(): Builder
    {
        return OwnerChange::query()->where('contact_id', $this->record?->getKey() ?? 0);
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
