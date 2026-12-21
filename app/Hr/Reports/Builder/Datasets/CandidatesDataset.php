<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\HrApplication;
use App\Models\HrCandidate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per candidate's application to a requisition, narrowed by the company the requisition is for: the candidate,
 * their source, the position and the stage reached. For people who do HR work only. Phone numbers are never listed.
 */
final class CandidatesDataset extends Dataset
{
    public function key(): string
    {
        return 'candidates';
    }

    public function label(): string
    {
        return 'Candidates';
    }

    public function description(): string
    {
        return 'One row per application: candidate, source, position and stage.';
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
            new Column('candidate', 'Candidate', Column::TEXT, 'ca.name', width: 26),
            new Column('candidate_email', 'Email', Column::TEXT, 'ca.email', Column::HR, width: 30),
            new Column('source', 'Source', Column::ENUM, 'ca.source', options: HrCandidate::SOURCES, width: 12),
            new Column('position', 'Position', Column::TEXT, 'r.title', width: 30),
            new Column('company', 'Company or branch', Column::TEXT, 'co.name', width: 26),
            new Column('country', 'Country', Column::TEXT, 'co.country', width: 9),
            new Column('department', 'Department', Column::TEXT, 'dp.name', width: 20),
            new Column('stage', 'Stage', Column::ENUM, 'ap.stage', options: HrApplication::STAGES, width: 12),
            new Column('applied_on', 'Applied on', Column::DATE, 'date(ap.created_at)', width: 12),
            new Column('stage_changed_on', 'Stage changed on', Column::DATE, 'date(ap.stage_changed_at)', width: 12),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return DB::table('hr_applications as ap')
            ->join('hr_candidates as ca', 'ca.id', '=', 'ap.candidate_id')
            ->join('hr_requisitions as r', 'r.id', '=', 'ap.requisition_id')
            ->leftJoin('hr_companies as co', 'co.id', '=', 'r.company_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'r.department_id');
    }

    public function idExpression(): string
    {
        return 'ap.id';
    }

    public function defaultColumns(): array
    {
        return ['candidate', 'source', 'position', 'company', 'stage', 'applied_on'];
    }

    public function defaultSort(): ?string
    {
        return 'candidate';
    }

    public function dateColumn(): ?string
    {
        return 'applied_on';
    }

    public function statusColumn(): ?string
    {
        return 'stage';
    }
}
