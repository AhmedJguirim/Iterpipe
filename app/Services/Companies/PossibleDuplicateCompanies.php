<?php

namespace App\Services\Companies;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Finds the other companies of the organization a company form should warn about: the same name, ignoring case and
 * spacing, or the same website domain. Only used for a hint, never to block a save.
 */
final class PossibleDuplicateCompanies
{
    public const FILTER_SAME_NAME = 'same_name';

    public const NAME_SQL = "lower(trim(regexp_replace(companies.name, '\s+', ' ', 'g')))";

    /**
     * The typed name with every run of whitespace collapsed to one space, trimmed and lower-cased, or null when it is
     * not text or is blank.
     */
    public static function normalizedName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * The other non-trashed companies of the current organization with the same normalised name, or null when the
     * typed value cannot be compared.
     *
     * @return Builder<Company>|null
     */
    public static function withSameName(mixed $name, ?Company $except): ?Builder
    {
        $normalized = self::normalizedName($name);

        if ($normalized === null) {
            return null;
        }

        return Company::query()
            ->when($except?->exists, fn (Builder $query): Builder => $query->whereKeyNot($except->getKey()))
            ->whereRaw(self::NAME_SQL.' = ?', [$normalized]);
    }

    /**
     * How many distinct normalised names are held by two or more live companies of the current organization.
     */
    public static function sameNameGroupCount(): int
    {
        return DB::query()->fromSub(self::sameNameGroups(), 'duplicate_groups')->count();
    }

    /**
     * Narrows the given companies query to the live companies the daily report counts as sharing a normalised name
     * with another live company of the current organization. Reads the ids of the duplicate companies first, so the
     * list query never re-runs a grouped subquery per row.
     *
     * @param  Builder<Company>  $companies
     * @return Builder<Company>
     */
    public static function whereSharesName(Builder $companies): Builder
    {
        return $companies
            ->whereNull('companies.deleted_at')
            ->whereIntegerInRaw('companies.id', self::sameNameCompanyIds());
    }

    /**
     * The ids of the live companies of the current organization that share their normalised name with another live
     * company.
     *
     * @return list<int>
     */
    private static function sameNameCompanyIds(): array
    {
        $rows = Company::query()
            ->selectRaw('companies.id, count(*) over (partition by '.self::NAME_SQL.') as duplicate_count')
            ->toBase();

        return DB::query()
            ->fromSub($rows, 'duplicate_rows')
            ->where('duplicate_rows.duplicate_count', '>', 1)
            ->pluck('duplicate_rows.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    private static function sameNameGroups(): \Illuminate\Database\Query\Builder
    {
        return Company::query()
            ->selectRaw(self::NAME_SQL.' as duplicate_name')
            ->groupByRaw(self::NAME_SQL)
            ->havingRaw('count(*) > 1')
            ->toBase();
    }

    /**
     * The other non-trashed companies of the current organization that use the domain of the typed website, or null
     * when the typed value has no domain. Not ordered.
     *
     * @return Builder<Company>|null
     */
    public static function withSameDomain(mixed $website, ?Company $except): ?Builder
    {
        $domain = Company::domainFrom(is_string($website) ? $website : null);

        if ($domain === null) {
            return null;
        }

        return Company::query()
            ->where('domain', $domain)
            ->when($except?->exists, fn (Builder $query): Builder => $query->whereKeyNot($except->getKey()));
    }
}
