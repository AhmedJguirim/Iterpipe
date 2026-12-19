<?php

namespace App\Jobs\Concerns;

use App\Enums\ImportMode;
use App\Models\Contact;
use App\Models\User;
use App\Services\ContactImportService;
use App\Support\CsvDialect;
use App\Support\Security\SecurityLog;
use App\Support\TemporaryFile;
use App\Support\Tenancy\TenantContext;
use App\Support\UserFiles;
use Filament\Actions\Action;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Spatie\SimpleExcel\SimpleExcelWriter;

/**
 * What every import job reports back to the user: the failed rows file, its signed download link and the columns that
 * were ignored. The job using it must have the `$filePath` (the uploaded file on the local disk), `$userId` (the user
 * who started the import), `$organizationId` and `$mode` (the {@see ImportMode}) properties. The failed rows file name
 * and its signed link carry the organization, so the download can check that the user may still import there.
 */
trait ReportsImportResults
{
    private const MAX_IGNORED_COLUMNS_LISTED = 10;

    private const int MAX_FAILED_ROWS_KEPT = 1000;

    /**
     * Whether the user who started the import may still import in its organization, read again now: a member removed,
     * demoted or gone meanwhile gets no failed-rows file and no notification. The `import` ability of a contact stands
     * for the company, catalog item and deal imports too: the four policies give it to the same roles (`PolicyMatrixTest`).
     */
    protected function userMayStillImport(User $user): bool
    {
        $user->forgetRoles();

        return app(TenantContext::class)->run(
            $this->organizationId,
            fn (): bool => Gate::forUser($user)->allows('import', Contact::class),
        );
    }

    /**
     * Keeps a failed row for the failed rows file while fewer than {@see self::MAX_FAILED_ROWS_KEPT} are kept, so a
     * file where every row fails cannot grow the worker's memory without bound. The caller still counts every failure.
     *
     * @param  array<int, array{row: int, data: array<string, string>, error: string}>  $failedRows
     * @param  array<string, string>  $data
     */
    protected function keepFailedRow(array &$failedRows, int $rowNumber, array $data, string $error): void
    {
        if (count($failedRows) >= self::MAX_FAILED_ROWS_KEPT) {
            return;
        }

        $failedRows[] = ['row' => $rowNumber, 'data' => $data, 'error' => $error];
    }

    /**
     * Writes the one `data.import_finished` security line of an import run: the list, the mode, how it ended and the
     * counts, ids only. The organization goes in `import_organization_id` because a worker has no panel tenant.
     *
     * @param  array{created: int, updated: int, failed: int}|null  $counts  null when the job did not finish
     */
    protected function logImportOutcome(string $list, string $outcome, ?User $user, ?array $counts): void
    {
        SecurityLog::info('data.import_finished', $user, [
            'list' => $list,
            'mode' => $this->mode->value,
            'outcome' => $outcome,
            ...($counts ?? []),
            'import_organization_id' => $this->organizationId,
        ]);
    }

    /**
     * The line telling that some failed rows are not in the failed rows file, or null when all of them are.
     */
    protected function failedRowsNotListedLine(int $failedCount, int $keptCount): ?string
    {
        if ($failedCount <= $keptCount) {
            return null;
        }

        return 'Only the first '.number_format($keptCount).' failed rows are in the failed rows file. Failed rows not listed: '.number_format($failedCount - $keptCount).'.';
    }

    /**
     * The line naming the columns that matched no field, at most {@see self::MAX_IGNORED_COLUMNS_LISTED} of them.
     *
     * @param  array<int, string>  $ignoredColumns
     */
    protected function ignoredColumnsLine(array $ignoredColumns): ?string
    {
        if ($ignoredColumns === []) {
            return null;
        }

        $listed = implode(', ', array_slice($ignoredColumns, 0, self::MAX_IGNORED_COLUMNS_LISTED));
        $more = count($ignoredColumns) - self::MAX_IGNORED_COLUMNS_LISTED;

        return 'Ignored columns (no matching field): '.$listed.($more > 0 ? ", … and {$more} more" : '');
    }

    protected function failedRowsAction(string $failedCsvPath): Action
    {
        return Action::make('downloadFailedRows')
            ->label('Download failed rows')
            ->url(URL::temporarySignedRoute(
                'contacts.import.failed-rows',
                now()->addDays(7),
                ['file' => basename($failedCsvPath), 'organization' => $this->organizationId, 'user' => $this->userId],
            ))
            ->openUrlInNewTab();
    }

    /**
     * Copies the uploaded file to a local temporary file that keeps its extension, as the stored disk may not be local.
     */
    protected function copyToTemporaryFile(string $extension, string $prefix): string
    {
        $tmpPath = TemporaryFile::reserve($prefix, $extension);

        file_put_contents($tmpPath, Storage::disk('local')->get($this->filePath));

        return $tmpPath;
    }

    /**
     * Written with the delimiter of the imported file, in UTF-8 with a BOM, so the user can fix it in the same Excel
     * and import it again as is.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array{row: int, data: array<string, string>, error: string}>  $failedRows
     */
    protected function storeFailedRowsCsv(array $headers, array $failedRows, CsvDialect $dialect): string
    {
        $tmpPath = TemporaryFile::reserve('failed-rows-', 'csv');

        $headers = array_values(array_filter(
            $headers,
            fn (string $header): bool => ! in_array(mb_strtolower(trim($header)), ContactImportService::FAILED_ROWS_META_COLUMNS, true),
        ));

        try {
            $writer = SimpleExcelWriter::create($tmpPath, delimiter: $dialect->delimiter)
                ->noHeaderRow()
                ->addRow([...ContactImportService::FAILED_ROWS_META_COLUMNS, ...$headers]);

            foreach ($failedRows as $failedRow) {
                $writer->addRow([
                    $failedRow['row'],
                    $failedRow['error'],
                    ...array_map(fn (string $header): string => $failedRow['data'][$header] ?? '', $headers),
                ]);
            }

            $writer->close();

            $path = UserFiles::failedRowsPath($this->organizationId, $this->userId);

            Storage::disk('local')->put($path, file_get_contents($tmpPath));
        } finally {
            @unlink($tmpPath);
        }

        return $path;
    }
}
