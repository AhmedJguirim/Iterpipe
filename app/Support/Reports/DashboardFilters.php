<?php

namespace App\Support\Reports;

use App\Enums\ReportPeriodPreset;
use App\Support\LocalTime;
use App\Support\Tenancy\CurrentOrganization;

/**
 * The dashboard filters (period, owner and slice) as safe values. The page filters travel in the URL, the session and the
 * Livewire payload, so they are forged input: every report widget reads them only through `fromPageFilters()`, which
 * turns anything invalid (a custom date that is not a real day or is outside 1900–2100 included) into the defaults (this month, everyone) and keeps an owner only when they are a current
 * member of the organization. The slice is read here too (a forged or foreign one becomes "no slice"); the home
 * dashboard has no slice field, so it never sets one (a forged one only narrows what the user already sees).
 */
final readonly class DashboardFilters
{
    private function __construct(
        public ReportPeriod $period,
        public ?int $ownerId,
        public ?ReportSlice $slice,
    ) {}

    /**
     * @param  mixed  $filters  the `pageFilters` of a widget or the `filters` of the dashboard page
     */
    public static function fromPageFilters(mixed $filters, ?string $timezone = null): self
    {
        $filters = is_array($filters) ? $filters : [];

        return new self(
            self::periodFrom($filters, $timezone),
            self::ownerFrom($filters['owner'] ?? null),
            ReportSlice::fromFilterValue($filters['slice'] ?? null),
        );
    }

    /**
     * A report description, followed by the sentence that names the slice when one is applied.
     */
    public function describe(string $description): string
    {
        if ($this->slice === null) {
            return $description;
        }

        return $description.' '.$this->slice->sentence();
    }

    /**
     * @param  array<array-key, mixed>  $filters
     */
    private static function periodFrom(array $filters, ?string $timezone): ReportPeriod
    {
        $value = $filters['period'] ?? null;

        $preset = match (true) {
            $value instanceof ReportPeriodPreset => $value,
            is_string($value) => ReportPeriodPreset::tryFrom($value),
            default => null,
        } ?? ReportPeriodPreset::ThisMonth;

        if ($preset !== ReportPeriodPreset::Custom) {
            return ReportPeriod::forPreset($preset, $timezone);
        }

        $from = LocalTime::boundedFilterDate($filters['from'] ?? null);
        $to = LocalTime::boundedFilterDate($filters['to'] ?? null);

        if ($from === null || $to === null) {
            return ReportPeriod::forPreset(ReportPeriodPreset::ThisMonth, $timezone);
        }

        return ReportPeriod::custom($from, $to, $timezone);
    }

    private static function ownerFrom(mixed $value): ?int
    {
        $id = match (true) {
            $value === 'me' => auth()->id(),
            is_int($value) && $value > 0 => $value,
            is_string($value) && preg_match('/^[1-9][0-9]{0,18}\z/', $value) === 1 => (int) $value,
            default => null,
        };

        if (! is_int($id)) {
            return null;
        }

        $isMember = CurrentOrganization::find()?->members()->where('users.id', $id)->exists() ?? false;

        return $isMember ? $id : null;
    }
}
