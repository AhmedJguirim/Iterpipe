<?php

namespace App\Jobs;

use App\Enums\ImportMode;
use App\Exceptions\UnreadableImportFileException;
use App\Jobs\Concerns\HoldsImportExportSlot;
use App\Jobs\Concerns\ReportsImportResults;
use App\Jobs\Contracts\HasImportExportSlot;
use App\Jobs\Middleware\ReleasesImportExportSlot;
use App\Jobs\Middleware\WithTenantContext;
use App\Models\User;
use App\Services\ContactImportFileReader;
use App\Services\DealImportService;
use App\Support\CsvDialect;
use App\Support\NotificationText;
use App\Support\Tenancy\ImportExportLimits;
use DateTimeInterface;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Imports the deals of an uploaded CSV or Excel (.xlsx) file with {@see DealImportService}, which holds every rule.
 * Only the first worksheet is read. "Create only" adds a deal for every valid row; "update only" and "create and
 * update" match a row to an existing deal by its `id` column (an exported deals file). Deals have no natural key, so a
 * row without an id always adds a new deal.
 *
 * Excel drops empty trailing cells, so shorter Excel rows are padded to the header length. CSV rows must match it.
 *
 * It runs on the `imports` queue, apart from the quick jobs, because a large file takes a long time.
 *
 * Imports of one organization run one at a time, contact, company and catalog imports included (the same lock); the
 * others wait, for up to three hours. Imports of other organizations are not blocked.
 *
 * Files with more than {@see ContactImportFileReader::MAX_DATA_ROWS} data rows are refused before any row is imported,
 * and only the first 1,000 failed rows are kept ({@see ReportsImportResults}), so one file holds an `imports` worker for
 * a bounded time and memory. The failed-rows file and the right to import are those of the contact import: deal
 * imports are for the same roles ({@see ReportsImportResults::userMayStillImport()}).
 *
 * The import holds one slot of {@see ImportExportLimits} from the moment it is queued until it ends.
 */
class ProcessDealImportJob implements HasImportExportSlot, ShouldQueue
{
    use HoldsImportExportSlot;
    use Queueable;
    use ReportsImportResults;

    /**
     * Just under the timeout of the `imports` Horizon supervisor, so a very long import fails cleanly before the
     * worker is killed.
     */
    public int $timeout = 1740;

    /** How many rows with a warning the notification lists. */
    private const WARNINGS_LISTED = 5;

    /**
     * With `retryUntil()` a timed-out job is otherwise not failed but retried for the whole window, and the worker
     * is killed, so `failed()` would never tell the user.
     */
    public bool $failOnTimeout = true;

    /**
     * Same reason: an unexpected exception must fail the import right away instead of retrying it for hours. Waiting
     * for the overlap lock is a release, not an exception, so it is not affected.
     */
    public int $maxExceptions = 1;

    public function __construct(
        private readonly string $filePath,
        private readonly int $organizationId,
        private readonly int $userId,
        private readonly ImportMode $mode = ImportMode::CreateOnly,
    ) {
        $this->onQueue('imports');
        $this->onConnection(config('queue.long_running_connection'));
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("organization-{$this->organizationId}"))
                ->releaseAfter(30)
                ->expireAfter(1800),
            new ReleasesImportExportSlot,
            new WithTenantContext($this->organizationId),
        ];
    }

    /**
     * Time-based on purpose: the `imports` supervisor runs with `tries = 1` and every release caused by the overlap
     * middleware counts as an attempt, so a waiting import would otherwise fail instead of being retried.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(3);
    }

    public function handle(ContactImportFileReader $reader): void
    {
        $extension = strtolower(pathinfo($this->filePath, PATHINFO_EXTENSION));
        $tmpPath = $this->copyToTemporaryFile($extension, 'deal-import-');

        $dialect = $reader->dialect($tmpPath, $extension);
        $service = new DealImportService($this->organizationId, $this->userId, $dialect, $this->mode);

        $headers = null;
        $canonicalHeaders = null;

        /** @var array<int, string> $ignoredColumns */
        $ignoredColumns = [];
        $importedCount = 0;
        $failedCount = 0;
        $warnedCount = 0;

        /** @var array<int, array{row: int, warning: string}> $warnings */
        $warnings = [];

        /** @var array<int, array{row: int, data: array<string, string>, error: string}> $failedRows */
        $failedRows = [];
        $rowNumber = 0;

        try {
            if ($reader->hasMoreDataRowsThan($tmpPath, $extension, $dialect, ContactImportFileReader::MAX_DATA_ROWS)) {
                throw UnreadableImportFileException::tooManyRows(ContactImportFileReader::MAX_DATA_ROWS);
            }

            foreach ($reader->rows($tmpPath, $extension, $dialect) as $row) {
                if ($headers === null) {
                    $headers = $row;
                    $canonicalHeaders = $service->canonicalHeaders($headers);
                    $ignoredColumns = $service->ignoredColumns($headers);

                    $duplicated = $service->duplicatedColumn($headers);

                    if ($duplicated !== null) {
                        throw UnreadableImportFileException::duplicateColumn($duplicated);
                    }

                    continue;
                }

                $rowNumber++;

                if ($extension === 'xlsx') {
                    $row = array_pad($row, count($headers), '');
                }

                if (count($row) !== count($headers)) {
                    $failedCount++;
                    $this->keepFailedRow(
                        $failedRows,
                        $rowNumber,
                        array_combine($headers, array_slice(array_pad($row, count($headers), ''), 0, count($headers))),
                        'Column count mismatch.',
                    );

                    continue;
                }

                $rowData = array_combine($headers, $row);
                $result = $service->processRow(array_combine($canonicalHeaders, $row));

                if ($result['success']) {
                    $importedCount++;

                    if ($result['warning'] !== null) {
                        $warnedCount++;

                        if (count($warnings) < self::WARNINGS_LISTED) {
                            $warnings[] = ['row' => $rowNumber, 'warning' => $result['warning']];
                        }
                    }
                } else {
                    $failedCount++;
                    $this->keepFailedRow($failedRows, $rowNumber, $rowData, $result['error'] ?? 'Unknown error.');
                }
            }
        } catch (UnreadableImportFileException $exception) {
            $this->handleUnreadableFile($exception, $importedCount, $failedCount, $failedRows, $headers, $rowNumber, $ignoredColumns, $dialect, $service, $warnedCount, $warnings);

            return;
        } finally {
            @unlink($tmpPath);
        }

        Storage::disk('local')->delete($this->filePath);

        $user = User::find($this->userId);

        $this->logImportOutcome('deals', 'completed', $user, $this->outcomeCounts($importedCount, $failedCount, $service));

        if (! $user || ! $this->userMayStillImport($user)) {
            return;
        }

        $ignoredLine = $this->ignoredColumnsLine($ignoredColumns);
        $warningLines = $this->warningsLines($warnedCount, $warnings);

        if ($failedCount === 0) {
            $notification = match (true) {
                $warnedCount > 0 => Notification::make()->warning()->title('Import complete with warnings'),
                $ignoredLine !== null => Notification::make()->warning()->title('Import complete, some columns were ignored'),
                default => Notification::make()->success()->title('Import complete'),
            };

            $notification
                ->body(NotificationText::plain(implode("\n\n", array_filter([$this->countsLine($importedCount, 0, $service), $ignoredLine, ...$warningLines]))))
                ->sendToDatabase($user);

            return;
        }

        $failedCsvPath = $this->storeFailedRowsCsv($headers, $failedRows, $dialect);

        if (! $this->userMayStillImport($user)) {
            Storage::disk('local')->delete($failedCsvPath);

            return;
        }

        $notListedLine = $this->failedRowsNotListedLine($failedCount, count($failedRows));

        $errorSummary = collect($failedRows)
            ->take(5)
            ->map(fn ($r) => "Row {$r['row']}: {$r['error']}")
            ->implode("\n");

        Notification::make()
            ->warning()
            ->title('Import complete with errors')
            ->body(NotificationText::plain(implode("\n\n", array_filter([$this->countsLine($importedCount, $failedCount, $service), $ignoredLine, $notListedLine, $errorSummary, ...$warningLines]))))
            ->actions([$this->failedRowsAction($failedCsvPath)])
            ->sendToDatabase($user);
    }

    /**
     * The counts of the notification: "Imported: N | Failed: M" when the import only creates, and the created and the
     * updated deals apart in the other modes.
     */
    private function countsLine(int $importedCount, int $failedCount, DealImportService $service): string
    {
        $counts = $this->outcomeCounts($importedCount, $failedCount, $service);

        if ($this->mode === ImportMode::CreateOnly) {
            return "Imported: {$importedCount} | Failed: {$counts['failed']}";
        }

        return "Created: {$counts['created']} | Updated: {$counts['updated']} | Failed: {$counts['failed']}";
    }

    /**
     * The warnings of the notification: how many rows were imported without a link that was not found, then the first
     * ones, one per line. Nothing when no row warned.
     *
     * @param  array<int, array{row: int, warning: string}>  $warnings
     * @return array<int, string>
     */
    private function warningsLines(int $warnedCount, array $warnings): array
    {
        if ($warnedCount === 0) {
            return [];
        }

        $line = 'Rows imported without a contact or company that was not found: '.number_format($warnedCount).'.';

        if ($warnedCount > self::WARNINGS_LISTED) {
            $line .= ' The first '.self::WARNINGS_LISTED.' are listed below.';
        }

        return [
            $line,
            collect($warnings)->map(fn (array $warning): string => "Row {$warning['row']}: {$warning['warning']}")->implode("\n"),
        ];
    }

    /**
     * The created, updated and failed rows of the run, for the notification and the security log alike.
     *
     * @return array{created: int, updated: int, failed: int}
     */
    private function outcomeCounts(int $importedCount, int $failedCount, DealImportService $service): array
    {
        $updatedCount = $this->mode === ImportMode::CreateOnly ? 0 : $service->updatedDealsCount();

        return ['created' => $importedCount - $updatedCount, 'updated' => $updatedCount, 'failed' => $failedCount];
    }

    /**
     * The file became unreadable: what was imported before is kept, so when rows were handled the user is told how far
     * the import went instead of a plain failure.
     *
     * @param  array<int, array{row: int, data: array<string, string>, error: string}>  $failedRows
     * @param  array<int, string>|null  $headers
     * @param  array<int, string>  $ignoredColumns
     * @param  array<int, array{row: int, warning: string}>  $warnings
     */
    private function handleUnreadableFile(UnreadableImportFileException $exception, int $importedCount, int $failedCount, array $failedRows, ?array $headers, int $lastRowRead, array $ignoredColumns, CsvDialect $dialect, DealImportService $service, int $warnedCount, array $warnings): void
    {
        Storage::disk('local')->delete($this->filePath);

        $user = User::find($this->userId);

        $this->logImportOutcome('deals', $importedCount > 0 || $failedCount > 0 ? 'stopped' : 'unreadable', $user, $this->outcomeCounts($importedCount, $failedCount, $service));

        if (! $user || ! $this->userMayStillImport($user)) {
            return;
        }

        if ($importedCount === 0 && $failedRows === []) {
            Notification::make()
                ->danger()
                ->title('Import failed')
                ->body(NotificationText::plain($exception->userMessage ?? "We couldn't read this file. Upload a CSV or an Excel (.xlsx) file whose first sheet starts with a header row."))
                ->sendToDatabase($user);

            return;
        }

        $notification = Notification::make()
            ->warning()
            ->title('Import stopped partway')
            ->body(NotificationText::plain(implode("\n\n", array_filter([
                $this->countsLine($importedCount, $failedCount, $service).". The file could not be read after row {$lastRowRead}, so the rest of it was not imported. The deals above were kept; import the remaining rows in a new file.",
                $this->ignoredColumnsLine($ignoredColumns),
                $this->failedRowsNotListedLine($failedCount, count($failedRows)),
                ...$this->warningsLines($warnedCount, $warnings),
            ]))));

        if ($failedRows !== [] && $headers !== null) {
            $failedCsvPath = $this->storeFailedRowsCsv($headers, $failedRows, $dialect);

            if (! $this->userMayStillImport($user)) {
                Storage::disk('local')->delete($failedCsvPath);

                return;
            }

            $notification->actions([$this->failedRowsAction($failedCsvPath)]);
        }

        $notification->sendToDatabase($user);
    }

    /**
     * The import crashed or timed out: the deals written so far are kept, and the user is told, because nothing else
     * would. Deals have no natural key, so a file imported again would add its rows without an id a second time.
     */
    public function failed(?Throwable $exception): void
    {
        $this->releaseImportExportSlot();

        Storage::disk('local')->delete($this->filePath);

        $user = User::find($this->userId);

        $this->logImportOutcome('deals', 'aborted', $user, null);

        if (! $user) {
            return;
        }

        Notification::make()
            ->danger()
            ->title('Import failed')
            ->body(NotificationText::plain($this->mode->createsNew()
                ? 'Something went wrong while importing your file. The deals imported so far were kept. Check the deals list before you upload the file again: rows without an id would be added a second time.'
                : 'Something went wrong while importing your file. The deals updated so far were kept; you can upload the file again.'))
            ->sendToDatabase($user);
    }
}
