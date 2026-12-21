<?php

namespace App\Services\Reports;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Services\Invoices\InvoiceLedger;
use App\Support\Reports\HomeAmount;
use App\Support\Reports\ReportSlice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The unpaid invoices of the current organization grouped by how late they are, for the whole organization (aging) or
 * per client (byClient).
 */
final class Receivables
{
    public const BUCKETS = ['not_due', 'days_1_30', 'days_31_60', 'days_61_90', 'over_90'];

    public const TOP_CLIENTS = 10;

    /**
     * Count and unpaid balance (amount minus amount paid) of the outstanding invoices (sent, partial, overdue) by age. The
     * balance is in the home currency, each invoice at its frozen exchange rate (an invoice in another currency without a
     * rate counts in the number but not in the balance).
     * Days late is the given local today minus the due date; an invoice with the Overdue status that is not yet past
     * its due date counts as 1 to 30 days late. Every bucket is returned, empty ones with zeros, in the order of
     * BUCKETS.
     *
     * @param  string  $todayDate  the organization's local today as `Y-m-d`
     * @return array<'not_due'|'days_1_30'|'days_31_60'|'days_61_90'|'over_90', array{count: int, balance: float}>
     */
    public static function aging(string $todayDate): array
    {
        $today = CarbonImmutable::createFromFormat('!Y-m-d', $todayDate);

        [$bucketSql, $bucketBindings] = self::bucketSql($today, $todayDate);

        $rows = Invoice::query()
            ->outstanding()
            ->selectRaw(
                $bucketSql.' AS bucket, '.
                'COUNT(*) AS invoices_count, COALESCE(SUM('.HomeAmount::sql('invoices.amount - invoices.amount_paid').'), 0) AS balance',
                [...$bucketBindings, HomeAmount::binding()],
            )
            ->groupBy('bucket')
            ->get()
            ->keyBy('bucket');

        $aging = [];

        foreach (self::BUCKETS as $bucket) {
            $row = $rows->get($bucket);

            $aging[$bucket] = [
                'count' => (int) ($row?->getAttribute('invoices_count') ?? 0),
                'balance' => (float) ($row?->getAttribute('balance') ?? 0),
            ];
        }

        return $aging;
    }

    /**
     * The unpaid balance per client with one column per aging bucket, attributed like RevenueByClient (see
     * ClientAttribution) and bucketed like aging(), so the total row equals aging(). Biggest balance first (then the
     * most over 90 days, then the name), cut at TOP_CLIENTS, the rest summed into an "Other clients (N)" row, and a
     * "Total" row last. An invoice in another currency without an exchange rate counts in `invoices` but adds nothing to
     * the balance. No outstanding invoice gives no rows.
     *
     * @param  string  $todayDate  the organization's local today as `Y-m-d`
     * @param  int|null  $ownerId  only the invoices created by this user; null for everyone
     * @param  ReportSlice|null  $slice  only records whose contact is in the slice; null = every record
     * @return array<string, array{client: string, kind: ?string, is_total: bool, invoices: int, not_due: float, days_1_30: float, days_31_60: float, days_61_90: float, over_90: float, total: float}>
     */
    public static function byClient(string $todayDate, ?int $ownerId, ?ReportSlice $slice = null): array
    {
        $today = CarbonImmutable::createFromFormat('!Y-m-d', $todayDate);
        [$bucketSql, $bucketBindings] = self::bucketSql($today, $todayDate);

        $groups = Invoice::query()
            ->outstanding()
            ->when($ownerId !== null, fn (Builder $query): Builder => $query->where('created_by', $ownerId))
            ->when($slice !== null, fn (Builder $query): Builder => $query->whereHas('contact', fn (Builder $contacts): Builder => $slice->constrainContacts($contacts->withoutTrashed())))
            ->select(['company_id', 'contact_id', 'deal_id'])
            ->selectRaw(
                $bucketSql.' AS bucket, '.
                'COUNT(*) AS invoices_count, COALESCE(SUM('.HomeAmount::sql('invoices.amount - invoices.amount_paid').'), 0) AS balance',
                [...$bucketBindings, HomeAmount::binding()],
            )
            ->groupBy('company_id', 'contact_id', 'deal_id', 'bucket')
            ->toBase()
            ->get();

        if ($groups->isEmpty()) {
            return [];
        }

        $resolver = ClientAttribution::resolver($groups);

        /** @var array<string, array{client: string, kind: string, invoices: int, cents: array<string, int>}> $clients */
        $clients = [];

        foreach ($groups as $group) {
            $client = $resolver($group->company_id, $group->contact_id, $group->deal_id);
            $clients[$client['key']] ??= [
                'client' => $client['label'],
                'kind' => $client['kind'],
                'invoices' => 0,
                'cents' => array_fill_keys(self::BUCKETS, 0),
            ];
            $clients[$client['key']]['invoices'] += (int) $group->invoices_count;
            $clients[$client['key']]['cents'][$group->bucket] += InvoiceLedger::cents($group->balance);
        }

        uasort($clients, fn (array $a, array $b): int => [array_sum($b['cents']), $b['cents']['over_90']] <=> [array_sum($a['cents']), $a['cents']['over_90']] ?: strcmp($a['client'], $b['client']));

        $shown = array_slice($clients, 0, self::TOP_CLIENTS, true);
        $others = array_slice($clients, self::TOP_CLIENTS, null, true);

        $rows = [];

        foreach ($shown as $key => $client) {
            $rows[$key] = self::clientRow($client['client'], $client['kind'], false, $client['invoices'], $client['cents']);
        }

        if ($others !== []) {
            $rows['others'] = self::clientRow('Other clients ('.count($others).')', null, false, self::sum($others, 'invoices'), self::sumCents($others));
        }

        $rows['total'] = self::clientRow('Total', null, true, self::sum($clients, 'invoices'), self::sumCents($clients));

        return $rows;
    }

    /**
     * The SQL `CASE` that puts an outstanding invoice in its aging bucket (without an alias) and its bindings in order.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function bucketSql(CarbonImmutable $today, string $todayDate): array
    {
        return [
            "CASE WHEN due_at < ? THEN 'over_90' ".
            "WHEN due_at < ? THEN 'days_61_90' ".
            "WHEN due_at < ? THEN 'days_31_60' ".
            "WHEN due_at < ? OR status = ? THEN 'days_1_30' ".
            "ELSE 'not_due' END",
            [
                $today->subDays(90)->toDateString(),
                $today->subDays(60)->toDateString(),
                $today->subDays(30)->toDateString(),
                $todayDate,
                InvoiceStatus::Overdue->value,
            ],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $clients
     */
    private static function sum(array $clients, string $field): int
    {
        return array_sum(array_column($clients, $field));
    }

    /**
     * @param  array<string, array{cents: array<string, int>}>  $clients
     * @return array<string, int>
     */
    private static function sumCents(array $clients): array
    {
        $cents = array_fill_keys(self::BUCKETS, 0);

        foreach ($clients as $client) {
            foreach (self::BUCKETS as $bucket) {
                $cents[$bucket] += $client['cents'][$bucket];
            }
        }

        return $cents;
    }

    /**
     * @param  array<string, int>  $cents  the balance of each bucket in cents
     * @return array{client: string, kind: ?string, is_total: bool, invoices: int, not_due: float, days_1_30: float, days_31_60: float, days_61_90: float, over_90: float, total: float}
     */
    private static function clientRow(string $client, ?string $kind, bool $isTotal, int $invoices, array $cents): array
    {
        return [
            'client' => $client,
            'kind' => $kind,
            'is_total' => $isTotal,
            'invoices' => $invoices,
            'not_due' => $cents['not_due'] / 100.0,
            'days_1_30' => $cents['days_1_30'] / 100.0,
            'days_31_60' => $cents['days_31_60'] / 100.0,
            'days_61_90' => $cents['days_61_90'] / 100.0,
            'over_90' => $cents['over_90'] / 100.0,
            'total' => array_sum($cents) / 100.0,
        ];
    }
}
