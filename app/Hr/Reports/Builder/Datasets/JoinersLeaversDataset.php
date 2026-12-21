<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\EmployeeProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per joining and one per leaving, from the dates on employee files: someone who joined and left in the period
 * has two rows. The exit type and reason are on the leaving row only.
 */
final class JoinersLeaversDataset extends Dataset
{
    public const EVENTS = ['joined' => 'Joined', 'left' => 'Left'];

    public function key(): string
    {
        return 'joiners_leavers';
    }

    public function label(): string
    {
        return 'Joiners and leavers';
    }

    public function description(): string
    {
        return 'One row per person joining or leaving, with the date and, for leavers, the exit type.';
    }

    public function columns(Audience $audience): array
    {
        return self::keyed([
            new Column('event', 'Joined or left', Column::ENUM, 'jl.event', options: self::EVENTS, width: 10),
            new Column('event_on', 'Date', Column::DATE, 'jl.event_on', width: 12),
        ]) + $this->personColumns() + self::keyed([
            new Column('exit_type', 'Exit type', Column::ENUM, "(case when jl.event = 'left' then ep.exit_type end)", Column::HR, EmployeeProfile::EXIT_TYPES),
            new Column('exit_reason', 'Exit reason', Column::TEXT, "(case when jl.event = 'left' then ep.exit_reason end)", Column::HR, width: 40),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        $joined = DB::table('employee_profiles as joiner')
            ->select(['joiner.user_id as user_id', DB::raw("'joined' as event"), 'joiner.joined_on as event_on'])
            ->whereNotNull('joiner.joined_on');
        $left = DB::table('employee_profiles as leaver')
            ->select(['leaver.user_id as user_id', DB::raw("'left' as event"), 'leaver.left_on as event_on'])
            ->whereNotNull('leaver.left_on');

        return $this->withPerson(DB::query()->fromSub($joined->unionAll($left), 'jl'), 'jl.user_id');
    }

    public function idExpression(): string
    {
        return 'u.id';
    }

    public function stableOrder(): array
    {
        return ['u.id', 'jl.event'];
    }

    public function defaultColumns(): array
    {
        return ['event', 'event_on', 'name', 'company', 'department', 'exit_type'];
    }

    public function defaultSort(): ?string
    {
        return 'event_on';
    }

    public function dateColumn(): ?string
    {
        return 'event_on';
    }

    public function statusColumn(): ?string
    {
        return 'event';
    }
}
