<?php

namespace App\Filament\Actions\Concerns;

use App\Enums\ExportFormat;
use App\Support\NotificationText;
use App\Support\Security\SecurityLog;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Tenancy\ImportExportLimits;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * What every export action shares: the format select, reading the chosen format and queueing the export job with
 * the "Export queued", "Export not queued" (a cap of {@see ImportExportLimits} is reached) or "Nothing to export." notification.
 */
trait QueuesExports
{
    protected static function exportFormatField(): Select
    {
        return Select::make('format')
            ->label('Format')
            ->options(ExportFormat::class)
            ->default(ExportFormat::Xlsx)
            ->required()
            ->helperText('CSV is UTF-8 with a BOM, separated by commas.');
    }

    /**
     * The chosen format: the select gives the case itself when it was left on its default, and its value otherwise.
     *
     * @param  array<string, mixed>  $data
     */
    protected static function exportFormatOf(array $data): ExportFormat
    {
        $format = $data['format'];

        return $format instanceof ExportFormat ? $format : ExportFormat::from($format);
    }

    /**
     * @param  array<int, int>  $ids  In the order of the file.
     * @param  string  $fileLabel  The start of the file name the user gets, e.g. `contacts`.
     * @param  class-string  $jobClass  A job using `DeliversExport`, whose constructor takes the ids, the organization id, the
     *                                  user id, the format value and the download name, in that order.
     * @param  string|null  $downloadExtension  The extension of the download name when it is not the format's (a ZIP).
     * @param  int|null  $segmentId  Set by the segment export: the security log then says `segment` and this id, never the
     *                               file label, which carries the segment's name.
     * @param  int|null  $contactId  Set by the contact data export: the security log then says `contact-data` and this id, never the
     *                               file label.
     * @param  int|null  $rows  The row count for the security log when `$ids` is not the list of the rows (the export of everything).
     */
    protected static function queueExport(array $ids, ExportFormat $format, string $fileLabel, string $jobClass, ?string $downloadExtension = null, ?int $segmentId = null, ?int $contactId = null, ?int $rows = null): void
    {
        if ($ids === []) {
            Notification::make()->warning()->title('Nothing to export.')->send();

            return;
        }

        $organization = CurrentOrganization::find();

        $slot = (string) Str::uuid();
        $refusal = ImportExportLimits::claim(ImportExportLimits::EXPORTS, $organization->getKey(), auth()->id(), $slot);

        if ($refusal !== null) {
            Notification::make()
                ->danger()
                ->title('Export not queued')
                ->body(NotificationText::plain($refusal))
                ->send();

            return;
        }

        $jobClass::dispatch(
            $ids,
            $organization->getKey(),
            auth()->id(),
            $format->value,
            "{$fileLabel}-{$organization->localNow()->format('Y-m-d')}.".($downloadExtension ?? $format->value),
        )->holdingSlot(ImportExportLimits::EXPORTS, $slot);

        SecurityLog::info('data.export_queued', auth()->user(), [
            'list' => match (true) {
                $segmentId !== null => 'segment',
                $contactId !== null => 'contact-data',
                default => $fileLabel,
            },
            'format' => $format->value,
            'rows' => $rows ?? count($ids),
            ...($segmentId === null ? [] : ['segment_id' => $segmentId]),
            ...($contactId === null ? [] : ['contact_id' => $contactId]),
        ]);

        Notification::make()
            ->success()
            ->title('Export queued')
            ->body('Your file is being built. You will receive a notification when it is ready, with a download link valid for 24 hours.')
            ->send();
    }
}
