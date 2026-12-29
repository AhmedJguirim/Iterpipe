<?php

namespace App\Services\Exports;

use App\Enums\ExportFormat;
use App\Models\Activity;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Task;
use App\Services\ActivityExportWriter;
use App\Services\CatalogItemExportWriter;
use App\Services\CompanyExportWriter;
use App\Services\ContactExportWriter;
use App\Services\DealExportWriter;
use App\Services\InvoiceExportWriter;
use App\Services\QuoteExportWriter;
use App\Services\RecurringInvoiceExportWriter;
use App\Services\TaskExportWriter;
use App\Support\LocalTime;
use App\Support\TemporaryFile;
use Closure;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;
use ZipArchive;

/**
 * Writes every kind of record of one organization to one ZIP (FEAT-221): a `README.txt` and one file per kind
 * (`contacts`, `companies`, `deals`, `tasks`, `activities`, `invoices`, `payments`, `quotes`, `catalog-items`,
 * `recurring-invoices`), all in the chosen format, in this order. Each file has the columns of the list export of the
 * same records, written by the same writers, so the contacts and companies files can be imported again and a cell
 * starting with `=`, `+`, `-` or `@` is neutralised the same way. A file is written even when there is no record (header
 * row only). Archived (soft-deleted) contacts, companies and tasks are left out, like in the list exports; the invoices
 * and quotes are every status, drafts included, and the recurring invoices every state. The README names the
 * organization by its id only, never by its name. A `definitions/` folder then holds how the organization is set up
 * (tags, company types, custom fields, pipeline stages, lost reasons, segments, email templates), for reference only: see
 * {@see OrganizationDefinitionsWriter}. Those files are not counted as records.
 */
class OrganizationArchiveWriter
{
    private const CHUNK_SIZE = 500;

    private const TIMESTAMP_FORMAT = 'd-m-Y H:i';

    private const README_FILE = 'README.txt';

    private const ZIP_ERROR = 'Could not write the export archive.';

    /**
     * @param  string  $timezone  A valid timezone identifier: the timezone of the organization.
     * @param  string  $homeCurrency  The currency code of the organization.
     */
    public function __construct(
        private readonly int $organizationId,
        private readonly string $timezone,
        private readonly string $homeCurrency,
    ) {}

    /**
     * Writes the ZIP.
     *
     * @return int The number of records written over the ten record files (the definition files are not counted).
     */
    public function write(string $zipPath, ExportFormat $format): int
    {
        $temporaryPaths = [];

        try {
            $readme = TemporaryFile::reserve('everything-', 'txt');
            $temporaryPaths[] = $readme;

            if (file_put_contents($readme, implode("\n", $this->readmeLines($format))."\n") === false) {
                throw new RuntimeException(self::ZIP_ERROR);
            }

            $files = [self::README_FILE => $readme];
            $total = 0;

            foreach ($this->parts($format) as $name => $write) {
                $path = TemporaryFile::reserve('everything-', $format->value);
                $temporaryPaths[] = $path;
                $files["{$name}.{$format->value}"] = $path;

                $total += $write($path);
            }

            foreach ((new OrganizationDefinitionsWriter($this->organizationId))->parts($format) as $name => $write) {
                $path = TemporaryFile::reserve('everything-', $format->value);
                $temporaryPaths[] = $path;
                $files["{$name}.{$format->value}"] = $path;

                $write($path);
            }

            $zip = new ZipArchive;

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException(self::ZIP_ERROR);
            }

            foreach ($files as $name => $file) {
                if ($zip->addFile($file, $name) === false) {
                    $zip->close();

                    throw new RuntimeException(self::ZIP_ERROR);
                }
            }

            if ($zip->close() === false) {
                throw new RuntimeException(self::ZIP_ERROR);
            }

            return $total;
        } finally {
            foreach ($temporaryPaths as $temporaryPath) {
                @unlink($temporaryPath);
            }
        }
    }

    /**
     * What each file is written by, in the order of the ZIP: a closure taking the path of the file and returning the
     * number of records written to it.
     *
     * @return array<string, Closure(string): int>
     */
    private function parts(ExportFormat $format): array
    {
        $org = $this->organizationId;
        $invoices = new InvoiceExportWriter($this->timezone, $this->homeCurrency);

        return [
            'contacts' => fn (string $path): int => (new ContactExportWriter(
                CustomField::forOrganization($org)->orderBy('order')->get(),
            ))->write($path, $format, [
                Contact::query()->forOrganization($org)->with(['tags', 'companies', 'owner'])->lazyById(self::CHUNK_SIZE),
            ]),
            'companies' => fn (string $path): int => (new CompanyExportWriter(
                CompanyCustomField::forOrganization($org)->orderBy('order')->get(),
            ))->write($path, $format, [
                Company::query()->forOrganization($org)
                    ->with(['address', 'companyTypeWithTrashed', 'owner'])
                    ->withCount('contacts')
                    ->lazyById(self::CHUNK_SIZE),
            ]),
            'deals' => fn (string $path): int => (new DealExportWriter($this->timezone, $this->homeCurrency))->write($path, $format, [
                Deal::query()->forOrganization($org)->with([
                    'pipelineStage',
                    'lostReason',
                    'owner',
                    'contact' => fn (BelongsTo $query) => $query->withTrashed(),
                    'companyWithTrashed',
                ])->lazyById(self::CHUNK_SIZE),
            ]),
            'tasks' => fn (string $path): int => (new TaskExportWriter($this->timezone))->write($path, $format, [
                Task::query()->forOrganization($org)->with([
                    'owner',
                    'contact' => fn (BelongsTo $query) => $query->withTrashed(),
                    'deal',
                ])->lazyById(self::CHUNK_SIZE),
            ]),
            'activities' => fn (string $path): int => (new ActivityExportWriter($this->timezone))->write($path, $format, [
                Activity::query()->forOrganization($org)->with([
                    'user',
                    'contact' => fn (BelongsTo $query) => $query->withTrashed(),
                    'deal',
                    'company' => fn (BelongsTo $query) => $query->withTrashed(),
                ])->lazyById(self::CHUNK_SIZE),
            ]),
            'invoices' => fn (string $path): int => ExportFileWriter::write(
                $path,
                $invoices->invoiceHeaders($format),
                [
                    Invoice::query()->forOrganization($org)->withHomeAmount($this->homeCurrency)->with([
                        'contact' => fn (BelongsTo $query) => $query->withTrashed(),
                        'company',
                        'deal',
                        'creator',
                    ])->lazyById(self::CHUNK_SIZE, 'invoices.id', 'id'),
                ],
                fn (Invoice $invoice): array => $invoices->invoiceRow($invoice, $format),
            ),
            'payments' => fn (string $path): int => ExportFileWriter::write(
                $path,
                $invoices->paymentHeaders($format),
                [
                    InvoicePayment::query()->forOrganization($org)->with(['invoice', 'recordedBy'])->lazyById(self::CHUNK_SIZE),
                ],
                fn (InvoicePayment $payment): array => $invoices->paymentRow($payment, $format),
            ),
            'quotes' => fn (string $path): int => (new QuoteExportWriter($this->timezone))->write($path, $format, [
                Quote::query()->forOrganization($org)->with(['contact', 'company', 'deal', 'creator', 'convertedInvoice'])->lazyById(self::CHUNK_SIZE),
            ]),
            'catalog-items' => fn (string $path): int => (new CatalogItemExportWriter($this->timezone, $this->homeCurrency))->write($path, $format, [
                CatalogItem::query()->forOrganization($org)->lazyById(self::CHUNK_SIZE),
            ]),
            'recurring-invoices' => fn (string $path): int => (new RecurringInvoiceExportWriter($this->timezone))->write($path, $format, [
                RecurringInvoice::query()->forOrganization($org)->with(['contact', 'company', 'deal', 'creator', 'lines'])->lazyById(self::CHUNK_SIZE),
            ]),
        ];
    }

    /**
     * @return list<string>
     */
    private function readmeLines(ExportFormat $format): array
    {
        $madeAt = LocalTime::format(now(), self::TIMESTAMP_FORMAT, $this->timezone);
        $ext = $format->value;

        return [
            "Export of organization #{$this->organizationId}, made {$madeAt} ({$this->timezone}).",
            '',
            "contacts.{$ext}: the contacts, with their tags, companies and custom fields. Re-import it with Contacts > Import Excel.",
            "companies.{$ext}: the companies, with their address, type and custom fields. Re-import it with Companies > Import Excel.",
            "deals.{$ext}: the deals of the pipeline.",
            "tasks.{$ext}: the tasks.",
            "activities.{$ext}: the activities (calls, meetings, notes, emails).",
            "invoices.{$ext}: the invoices, drafts included, with their amount in {$this->homeCurrency}.",
            "payments.{$ext}: the payments and refunds of those invoices.",
            "quotes.{$ext}: the quotes, drafts included, with the invoice each one was converted to.",
            "catalog-items.{$ext}: the products and services of the catalog, with their price in {$this->homeCurrency}.",
            "recurring-invoices.{$ext}: the recurring invoices (monthly templates), with the total of one invoice of each.",
            '',
            'The definitions folder shows how the organization is set up. Its files are for reference: they cannot be imported.',
            "definitions/tags.{$ext}: the tags.",
            "definitions/company-types.{$ext}: the company types.",
            "definitions/contact-custom-fields.{$ext}: the custom fields of contacts, with their type, options and whether they are required or unique.",
            "definitions/company-custom-fields.{$ext}: the custom fields of companies, the same way.",
            "definitions/pipeline-stages.{$ext}: the stages of the pipeline, in board order, with their win probability and the task created when a deal enters them.",
            "definitions/lost-reasons.{$ext}: the reasons a deal can be lost.",
            "definitions/segments.{$ext}: the segments and their rules, written as sentences.",
            "definitions/email-templates.{$ext}: the email templates, with their message as HTML.",
            '',
            'Archived (deleted) contacts, companies, tasks, catalog items, tags, company types, custom fields and lost reasons are not included.',
            'Timestamps are in the organization\'s timezone, named in each header. Calendar dates are not shifted.',
        ];
    }
}
