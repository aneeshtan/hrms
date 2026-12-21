<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\EmployeePay;
use App\Models\EmployeeProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per person with a staff account: where they sit, their dates, and, for people who see pay, the pay in force
 * today. Pay is filled only for the people whose pay the reader may see; for anyone else those cells stay empty.
 */
final class PeopleDataset extends Dataset
{
    public const EMPLOYMENT = ['employed' => 'Employed', 'joining' => 'Joining later', 'left' => 'Left'];

    public function key(): string
    {
        return 'people';
    }

    public function label(): string
    {
        return 'People';
    }

    public function description(): string
    {
        return 'One row per person: company, department, grade, dates and, if you see pay, their pay.';
    }

    public function columns(Audience $audience): array
    {
        $today = self::day($audience->today);
        $until = 'coalesce(case when ep.left_on < '.$today.' then ep.left_on end, '.$today.')';

        return $this->personColumns() + self::keyed([
            new Column('employment', 'Employment', Column::ENUM, '(case when (ep.left_on is not null and ep.left_on < '.$today.') or (ep.left_on is null and ep.joined_on is null and u.is_active = 0) then \'left\' when ep.joined_on > '.$today.' then \'joining\' else \'employed\' end)', options: self::EMPLOYMENT, width: 14),
            new Column('joined_on', 'Joined on', Column::DATE, 'ep.joined_on', width: 12),
            new Column('probation_ends_on', 'Probation ends', Column::DATE, 'ep.probation_ends_on', width: 12),
            new Column('left_on', 'Left on', Column::DATE, 'ep.left_on', width: 12),
            new Column('years_of_service', 'Years of service', Column::NUMBER, 'round('.self::daysBetween('ep.joined_on', $until).' / 365.25, 1)', width: 10),
            new Column('exit_type', 'Exit type', Column::ENUM, 'ep.exit_type', Column::HR, EmployeeProfile::EXIT_TYPES),
            new Column('nationality', 'Nationality', Column::TEXT, 'ep.nationality', Column::HR, width: 16),
            new Column('gender', 'Gender', Column::ENUM, 'ep.gender', Column::HR, EmployeeProfile::GENDERS, width: 10),
            new Column('date_of_birth', 'Date of birth', Column::DATE, 'ep.date_of_birth', Column::HR, width: 12),
            new Column('basic_pay', 'Basic pay', Column::MONEY, null, Column::PAY, width: 12),
            new Column('gross_pay', 'Gross pay', Column::MONEY, null, Column::PAY, width: 12),
            new Column('pay_currency', 'Pay currency', Column::TEXT, null, Column::PAY, width: 9),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('users as person'), 'person.id');
    }

    public function idExpression(): string
    {
        return 'u.id';
    }

    public function defaultColumns(): array
    {
        return ['employee_no', 'name', 'company', 'department', 'designation', 'joined_on'];
    }

    public function dateColumn(): ?string
    {
        return 'joined_on';
    }

    public function statusColumn(): ?string
    {
        return 'employment';
    }

    public function derive(array $rows, array $keys, Audience $audience, ReportDefinition $definition): array
    {
        if (array_intersect($keys, ['basic_pay', 'gross_pay', 'pay_currency']) === []) {
            return $rows;
        }

        $open = array_values(array_unique(array_map(
            fn (array $row): int => (int) $row['_uid'],
            array_filter($rows, fn (array $row): bool => $audience->seesPayFor($row['_company'] === null ? null : (int) $row['_company'])),
        )));
        $pay = $open === [] ? collect() : EmployeePay::query()
            ->whereIn('user_id', $open)
            ->whereDate('effective_on', '<=', $audience->today->toDateString())
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get()
            ->keyBy('user_id');

        foreach ($rows as $index => $row) {
            $current = $pay->get((int) $row['_uid']);
            $rows[$index]['basic_pay'] = $current?->amount('basic');
            $rows[$index]['gross_pay'] = $current?->gross();
            $rows[$index]['pay_currency'] = $current?->currency;
        }

        return $rows;
    }
}
