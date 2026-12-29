<?php

namespace App\Services\Companies;

use App\Enums\MergeSide;
use App\Enums\SegmentConditionType;
use App\Exceptions\CompanyMergeRefused;
use App\Exceptions\UsedInSegmentsException;
use App\Jobs\ResyncContactSegments;
use App\Jobs\SyncSegmentMembership;
use App\Models\Activity;
use App\Models\Address;
use App\Models\Company;
use App\Models\CompanyCustomField;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\Segment;
use App\Models\User;
use App\Services\Owners\AssignmentNotices;
use App\Services\Segments\SegmentUsage;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Merges a company (the loser) into another company of the same organization (the survivor).
 *
 * The loser's activities, deals, invoices, quotes and recurring invoice templates are repointed to the survivor with one update per kind (which skips their
 * observers; the merge queues the segment resync of the moved rows itself, per contact, or per affected segment above
 * `MAX_CONTACT_RESYNCS` contacts); its contacts are added to the survivor's. Each field takes the value of the side the
 * caller chose, or else the survivor's, or the loser's when the survivor's is blank. The address the survivor does not keep is
 * soft-deleted. The loser is then soft-deleted with a link to the survivor and a snapshot, and can never be restored
 * (there is no unmerge). A company used in a segment condition can not be the loser.
 * The loser's own owner history stays on the loser; moved, it would tell a false story of the survivor.
 *
 * Everything runs in one transaction with both rows locked in id order. The loser is written before the survivor on
 * purpose: a unique custom field counts the loser while it is live, so the survivor can take such a value only after
 * the loser has let go of it.
 *
 * The contact links are pivot writes that fire no model event, and company conditions read them, so the merge queues
 * one membership sync per published segment with a company condition (not one per contact: a company can have
 * thousands of them).
 */
class CompanyMerger
{
    /**
     * Every foreign key that references `companies`, and how a merge handles it. A test fails when the database has a
     * key that is not listed here.
     *
     * @var array<string, string>
     */
    public const HANDLED_FOREIGN_KEYS = [
        'companies.merged_into_id' => 'merge link',
        'company_contact.company_id' => 'union',
        'contact_activities.company_id' => 'repoint',
        'deals.company_id' => 'repoint',
        'invoices.company_id' => 'repoint',
        'owner_changes.company_id' => 'stay',
        'quotes.company_id' => 'repoint',
        'recurring_invoices.company_id' => 'repoint',
    ];

    /**
     * Above this many distinct contacts on the moved activities and deals, the merge queues one membership sync per
     * affected segment instead of one resync per contact: each push costs about half a millisecond inside the request.
     */
    public const MAX_CONTACT_RESYNCS = 200;

    private const FIELDS = ['name', 'website', 'phone', 'billing_email', 'industry', 'employees', 'annual_revenue', 'notes', 'owner_id', 'company_type_id', 'address_id'];

    /**
     * @param  array<string, MergeSide>  $choices  Field (or `custom.<key>`) to the side its value comes from.
     *
     * @throws CompanyMergeRefused
     */
    public function merge(Company $survivor, Company $loser, array $choices, User $mergedBy): Company
    {
        $this->refuseUnlessAllowed($survivor, $loser, $mergedBy);

        $definitions = $survivor->customFieldDefinitions();
        $this->refuseForgedChoices($choices, $definitions);

        return DB::transaction(function () use ($survivor, $loser, $choices, $mergedBy, $definitions): Company {
            [$keep, $drop] = $this->lockedPair($survivor, $loser);

            $this->refuseWhileUsedInSegments($keep, $drop);

            $survivorBefore = $this->valuesOf($keep);
            $loserBefore = $this->valuesOf($drop);
            $final = $this->finalValues($keep, $drop, $choices, $definitions);
            $removedAddressIds = $this->unusedAddressIds($keep, $drop, $final['attributes']['address_id']);
            $moved = $this->repointRows($keep, $drop);
            $added = $this->unionContacts($keep, $drop);
            $snapshot = [
                'survivor_id' => $keep->id,
                'loser' => $loserBefore,
                'survivor_before' => $survivorBefore,
                'moved' => $moved,
                'added_to_survivor' => $added,
                'removed_address_ids' => $removedAddressIds,
            ];

            $this->retire($keep, $drop, $final, $definitions, $mergedBy, $snapshot);

            $keep->fill($final['attributes']);
            $keep->custom_field_values = $final['custom_field_values'];
            app(AssignmentNotices::class)->withoutSending(fn () => $keep->save());

            $this->removeAddresses($keep->organization_id, $removedAddressIds);
            $this->syncCompanySegments($keep->organization_id);

            return $keep->fresh();
        });
    }

    /**
     * @throws CompanyMergeRefused
     */
    private function refuseUnlessAllowed(Company $survivor, Company $loser, User $mergedBy): void
    {
        if ($survivor->is($loser)) {
            throw new CompanyMergeRefused('Pick two different companies to merge.');
        }

        if ($survivor->organization_id !== $loser->organization_id) {
            throw new CompanyMergeRefused('Only companies of the same organization can be merged.');
        }

        $mergedBy->forgetRoles();
        $gate = Gate::forUser($mergedBy);

        if ($gate->denies('merge', $survivor) || $gate->denies('merge', $loser)) {
            throw new CompanyMergeRefused('Only admins and the owner can merge companies.');
        }
    }

    /**
     * @param  array<mixed>  $choices
     * @param  Collection<int, CompanyCustomField>  $definitions
     *
     * @throws CompanyMergeRefused
     */
    private function refuseForgedChoices(array $choices, Collection $definitions): void
    {
        $allowed = array_merge(self::FIELDS, $definitions->map(fn (CompanyCustomField $field): string => 'custom.'.$field->key)->all());

        foreach ($choices as $key => $side) {
            if (! in_array($key, $allowed, true) || ! $side instanceof MergeSide) {
                throw new CompanyMergeRefused('The merge form is out of date. Refresh the page and try again.');
            }
        }
    }

    /**
     * Both rows, locked in id order and read again from the database: the objects passed in may be stale.
     *
     * @return array{0: Company, 1: Company} The survivor, then the loser.
     *
     * @throws CompanyMergeRefused
     */
    private function lockedPair(Company $survivor, Company $loser): array
    {
        $rows = Company::withTrashed()
            ->forOrganization($survivor->organization_id)
            ->whereKey([$survivor->id, $loser->id])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $keep = $rows->get($survivor->id);
        $drop = $rows->get($loser->id);

        if ($keep === null || $drop === null || $keep->trashed() || $drop->trashed() || $keep->isMerged() || $drop->isMerged()) {
            throw new CompanyMergeRefused('One of these companies was deleted or merged in the meantime. Refresh the page and try again.');
        }

        return [$keep, $drop];
    }

    /**
     * @throws CompanyMergeRefused
     */
    private function refuseWhileUsedInSegments(Company $survivor, Company $loser): void
    {
        $segments = SegmentUsage::segmentsUsing($loser);

        if ($segments->isEmpty()) {
            return;
        }

        throw $this->usedInSegments($survivor, $loser, $segments);
    }

    /**
     * @param  Collection<int, Segment>  $segments
     */
    private function usedInSegments(Company $survivor, Company $loser, Collection $segments): CompanyMergeRefused
    {
        return new CompanyMergeRefused(
            'The company "'.$loser->name.'" is used in the conditions of '.SegmentUsage::describeSegments($segments)
                .'. Switch those conditions to "'.$survivor->name.'" first, then merge.',
            $segments->pluck('id')->all(),
        );
    }

    /**
     * @param  array<string, MergeSide>  $choices
     * @param  Collection<int, CompanyCustomField>  $definitions
     * @return array{attributes: array<string, mixed>, custom_field_values: array<string, mixed>, taken_from_loser: array<int, string>}
     */
    private function finalValues(Company $survivor, Company $loser, array $choices, Collection $definitions): array
    {
        $attributes = [];

        foreach (self::FIELDS as $field) {
            $attributes[$field] = $this->pick($choices[$field] ?? null, $survivor->{$field}, $loser->{$field});
        }

        $live = $definitions->pluck('key')->all();
        $survivorValues = $survivor->custom_field_values ?? [];
        $loserValues = $loser->custom_field_values ?? [];
        $custom = $survivorValues;
        $takenFromLoser = [];

        foreach (array_unique([...array_keys($survivorValues), ...array_keys($loserValues)]) as $key) {
            $side = in_array($key, $live, true) ? ($choices['custom.'.$key] ?? null) : null;
            $value = $this->pick($side, $survivorValues[$key] ?? null, $loserValues[$key] ?? null);

            if ($value === null) {
                unset($custom[$key]);

                continue;
            }

            $custom[$key] = $value;

            if (! blank($value) && $value === ($loserValues[$key] ?? null) && $value !== ($survivorValues[$key] ?? null)) {
                $takenFromLoser[] = (string) $key;
            }
        }

        return [
            'attributes' => $attributes,
            'custom_field_values' => $custom,
            'taken_from_loser' => $takenFromLoser,
        ];
    }

    private function pick(?MergeSide $side, mixed $survivorValue, mixed $loserValue): mixed
    {
        return match ($side) {
            MergeSide::Survivor => $survivorValue,
            MergeSide::Loser => $loserValue,
            null => blank($survivorValue) && ! blank($loserValue) ? $loserValue : $survivorValue,
        };
    }

    /**
     * The addresses of the two companies that the survivor does not end up with, and that no other company uses.
     *
     * @return array<int, int> The address ids, ascending.
     */
    private function unusedAddressIds(Company $survivor, Company $loser, mixed $finalAddressId): array
    {
        $ids = [];

        foreach (array_unique(array_filter([$survivor->address_id, $loser->address_id])) as $id) {
            if ($id === $finalAddressId) {
                continue;
            }

            $usedElsewhere = Company::withTrashed()
                ->forOrganization($survivor->organization_id)
                ->where('address_id', $id)
                ->whereKeyNot([$survivor->id, $loser->id])
                ->exists();

            if (! $usedElsewhere) {
                $ids[] = $id;
            }
        }

        sort($ids);

        return $ids;
    }

    /**
     * Moves the loser's activities, deals, invoices, quotes and recurring invoice templates to the survivor with one update per kind, which skips the
     * Activity, Deal and Invoice observers: their organization check is already met by the locked survivor, and nothing else on those saves
     * matters when only `company_id` changes. The caller queues the segment resync of the moved rows.
     *
     * @return array<string, array<int, int>> The ids moved, by kind, in ascending order.
     */
    private function repointRows(Company $survivor, Company $loser): array
    {
        $organizationId = $survivor->organization_id;

        $activities = Activity::forOrganization($organizationId)->where('company_id', $loser->id)->orderBy('id')->toBase()->get(['id', 'contact_id']);
        $deals = Deal::forOrganization($organizationId)->where('company_id', $loser->id)->orderBy('id')->toBase()->get(['id', 'contact_id']);

        $invoices = Invoice::forOrganization($organizationId)->where('company_id', $loser->id)->orderBy('id')->toBase()->pluck('id');
        $quotes = Quote::forOrganization($organizationId)->where('company_id', $loser->id)->orderBy('id')->toBase()->pluck('id');
        $recurringInvoices = RecurringInvoice::forOrganization($organizationId)->where('company_id', $loser->id)->orderBy('id')->toBase()->pluck('id');

        Activity::forOrganization($organizationId)->where('company_id', $loser->id)->update(['company_id' => $survivor->id]);
        Deal::forOrganization($organizationId)->where('company_id', $loser->id)->update(['company_id' => $survivor->id]);

        Invoice::forOrganization($organizationId)->where('company_id', $loser->id)->update(['company_id' => $survivor->id]);
        Quote::forOrganization($organizationId)->where('company_id', $loser->id)->update(['company_id' => $survivor->id]);
        RecurringInvoice::forOrganization($organizationId)->where('company_id', $loser->id)->update(['company_id' => $survivor->id]);

        $this->resyncMovedContacts($organizationId, [...$activities->pluck('contact_id')->all(), ...$deals->pluck('contact_id')->all()]);

        return [
            'activities' => $activities->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            'deals' => $deals->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            'invoices' => $invoices->map(fn (mixed $id): int => (int) $id)->all(),
            'quotes' => $quotes->map(fn (mixed $id): int => (int) $id)->all(),
            'recurring_invoices' => $recurringInvoices->map(fn (mixed $id): int => (int) $id)->all(),
        ];
    }

    /**
     * Adds the loser's contacts of the organization (trashed ones too) to the survivor with one `insert … select`, so the
     * number of queries does not grow with the number of contacts. The loser keeps its own links, the survivor's own
     * links keep their timestamps.
     *
     * @return array{contacts: array<int, int>} The ids newly linked to the survivor, ascending.
     */
    private function unionContacts(Company $survivor, Company $loser): array
    {
        $ids = $this->loserContactsMissingOnSurvivor($survivor, $loser)
            ->pluck('company_contact.contact_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($ids === []) {
            return ['contacts' => []];
        }

        $now = $survivor->freshTimestampString();

        DB::table('company_contact')->insertOrIgnoreUsing(
            ['company_id', 'contact_id', 'created_at', 'updated_at'],
            $this->loserContactsMissingOnSurvivor($survivor, $loser)
                ->selectRaw('CAST(? AS bigint), company_contact.contact_id, CAST(? AS timestamp(0)), CAST(? AS timestamp(0))', [$survivor->id, $now, $now])
        );

        return ['contacts' => $ids];
    }

    /**
     * The loser's links to contacts of the survivor's organization (trashed ones included) that the survivor lacks, by contact id.
     */
    private function loserContactsMissingOnSurvivor(Company $survivor, Company $loser): QueryBuilder
    {
        return DB::table('company_contact')
            ->join('contacts', 'contacts.id', '=', 'company_contact.contact_id')
            ->where('company_contact.company_id', $loser->id)
            ->where('contacts.organization_id', $survivor->organization_id)
            ->whereNotExists(fn (QueryBuilder $query) => $query
                ->select('survivor_links.contact_id')
                ->from('company_contact as survivor_links')
                ->where('survivor_links.company_id', $survivor->id)
                ->whereColumn('survivor_links.contact_id', 'company_contact.contact_id'))
            ->orderBy('company_contact.contact_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function valuesOf(Company $company): array
    {
        $address = $company->address_id === null
            ? null
            : Address::withTrashed()->forOrganization($company->organization_id)->find($company->address_id);

        return [
            'name' => $company->name,
            'website' => $company->website,
            'phone' => $company->phone,
            'billing_email' => $company->billing_email,
            'industry' => $company->industry?->value,
            'employees' => $company->employees,
            'annual_revenue' => $company->annual_revenue,
            'notes' => $company->notes,
            'owner_id' => $company->owner_id,
            'company_type_id' => $company->company_type_id,
            'address_id' => $company->address_id,
            'address' => $address === null ? null : [
                'street' => $address->street,
                'city' => $address->city,
                'zip' => $address->zip,
                'country' => $address->country,
            ],
            'custom_field_values' => $company->custom_field_values ?? [],
        ];
    }

    /**
     * Lets go of what the survivor takes (its unique custom values, the address it takes over), then links the loser to
     * the survivor and soft-deletes it. Must run before the survivor is saved.
     *
     * @param  array{attributes: array<string, mixed>, custom_field_values: array<string, mixed>, taken_from_loser: array<int, string>}  $final
     * @param  Collection<int, CompanyCustomField>  $definitions
     * @param  array<string, mixed>  $snapshot
     *
     * @throws CompanyMergeRefused
     */
    private function retire(Company $survivor, Company $loser, array $final, Collection $definitions, User $mergedBy, array $snapshot): void
    {
        $finalAddressId = $final['attributes']['address_id'];

        if ($loser->address_id !== null && $loser->address_id === $finalAddressId) {
            $loser->address_id = null;
        }

        $uniqueKeys = $definitions->where('unique', true)->pluck('key')->all();
        $loserValues = $loser->custom_field_values ?? [];

        foreach (array_intersect($final['taken_from_loser'], $uniqueKeys) as $key) {
            unset($loserValues[$key]);
        }

        $loser->custom_field_values = $loserValues;
        $loser->merged_into_id = $survivor->id;
        $loser->merged_by_id = $mergedBy->id;
        $loser->merged_at = now();
        $loser->merge_snapshot = $snapshot;
        $loser->save();

        try {
            $loser->delete();
        } catch (UsedInSegmentsException) {
            throw $this->usedInSegments($survivor, $loser, SegmentUsage::segmentsUsing($loser));
        }
    }

    /**
     * @param  array<int, int>  $addressIds
     */
    private function removeAddresses(int $organizationId, array $addressIds): void
    {
        foreach ($addressIds as $id) {
            Address::forOrganization($organizationId)->find($id)?->delete();
        }
    }

    /**
     * Queues one membership sync for every published segment of the organization with a company condition.
     */
    private function syncCompanySegments(int $organizationId): void
    {
        $this->publishedSegmentIdsUsing($organizationId, SegmentConditionType::Company)
            ->each(fn (int $segmentId) => SyncSegmentMembership::dispatch($segmentId)->afterCommit());
    }

    /**
     * Queues the segment resync of the contacts of the moved rows: one per distinct contact up to
     * `MAX_CONTACT_RESYNCS`, else one membership sync per published segment with an activity or deal condition.
     *
     * @param  array<int, int|string|null>  $contactIds
     */
    private function resyncMovedContacts(int $organizationId, array $contactIds): void
    {
        $contactIds = array_values(array_unique(array_map('intval', array_filter($contactIds))));

        if (count($contactIds) <= self::MAX_CONTACT_RESYNCS) {
            ResyncContactSegments::dispatchForContacts($organizationId, $contactIds);

            return;
        }

        $this->publishedSegmentIdsUsing($organizationId, SegmentConditionType::Activity, SegmentConditionType::Deal)
            ->each(fn (int $segmentId) => SyncSegmentMembership::dispatch($segmentId)->afterCommit());
    }

    /**
     * @return Collection<int, int>
     */
    private function publishedSegmentIdsUsing(int $organizationId, SegmentConditionType ...$types): Collection
    {
        return collect($types)
            ->flatMap(fn (SegmentConditionType $type): Collection => Segment::query()
                ->withoutGlobalScope('organization')
                ->where('organization_id', $organizationId)
                ->where('is_published', true)
                ->usingConditionType($type)
                ->pluck('id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
    }
}
