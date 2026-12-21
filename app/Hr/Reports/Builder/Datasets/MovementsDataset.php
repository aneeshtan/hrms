<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\EmployeeMovement;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One row per staff movement (transfer, promotion, pay change …): kind, effective date and where it stands. No amounts. */
final class MovementsDataset extends Dataset
{
    public function key(): string
    {
        return 'movements';
    }

    public function label(): string
    {
        return 'Movements';
    }

    public function description(): string
    {
        return 'One row per transfer, promotion, role, manager or pay change and rehire, without amounts.';
    }

    public function hrOnly(): bool
    {
        return true;
    }

    public function columns(Audience $audience): array
    {
        return $this->personColumns() + self::keyed([
            new Column('movement_kind', 'Kind of movement', Column::ENUM, 'mv.kind', options: EmployeeMovement::KINDS),
            new Column('effective_on', 'Effective on', Column::DATE, 'mv.effective_on', width: 12),
            new Column('movement_status', 'Status', Column::ENUM, 'mv.status', options: EmployeeMovement::STATUSES),
            new Column('reason', 'Reason', Column::TEXT, 'mv.reason', Column::HR, width: 40),
            new Column('requested_on', 'Asked for on', Column::DATE, 'date(mv.created_at)', width: 12),
            new Column('requested_by', 'Asked for by', Column::TEXT, 'asker.name', width: 22),
            new Column('decided_on', 'Decided on', Column::DATE, 'date(mv.decided_at)', width: 12),
            new Column('applied_on', 'Applied on', Column::DATE, 'date(mv.applied_at)', width: 12),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        return $this->withPerson(DB::table('employee_movements as mv'), 'mv.user_id')
            ->leftJoin('users as asker', 'asker.id', '=', 'mv.created_by');
    }

    public function idExpression(): string
    {
        return 'mv.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'movement_kind', 'effective_on', 'movement_status'];
    }

    public function dateColumn(): ?string
    {
        return 'effective_on';
    }

    public function statusColumn(): ?string
    {
        return 'movement_status';
    }
}
