<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ClearDeletedDealsFromTasksCommand extends Command
{
    protected $signature = 'tasks:clear-deleted-deals {--dry-run : Only count the tasks}';

    protected $description = 'Temporary (BUG-130): empty the deal of every task whose deal no longer exists';

    /**
     * Sets `tasks.deal_id` to null where no row of "deals" has that id, in every organization, soft-deleted tasks
     * included. No other column changes (`updated_at` neither) and nothing is deleted. With `--dry-run` it only
     * counts. Run it only with the owner's permission, dry run first.
     */
    public function handle(): int
    {
        $orphans = DB::table('tasks')
            ->whereNotNull('deal_id')
            ->whereNotExists(fn (Builder $query) => $query->from('deals')->whereColumn('deals.id', 'tasks.deal_id'));

        if ($this->option('dry-run')) {
            $this->info("{$orphans->count()} tasks point to a deal that no longer exists and would lose it.");

            return self::SUCCESS;
        }

        $this->info("Emptied the deal of {$orphans->update(['deal_id' => null])} tasks.");

        return self::SUCCESS;
    }
}
