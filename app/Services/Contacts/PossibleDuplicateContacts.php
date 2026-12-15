<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Builder;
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
     * another live contact of the current organization.
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public static function whereSharesPhone(Builder $contacts): Builder
    {
        return $contacts
            ->whereNull('contacts.deleted_at')
            ->whereIn(DB::raw(self::PHONE_DIGITS_SQL), self::samePhoneGroups());
    }

    /**
     * Narrows the given contacts query to the live contacts the daily report counts as sharing a name (ignoring case
     * and outer spaces) with another live contact at one of the same live companies.
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public static function whereSharesNameAtCompany(Builder $contacts): Builder
    {
        return $contacts
            ->whereNull('contacts.deleted_at')
            ->whereExists(fn (\Illuminate\Database\Query\Builder $links) => $links
                ->selectRaw('1')
                ->from('company_contact as duplicate_links')
                ->joinSub(self::sameNameAndCompanyGroups(), 'duplicate_groups', 'duplicate_groups.company_id', '=', 'duplicate_links.company_id')
                ->whereColumn('duplicate_links.contact_id', 'contacts.id')
                ->whereRaw('duplicate_groups.duplicate_name = '.self::NAME_SQL));
    }

    private static function samePhoneGroups(): \Illuminate\Database\Query\Builder
    {
        return Contact::query()
            ->whereRaw('length('.self::PHONE_DIGITS_SQL.') >= ?', [self::PHONE_MIN_DIGITS])
            ->selectRaw(self::PHONE_DIGITS_SQL.' as duplicate_phone')
            ->groupByRaw(self::PHONE_DIGITS_SQL)
            ->havingRaw('count(*) > 1')
            ->toBase();
    }

    private static function sameNameAndCompanyGroups(): \Illuminate\Database\Query\Builder
    {
        return Contact::query()
            ->join('company_contact', 'company_contact.contact_id', '=', 'contacts.id')
            ->join('companies', 'companies.id', '=', 'company_contact.company_id')
            ->whereNull('companies.deleted_at')
            ->whereColumn('companies.organization_id', 'contacts.organization_id')
            ->whereRaw(self::NAME_SQL." <> ''")
            ->selectRaw(self::NAME_SQL.' as duplicate_name, company_contact.company_id')
            ->groupByRaw(self::NAME_SQL.', company_contact.company_id')
            ->havingRaw('count(*) > 1')
            ->toBase();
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
