<?php

namespace App\Filament\Actions;

use App\Enums\ExportFormat;
use App\Filament\Actions\Concerns\QueuesExports;
use App\Jobs\ExportContactDataJob;
use App\Models\Contact;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;

/**
 * The "Export personal data" button of a contact's View page (GDPR Art. 15 and 20): an admin or the owner picks Excel or
 * CSV and an `ExportContactDataJob` builds one file with everything held about the person. It is hidden on a merged or an
 * erased contact; the file name and the security log carry the contact's id, never its name.
 */
class ExportContactDataAction
{
    use QueuesExports;

    public static function make(): Action
    {
        return Action::make('exportData')
            ->label('Export personal data')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('exportData')
            ->modalHeading('Export this contact\'s data')
            ->modalDescription('Builds one file with everything kept about this contact: its details, the contacts merged into it, activities, tasks, deals, invoices and payments, quotes, recurring invoices, segments and sent emails. You will get a notification when it is ready.')
            ->modalSubmitActionLabel('Export')
            ->schema([
                self::exportFormatField()->helperText('CSV comes as a ZIP with one file per kind of record and a README.txt, UTF-8 with a BOM, separated by commas. Excel has one sheet per kind of record.'),
            ])
            ->action(function (array $data, Contact $record): void {
                $format = self::exportFormatOf($data);

                self::queueExport(
                    [$record->getKey()],
                    $format,
                    "contact-{$record->getKey()}-data",
                    ExportContactDataJob::class,
                    $format === ExportFormat::Csv ? 'zip' : null,
                    contactId: $record->getKey(),
                );
            });
    }
}
