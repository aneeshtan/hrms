<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\LeaveStatus;
use App\Hr\LeaveType;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One row per leave request: who, which kind, the dates and days, and where it stands. The reason is never listed. */
final class LeaveRequestsDataset extends Dataset
{
    public function key(): string
    {
        return 'leave_requests';
    }

    public function label(): string
    {
        return 'Leave requests';
    }

    public function description(): string
    {
        return 'One row per leave request: kind of leave, dates, days and status.';
    }

    public function columns(Audience $audience): array
    {
        return $this->personColumns() + self::keyed([
            new Column('leave_type', 'Kind of leave', Column::ENUM, 'lr.type', options: self::types()),
            new Column('starts_on', 'Starts on', Column::DATE, 'lr.starts_on', width: 12),
            new Column('ends_on', 'Ends on', Column::DATE, 'lr.ends_on', width: 12),
            new Column('days', 'Days', Column::NUMBER, 'lr.days', width: 8),
            new Column('half_day', 'Half day', Column::BOOL, 'lr.half_day', width: 9),
            new Column('leave_status', 'Status', Column::ENUM, 'lr.status', options: self::statuses(), width: 12),
            new Column('on_behalf', 'Asked for by HR', Column::BOOL, '(case when lr.requested_by is not null then 1 else 0 end)', width: 10),
            new Column('requested_on', 'Asked for on', Column::DATE, 'date(lr.created_at)', width: 12),
            new Column('decided_on', 'Decided on', Column::DATE, 'date(lr.decided_at)', width: 12),
            new Column('decided_by', 'Decided by', Column::TEXT, 'decider.name', width: 22),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('leave_requests as lr'), 'lr.user_id')
            ->leftJoin('users as decider', 'decider.id', '=', 'lr.decided_by');
    }

    public function idExpression(): string
    {
        return 'lr.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'leave_type', 'starts_on', 'ends_on', 'days', 'leave_status'];
    }

    public function dateColumn(): ?string
    {
        return 'starts_on';
    }

    public function statusColumn(): ?string
    {
        return 'leave_status';
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        $types = [];

        foreach (LeaveType::cases() as $type) {
            $types[$type->value] = $type->label();
        }

        return $types;
    }

    /** @return array<string, string> */
    public static function statuses(): array
    {
        $statuses = [];

        foreach (LeaveStatus::cases() as $status) {
            $statuses[$status->value] = $status->label();
        }

        return $statuses;
    }
}
