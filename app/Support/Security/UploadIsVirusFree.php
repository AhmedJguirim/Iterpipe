<?php

namespace App\Support\Security;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Scans a new upload with ClamAV when the form is submitted, before Filament stores it (FEAT-216). Mirrors
 * ContactMailAttachments::scanProblem() (FEAT-199). The infected temporary file is not deleted here: it stays in the
 * Livewire state, and a resubmit would make Filament's own rules read a missing file. It is removed with the other
 * temporary uploads.
 */
final class UploadIsVirusFree implements ValidationRule
{
    public const INFECTED_MESSAGE = 'This file looks like it contains a virus, so it was not accepted. Choose another file.';

    public const UNAVAILABLE_MESSAGE = 'The virus scan is not available right now, so this file cannot be accepted. Try again in a few minutes.';

    /**
     * @param  string  $upload  the label written to the security log: organization_logo, contact_import, company_import, catalog_import or deal_import
     */
    public function __construct(private string $upload) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (config('security.antivirus.enabled') !== true) {
            return;
        }

        if (! $value instanceof UploadedFile) {
            return;
        }

        $result = app(VirusScanner::class)->scan((string) $value->getRealPath());

        if ($result->isInfected()) {
            SecurityLog::refusal('file_upload.refused', ['upload' => $this->upload, 'reason' => 'virus', 'signature' => $result->signature]);
            $fail(self::INFECTED_MESSAGE);

            return;
        }

        if ($result->isClean()) {
            return;
        }

        if (config('security.antivirus.when_unavailable') !== 'allow') {
            SecurityLog::refusal('file_upload.refused', ['upload' => $this->upload, 'reason' => 'scanner_unavailable']);
            $fail(self::UNAVAILABLE_MESSAGE);

            return;
        }

        SecurityLog::warning('file_upload.not_scanned', auth()->user(), ['upload' => $this->upload]);
    }
}
