<?php

namespace App\Console\Commands;

use App\Enums\OrganizationPlan;
use App\Models\Organization;
use App\Support\Security\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;

class SetOrganizationPlanCommand extends Command
{
    protected $signature = 'organizations:set-plan {organization : The id or the slug of the organization} {plan : free or paid}';

    protected $description = 'Switch an organization between the free and the paid plan (FEAT-241)';

    /**
     * Operator-only. The only way to change a plan besides the dev seeder: the plan is not fillable and no page has a
     * field for it. The row is re-read under a lock, a deleted organization is refused, and a real change is logged.
     */
    public function handle(): int
    {
        $plan = OrganizationPlan::tryFrom((string) $this->argument('plan'));

        if ($plan === null) {
            return $this->refuse('The plan must be "free" or "paid".');
        }

        $argument = (string) $this->argument('organization');
        $organization = $this->find($argument);

        if ($organization === null) {
            return $this->refuse('No organization matches "'.$this->plain($argument).'".');
        }

        if ($organization->trashed()) {
            return $this->refuse("Organization #{$organization->getKey()} \"{$this->plain($organization->name)}\" is deleted. Restore it first with organizations:restore.");
        }

        $result = DB::transaction(function () use ($organization, $plan): ?array {
            $locked = Organization::withTrashed()->whereKey($organization->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->trashed()) {
                return null;
            }

            $old = $locked->plan;

            if ($old === $plan) {
                return ['name' => $locked->name, 'old' => $old, 'changed' => false];
            }

            $locked->forceFill(['plan' => $plan])->save();

            return ['name' => $locked->name, 'old' => $old, 'changed' => true];
        });

        if ($result === null) {
            return $this->refuse('No organization matches "'.$this->plain($argument).'".');
        }

        $id = $organization->getKey();
        $name = $this->plain($result['name']);

        if (! $result['changed']) {
            $this->line("Organization #{$id} \"{$name}\" is already on the {$plan->value} plan. Nothing was changed.");

            return self::SUCCESS;
        }

        SecurityLog::warning('organization.plan_changed', null, [
            'changed_organization_id' => $id,
            'from' => $result['old']->value,
            'to' => $plan->value,
        ]);

        $this->info("Organization #{$id} \"{$name}\" is now on the {$plan->value} plan (was {$result['old']->value}).");

        return self::SUCCESS;
    }

    /**
     * An argument that is a plain positive whole number within the integer range is an id; anything else is a slug (a
     * slug always ends in a dash and random characters, so it is never only digits).
     */
    private function find(string $argument): ?Organization
    {
        if (! mb_check_encoding($argument, 'UTF-8')) {
            return null;
        }

        if (preg_match('/\A[1-9][0-9]*\z/', $argument) === 1 && filter_var($argument, FILTER_VALIDATE_INT) !== false) {
            return Organization::withTrashed()->find((int) $argument);
        }

        return Organization::withTrashed()->where('slug', $argument)->first();
    }

    private function refuse(string $message): int
    {
        $this->line('<error>'.$message.'</error>');

        return self::FAILURE;
    }

    /**
     * Text from the database or the terminal as literal text: control characters (ANSI escapes) removed, console tags
     * escaped.
     */
    private function plain(string $text): string
    {
        return OutputFormatter::escape(preg_replace('/[\x00-\x1F\x7F]/u', '', $text) ?? '');
    }
}
