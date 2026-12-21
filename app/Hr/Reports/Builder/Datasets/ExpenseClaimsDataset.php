<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\HrExpenseClaim;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per expense claim: title, trip, status and how it is paid. The amounts are held encrypted, so they are read
 * in PHP a chunk of claims at a time, and only HR and viewers see them.
 */
final class ExpenseClaimsDataset extends Dataset
{
    public const METHODS = [HrExpenseClaim::PAID_WITH_SALARY => 'With salary', HrExpenseClaim::PAID_DIRECTLY => 'Paid directly'];

    public function key(): string
    {
        return 'expense_claims';
    }

    public function label(): string
    {
        return 'Expense claims';
    }

    public function description(): string
    {
        return 'One row per expense claim: trip, status, how and when it is paid and, for HR, the amounts.';
    }

    public function columns(Audience $audience): array
    {
        return $this->personColumns() + self::keyed([
            new Column('title', 'Claim', Column::TEXT, 'ec.title', width: 30),
            new Column('trip', 'Trip', Column::TEXT, 'trip.purpose', width: 30),
            new Column('claim_status', 'Status', Column::ENUM, 'ec.status', options: HrExpenseClaim::STATUSES, width: 20),
            new Column('late', 'Sent late', Column::BOOL, 'ec.is_late', width: 8),
            new Column('submitted_on', 'Sent on', Column::DATE, 'date(ec.submitted_at)', width: 12),
            new Column('payment_method', 'Paid', Column::ENUM, 'ec.payment_method', options: self::METHODS, width: 14),
            new Column('payment_month', 'Payroll month', Column::DATE, 'ec.payment_month', width: 12),
            new Column('paid_on', 'Paid on', Column::DATE, 'ec.paid_on', width: 12),
            new Column('pay_currency', 'Currency', Column::TEXT, 'ec.pay_currency', width: 9),
            new Column('total', 'Total', Column::MONEY, null, Column::HR, width: 12),
            new Column('payable', 'Payable', Column::MONEY, null, Column::HR, width: 12),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('hr_expense_claims as ec'), 'ec.user_id')
            ->leftJoin('hr_travel_requests as trip', 'trip.id', '=', 'ec.hr_travel_request_id');
    }

    public function idExpression(): string
    {
        return 'ec.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'title', 'claim_status', 'submitted_on', 'pay_currency'];
    }

    public function dateColumn(): ?string
    {
        return 'submitted_on';
    }

    public function statusColumn(): ?string
    {
        return 'claim_status';
    }

    public function derive(array $rows, array $keys, Audience $audience, ReportDefinition $definition): array
    {
        if (array_intersect($keys, ['total', 'payable']) === [] || ! $audience->readsHr) {
            return $rows;
        }

        $claims = HrExpenseClaim::query()->whereIn('id', array_map(fn (array $row): int => (int) $row['_id'], $rows))->get(['id', 'total', 'payable'])->keyBy('id');

        foreach ($rows as $index => $row) {
            $claim = $claims->get((int) $row['_id']);
            $rows[$index]['total'] = is_numeric($claim?->total) ? (float) $claim->total : null;
            $rows[$index]['payable'] = is_numeric($claim?->payable) ? (float) $claim->payable : null;
        }

        return $rows;
    }
}
