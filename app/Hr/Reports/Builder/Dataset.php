<?php

namespace App\Hr\Reports\Builder;

use App\Auth\Role;
use App\Models\EmployeeProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One kind of row a report can list (people, leave requests, documents …) and the whitelist of columns it offers. The
 * dataset writes its own query and every column's SQL; a report only ever names column keys from this list, so nothing
 * from a request reaches SQL but bound values.
 *
 * Rows that are about a person join the person's account as `u`, their employee file as `ep`, their company or branch
 * as `co`, department as `dp`, grade as `gr` and manager as `mg`. A dataset whose rows carry their own company instead
 * (hiring) says so with scopedByCompany().
 */
abstract class Dataset
{
    abstract public function key(): string;

    abstract public function label(): string;

    /** One line on what a row is. */
    abstract public function description(): string;

    /**
     * Every column the dataset offers, before checking who may see which.
     *
     * @return array<string, Column>
     */
    abstract public function columns(Audience $audience): array;

    /** The dataset's rows with every table its columns read joined, before any scope, filter or select. */
    abstract public function query(Audience $audience, ReportDefinition $definition): Builder;

    /** @return list<string> The columns a new report starts with. */
    abstract public function defaultColumns(): array;

    /** Whether only HR and viewers may use it, never a manager for their team alone. */
    public function hrOnly(): bool
    {
        return false;
    }

    /** Whether only people who do HR work may use it (viewers may not), read over the people they look after. */
    public function hrWorkOnly(): bool
    {
        return false;
    }

    /** Whether rows are narrowed by the company the record carries rather than by the person it is about. */
    public function scopedByCompany(): bool
    {
        return false;
    }

    /** The SQL holding the user id of the person each row is about. */
    public function personExpression(): string
    {
        return 'u.id';
    }

    /** The SQL holding the company or branch each row belongs to, for the company and country filters. */
    public function companyExpression(): string
    {
        return 'ep.company_id';
    }

    /** The SQL holding each row's department, for the department filter. */
    public function departmentExpression(): string
    {
        return 'u.department_id';
    }

    /** The SQL holding each row's own id, used to keep the order stable. */
    abstract public function idExpression(): string;

    /**
     * The SQL that orders rows that tie on the chosen sort, so reading them a chunk at a time never skips or repeats one.
     *
     * @return list<string>
     */
    public function stableOrder(): array
    {
        return [$this->idExpression()];
    }

    /** The column the "from" and "to" dates narrow, if any. */
    public function dateColumn(): ?string
    {
        return null;
    }

    /** The column the status filter narrows, if any. */
    public function statusColumn(): ?string
    {
        return null;
    }

    /** The column rows are ordered by when the report names none. */
    public function defaultSort(): ?string
    {
        return 'name';
    }

    /** Whether the rows are made in PHP from each person (balances, attendance days) rather than read as they are. */
    public function isGenerated(): bool
    {
        return false;
    }

    /** For datasets read over a run of days: the longest run allowed, in days. */
    public function maxDays(): ?int
    {
        return null;
    }

    /** Whether the dataset is read for one year, chosen on the report. */
    public function usesYear(): bool
    {
        return false;
    }

    /**
     * Fills the columns worked out in PHP for a chunk of rows, or, for a generated dataset, turns each person into their
     * rows. Each row carries `_id`, `_uid` and `_company` besides the columns asked for.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keys  The derived columns needed.
     * @return list<array<string, mixed>>
     */
    public function derive(array $rows, array $keys, Audience $audience, ReportDefinition $definition): array
    {
        return $rows;
    }

    /**
     * Joins the person a row is about and what describes them, leaving out the machine account that is never a person.
     */
    protected function withPerson(Builder $query, string $userId): Builder
    {
        return $query
            ->join('users as u', 'u.id', '=', $userId)
            ->leftJoin('employee_profiles as ep', 'ep.user_id', '=', 'u.id')
            ->leftJoin('hr_companies as co', 'co.id', '=', 'ep.company_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'u.department_id')
            ->leftJoin('hr_grades as gr', 'gr.id', '=', 'ep.grade_id')
            ->leftJoin('users as mg', 'mg.id', '=', 'u.reports_to_id')
            ->where(fn (Builder $people) => $people->whereNull('u.role')->orWhere('u.role', '!=', Role::MachineService->value));
    }

    /**
     * The columns that describe the person a row is about.
     *
     * @return array<string, Column>
     */
    protected function personColumns(): array
    {
        return self::keyed([
            new Column('employee_no', 'Employee no.', Column::TEXT, 'ep.employee_no', width: 14),
            new Column('name', 'Name', Column::TEXT, 'u.name', width: 26),
            new Column('email', 'Email', Column::TEXT, 'u.email', Column::HR, width: 30),
            new Column('company', 'Company or branch', Column::TEXT, 'co.name', width: 26),
            new Column('country', 'Country', Column::TEXT, 'co.country', width: 9),
            new Column('department', 'Department', Column::TEXT, 'dp.name', width: 20),
            new Column('grade', 'Grade', Column::TEXT, 'gr.code', width: 9),
            new Column('designation', 'Designation', Column::TEXT, 'ep.designation', width: 24),
            new Column('employment_type', 'Employment type', Column::ENUM, "coalesce(ep.employment_type, 'employee')", options: EmployeeProfile::EMPLOYMENT_TYPES),
            new Column('manager', 'Manager', Column::TEXT, 'mg.name', width: 24),
        ]);
    }

    /**
     * @param  list<Column>  $columns
     * @return array<string, Column>
     */
    protected static function keyed(array $columns): array
    {
        $keyed = [];

        foreach ($columns as $column) {
            $keyed[$column->key] = $column;
        }

        return $keyed;
    }

    /** A date as an SQL literal. Only ever given dates the server made, never text from a request. */
    protected static function day(\DateTimeInterface $day): string
    {
        return "'".$day->format('Y-m-d')."'";
    }

    /** The SQL for the whole days from one date to another, on MySQL and SQLite alike. */
    protected static function daysBetween(string $from, string $to): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? 'cast(julianday('.$to.') - julianday('.$from.') as integer)'
            : 'datediff('.$to.', '.$from.')';
    }
}
