<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Services\Invoices\RecurringInvoiceGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GenerateRecurringInvoicesCommand extends Command
{
    protected $signature = 'invoices:generate-recurring';

    protected $description = 'Create the due draft invoices of the recurring invoice templates';

    /**
     * Runs the generator for every organization that has a template (a deleted organization is left out). Only ids and
     * the generator's own reasons are printed, never a name, a note or a description.
     */
    public function handle(RecurringInvoiceGenerator $generator): int
    {
        $created = 0;
        $skipped = 0;
        $failed = 0;

        $organizations = Organization::query()
            ->whereIn('id', RecurringInvoice::query()->withoutGlobalScope('organization')->select('organization_id'))
            ->lazyById();

        foreach ($organizations as $organization) {
            $result = $generator->generateDue($organization);

            foreach ($result['skipped'] as $templateId => $reason) {
                $this->line("Skipped template #{$templateId}: {$reason}");
            }

            foreach ($result['failed'] as $templateId) {
                $this->line("Template #{$templateId} failed, see the log.");
            }

            $created += $result['created'];
            $skipped += count($result['skipped']);
            $failed += count($result['failed']);
        }

        $this->line("Created {$created} draft ".Str::plural('invoice', $created).", skipped {$skipped}, failed {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
