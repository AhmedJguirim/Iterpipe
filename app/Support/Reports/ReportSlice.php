<?php

namespace App\Support\Reports;

use App\Enums\ReportSliceKind;
use App\Models\CompanyType;
use App\Models\Contact;
use App\Models\Segment;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;

/**
 * A "slice" of the reports: one published segment, one tag or one company type of the current organization, read from
 * the report page filters as `"<kind>:<id>"` (e.g. `segment:12`). The filter value is forged input: only a string that
 * matches the pattern and names a record of the current organization (published segment, live tag, live company type)
 * gives a slice, anything else is "no slice". Every report of the Reports page follows it (the page's "Slice" select), and so does the "Slice" filter of the deals list.
 */
final readonly class ReportSlice
{
    private const PATTERN = '/^(segment|tag|company-type):([1-9][0-9]{0,18})\z/';

    private function __construct(
        public ReportSliceKind $kind,
        public int $id,
        public string $name,
    ) {}

    public static function fromFilterValue(mixed $value): ?self
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value, $matches) !== 1) {
            return null;
        }

        $kind = ReportSliceKind::from($matches[1]);
        $id = (int) $matches[2];

        $name = match ($kind) {
            ReportSliceKind::Segment => Segment::query()->where('is_published', true)->whereKey($id)->value('name'),
            ReportSliceKind::Tag => Tag::query()->whereKey($id)->value('name'),
            ReportSliceKind::CompanyType => CompanyType::query()->whereKey($id)->value('name'),
        };

        return is_string($name) ? new self($kind, $id, $name) : null;
    }

    public function filterValue(): string
    {
        return $this->kind->value.':'.$this->id;
    }

    /**
     * The sentence that tells a report reader which slice is applied; the name is plain text (the views escape it).
     */
    public function sentence(): string
    {
        return match ($this->kind) {
            ReportSliceKind::Segment => 'Slice applied: only records linked to a contact in the segment "'.$this->name.'" are counted.',
            ReportSliceKind::Tag => 'Slice applied: only records linked to a contact with the tag "'.$this->name.'" are counted.',
            ReportSliceKind::CompanyType => 'Slice applied: only records linked to a contact in a company of type "'.$this->name.'" are counted.',
        };
    }

    /**
     * The short label of the slice, e.g. for a filter indicator ("Segment: VIP").
     */
    public function label(): string
    {
        return match ($this->kind) {
            ReportSliceKind::Segment => 'Segment: '.$this->name,
            ReportSliceKind::Tag => 'Tag: '.$this->name,
            ReportSliceKind::CompanyType => 'Company type: '.$this->name,
        };
    }

    /**
     * The slices the current organization can pick, in Filament's grouped-options shape; an empty group is left out.
     *
     * @return array<string, array<string, string>>
     */
    public static function options(): array
    {
        $groups = [
            ReportSliceKind::Segment->getLabel() => [ReportSliceKind::Segment, Segment::query()->where('is_published', true)],
            ReportSliceKind::Tag->getLabel() => [ReportSliceKind::Tag, Tag::query()],
            ReportSliceKind::CompanyType->getLabel() => [ReportSliceKind::CompanyType, CompanyType::query()],
        ];

        $options = [];

        foreach ($groups as $label => [$kind, $query]) {
            $group = [];

            foreach ($query->select('id', 'name')->orderBy('name')->orderBy('id')->get() as $record) {
                $group[$kind->value.':'.$record->id] = (string) $record->name;
            }

            if ($group !== []) {
                $options[(string) $label] = $group;
            }
        }

        return $options;
    }

    /**
     * Narrows a contacts query to the contacts in this slice: the stored membership of the segment, the tag, or a live
     * company of the type (the rule of the segment engine's "company type is any of").
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public function constrainContacts(Builder $contacts): Builder
    {
        return match ($this->kind) {
            ReportSliceKind::Segment => $contacts->whereHas('segments', fn (Builder $segments): Builder => $segments->whereKey($this->id)),
            ReportSliceKind::Tag => $contacts->whereHas('tags', fn (Builder $tags): Builder => $tags->whereKey($this->id)),
            ReportSliceKind::CompanyType => $contacts->whereHas('companies', fn (Builder $companies): Builder => $companies->where('company_type_id', $this->id)),
        };
    }

    /**
     * Narrows records that have a `contact()` relation to those whose contact is in this slice; a record without a
     * contact is left out.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $records
     * @return Builder<TModel>
     */
    public function constrainThroughContact(Builder $records): Builder
    {
        return $records->whereHas('contact', fn (Builder $contacts): Builder => $this->constrainContacts($contacts));
    }
}
