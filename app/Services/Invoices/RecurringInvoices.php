<?php

namespace App\Services\Invoices;

use App\Enums\InvoiceStatus;
use App\Enums\RecurringInvoiceState;
use App\Exceptions\LinesRefused;
use App\Exceptions\RecurringInvoiceRefused;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Organization;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Support\LineMath;
use App\Support\LocalTime;
use App\Support\MoneyLimit;
use App\Support\Security\SecurityLog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * The only code that creates, edits, pauses, resumes or deletes a recurring invoice template.
 *
 * Lock order, the one of the generator and of the mergers, which lock the contact or company before its documents (any
 * other order could deadlock with a merge): the record is read without a lock, then its contact and then its company
 * are locked (shared), then the record is read again and locked for update.
 *
 * - `createFromInvoice()`: the record is the invoice, and a per-organization advisory lock comes before everything (so
 *   two tabs can't pass the cap). The organization row is not locked, as that too could deadlock with a merge.
 * - `delete()`: the record is the template. Deleting it also updates its invoices (the foreign key sets them to null),
 *   which a merge locks before the templates.
 * - `update()`: the record is the template, and the contact and company locked are the submitted ones (the previous ones
 *   are not touched, so they need no lock), then the submitted deal, then the template. The deal comes before the
 *   template because deleting a deal locks the deal and then the templates that point to it.
 *
 * `pause()` and `resume()` lock the template only, as they touch no other row.
 */
class RecurringInvoices
{
    public const GONE_MESSAGE = 'This recurring invoice was deleted. Reload the page.';

    /** The only columns an edit writes from what it is given; every other column is the server's. */
    private const EDITABLE = [
        'contact_id',
        'company_id',
        'deal_id',
        'payment_terms',
        'default_tax_rate',
        'tax_exempt_note',
        'notes',
        'day_of_month',
        'ends_on',
        'max_invoices',
    ];

    public function __construct(private RecurringInvoiceGenerator $generator) {}

    /**
     * Stores a monthly template with a copy of the invoice's content and links the invoice to it, as the invoice of the
     * month it is dated in. Everything is read from the locked invoice; nothing is written when the call is refused.
     *
     * @throws RecurringInvoiceRefused
     */
    public function createFromInvoice(Invoice $invoice, User $user, int $dayOfMonth, string $startsOn, ?string $endsOn, ?int $maxInvoices): RecurringInvoice
    {
        $organizationId = (int) $invoice->organization_id;

        return app(TenantContext::class)->run($organizationId, fn (): RecurringInvoice => DB::transaction(function () use ($organizationId, $invoice, $user, $dayOfMonth, $startsOn, $endsOn, $maxInvoices): RecurringInvoice {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['recurring-invoice:'.$organizationId]);

            $source = $this->lockInvoice($organizationId, $invoice->getKey());

            $this->refuseUnlessCopyable($organizationId, $source);
            $this->refuseStartOutsideLimits($source, $startsOn);

            $template = new RecurringInvoice([
                'organization_id' => $organizationId,
                'contact_id' => $source->contact_id,
                'company_id' => $source->company_id,
                'deal_id' => $source->deal_id,
                'currency' => $source->currency,
                'payment_terms' => $source->payment_terms,
                'default_tax_rate' => $source->default_tax_rate,
                'tax_exempt_note' => $source->tax_exempt_note,
                'notes' => $source->notes,
                'day_of_month' => $dayOfMonth,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'max_invoices' => $maxInvoices,
                'created_by' => $user->getKey(),
            ]);

            $first = $template->firstIssueDateFrom(CarbonImmutable::parse($startsOn))->toDateString();

            if ($endsOn !== null && $first > $endsOn) {
                throw new RecurringInvoiceRefused('No invoice would be created before the end date. Choose a later end date.');
            }

            if (RecurringInvoice::query()->forOrganization($organizationId)->count() >= RecurringInvoice::MAX_PER_ORGANIZATION) {
                throw new RecurringInvoiceRefused('This organization already has '.RecurringInvoice::MAX_PER_ORGANIZATION.' recurring invoices. Delete one you no longer use, then try again.');
            }

            $template->forceFill(['next_issue_on' => $first])->save();

            foreach ($source->displayLines()->values() as $index => $line) {
                /** @var InvoiceLine $line */
                $template->lines()->create([
                    'organization_id' => $organizationId,
                    'position' => $index + 1,
                    'description' => $line->description,
                    'quantity' => (string) $line->quantity,
                    'unit_price' => (string) $line->unit_price,
                    'tax_rate' => (string) $line->tax_rate,
                ]);
            }

            $template->setRelation('contact', $source->contact);
            $template->setRelation('company', $source->company);
            $template->load('lines');

            $reason = $this->generator->blockedReason($template);

            if ($reason !== null) {
                throw new RecurringInvoiceRefused($reason);
            }

            $source->forceFill([
                'recurring_invoice_id' => $template->id,
                'recurring_period' => CarbonImmutable::instance($source->issued_at)->startOfMonth()->toDateString(),
            ])->save();

            $invoice->setRawAttributes($source->getAttributes(), true);
            $invoice->unsetRelation('recurringInvoice');

            return $template;
        }));
    }

    /**
     * Replaces the content, the lines and the schedule of the template; the change applies to the next drafts only, the
     * invoices already made are not touched. The contact, company and deal are checked in the template's organization
     * on locked rows, and nothing is written when the call is refused. A contact, company or deal left out of `$data`
     * is read as none. The template passed in is not changed.
     *
     * The next date keeps its month: a changed day moves it within that month (never before `starts_on`), and an edit
     * never skips a month. Only a template that was finished and no longer is, with a date already past, moves to the
     * first matching day from today.
     *
     * @param  array{contact_id?: int|string|null, company_id?: int|string|null, deal_id?: int|string|null, payment_terms?: int|string, default_tax_rate?: float|int|string, tax_exempt_note?: ?string, notes?: ?string, day_of_month?: int|string, ends_on?: ?string, max_invoices?: int|string|null}  $data
     * @param  list<mixed>  $lines
     *
     * @throws RecurringInvoiceRefused
     */
    public function update(RecurringInvoice $template, array $data, array $lines): RecurringInvoice
    {
        $organizationId = (int) $template->organization_id;
        $attributes = Arr::only($data, self::EDITABLE);
        $contactId = filled($attributes['contact_id'] ?? null) ? (int) $attributes['contact_id'] : null;
        $companyId = filled($attributes['company_id'] ?? null) ? (int) $attributes['company_id'] : null;
        $dealId = filled($attributes['deal_id'] ?? null) ? (int) $attributes['deal_id'] : null;

        $attributes = [...$attributes, 'contact_id' => $contactId, 'company_id' => $companyId, 'deal_id' => $dealId];

        return app(TenantContext::class)->run($organizationId, fn (): RecurringInvoice => DB::transaction(function () use ($organizationId, $template, $attributes, $lines, $contactId, $companyId, $dealId): RecurringInvoice {
            [$contact, $company] = $this->lockParties($organizationId, $contactId, $companyId);
            $deal = $this->lockDeal($organizationId, $dealId);
            $locked = $this->lockTemplate($template) ?? throw new RecurringInvoiceRefused(self::GONE_MESSAGE);

            $this->refuseUnusableParties($locked, $contactId, $contact, $companyId, $company);

            if ($dealId !== null && ($contactId === null || $deal?->contact_id !== $contactId)) {
                throw new RecurringInvoiceRefused('This deal can\'t be used. Pick another deal, then try again.');
            }

            $rows = $this->computeLineRows($locked, $lines);

            $this->applyChanges($locked, $attributes);
            $locked->save();
            $this->replaceLines($locked, $rows);

            return $locked;
        }));
    }

    /**
     * Stops the drafts until the template is resumed. A paused template is left as it is. False when it no longer exists.
     */
    public function pause(RecurringInvoice $template): bool
    {
        return DB::transaction(function () use ($template): bool {
            $locked = $this->lockTemplate($template);

            if ($locked === null) {
                return false;
            }

            if ($locked->paused_at === null) {
                $locked->forceFill(['paused_at' => now()])->save();
            }

            return true;
        });
    }

    /**
     * Starts the drafts again. A next date already past (in the organization's timezone) moves to the first matching day
     * from today, so the paused months are skipped; a date of today or later is kept, so no month is made twice. A
     * template that is not paused any more is left as it is.
     *
     * @throws RecurringInvoiceRefused when the template no longer exists
     */
    public function resume(RecurringInvoice $template): RecurringInvoice
    {
        return DB::transaction(function () use ($template): RecurringInvoice {
            $locked = $this->lockTemplate($template) ?? throw new RecurringInvoiceRefused(self::GONE_MESSAGE);

            if ($locked->paused_at === null) {
                return $locked;
            }

            $today = $this->today($locked->organization);
            $attributes = ['paused_at' => null];

            if ($locked->next_issue_on->toDateString() < $today) {
                $attributes['next_issue_on'] = $locked->firstIssueDateFrom(CarbonImmutable::parse($today))->toDateString();
            }

            $locked->forceFill($attributes)->save();

            return $locked;
        });
    }

    /**
     * Deletes the template and its lines, keeping every invoice made from it, and writes the security log line. Takes the
     * locks in the order of the class comment. False when it no longer exists.
     *
     * @throws RecurringInvoiceRefused when the template moved to another contact or company while the locks were taken
     */
    public function delete(RecurringInvoice $template): bool
    {
        $deleted = DB::transaction(function () use ($template): bool {
            $seen = $this->templateQuery($template)->first();

            if ($seen === null) {
                return false;
            }

            $this->lockParties((int) $seen->organization_id, $seen->contact_id, $seen->company_id);

            $locked = $this->lockTemplate($template);

            if ($locked === null) {
                return false;
            }

            if ($locked->contact_id !== $seen->contact_id || $locked->company_id !== $seen->company_id) {
                throw new RecurringInvoiceRefused('This recurring invoice was changed. Reload the page and try again.');
            }

            return (bool) $locked->delete();
        });

        if ($deleted) {
            SecurityLog::warning('recurring_invoice.deleted', auth()->user(), ['recurring_invoice_id' => $template->getKey()]);
        }

        return $deleted;
    }

    /**
     * The first state that applies: Finished, Paused, Blocked, else Active.
     */
    public function stateOf(RecurringInvoice $template): RecurringInvoiceState
    {
        return match (true) {
            $template->isFinished() => RecurringInvoiceState::Finished,
            $template->paused_at !== null => RecurringInvoiceState::Paused,
            $this->generator->blockedReason($template) !== null => RecurringInvoiceState::Blocked,
            default => RecurringInvoiceState::Active,
        };
    }

    /**
     * What happens next for the template, said after it was saved or resumed.
     */
    public function nextStepText(RecurringInvoice $template): string
    {
        return match ($this->stateOf($template)) {
            RecurringInvoiceState::Finished => 'No invoice is left to create.',
            RecurringInvoiceState::Paused => 'It is paused: no draft is created until you resume it.',
            RecurringInvoiceState::Blocked => (string) $this->generator->blockedReason($template),
            RecurringInvoiceState::Active => $this->nextDraftText($template),
        };
    }

    /**
     * The first date a template made from the invoice can start on: today (in the organization's timezone), or, when
     * later, the first day of the month after the invoice's date, as the invoice itself is that month's invoice.
     */
    public function earliestStart(Invoice $invoice): string
    {
        return $this->earliestStartDate($invoice)->toDateString();
    }

    /**
     * The last date a template made from the invoice can start on: two years after the earliest one.
     */
    public function latestStart(Invoice $invoice): string
    {
        return $this->earliestStartDate($invoice)->addYearsNoOverflow(2)->toDateString();
    }

    /**
     * The refusal of a start date before `earliestStart()`, also shown under the form field.
     */
    public static function startTooEarlyMessage(string $earliest): string
    {
        return 'Choose a start date on or after '.CarbonImmutable::parse($earliest)->format('M j, Y').'.';
    }

    /**
     * The refusal of a start date after `latestStart()`, also shown under the form field.
     */
    public static function startTooLateMessage(string $latest): string
    {
        return 'Choose a start date on or before '.CarbonImmutable::parse($latest)->format('M j, Y').'.';
    }

    private function nextDraftText(RecurringInvoice $template): string
    {
        $text = 'Next draft: '.$template->next_issue_on->format('M j, Y').'.';

        return $template->next_issue_on->toDateString() < $this->today($template->organization)
            ? $text.' This date is past: the draft is created within the hour and marked late.'
            : $text;
    }

    /**
     * A contact or company must be one of the organization's; a deleted one is accepted only when the template already
     * bills it.
     *
     * @throws RecurringInvoiceRefused
     */
    private function refuseUnusableParties(RecurringInvoice $locked, ?int $contactId, ?Contact $contact, ?int $companyId, ?Company $company): void
    {
        if ($contactId === null && $companyId === null) {
            throw new RecurringInvoiceRefused('Pick a contact, or a company in "Bill to".');
        }

        if ($contactId !== null && ($contact === null || ($contact->trashed() && $contactId !== $locked->contact_id))) {
            throw new RecurringInvoiceRefused('This contact can\'t be used. Pick another contact, then try again.');
        }

        if ($companyId !== null && ($company === null || ($company->trashed() && $companyId !== $locked->company_id))) {
            throw new RecurringInvoiceRefused('This company can\'t be used. Pick another company, then try again.');
        }
    }

    /**
     * @param  list<mixed>  $lines
     * @return list<array{description: string, quantity: int, unit_price: int, total: int, rate: int, tax: int}>
     *
     * @throws RecurringInvoiceRefused
     */
    private function computeLineRows(RecurringInvoice $locked, array $lines): array
    {
        try {
            return LineMath::computeRows($lines, 'invoice', (string) Number::currency(MoneyLimit::MAX, $locked->currency->value, precision: 2));
        } catch (LinesRefused $exception) {
            throw new RecurringInvoiceRefused($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Sets the new values on the locked template and works out its next date.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function applyChanges(RecurringInvoice $locked, array $attributes): void
    {
        $wasFinished = $locked->isFinished();
        $previousDay = $locked->day_of_month;

        $locked->fill($attributes);

        if ($locked->day_of_month !== $previousDay) {
            $moved = $locked->issueDateIn($locked->next_issue_on);

            $locked->next_issue_on = $moved->toDateString() < $locked->starts_on->toDateString()
                ? $locked->firstIssueDateFrom($locked->starts_on)
                : $moved;
        }

        if (! $wasFinished || $locked->isFinished()) {
            return;
        }

        $today = $this->today($locked->organization);

        if ($locked->next_issue_on->toDateString() < $today) {
            $locked->next_issue_on = $locked->firstIssueDateFrom(CarbonImmutable::parse($today));
        }
    }

    /**
     * @param  list<array{description: string, quantity: int, unit_price: int, total: int, rate: int, tax: int}>  $rows
     */
    private function replaceLines(RecurringInvoice $locked, array $rows): void
    {
        $locked->lines()->forOrganization($locked->organization_id)->delete();

        foreach ($rows as $index => $row) {
            $locked->lines()->create([
                'organization_id' => $locked->organization_id,
                'position' => $index + 1,
                'description' => $row['description'],
                'quantity' => LineMath::decimal($row['quantity']),
                'unit_price' => LineMath::decimal($row['unit_price']),
                'tax_rate' => LineMath::decimal($row['rate']),
            ]);
        }

        $locked->unsetRelation('lines');
    }

    private function lockDeal(int $organizationId, ?int $dealId): ?Deal
    {
        return $dealId === null ? null : Deal::query()->forOrganization($organizationId)->whereKey($dealId)->sharedLock()->first();
    }

    private function earliestStartDate(Invoice $invoice): CarbonImmutable
    {
        $today = CarbonImmutable::parse($this->today($invoice->organization));

        return $today->max(CarbonImmutable::parse($invoice->issued_at->toDateString())->startOfMonth()->addMonth());
    }

    private function today(?Organization $organization): string
    {
        return LocalTime::todayDate(Organization::validTimezoneOrUtc($organization?->timezone));
    }

    /**
     * The invoice locked for update, after its contact and company (see the class comment), with both set as relations.
     *
     * @throws RecurringInvoiceRefused
     */
    private function lockInvoice(int $organizationId, int $id): Invoice
    {
        $gone = 'This invoice was deleted. Reload the page.';

        $seen = Invoice::query()->forOrganization($organizationId)->find($id) ?? throw new RecurringInvoiceRefused($gone);

        [$contact, $company] = $this->lockParties($organizationId, $seen->contact_id, $seen->company_id);

        $locked = Invoice::query()->forOrganization($organizationId)->whereKey($id)->lockForUpdate()->first()
            ?? throw new RecurringInvoiceRefused($gone);

        if ($locked->contact_id !== $seen->contact_id || $locked->company_id !== $seen->company_id) {
            throw new RecurringInvoiceRefused('This invoice was changed. Reload the page and try again.');
        }

        $locked->setRelation('contact', $contact);
        $locked->setRelation('company', $company);

        return $locked;
    }

    /**
     * @throws RecurringInvoiceRefused
     */
    private function refuseUnlessCopyable(int $organizationId, Invoice $invoice): void
    {
        if ($invoice->recurring_invoice_id !== null) {
            throw new RecurringInvoiceRefused('This invoice is already recurring.');
        }

        if ($invoice->status === InvoiceStatus::Cancelled) {
            throw new RecurringInvoiceRefused('A cancelled invoice can\'t be made recurring.');
        }

        if ($invoice->deal_id !== null && ! Deal::query()->forOrganization($organizationId)->whereKey($invoice->deal_id)->exists()) {
            throw new RecurringInvoiceRefused('The deal of this invoice can\'t be used. Pick another deal on the invoice, then try again.');
        }
    }

    /**
     * @throws RecurringInvoiceRefused
     */
    private function refuseStartOutsideLimits(Invoice $invoice, string $startsOn): void
    {
        $earliest = $this->earliestStartDate($invoice);
        $latest = $earliest->addYearsNoOverflow(2);
        $start = CarbonImmutable::parse($startsOn);

        if ($start->lessThan($earliest)) {
            throw new RecurringInvoiceRefused(self::startTooEarlyMessage($earliest->toDateString()));
        }

        if ($start->greaterThan($latest)) {
            throw new RecurringInvoiceRefused(self::startTooLateMessage($latest->toDateString()));
        }
    }

    /**
     * Locks (shared) the contact and then the company of the organization, deleted ones too.
     *
     * @return array{0: ?Contact, 1: ?Company}
     */
    private function lockParties(int $organizationId, ?int $contactId, ?int $companyId): array
    {
        return [
            $contactId === null ? null : Contact::withTrashed()->forOrganization($organizationId)->whereKey($contactId)->sharedLock()->first(),
            $companyId === null ? null : Company::withTrashed()->forOrganization($organizationId)->whereKey($companyId)->sharedLock()->first(),
        ];
    }

    private function lockTemplate(RecurringInvoice $template): ?RecurringInvoice
    {
        return $this->templateQuery($template)->lockForUpdate()->first();
    }

    /**
     * @return Builder<RecurringInvoice>
     */
    private function templateQuery(RecurringInvoice $template): Builder
    {
        return RecurringInvoice::query()
            ->forOrganization($template->organization_id)
            ->whereKey($template->getKey());
    }
}
