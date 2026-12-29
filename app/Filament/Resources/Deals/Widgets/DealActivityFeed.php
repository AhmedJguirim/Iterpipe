<?php

namespace App\Filament\Resources\Deals\Widgets;

use App\Filament\Support\Concerns\ChangesFeedActivities;
use App\Filament\Support\Concerns\FiltersActivityFeed;
use App\Models\Activity;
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
        return Activity::query()->where('deal_id', $this->record?->getKey() ?? 0);
    }

    protected function getViewData(): array
    {
        $activities = $this->applyFeedFilters($this->feedQuery()->with(['user', 'linkedContact']))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($this->perPage);

        return [
            ...$this->feedFilterViewData(),
            'activities' => $activities,
        ];
    }
}
