<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\HrCourseEnrolment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One row per course assigned to a person: the course, why it was assigned, when it is due and how far they are. */
final class LearningDataset extends Dataset
{
    public function key(): string
    {
        return 'learning';
    }

    public function label(): string
    {
        return 'Learning assignments';
    }

    public function description(): string
    {
        return 'One row per course assigned: due date, started, done or overdue.';
    }

    public function columns(Audience $audience): array
    {
        $today = self::day($audience->today);

        return $this->personColumns() + self::keyed([
            new Column('course', 'Course', Column::TEXT, 'cs.title', width: 30),
            new Column('mandatory', 'Mandatory', Column::BOOL, 'cs.mandatory', width: 9),
            new Column('assigned_because', 'Assigned', Column::ENUM, 'en.source', options: HrCourseEnrolment::SOURCES, width: 12),
            new Column('assigned_on', 'Assigned on', Column::DATE, 'en.assigned_on', width: 12),
            new Column('due_on', 'Due on', Column::DATE, 'en.due_on', width: 12),
            new Column('started_on', 'Started on', Column::DATE, 'date(en.started_at)', width: 12),
            new Column('completed_on', 'Done on', Column::DATE, 'date(en.completed_at)', width: 12),
            new Column('learning_status', 'Status', Column::ENUM, "(case when en.completed_at is not null then 'done' when en.due_on is not null and en.due_on < ".$today." then 'overdue' when en.started_at is not null then 'in_progress' else 'assigned' end)", options: HrCourseEnrolment::STATE_LABELS, width: 12),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('hr_course_enrolments as en'), 'en.user_id')
            ->join('hr_courses as cs', 'cs.id', '=', 'en.hr_course_id');
    }

    public function idExpression(): string
    {
        return 'en.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'course', 'due_on', 'learning_status'];
    }

    public function dateColumn(): ?string
    {
        return 'assigned_on';
    }

    public function statusColumn(): ?string
    {
        return 'learning_status';
    }
}
