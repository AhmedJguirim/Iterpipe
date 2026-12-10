<?php

namespace App\Filament\Resources\Quotes\Pages;

use App\Enums\QuoteStatus;
use App\Exceptions\LinesRefused;
use App\Filament\Resources\Quotes\QuoteResource;
use App\Filament\Support\BillingDocumentFields;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Quote;
use App\Services\Quotes\QuoteLines;
use App\Services\Quotes\QuoteNumbers;
use App\Support\NotificationText;
use App\Support\Tenancy\CurrentOrganization;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

class CreateQuote extends CreateRecord
{
    protected static string $resource = QuoteResource::class;

    protected Width|string|null $maxContentWidth = Width::SevenExtraLarge;

    #[Url(as: 'deal')]
    public ?string $prefillDealId = null;

    #[Url(as: 'contact')]
    public ?string $prefillContactId = null;

    #[Url(as: 'company')]
    public ?string $prefillCompanyId = null;

    /**
     * Forces Draft status and the authenticated user as creator (overriding anything forged into the form data).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = Auth::id();
        $data['status'] = QuoteStatus::Draft;

        return $data;
    }

    /**
     * Saves the quote with the number assigned by the server under a per-organization lock; the form never sends one.
     * The totals are never taken from the form: the lines are written through `QuoteLines::replace()` inside the same
     * transaction as the number, so a refusal leaves no quote and no gap.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $organization = CurrentOrganization::find();

        abort_if($organization === null, 404);

        $lines = $data['lines'] ?? [];
        $data = Arr::except($data, ['amount', 'tax_total', 'lines']);

        try {
            return QuoteNumbers::withNextNumber(
                $organization,
                function (string $number) use ($data, $lines): Quote {
                    $quote = parent::handleRecordCreation([...$data, 'quote_number' => $number]);

                    app(QuoteLines::class)->replace($quote, BillingDocumentFields::linesForService($lines));

                    return $quote;
                },
            );
        } catch (LinesRefused $exception) {
            Notification::make()
                ->danger()
                ->title(NotificationText::plain('Quote not created'))
                ->body(NotificationText::plain($exception->getMessage()))
                ->send();

            throw new Halt;
        }
    }

    /**
     * The create page never calls mutateFormDataBeforeFill(), so the ?deal= / ?contact= / ?company= prefill is applied here.
     */
    protected function fillForm(): void
    {
        parent::fillForm();

        $prefill = $this->prefillData();

        if ($prefill === []) {
            return;
        }

        $this->form->fillPartially($prefill, array_keys($prefill));
    }

    /**
     * The first parameter that resolves in this organization wins (deal, then contact, then company); one that does
     * not resolve is skipped. The values only fill the form, the saved quote passes the usual form rules.
     *
     * @return array<string, mixed>
     */
    private function prefillData(): array
    {
        $dealId = $this->positiveIntOrNull($this->prefillDealId);
        $deal = $dealId === null ? null : Deal::query()->with(['contact', 'company'])->find($dealId);

        if ($deal !== null) {
            $line = [
                'description' => $deal->title,
                'quantity' => '1',
                'unit_price' => $deal->value,
                'tax_rate' => (string) (CurrentOrganization::find()?->default_tax_rate ?? '0'),
            ];

            if ($deal->contact !== null) {
                return [
                    'company_id' => BillingDocumentFields::defaultCompanyId($deal->contact_id, $deal),
                    'contact_id' => $deal->contact_id,
                    'deal_id' => $deal->id,
                    'lines' => [$line],
                ];
            }

            return ['company_id' => $deal->company?->id, 'lines' => [$line]];
        }

        $contactId = $this->positiveIntOrNull($this->prefillContactId);
        $contact = $contactId === null ? null : Contact::query()->find($contactId);

        if ($contact !== null) {
            return ['company_id' => BillingDocumentFields::defaultCompanyId($contact->id), 'contact_id' => $contact->id];
        }

        $companyId = $this->positiveIntOrNull($this->prefillCompanyId);
        $company = $companyId === null ? null : Company::query()->find($companyId);

        return $company === null ? [] : ['company_id' => $company->id];
    }

    private function positiveIntOrNull(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }

    protected function getRedirectUrl(): string
    {
        return QuoteResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Quote created';
    }
}
