<?php

namespace App\Filament\Actions;

use App\Filament\Actions\Concerns\QueuesExports;
use App\Jobs\ExportEverythingJob;
use App\Models\Activity;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Organization;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Task;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

/**
 * The "Export everything" button of Organization Settings (FEAT-221): the owner picks Excel or CSV and an
 * `ExportEverythingJob` builds one ZIP with a file per kind of record and a README.txt. The security log carries the
 * file label and the number of rows over the ten kinds, never a name.
 */
class ExportEverythingAction
{
    use QueuesExports;

    public static function make(): Action
    {
        return Action::make('exportEverything')
            ->label('Export everything')
            ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
            ->color('gray')
            ->authorize('export', Organization::class)
            ->modalHeading('Export everything')
            ->modalDescription('Builds one ZIP with your contacts, companies, deals, tasks, activities, invoices, payments, quotes, catalog items and recurring invoices, one file each, a definitions folder with your tags, custom fields, stages, segments and email templates, and a README.txt. You will get a notification with a download link, valid for 24 hours.')
            ->modalSubmitActionLabel('Export')
            ->schema([
                self::exportFormatField()->helperText('Every file in the ZIP is in this format. CSV is UTF-8 with a BOM, separated by commas.'),
            ])
            ->action(function (array $data): void {
                $organization = CurrentOrganization::get();

                self::queueExport(
                    [$organization->getKey()],
                    self::exportFormatOf($data),
                    'everything',
                    ExportEverythingJob::class,
                    'zip',
                    rows: self::rowCount($organization->getKey()),
                );
            });
    }

    /**
     * The rows the archive will hold over its ten files, for the security log.
     */
    private static function rowCount(int $organizationId): int
    {
        return Contact::query()->forOrganization($organizationId)->count()
            + Company::query()->forOrganization($organizationId)->count()
            + Deal::query()->forOrganization($organizationId)->count()
            + Task::query()->forOrganization($organizationId)->count()
            + Activity::query()->forOrganization($organizationId)->count()
            + Invoice::query()->forOrganization($organizationId)->count()
            + InvoicePayment::query()->forOrganization($organizationId)->count()
            + Quote::query()->forOrganization($organizationId)->count()
            + CatalogItem::query()->forOrganization($organizationId)->count()
            + RecurringInvoice::query()->forOrganization($organizationId)->count();
    }
}
