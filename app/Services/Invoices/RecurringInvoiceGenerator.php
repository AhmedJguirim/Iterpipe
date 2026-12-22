<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Exceptions\InvoiceLinesRefused;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\RecurringInvoiceLine;
use App\Support\LocalTime;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only code that creates invoices from the recurring templates. Every invoice is a Draft and nothing is sent. Each
 * invoice and the move of its template commit together, one transaction per invoice, and a template makes at most one
 * invoice per month.
 *
 * Lock order inside that transaction: the template is read without a lock, then its contact and then its company are
 * locked (shared), then the template is read again and locked for update. `ContactMerger` and `CompanyMerger` lock the
 * contact or company first and then update the templates, so locking the template first could deadlock with a merge.
 */
class RecurringInvoiceGenerator
{
    public const MAX_PER_TEMPLATE_PER_RUN = 12;

    public function __construct(private InvoiceLines $invoiceLines) {}

    /**
     * Makes the due invoices of the organization's templates, "today" being the date in its timezone. A template that
     * can't generate is reported in `skipped` with its reason, one that failed unexpectedly in `failed`; neither stops
     * the others.
     *
     * `late` counts the drafts of `created` that were saved as late.
     *
     * @return array{created: int, late: int, skipped: array<int, string>, failed: list<int>}
     */
    public function generateDue(Organization $organization): array
    {
        return app(TenantContext::class)->run($organization->getKey(), function () use ($organization): array {
            $today = LocalTime::todayDate(Organization::validTimezoneOrUtc($organization->timezone));
            $created = 0;
            $late = 0;
            $skipped = [];
            $failed = [];

            $ids = $this->templates($organization)
                ->due($today)
                ->orderBy('next_issue_on')
                ->orderBy('id')
                ->pluck('id');

            foreach ($ids as $id) {
                try {
                    for ($handled = 0; $handled < self::MAX_PER_TEMPLATE_PER_RUN; $handled++) {
                        $outcome = $this->makeNext($organization, $id, $today);

                        if ($outcome === null) {
                            break;
                        }

                        if (is_string($outcome)) {
                            $skipped[$id] = $outcome;

                            break;
                        }

                        if ($outcome instanceof Invoice) {
                            $created++;
                            $late += (int) $outcome->recurring_late;
                        }
                    }
                } catch (InvoiceLinesRefused $exception) {
                    $skipped[$id] = $exception->getMessage();
                } catch (Throwable $exception) {
                    report($exception);

                    $failed[] = $id;
                }
            }

            return ['created' => $created, 'late' => $late, 'skipped' => $skipped, 'failed' => $failed];
        });
    }

    /**
     * Why the template can't make an invoice now, in a sentence meant for the user, or null when it can. A contact or
     * company that can't be read at all counts as deleted.
     */
    public function blockedReason(RecurringInvoice $template): ?string
    {
        if ($template->contact_id !== null && ($template->contact === null || $template->contact->trashed() || $template->contact->isErased())) {
            return 'The contact of this recurring invoice was deleted.';
        }

        if ($template->company_id !== null && ($template->company === null || $template->company->trashed())) {
            return 'The company of this recurring invoice was deleted.';
        }

        if ($template->lines->isEmpty()) {
            return 'This recurring invoice has no lines.';
        }

        return null;
    }

    /**
     * Handles the next month of the template in one transaction: makes its draft, unless the month already has one, and
     * moves the template forward.
     *
     * @return Invoice|false|string|null the draft when one was made, false when the month already had its invoice, the
     *                                   reason when the template can't generate, null when there is nothing (more) to do
     *
     * @throws InvoiceLinesRefused when the lines of the template can't make an invoice (nothing is written)
     */
    private function makeNext(Organization $organization, int $id, string $today): Invoice|false|string|null
    {
        return DB::transaction(function () use ($organization, $id, $today): Invoice|false|string|null {
            $seen = $this->templates($organization)->find($id);

            if ($seen === null) {
                return null;
            }

            $contact = $seen->contact_id === null ? null : Contact::withTrashed()->whereKey($seen->contact_id)->sharedLock()->first();
            $company = $seen->company_id === null ? null : Company::withTrashed()->whereKey($seen->company_id)->sharedLock()->first();

            $template = $this->templates($organization)->due($today)->whereKey($id)->lockForUpdate()->first();

            if ($template === null || $template->contact_id !== $seen->contact_id || $template->company_id !== $seen->company_id) {
                return null;
            }

            $template->setRelation('contact', $contact);
            $template->setRelation('company', $company);

            $reason = $this->blockedReason($template);

            if ($reason !== null) {
                return $reason;
            }

            $period = CarbonImmutable::instance($template->next_issue_on)->startOfMonth();
            $alreadyMade = $template->invoices()->where('recurring_period', $period->toDateString())->exists();

            $draft = $alreadyMade ? false : $this->createDraft($organization, $template, $period, $today);

            $template->forceFill([
                'next_issue_on' => $template->issueDateIn($period->addMonth())->toDateString(),
                'invoices_created' => $template->invoices_created + ($alreadyMade ? 0 : 1),
            ])->save();

            return $draft;
        });
    }

    /**
     * @return Builder<RecurringInvoice>
     */
    private function templates(Organization $organization): Builder
    {
        return RecurringInvoice::query()->forOrganization($organization->getKey());
    }

    /**
     * Writes the Draft invoice of the template's next date, with its number and its lines. It is late when that date is
     * already before today.
     *
     * @throws InvoiceLinesRefused
     */
    private function createDraft(Organization $organization, RecurringInvoice $template, CarbonImmutable $period, string $today): Invoice
    {
        $issuedAt = CarbonImmutable::instance($template->next_issue_on);

        return InvoiceNumbers::withNextNumber($organization, function (string $number) use ($template, $period, $today, $issuedAt): Invoice {
            $invoice = new Invoice;

            $invoice->fill([
                'organization_id' => $template->organization_id,
                'contact_id' => $template->contact_id,
                'company_id' => $template->company_id,
                'deal_id' => $template->deal_id,
                'currency' => $template->currency,
                'payment_terms' => $template->payment_terms,
                'default_tax_rate' => $template->default_tax_rate,
                'tax_exempt_note' => $template->tax_exempt_note,
                'notes' => $template->notes,
                'created_by' => $template->created_by,
                'invoice_number' => $number,
                'amount' => '0.00',
                'status' => InvoiceStatus::Draft,
                'issued_at' => $issuedAt->toDateString(),
                'due_at' => $issuedAt->addDays($template->payment_terms)->toDateString(),
            ]);

            $invoice->forceFill([
                'recurring_invoice_id' => $template->id,
                'recurring_period' => $period->toDateString(),
                'recurring_late' => $issuedAt->toDateString() < $today,
            ]);

            $invoice->save();

            $this->invoiceLines->replace($invoice, $template->lines->map(fn (RecurringInvoiceLine $line): array => [
                'description' => $line->description,
                'quantity' => (string) $line->quantity,
                'unit_price' => (string) $line->unit_price,
                'tax_rate' => (string) $line->tax_rate,
            ])->values()->all());

            return $invoice;
        });
    }
}
