<?php

namespace App\Services\Activities;

use App\Enums\TaskStatus;
use App\Models\Activity;
use App\Models\Deal;
use App\Models\DealStageChange;
use App\Models\OwnerChange;
use App\Models\Task;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The activity feed of a contact, deal or company: the logged activities and the system events read from deals, stage
 * history, owner history and tasks, newest first. The database merges, orders and paginates; only the records of one
 * page are loaded.
 *
 * The caller says which records belong to its page. Every source is read through its model's builder, so the
 * organization and soft-delete scopes apply to each branch of the union.
 */
final class RecordTimeline
{
    private const int ACTIVITY = 5;

    private const int TASK_COMPLETED = 4;

    private const int STAGE_CHANGED = 3;

    private const int OWNER_CHANGED = 2;

    private const int DEAL_CREATED = 1;

    /**
     * @param  Builder<Activity>  $activities  already filtered; its eager loads are used for the page
     * @param  Builder<Deal>|null  $deals  the deals of the page, null to leave their events out
     * @param  Builder<Task>|null  $tasks  the tasks of the page, null to leave their events out
     * @param  Builder<OwnerChange>|null  $ownerChanges  the owner changes of the page's own record (those of its deals come
     *                                                   with `$deals`), null to leave them out
     * @param  CarbonInterface|null  $from  the first UTC moment of the events
     * @param  CarbonInterface|null  $until  the last UTC moment of the events
     */
    public function __construct(
        private readonly Builder $activities,
        private readonly ?Builder $deals,
        private readonly ?Builder $tasks,
        private readonly ?Builder $ownerChanges,
        private readonly ?CarbonInterface $from = null,
        private readonly ?CarbonInterface $until = null,
    ) {}

    public function total(): int
    {
        return $this->query()->count();
    }

    /**
     * One page of the feed. A row that is gone when its record is loaded is left out.
     *
     * @return LengthAwarePaginator<int, Activity|TimelineEvent>
     */
    public function paginate(int $perPage, string $pageName): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, object{id: int, occurred_at: string, kind: int}> $page */
        $page = $this->query()
            ->orderByDesc('occurred_at')
            ->orderByDesc('kind')
            ->orderByDesc('id')
            ->paginate($perPage, pageName: $pageName);

        return $page->setCollection($this->load($page->getCollection()));
    }

    private function query(): QueryBuilder
    {
        $union = $this->source((clone $this->activities), 'occurred_at', self::ACTIVITY);

        foreach ($this->eventSources() as [$query, $column, $kind]) {
            $this->withinBounds($query, $column);

            $union->unionAll($this->source($query, $column, $kind));
        }

        return DB::query()->fromSub($union, 'timeline');
    }

    /**
     * @return list<array{0: Builder<Deal>|Builder<DealStageChange>|Builder<OwnerChange>|Builder<Task>, 1: string, 2: int}>
     */
    private function eventSources(): array
    {
        $sources = [];

        if ($this->deals !== null) {
            $sources[] = [$this->createdDeals(), 'created_at', self::DEAL_CREATED];
            $sources[] = [$this->stageChanges(), 'changed_at', self::STAGE_CHANGED];
            $sources[] = [$this->dealOwnerChanges(), 'changed_at', self::OWNER_CHANGED];
        }

        if ($this->tasks !== null) {
            $sources[] = [$this->completedTasks(), 'completed_at', self::TASK_COMPLETED];
        }

        if ($this->ownerChanges !== null) {
            $sources[] = [clone $this->ownerChanges, 'changed_at', self::OWNER_CHANGED];
        }

        return $sources;
    }

    /**
     * @return Builder<Deal>
     */
    private function createdDeals(): Builder
    {
        return (clone $this->deals)->whereNotNull('deals.created_at');
    }

    /**
     * The moves of the deals. The creation row of a deal is not repeated, unless it is dated on another moment than the
     * deal itself (an imported won or lost deal).
     *
     * @return Builder<DealStageChange>
     */
    private function stageChanges(): Builder
    {
        return DealStageChange::query()
            ->join('deals', 'deals.id', '=', 'deal_stage_changes.deal_id')
            ->whereIn('deal_stage_changes.deal_id', (clone $this->deals)->select('deals.id'))
            ->where(fn (Builder $query): Builder => $query
                ->whereNotNull('deal_stage_changes.from_pipeline_stage_id')
                ->orWhereColumn('deal_stage_changes.changed_at', '!=', 'deals.created_at'));
    }

    /**
     * The owner changes of the deals. A row names one record only, so it can't also be one of the page's own changes.
     *
     * @return Builder<OwnerChange>
     */
    private function dealOwnerChanges(): Builder
    {
        return OwnerChange::query()->whereIn('owner_changes.deal_id', (clone $this->deals)->select('deals.id'));
    }

    /**
     * @return Builder<Task>
     */
    private function completedTasks(): Builder
    {
        return (clone $this->tasks)
            ->where('tasks.status', TaskStatus::Done)
            ->whereNotNull('tasks.completed_at');
    }

    /**
     * @param  Builder<Deal>|Builder<DealStageChange>|Builder<OwnerChange>|Builder<Task>  $query
     */
    private function withinBounds(Builder $query, string $column): void
    {
        $column = $query->getModel()->qualifyColumn($column);

        if ($this->from !== null) {
            $query->where($column, '>=', $this->from);
        }

        if ($this->until !== null) {
            $query->where($column, '<=', $this->until);
        }
    }

    /**
     * @param  Builder<Activity>|Builder<Deal>|Builder<DealStageChange>|Builder<OwnerChange>|Builder<Task>  $query
     */
    private function source(Builder $query, string $column, int $kind): QueryBuilder
    {
        $model = $query->getModel();

        return $query->toBase()
            ->select([$model->getQualifiedKeyName().' as id', $model->qualifyColumn($column).' as occurred_at'])
            ->selectRaw('?::int as kind', [$kind]);
    }

    /**
     * The records of the rows, in the order of the rows: one query per kind present, plus its relations.
     *
     * @param  Collection<int, object{id: int, occurred_at: string, kind: int}>  $rows
     * @return Collection<int, Activity|TimelineEvent>
     */
    private function load(Collection $rows): Collection
    {
        $records = [];

        foreach ($rows->groupBy('kind') as $kind => $group) {
            $records[$kind] = $this->records((int) $kind, $group->pluck('id')->all());
        }

        return $rows
            ->map(fn (object $row): Activity|TimelineEvent|null => $records[$row->kind]->get($row->id))
            ->filter()
            ->values();
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Activity>|Collection<int, TimelineEvent>
     */
    private function records(int $kind, array $ids): Collection
    {
        if ($kind === self::ACTIVITY) {
            return (clone $this->activities)->whereKey($ids)->get()->toBase()->keyBy('id');
        }

        $query = match ($kind) {
            self::DEAL_CREATED => $this->createdDeals()->with('creator.organizations'),
            self::STAGE_CHANGED => DealStageChange::query()->with(['deal', 'fromStage', 'toStage', 'changedBy.organizations']),
            self::TASK_COMPLETED => $this->completedTasks()->with(['deal', 'completedBy.organizations']),
            self::OWNER_CHANGED => OwnerChange::query()->with(['deal', 'fromUser.organizations', 'toUser.organizations', 'changedBy.organizations']),
        };

        return $query->whereKey($ids)->get()->toBase()
            ->keyBy('id')
            ->map(fn (Deal|DealStageChange|OwnerChange|Task $record): TimelineEvent => TimelineEvent::of($record));
    }
}
