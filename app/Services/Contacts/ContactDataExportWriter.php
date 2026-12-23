<?php

namespace App\Services\Contacts;

use App\Enums\ExportFormat;
use App\Enums\OutboundEmailStatus;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\CustomField;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\OutboundEmail;
use App\Models\OutboundEmailCc;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Segment;
use App\Models\Task;
use App\Services\ActivityExportWriter;
use App\Services\ContactExportWriter;
use App\Services\DealExportWriter;
use App\Services\Exports\ExportCells;
use App\Services\Exports\ExportFileWriter;
use App\Services\InvoiceExportWriter;
use App\Services\QuoteExportWriter;
use App\Services\RecurringInvoiceExportWriter;
use App\Services\TaskExportWriter;
use App\Support\LocalTime;
use App\Support\TemporaryFile;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use RuntimeException;
use Spatie\SimpleExcel\SimpleExcelWriter;
use ZipArchive;

/**
 * Writes everything the organization holds about one person (GDPR access and portability, FEAT-218): in Excel one file
 * with a sheet per part, in CSV a ZIP with one CSV file per part and a `README.txt`.
 *
 * The parts, always all written (header row only when empty): the read me, the contact, the contacts merged into it
 * (with what they held before the merge), its activities, tasks (deleted ones too), deals (as primary contact),
 * invoices (drafts too) and their payments, quotes (drafts too), recurring invoices (paused and finished ones too), the
 * segments it is in and its sent-email ledger (as To or Cc). Every query is scoped to the organization of the contact
 * and to the contact and the contacts merged into it, never to anything else. Formula safety, timestamps in the
 * organization timezone and number cells are those of the writers that already export each kind of record
 * ({@see ExportCells}). Neither the read me nor the file names carry the contact's name.
 */
class ContactDataExportWriter
{
    private const TIMESTAMP_FORMAT = 'd-m-Y H:i';

    private const README_SHEET = 'Read me';

    private const README_FILE = 'README.txt';

    /**
     * The parts after the read me: sheet name, CSV file name and the line the read me gives them.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const PARTS = [
        'contact' => ['Contact', 'contact.csv', 'the contact, with its tags, companies and custom fields.'],
        'merged' => ['Merged contacts', 'merged-contacts.csv', 'the contacts merged into this one, with what they held before the merge.'],
        'activities' => ['Activities', 'activities.csv', 'the activities linked to the contact.'],
        'tasks' => ['Tasks', 'tasks.csv', 'the tasks linked to the contact, deleted ones included.'],
        'deals' => ['Deals', 'deals.csv', 'the deals whose primary contact is the contact.'],
        'invoices' => ['Invoices', 'invoices.csv', 'the invoices billed to the contact, drafts included.'],
        'payments' => ['Payments', 'payments.csv', 'the payments and refunds of those invoices.'],
        'quotes' => ['Quotes', 'quotes.csv', 'the quotes made out to the contact, drafts included.'],
        'recurring' => ['Recurring invoices', 'recurring-invoices.csv', 'the recurring invoices (monthly templates) made out to the contact, paused and finished ones included.'],
        'segments' => ['Segments', 'segments.csv', 'the segments the contact is in now.'],
        'emails' => ['Sent emails', 'sent-emails.csv', 'the emails sent to the contact through the app, as To or Cc.'],
    ];

    private const CHUNK_SIZE = 500;

    /**
     * @param  string  $timezone  A valid timezone identifier: the timezone of the organization.
     * @param  string  $homeCurrency  The currency code of the organization, named in the header of the invoices' home amount.
     * @param  Collection<int, CustomField>  $customFields  The active custom fields of the organization, in column order.
     */
    public function __construct(
        private readonly string $timezone,
        private readonly string $homeCurrency,
        private readonly Collection $customFields,
    ) {}

    /**
     * Writes the file; the type comes from the format: an .xlsx with one sheet per part, or a ZIP of CSV files.
     *
     * @param  Contact  $contact  With its `tags`, `companies` and `owner` loaded.
     * @return int Always 1: the number of contacts the file is about.
     */
    public function write(string $path, ExportFormat $format, Contact $contact): int
    {
        $parts = $this->parts($contact, $format);

        if ($format === ExportFormat::Csv) {
            $this->writeZip($path, $contact, $format, $parts);

            return 1;
        }

        $writer = SimpleExcelWriter::create($path, 'xlsx')->noHeaderRow();
        $writer->nameCurrentSheet(self::README_SHEET);

        ExportFileWriter::writeSheet(
            $writer,
            ExportCells::headers([self::README_SHEET], $format),
            [$this->readmeLines($contact)],
            fn (string $line): array => ExportCells::row([$line], $format),
        );

        foreach ($parts as $key => $part) {
            $writer->addNewSheetAndMakeItCurrent(self::PARTS[$key][0]);

            ExportFileWriter::writeSheet($writer, $part['headers'], $part['chunks'](), $part['row']);
        }

        $writer->close();

        return 1;
    }

    /**
     * Every part after the read me: its headers, a function giving its records one chunk at a time, and the one turning
     * a record into the final cells.
     *
     * @return array<string, array{headers: array<int, string>, chunks: Closure(): iterable<int, iterable<int, mixed>>, row: Closure(mixed): array<int, string|int|float>}>
     */
    private function parts(Contact $contact, ExportFormat $format): array
    {
        $organizationId = $contact->organization_id;
        $mergedIds = $contact->mergedInIds();
        $ids = [...$mergedIds, $contact->id];

        $contactWriter = new ContactExportWriter($this->customFields);
        $activityWriter = new ActivityExportWriter($this->timezone);
        $taskWriter = new TaskExportWriter($this->timezone);
        $dealWriter = new DealExportWriter($this->timezone, $this->homeCurrency);
        $invoiceWriter = new InvoiceExportWriter($this->timezone, $this->homeCurrency);
        $quoteWriter = new QuoteExportWriter($this->timezone);
        $recurringWriter = new RecurringInvoiceExportWriter($this->timezone);

        return [
            'contact' => [
                'headers' => $contactWriter->headers($format),
                'chunks' => fn (): array => [[$contact]],
                'row' => fn (Contact $row): array => $contactWriter->row($row, $format),
            ],
            'merged' => [
                'headers' => [
                    ...$contactWriter->headers($format),
                    ...ExportCells::headers(['merged into id', "merged at ({$this->timezone})", 'merge snapshot'], $format),
                ],
                'chunks' => fn (): array => [$this->mergedContacts($organizationId, $mergedIds)],
                'row' => fn (Contact $row): array => [
                    ...$contactWriter->row($row, $format),
                    ...ExportCells::row([
                        (int) $row->merged_into_id,
                        (string) LocalTime::format($row->merged_at, self::TIMESTAMP_FORMAT, $this->timezone),
                        $row->merge_snapshot === null ? '' : (string) json_encode($row->merge_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ], $format),
                ],
            ],
            'activities' => [
                'headers' => $activityWriter->headers($format),
                'chunks' => fn (): array => [Activity::query()
                    ->forOrganization($organizationId)
                    ->with([
                        'user',
                        'contact' => fn (BelongsTo $query) => $query->withTrashed(),
                        'deal',
                        'company' => fn (BelongsTo $query) => $query->withTrashed(),
                    ])
                    ->whereIn('contact_id', $ids)
                    ->lazyById(self::CHUNK_SIZE)],
                'row' => fn (Activity $row): array => $activityWriter->row($row, $format),
            ],
            'tasks' => [
                'headers' => $taskWriter->headers($format),
                'chunks' => fn (): array => [Task::query()
                    ->withTrashed()
                    ->forOrganization($organizationId)
                    ->with(['owner', 'contact' => fn (BelongsTo $query) => $query->withTrashed(), 'deal'])
                    ->whereIn('contact_id', $ids)
                    ->lazyById(self::CHUNK_SIZE)],
                'row' => fn (Task $row): array => $taskWriter->row($row, $format),
            ],
            'deals' => [
                'headers' => $dealWriter->headers($format),
                'chunks' => fn (): array => [Deal::query()
                    ->forOrganization($organizationId)
                    ->with(['pipelineStage', 'lostReason', 'owner', 'contact' => fn (BelongsTo $query) => $query->withTrashed(), 'companyWithTrashed'])
                    ->whereIn('contact_id', $ids)
                    ->lazyById(self::CHUNK_SIZE)],
                'row' => fn (Deal $row): array => $dealWriter->row($row, $format),
            ],
            'invoices' => [
                'headers' => $invoiceWriter->invoiceHeaders($format),
                'chunks' => fn (): array => [$this->invoices($organizationId, $ids)],
                'row' => fn (Invoice $row): array => $invoiceWriter->invoiceRow($row, $format),
            ],
            'payments' => [
                'headers' => $invoiceWriter->paymentHeaders($format),
                'chunks' => fn (): array => [$this->payments($organizationId, $ids)],
                'row' => fn (InvoicePayment $row): array => $invoiceWriter->paymentRow($row, $format),
            ],
            'quotes' => [
                'headers' => $quoteWriter->headers($format),
                'chunks' => fn (): array => [$this->quotes($organizationId, $ids)],
                'row' => fn (Quote $row): array => $quoteWriter->row($row, $format),
            ],
            'recurring' => [
                'headers' => $recurringWriter->headers($format),
                'chunks' => fn (): array => [$this->recurringInvoices($organizationId, $ids)],
                'row' => fn (RecurringInvoice $row): array => $recurringWriter->row($row, $format),
            ],
            'segments' => [
                'headers' => ExportCells::headers(['id', 'name', "member since ({$this->timezone})"], $format),
                'chunks' => fn (): array => [$this->segments($contact)],
                'row' => fn (Segment $row): array => ExportCells::row([
                    (int) $row->id,
                    (string) $row->name,
                    (string) LocalTime::format($row->pivot->getAttribute('created_at'), self::TIMESTAMP_FORMAT, $this->timezone),
                ], $format),
            ],
            'emails' => [
                'headers' => ExportCells::headers([
                    'id', 'as', 'kind', 'recipient email', 'status', "sent at ({$this->timezone})", "created at ({$this->timezone})",
                ], $format),
                'chunks' => fn (): array => [$this->sentEmails($organizationId, $ids)],
                'row' => fn (array $row): array => ExportCells::row([
                    $row['id'],
                    $row['as'],
                    $row['kind'],
                    $row['recipient'],
                    $row['status'],
                    (string) LocalTime::format($row['sent_at'], self::TIMESTAMP_FORMAT, $this->timezone),
                    (string) LocalTime::format($row['created_at'], self::TIMESTAMP_FORMAT, $this->timezone),
                ], $format),
            ],
        ];
    }

    /**
     * The contacts merged into the contact, in the order of the ids (deepest first).
     *
     * @param  list<int>  $mergedIds
     * @return Collection<int, Contact>
     */
    private function mergedContacts(int $organizationId, array $mergedIds): Collection
    {
        $positions = array_flip($mergedIds);

        return Contact::withTrashed()
            ->forOrganization($organizationId)
            ->with(['tags', 'companies', 'owner'])
            ->whereIn('id', $mergedIds)
            ->get()
            ->sortBy(fn (Contact $merged): int => $positions[$merged->getKey()])
            ->values();
    }

    /**
     * @param  list<int>  $contactIds
     * @return Collection<int, Invoice>
     */
    private function invoices(int $organizationId, array $contactIds): Collection
    {
        return Invoice::query()
            ->forOrganization($organizationId)
            ->withHomeAmount($this->homeCurrency)
            ->with([
                'contact' => fn (BelongsTo $query) => $query->withTrashed(),
                'company',
                'deal',
                'creator',
            ])
            ->whereIn('invoices.contact_id', $contactIds)
            ->orderBy('invoices.id')
            ->get();
    }

    /**
     * @param  list<int>  $contactIds
     * @return Collection<int, InvoicePayment>
     */
    private function payments(int $organizationId, array $contactIds): Collection
    {
        $invoiceIds = Invoice::query()
            ->forOrganization($organizationId)
            ->whereIn('contact_id', $contactIds)
            ->pluck('id')
            ->all();

        return InvoicePayment::query()
            ->forOrganization($organizationId)
            ->with(['invoice', 'recordedBy'])
            ->whereIn('invoice_id', $invoiceIds)
            ->orderBy('invoice_id')
            ->orderBy('paid_on')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<int>  $contactIds
     * @return Collection<int, Quote>
     */
    private function quotes(int $organizationId, array $contactIds): Collection
    {
        return Quote::query()
            ->forOrganization($organizationId)
            ->with(['contact', 'company', 'deal', 'creator', 'convertedInvoice'])
            ->whereIn('contact_id', $contactIds)
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<int>  $contactIds
     * @return Collection<int, RecurringInvoice>
     */
    private function recurringInvoices(int $organizationId, array $contactIds): Collection
    {
        return RecurringInvoice::query()
            ->forOrganization($organizationId)
            ->with(['contact', 'company', 'deal', 'creator', 'lines'])
            ->whereIn('contact_id', $contactIds)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, Segment>
     */
    private function segments(Contact $contact): Collection
    {
        return $contact->segments()
            ->forOrganization($contact->organization_id)
            ->orderBy('segments.name')
            ->get();
    }

    /**
     * The ledger rows of the mails sent to the contact (To), then those it was copied on (Cc), by creation, then To before Cc, then id.
     *
     * @param  list<int>  $contactIds
     * @return Collection<int, array{id: int, as: string, kind: string, recipient: string, status: string, sent_at: ?CarbonInterface, created_at: ?CarbonInterface}>
     */
    private function sentEmails(int $organizationId, array $contactIds): Collection
    {
        $to = OutboundEmail::query()
            ->forOrganization($organizationId)
            ->whereIn('contact_id', $contactIds)
            ->get()
            ->map(fn (OutboundEmail $email): array => [
                'id' => (int) $email->id,
                'as' => 'To',
                'kind' => (string) $email->kind?->getLabel(),
                'recipient' => (string) $email->recipient_email,
                'status' => (string) $email->status?->getLabel(),
                'sent_at' => $email->sent_at,
                'created_at' => $email->created_at,
            ]);

        $cc = OutboundEmailCc::query()
            ->forOrganization($organizationId)
            ->with('outboundEmail')
            ->whereIn('contact_id', $contactIds)
            ->get()
            ->map(fn (OutboundEmailCc $copy): array => [
                'id' => (int) $copy->outbound_email_id,
                'as' => 'Cc',
                'kind' => (string) $copy->outboundEmail?->kind?->getLabel(),
                'recipient' => (string) $copy->recipient_email,
                'status' => $copy->dropped_reason !== null
                    ? (string) OutboundEmailStatus::Cancelled->getLabel()
                    : (string) $copy->outboundEmail?->status?->getLabel(),
                'sent_at' => $copy->outboundEmail?->sent_at,
                'created_at' => $copy->outboundEmail?->created_at,
            ]);

        return $to->concat($cc)
            ->sort(fn (array $a, array $b): int => [
                $a['created_at']?->getTimestamp() ?? 0, $a['as'] === 'To' ? 0 : 1, $a['id'],
            ] <=> [
                $b['created_at']?->getTimestamp() ?? 0, $b['as'] === 'To' ? 0 : 1, $b['id'],
            ])
            ->values();
    }

    /**
     * The read me: what the file is about and one line per part. Never the contact's name.
     *
     * @return list<string>
     */
    private function readmeLines(Contact $contact, bool $asFiles = false): array
    {
        $exportedAt = LocalTime::format(now(), self::TIMESTAMP_FORMAT, $this->timezone);

        return [
            "Personal data held about contact #{$contact->id}, exported {$exportedAt} ({$this->timezone}).",
            ...array_map(
                fn (array $part): string => ($asFiles ? $part[1] : $part[0]).': '.$part[2],
                array_values(self::PARTS),
            ),
            'Timestamps are in the organization\'s timezone, named in each header. Calendar dates are not shifted.',
        ];
    }

    /**
     * @param  array<string, array{headers: array<int, string>, chunks: Closure(): iterable<int, iterable<int, mixed>>, row: Closure(mixed): array<int, string|int|float>}>  $parts
     */
    private function writeZip(string $path, Contact $contact, ExportFormat $format, array $parts): void
    {
        $temporaryPaths = [];

        try {
            $readme = TemporaryFile::reserve('contact-data-', 'txt');
            $temporaryPaths[] = $readme;

            if (file_put_contents($readme, implode("\n", $this->readmeLines($contact, asFiles: true))."\n") === false) {
                throw new RuntimeException('Could not write the contact data ZIP.');
            }

            $files = [self::README_FILE => $readme];

            foreach ($parts as $key => $part) {
                $csv = TemporaryFile::reserve('contact-data-', 'csv');
                $temporaryPaths[] = $csv;
                $files[self::PARTS[$key][1]] = $csv;

                ExportFileWriter::write($csv, $part['headers'], $part['chunks'](), $part['row']);
            }

            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not write the contact data ZIP.');
            }

            foreach ($files as $name => $file) {
                $zip->addFile($file, $name);
            }

            if ($zip->close() === false) {
                throw new RuntimeException('Could not write the contact data ZIP.');
            }
        } finally {
            foreach ($temporaryPaths as $temporaryPath) {
                @unlink($temporaryPath);
            }
        }
    }
}
