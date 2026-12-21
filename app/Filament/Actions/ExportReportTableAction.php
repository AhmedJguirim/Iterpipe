<?php

namespace App\Filament\Actions;

use App\Filament\Actions\Concerns\QueuesExports;
use App\Services\Exports\ExportCells;
use App\Services\Exports\ExportFileWriter;
use App\Support\Reports\DashboardFilters;
use App\Support\TemporaryFile;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * The "Export" button of a Reports page table: admins and the owner download the rows the table shows now (same
 * period, owner and slice filters) as an .xlsx or a CSV. The file is built in the request and returned as the download of the
 * authenticated user who clicked, because these tables are small and the report services read the panel tenant, so
 * they cannot run in a queued job; no URL is created and no file is stored. A table that is a position today (no
 * period) passes its data date as `$asOfDate`: the file is then named by that date and the modal says the period does not apply.
 */
class ExportReportTableAction
{
    use QueuesExports;

    /**
     * The modal text of a table that follows the period; it names the slice only when one is applied.
     */
    public static function periodModalText(DashboardFilters $filters): string
    {
        return $filters->slice === null
            ? 'Exports the rows the table shows now, with the period and owner filters applied.'
            : 'Exports the rows the table shows now, with the period, owner and slice filters applied.';
    }

    /**
     * @param  string  $fileLabel  The start of the file name, e.g. `team-activity`.
     * @param  string  $tableName  The table in the modal heading, e.g. `team activity`.
     * @param  Closure(): array{headers: list<string>, rows: list<list<string|int|float>>}  $sheet
     * @param  string|null  $asOfDate  the `Y-m-d` day of a table that ignores the period, used as the file date
     */
    public static function make(string $fileLabel, string $tableName, DashboardFilters $filters, Closure $sheet, ?string $asOfDate = null): Action
    {
        return Action::make('exportTable')
            ->authorize(fn (): bool => Gate::allows('exportReports', CurrentOrganization::find()))
            ->label('Export')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading("Export {$tableName}")
            ->modalDescription($asOfDate === null
                ? self::periodModalText($filters)
                : ($filters->slice === null
                    ? 'Exports the rows the table shows now, as of today, with the owner filter applied.'
                    : 'Exports the rows the table shows now, as of today, with the owner and slice filters applied.'))
            ->schema([self::exportFormatField()])
            ->action(function (array $data) use ($fileLabel, $filters, $sheet, $asOfDate): ?BinaryFileResponse {
                $format = self::exportFormatOf($data);
                $content = $sheet();

                if ($content['rows'] === []) {
                    Notification::make()->warning()->title('Nothing to export.')->send();

                    return null;
                }

                $dateLabel = $asOfDate ?? implode('-to-', $filters->period->dates());
                $path = TemporaryFile::reserve("{$fileLabel}-export-", $format->value);

                try {
                    ExportFileWriter::write(
                        $path,
                        ExportCells::headers($content['headers'], $format),
                        [$content['rows']],
                        fn (array $cells): array => ExportCells::row($cells, $format),
                    );
                } catch (Throwable $exception) {
                    @unlink($path);

                    throw $exception;
                }

                return response()
                    ->download($path, "{$fileLabel}-{$dateLabel}.{$format->value}", ['Content-Type' => $format->contentType()])
                    ->deleteFileAfterSend();
            });
    }
}
