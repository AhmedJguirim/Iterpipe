<?php

namespace App\Services\Reports;

use App\Enums\DealStatus;
use App\Enums\InvoicePaymentKind;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\InvoicePayment;
use App\Support\Reports\HomeAmount;
use App\Support\Reports\ReportPeriod;
use App\Support\Reports\ReportSlice;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;

/**
 * The figures of the dashboard KPI row for a list of periods (oldest first) and an optional owner, one UNION ALL query
 * per table for all the periods.
 */
final class DashboardKpis
{
    /**
     * Per period: deals won (status won and won in the period), lost (status lost and lost in the period) and created
     * in the period, with the total value of the won ones. Periods without a deal are zeros.
     *
     * @param  list<ReportPeriod>  $periods
     * @return list<array{won_count: int, won_value: float, lost_count: int, created_count: int}>
     */
    public static function dealFiguresByPeriod(array $periods, ?int $ownerId): array
    {
        $rows = self::rowsByPeriod($periods, function (ReportPeriod $period, int $index) use ($ownerId): Builder {
            [$from, $to] = $period->bounds();

            return Deal::query()
                ->when($ownerId !== null, fn (Builder $query): Builder => $query->where('owner_id', $ownerId))
                ->selectRaw(
                    'COUNT(CASE WHEN status = ? AND won_at BETWEEN ? AND ? THEN 1 END) AS won_count, '.
                    'COALESCE(SUM(CASE WHEN status = ? AND won_at BETWEEN ? AND ? THEN value END), 0) AS won_value, '.
                    'COUNT(CASE WHEN status = ? AND lost_at BETWEEN ? AND ? THEN 1 END) AS lost_count, '.
                    'COUNT(CASE WHEN created_at BETWEEN ? AND ? THEN 1 END) AS created_count, '.
                    'CAST(? AS integer) AS period_index',
                    [
                        DealStatus::Won->value, $from, $to,
                        DealStatus::Won->value, $from, $to,
                        DealStatus::Lost->value, $from, $to,
                        $from, $to,
                        $index,
                    ],
                );
        });

        return array_map(fn (int $index): array => [
            'won_count' => (int) ($rows[$index]?->getAttribute('won_count') ?? 0),
            'won_value' => (float) ($rows[$index]?->getAttribute('won_value') ?? 0),
            'lost_count' => (int) ($rows[$index]?->getAttribute('lost_count') ?? 0),
            'created_count' => (int) ($rows[$index]?->getAttribute('created_count') ?? 0),
        ], array_keys($periods));
    }

    /**
     * Per period, the figures of the sales results: deals won (status won and won in the period) with their total value
     * and summed sales cycle in seconds (won_at minus created_at per deal, never below 0), and deals lost (status lost
     * and lost in the period) with their total value. A null value adds 0. Periods without a deal are zeros.
     *
     * @param  list<ReportPeriod>  $periods
     * @param  ReportSlice|null  $slice  only deals whose contact is in the slice; null = every deal
     * @return list<array{won_count: int, won_value: float, won_cycle_seconds: float, lost_count: int, lost_value: float}>
     */
    public static function salesResultsByPeriod(array $periods, ?int $ownerId, ?ReportSlice $slice = null): array
    {
        $rows = self::rowsByPeriod($periods, function (ReportPeriod $period, int $index) use ($ownerId, $slice): Builder {
            [$from, $to] = $period->bounds();

            return Deal::query()
                ->when($ownerId !== null, fn (Builder $query): Builder => $query->where('owner_id', $ownerId))
                ->when($slice !== null, fn (Builder $query): Builder => $slice->constrainThroughContact($query))
                ->selectRaw(
                    'COUNT(CASE WHEN status = ? AND won_at BETWEEN ? AND ? THEN 1 END) AS won_count, '.
                    'COALESCE(SUM(CASE WHEN status = ? AND won_at BETWEEN ? AND ? THEN value END), 0) AS won_value, '.
                    'COALESCE(SUM(CASE WHEN status = ? AND won_at BETWEEN ? AND ? THEN GREATEST(EXTRACT(EPOCH FROM (won_at - created_at)), 0) END), 0) AS won_cycle_seconds, '.
                    'COUNT(CASE WHEN status = ? AND lost_at BETWEEN ? AND ? THEN 1 END) AS lost_count, '.
                    'COALESCE(SUM(CASE WHEN status = ? AND lost_at BETWEEN ? AND ? THEN value END), 0) AS lost_value, '.
                    'CAST(? AS integer) AS period_index',
                    [
                        DealStatus::Won->value, $from, $to,
                        DealStatus::Won->value, $from, $to,
                        DealStatus::Won->value, $from, $to,
                        DealStatus::Lost->value, $from, $to,
                        DealStatus::Lost->value, $from, $to,
                        $index,
                    ],
                );
        });

        return array_map(fn (int $index): array => [
            'won_count' => (int) ($rows[$index]?->getAttribute('won_count') ?? 0),
            'won_value' => (float) ($rows[$index]?->getAttribute('won_value') ?? 0),
            'won_cycle_seconds' => (float) ($rows[$index]?->getAttribute('won_cycle_seconds') ?? 0),
            'lost_count' => (int) ($rows[$index]?->getAttribute('lost_count') ?? 0),
            'lost_value' => (float) ($rows[$index]?->getAttribute('lost_value') ?? 0),
        ], array_keys($periods));
    }

    /**
     * Per period, the deals lost in it (status lost and lost in the period) counted by lost reason id, and those without
     * a reason. One UNION ALL query of one grouped part per period.
     *
     * @param  list<ReportPeriod>  $periods
     * @param  ReportSlice|null  $slice  only deals whose contact is in the slice; null = every deal
     * @return list<array{by_reason: array<int, int>, no_reason: int}>
     */
    public static function lostReasonCountsByPeriod(array $periods, ?int $ownerId, ?ReportSlice $slice = null): array
    {
        $union = null;

        foreach ($periods as $index => $period) {
            $part = Deal::query()
                ->when($ownerId !== null, fn (Builder $query): Builder => $query->where('owner_id', $ownerId))
                ->when($slice !== null, fn (Builder $query): Builder => $slice->constrainThroughContact($query))
                ->where('status', DealStatus::Lost)
                ->whereBetween('lost_at', $period->bounds())
                ->select('lost_reason_id')
                ->selectRaw('COUNT(*) AS lost_count, CAST(? AS integer) AS period_index', [$index])
                ->groupBy('lost_reason_id');

            if ($union === null) {
                $union = $part;

                continue;
            }

            $union->unionAll($part);
        }

        $counts = array_map(fn (): array => ['by_reason' => [], 'no_reason' => 0], array_keys($periods));

        foreach ($union?->get() ?? [] as $row) {
            $index = (int) $row->getAttribute('period_index');
            $reasonId = $row->getAttribute('lost_reason_id');

            if ($reasonId === null) {
                $counts[$index]['no_reason'] = (int) $row->getAttribute('lost_count');

                continue;
            }

            $counts[$index]['by_reason'][(int) $reasonId] = (int) $row->getAttribute('lost_count');
        }

        return $counts;
    }

    /**
     * Per period, the contacts created in it (soft-deleted ones excluded by the model scope).
     *
     * @param  list<ReportPeriod>  $periods
     * @return list<int>
     */
    public static function newContactsCountByPeriod(array $periods, ?int $ownerId): array
    {
        $rows = self::rowsByPeriod($periods, fn (ReportPeriod $period, int $index): Builder => Contact::query()
            ->when($ownerId !== null, fn (Builder $query): Builder => $query->where('owner_id', $ownerId))
            ->whereBetween('created_at', $period->bounds())
            ->selectRaw('COUNT(*) AS contacts_count, CAST(? AS integer) AS period_index', [$index]));

        return array_map(
            fn (int $index): int => (int) ($rows[$index]?->getAttribute('contacts_count') ?? 0),
            array_keys($periods),
        );
    }

    /**
     * Per period, payments minus refunds of the invoice ledger dated in it, optionally for the invoices one user created. The
     * amounts are in the home currency, each invoice at its frozen exchange rate.
     *
     * @param  list<ReportPeriod>  $periods
     * @return list<float>
     */
    public static function cashCollectedByPeriod(array $periods, ?int $ownerId): array
    {
        return self::ledgerSumByPeriod($periods, $ownerId, 'invoice_payments.amount');
    }

    /**
     * Per period, payments minus refunds of the invoice ledger dated in it, net of tax (each payment counts its share
     * before tax), optionally for the invoices one user created. The amounts are in the home currency, each invoice at
     * its frozen exchange rate.
     *
     * @param  list<ReportPeriod>  $periods
     * @return list<float>
     */
    public static function revenueCollectedByPeriod(array $periods, ?int $ownerId): array
    {
        return self::ledgerSumByPeriod($periods, $ownerId, HomeAmount::PAYMENT_NET_OF_TAX);
    }

    /**
     * Per period, payments minus refunds of the invoice ledger dated in it, each payment counted as the given amount
     * expression, in the home currency.
     *
     * @param  list<ReportPeriod>  $periods
     * @param  string  $paymentAmountExpression  one of the HomeAmount payment expressions
     * @return list<float>
     */
    private static function ledgerSumByPeriod(array $periods, ?int $ownerId, string $paymentAmountExpression): array
    {
        $rows = self::rowsByPeriod($periods, fn (ReportPeriod $period, int $index): Builder => InvoicePayment::query()
            ->join('invoices', fn (JoinClause $join) => $join
                ->on('invoices.id', '=', 'invoice_payments.invoice_id')
                ->on('invoices.organization_id', '=', 'invoice_payments.organization_id'))
            ->when($ownerId !== null, fn (Builder $query): Builder => $query->where('invoices.created_by', $ownerId))
            ->whereBetween('invoice_payments.paid_on', $period->dates())
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN invoice_payments.kind = ? THEN 1 ELSE -1 END * '.HomeAmount::sql($paymentAmountExpression).'), 0) AS ledger_sum, '.
                'CAST(? AS integer) AS period_index',
                [InvoicePaymentKind::Payment->value, HomeAmount::binding(), $index],
            ));

        return array_map(
            fn (int $index): float => (float) ($rows[$index]?->getAttribute('ledger_sum') ?? 0),
            array_keys($periods),
        );
    }

    /**
     * Runs one UNION ALL query made of one part per period and returns its rows keyed by the period's index.
     *
     * @param  list<ReportPeriod>  $periods
     * @param  Closure(ReportPeriod, int): Builder  $queryForPeriod  an aggregate query that selects `period_index`
     * @return array<int, Model>
     */
    private static function rowsByPeriod(array $periods, Closure $queryForPeriod): array
    {
        $union = null;

        foreach ($periods as $index => $period) {
            $part = $queryForPeriod($period, $index);

            if ($union === null) {
                $union = $part;

                continue;
            }

            $union->unionAll($part);
        }

        if ($union === null) {
            return [];
        }

        return $union->get()->keyBy(fn (Model $row): int => (int) $row->getAttribute('period_index'))->all();
    }
}
