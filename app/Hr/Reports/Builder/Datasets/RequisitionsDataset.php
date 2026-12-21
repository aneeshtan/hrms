<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\EmployeeProfile;
use App\Models\HrRequisition;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per hiring requisition, narrowed by the company it is for: title, company, headcount, status and how many
 * candidates applied and were hired. For people who do HR work only. The budget is never listed.
 */
final class RequisitionsDataset extends Dataset
{
    public function key(): string
    {
        return 'requisitions';
    }

    public function label(): string
    {
        return 'Hiring requisitions';
    }

    public function description(): string
    {
        return 'One row per position asked for: company, headcount, status and candidates.';
    }

    public function hrOnly(): bool
    {
        return true;
    }

    public function hrWorkOnly(): bool
    {
        return true;
    }

    public function scopedByCompany(): bool
    {
        return true;
    }

    public function companyExpression(): string
    {
        return 'r.company_id';
    }

    public function departmentExpression(): string
    {
        return 'r.department_id';
    }

    public function personExpression(): string
    {
        return 'r.requested_by';
    }

    public function columns(Audience $audience): array
    {
        return self::keyed([
            new Column('title', 'Position', Column::TEXT, 'r.title', width: 30),
            new Column('company', 'Company or branch', Column::TEXT, 'co.name', width: 26),
            new Column('country', 'Country', Column::TEXT, 'co.country', width: 9),
            new Column('department', 'Department', Column::TEXT, 'dp.name', width: 20),
            new Column('grade', 'Grade', Column::TEXT, 'gr.code', width: 9),
            new Column('requisition_reason', 'Reason', Column::ENUM, 'r.reason', options: HrRequisition::REASONS),
            new Column('headcount', 'Headcount', Column::NUMBER, 'r.headcount', width: 9),
            new Column('employment_type', 'Employment type', Column::ENUM, 'r.employment_type', options: EmployeeProfile::EMPLOYMENT_TYPES),
            new Column('requisition_status', 'Status', Column::ENUM, 'r.status', options: HrRequisition::STATUSES, width: 20),
            new Column('hiring_manager', 'Hiring manager', Column::TEXT, 'hm.name', width: 22),
            new Column('requested_by', 'Asked for by', Column::TEXT, 'asker.name', width: 22),
            new Column('submitted_on', 'Sent on', Column::DATE, 'date(r.submitted_at)', width: 12),
            new Column('decided_on', 'Decided on', Column::DATE, 'date(r.decided_at)', width: 12),
            new Column('candidates', 'Candidates', Column::NUMBER, '(select count(*) from hr_applications as ap_count where ap_count.requisition_id = r.id)', width: 10),
            new Column('hired', 'Hired', Column::NUMBER, "(select count(*) from hr_applications as ap_hired where ap_hired.requisition_id = r.id and ap_hired.stage = 'hired')", width: 8),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return DB::table('hr_requisitions as r')
            ->leftJoin('hr_companies as co', 'co.id', '=', 'r.company_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'r.department_id')
            ->leftJoin('hr_grades as gr', 'gr.id', '=', 'r.grade_id')
            ->leftJoin('users as hm', 'hm.id', '=', 'r.hiring_manager_id')
            ->leftJoin('users as asker', 'asker.id', '=', 'r.requested_by');
    }

    public function idExpression(): string
    {
        return 'r.id';
    }

    public function defaultColumns(): array
    {
        return ['title', 'company', 'department', 'headcount', 'requisition_status', 'candidates', 'hired'];
    }

    public function defaultSort(): ?string
    {
        return 'title';
    }

    public function dateColumn(): ?string
    {
        return 'submitted_on';
    }

    public function statusColumn(): ?string
    {
        return 'requisition_status';
    }
}
