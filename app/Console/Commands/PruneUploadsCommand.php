<?php

namespace App\Console\Commands;

use App\Support\Mail\ContactMailAttachments;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToRetrieveMetadata;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/**
 * Deletes the abandoned temporary uploads and import files after 24 hours, the failed-rows files after 7 days and the
 * contact mail attachments left behind after 48 hours.
 */
class PruneUploadsCommand extends Command
{
    /**
     * Longer than the longest an import can wait and run (`retryUntil()` 3 hours + `$timeout` 1740 s),
     * and than Livewire's own one-day cleanup.
     */
    private const KEEP_HOURS = 24;

    /**
     * Files attached to a contact mail (FEAT-193) are deleted when their ledger row is final; this is the backstop. Far above a
     * normal delivery (3 tries, backoff 60 s + 300 s): a mail delivered later is cancelled as "attachment missing".
     */
    private const CONTACT_MAIL_ATTACHMENT_KEEP_HOURS = 48;

    /** Import upload folders on the local disk (top level only). */
    private const IMPORT_DIRECTORIES = ['contact-imports', 'company-imports', 'catalog-imports', 'deal-imports'];

    /**
     * As long as the signed download link (`ReportsImportResults::failedRowsAction()`), so the file always outlives its link.
     */
    private const FAILED_ROWS_KEEP_DAYS = 7;

    /** Failed-rows files (also the names written before SEC-49) keep the 7-day rule, not the 24-hour one. */
    private const FAILED_ROWS_PATTERN = '/^failed-(?:o[1-9][0-9]*-u[1-9][0-9]*-)?[A-Za-z0-9]{40}\.csv\z/';

    protected $signature = 'uploads:prune';

    protected $description = 'Delete the temporary and abandoned import uploads older than 24 hours, the contact mail attachments older than 48 hours and the failed-rows files older than 7 days';

    public function handle(): int
    {
        $limit = now()->subHours(self::KEEP_HOURS)->getTimestamp();
        $failedRowsLimit = now()->subDays(self::FAILED_ROWS_KEEP_DAYS)->getTimestamp();
        $deleted = 0;

        if (! FileUploadConfiguration::isUsingS3()) {
            $storage = FileUploadConfiguration::storage();
            $deleted += $this->pruneFiles($storage, $storage->allFiles(FileUploadConfiguration::path()), $limit);
        }

        $local = Storage::disk('local');

        foreach (self::IMPORT_DIRECTORIES as $directory) {
            $deleted += $this->pruneFiles($local, $local->files($directory), $limit, failedRowsLimit: $failedRowsLimit);
        }

        $attachmentLimit = now()->subHours(self::CONTACT_MAIL_ATTACHMENT_KEEP_HOURS)->getTimestamp();
        $deleted += $this->pruneFiles($local, $local->files(ContactMailAttachments::DIRECTORY), $attachmentLimit);

        $this->comment("Deleted {$deleted} upload ".Str::plural('file', $deleted).'.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $files
     * @param  int|null  $failedRowsLimit  Timestamp before which a failed-rows file is old; null = no special rule.
     */
    private function pruneFiles(Filesystem $disk, array $files, int $limit, ?int $failedRowsLimit = null): int
    {
        $deleted = 0;

        foreach ($files as $file) {
            $isFailedRows = $failedRowsLimit !== null && preg_match(self::FAILED_ROWS_PATTERN, basename($file)) === 1;

            if (! $this->isOlderThan($disk, $file, $isFailedRows ? $failedRowsLimit : $limit)) {
                continue;
            }

            $this->info("Deleting {$file}...");
            $disk->delete($file);
            $deleted++;
        }

        return $deleted;
    }

    /**
     * A file that vanished since the listing (Livewire's cleanup, a finishing import) is not old: skip it.
     */
    private function isOlderThan(Filesystem $disk, string $file, int $limit): bool
    {
        try {
            return $disk->lastModified($file) < $limit;
        } catch (UnableToRetrieveMetadata) {
            return false;
        }
    }
}
