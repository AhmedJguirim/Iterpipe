<?php

namespace App\Filament\Resources\Companies\Widgets;

use App\Filament\Support\Concerns\ChangesFeedActivities;
use App\Filament\Support\Concerns\FiltersActivityFeed;
use App\Models\Activity;
use App\Models\Contact;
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

class CompanyActivityFeed extends Widget implements HasActions, HasSchemas
{
    use ChangesFeedActivities;
    use FiltersActivityFeed;
    use WithPagination;

    public ?Model $record = null;

    protected string $view = 'filament.resources.companies.widgets.company-activity-feed';

    protected int|string|array $columnSpan = 'full';

    protected int $perPage = 15;

    #[On('activityLogged')]
    public function activityLogged(): void
    {
        $this->resetFeedPage();
    }

    protected function feedPageName(): string
    {
        return 'activitiesPage';
    }

    /**
     * The company's own activities, its deals' and those of its live linked contacts.
     *
     * @return Builder<Activity>
     */
    protected function feedQuery(): Builder
    {
        return Activity::query()->concerningCompany($this->record?->getKey() ?? 0);
    }

    /**
     * @return Builder<Deal>
     */
    protected function timelineDeals(): Builder
    {
        return Deal::query()->where('company_id', $this->record?->getKey() ?? 0);
    }

    /**
     * The tasks of the company's deals and of its live linked contacts, the same rule as
     * `Activity::scopeConcerningCompany()`.
     *
     * @return Builder<Task>
     */
    protected function timelineTasks(): Builder
    {
        $companyId = $this->record?->getKey() ?? 0;

        return Task::query()->where(function (Builder $query) use ($companyId): void {
            $query->whereIn('deal_id', Deal::query()->select('id')->where('company_id', $companyId))
                ->orWhereIn('contact_id', Contact::query()->select('contacts.id')->whereHas('companies', fn (Builder $companies): Builder => $companies->withTrashed()->whereKey($companyId)));
        });
    }

    /**
     * @return Builder<OwnerChange>
     */
    protected function timelineOwnerChanges(): Builder
    {
        return OwnerChange::query()->where('company_id', $this->record?->getKey() ?? 0);
    }

    /**
     * The feed's activities and system events, newest first, each listed once.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $activities = $this->timeline($this->feedQuery()->with(['user', 'contact', 'linkedContact', 'deal']))
            ->paginate($this->perPage, $this->feedPageName());

        return [
            ...$this->feedFilterViewData(),
            'activities' => $activities,
        ];
    }
}
