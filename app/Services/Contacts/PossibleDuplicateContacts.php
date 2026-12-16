<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Finds the other contacts of the organization a contact form should warn about: the same phone number or the same
 * name working for one of the same companies. Only used for a hint, never to block a save.
 */
final class PossibleDuplicateContacts
{
    public const FILTER_SAME_PHONE = 'same_phone';

    public const FILTER_SAME_NAME_AT_COMPANY = 'same_name_at_company';

    public const PHONE_MIN_DIGITS = 6;

    public const PHONE_DIGITS_SQL = "regexp_replace(contacts.phone, '[^0-9]', '', 'g')";

    public const NAME_SQL = 'lower(trim(contacts.name))';

    /**
     * The ASCII digits of a typed phone number, or null when it is not text or has too few digits to compare.
     */
    public static function phoneDigits(mixed $phone): ?string
    {
        if (! is_string($phone)) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $phone);

        if ($digits === null || strlen($digits) < self::PHONE_MIN_DIGITS) {
            return null;
        }

        return $digits;
    }

    /**
     * The other contacts with the same phone digits, or null when the typed value cannot be compared.
     *
     * @return Builder<Contact>|null
     */
    public static function withSamePhone(mixed $phone, ?Contact $except): ?Builder
    {
        $digits = self::phoneDigits($phone);

        if ($digits === null) {
            return null;
        }

        return self::candidates($except)
            ->whereRaw(self::PHONE_DIGITS_SQL.' = ?', [$digits]);
    }

    /**
     * The other contacts with the same name (ignoring case and outer spaces) working for at least one of the given
     * companies, or null when the name is blank or no valid company id is given.
     *
     * @return Builder<Contact>|null
     */
    public static function withSameNameAndCompany(mixed $name, mixed $companyIds, ?Contact $except): ?Builder
    {
        if (! is_string($name) || ! is_array($companyIds)) {
            return null;
        }

        $name = mb_strtolower(trim($name));

        $ids = collect($companyIds)
            ->filter(fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        if ($name === '' || $ids === []) {
            return null;
        }

        return self::candidates($except)
            ->whereRaw(self::NAME_SQL.' = ?', [$name])
            ->whereHas('companies', fn (Builder $query): Builder => $query->whereKey($ids));
    }

    /**
     * How many distinct phone numbers (digits only, at least PHONE_MIN_DIGITS of them) are held by two or more live
     * contacts of the current organization.
     */
    public static function samePhoneGroupCount(): int
    {
        return DB::query()->fromSub(self::samePhoneGroups(), 'duplicate_groups')->count();
    }

    /**
     * How many distinct (name, live company) pairs, the name ignoring case and outer spaces, are held by two or more
     * live contacts of the current organization.
     */
    public static function sameNameAndCompanyGroupCount(): int
    {
        return DB::query()->fromSub(self::sameNameAndCompanyGroups(), 'duplicate_groups')->count();
    }

    /**
     * Narrows the given contacts query to the live contacts the daily report counts as sharing a phone number with
     * another live contact of the current organization. Reads the ids of the duplicate contacts first, so the list
     * query never re-runs a grouped subquery per row.
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public static function whereSharesPhone(Builder $contacts): Builder
    {
        return $contacts
            ->whereNull('contacts.deleted_at')
            ->whereIntegerInRaw('contacts.id', self::samePhoneContactIds());
    }

    /**
     * Narrows the given contacts query to the live contacts the daily report counts as sharing a name (ignoring case
     * and outer spaces) with another live contact at one of the same live companies. Reads the ids of the duplicate
     * contacts first, so the list query never re-runs a grouped subquery per row.
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public static function whereSharesNameAtCompany(Builder $contacts): Builder
    {
        return $contacts
            ->whereNull('contacts.deleted_at')
            ->whereIntegerInRaw('contacts.id', self::sameNameAtCompanyContactIds());
    }

    /**
     * The ids of the live contacts of the current organization that share their phone digits with another live contact.
     *
     * @return list<int>
     */
    private static function samePhoneContactIds(): array
    {
        $rows = Contact::query()
            ->whereRaw('length('.self::PHONE_DIGITS_SQL.') >= ?', [self::PHONE_MIN_DIGITS])
            ->selectRaw('contacts.id, count(*) over (partition by '.self::PHONE_DIGITS_SQL.') as duplicate_count')
            ->toBase();

        return DB::query()
            ->fromSub($rows, 'duplicate_rows')
            ->where('duplicate_rows.duplicate_count', '>', 1)
            ->pluck('duplicate_rows.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The ids of the live contacts of the current organization that share their name with another live contact at one
     * of the same live companies.
     *
     * @return list<int>
     */
    private static function sameNameAtCompanyContactIds(): array
    {
        $rows = self::liveCompanyLinks()
            ->selectRaw('company_contact.contact_id, count(*) over (partition by '.self::NAME_SQL.', company_contact.company_id) as duplicate_count')
            ->toBase();

        return DB::query()
            ->fromSub($rows, 'duplicate_rows')
            ->where('duplicate_rows.duplicate_count', '>', 1)
            ->distinct()
            ->pluck('duplicate_rows.contact_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    private static function samePhoneGroups(): QueryBuilder
    {
        return Contact::query()
            ->whereRaw('length('.self::PHONE_DIGITS_SQL.') >= ?', [self::PHONE_MIN_DIGITS])
            ->selectRaw(self::PHONE_DIGITS_SQL.' as duplicate_phone')
            ->groupByRaw(self::PHONE_DIGITS_SQL)
            ->havingRaw('count(*) > 1')
            ->toBase();
    }

    private static function sameNameAndCompanyGroups(): QueryBuilder
    {
        return self::liveCompanyLinks()
            ->selectRaw(self::NAME_SQL.' as duplicate_name, company_contact.company_id')
            ->groupByRaw(self::NAME_SQL.', company_contact.company_id')
            ->havingRaw('count(*) > 1')
            ->toBase();
    }

    /**
     * The links of the current organization's live contacts with a non-blank name to a live company of the same
     * organization. The company is checked with NOT EXISTS rather than a join, so a stale-statistics plan cannot
     * cross-join every contact with every company (FEAT-239).
     *
     * @return Builder<Contact>
     */
    private static function liveCompanyLinks(): Builder
    {
        return Contact::query()
            ->join('company_contact', 'company_contact.contact_id', '=', 'contacts.id')
            ->whereNotExists(fn (QueryBuilder $companies) => $companies
                ->selectRaw('1')
                ->from('companies as duplicate_companies')
                ->whereColumn('duplicate_companies.id', 'company_contact.company_id')
                ->where(fn (QueryBuilder $guard) => $guard
                    ->whereNotNull('duplicate_companies.deleted_at')
                    ->orWhereColumn('duplicate_companies.organization_id', '<>', 'contacts.organization_id')))
            ->whereRaw(self::NAME_SQL." <> ''");
    }

    /**
     * @return Builder<Contact>
     */
    private static function candidates(?Contact $except): Builder
    {
        return Contact::query()
            ->when($except?->exists, fn (Builder $query): Builder => $query->whereKeyNot($except->getKey()));
    }
}
