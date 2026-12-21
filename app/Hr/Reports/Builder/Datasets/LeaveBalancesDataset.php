<?php

namespace App\Hr\Reports\Builder\Datasets;

use App\Hr\LeaveDesk;
use App\Hr\Reports\Builder\Audience;
use App\Hr\Reports\Builder\Column;
use App\Hr\Reports\Builder\Dataset;
use App\Hr\Reports\Builder\ReportDefinition;
use App\Models\LeaveAdjustment;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One row per person and kind of leave with an allowance, for one year: the allowance, days adjusted, taken, waiting
 * and left, worked out exactly as the person's own leave page does (LeaveDesk::balance). Only people employed at some
 * point in the year are listed. Requests and adjustments are read once per chunk of people.
 */
final class LeaveBalancesDataset extends Dataset
{
    public function key(): string
    {
        return 'leave_balances';
    }

    public function label(): string
    {
        return 'Leave balances';
    }

    public function description(): string
    {
        return 'One row per person and kind of leave for a year: allowance, taken, waiting and days left.';
    }

    public function columns(Audience $audience): array
    {
        return $this->personColumns() + self::keyed([
            new Column('year', 'Year', Column::NUMBER, null, width: 8),
            new Column('leave_type', 'Kind of leave', Column::TEXT, null, width: 20),
            new Column('allowance', 'Allowance', Column::NUMBER, null, width: 10),
            new Column('adjusted', 'Adjusted', Column::NUMBER, null, width: 10),
            new Column('taken', 'Taken', Column::NUMBER, null, width: 10),
            new Column('waiting', 'Waiting', Column::NUMBER, null, width: 10),
            new Column('left', 'Left', Column::NUMBER, null, width: 10),
            new Column('available', 'Available now', Column::NUMBER, null, width: 10),
        ]);
    }

    public function query(Audience $audience, ReportDefinition $definition): Builder
    {
        $year = $definition->year ?? $audience->today->year;

        return $this->withPerson(DB::table('users as person'), 'person.id')
            ->where(fn (Builder $people) => $people->whereNull('ep.joined_on')->orWhere('ep.joined_on', '<=', $year.'-12-31'))
            ->where(fn (Builder $people) => $people->whereNull('ep.left_on')->orWhere('ep.left_on', '>=', $year.'-01-01'))
            ->where(fn (Builder $people) => $people->whereNotNull('ep.joined_on')->orWhereNotNull('ep.left_on')->orWhere('u.is_active', true));
    }

    public function idExpression(): string
    {
        return 'u.id';
    }

    public function defaultColumns(): array
    {
        return ['name', 'company', 'leave_type', 'allowance', 'taken', 'left'];
    }

    public function isGenerated(): bool
    {
        return true;
    }

    public function usesYear(): bool
    {
        return true;
    }

    public function derive(array $rows, array $keys, Audience $audience, ReportDefinition $definition): array
    {
        $year = $definition->year ?? $audience->today->year;
        $ids = array_map(fn (array $row): int => (int) $row['_uid'], $rows);
        $people = User::query()->whereIn('id', $ids)->with(['employeeProfile', 'staffProfile'])->get()->keyBy('id');
        $requests = LeaveRequest::query()->whereIn('user_id', $ids)->whereYear('starts_on', $year)->get()->groupBy('user_id');
        $adjustments = LeaveAdjustment::query()->whereIn('user_id', $ids)->where('year', $year)->get()->groupBy('user_id');
        $desk = app(LeaveDesk::class);
        $expanded = [];

        foreach ($rows as $row) {
            $person = $people->get((int) $row['_uid']);

            if ($person === null) {
                continue;
            }

            $balance = $desk->balance($person, $year, $requests->get($person->id, collect()), $adjustments->get($person->id, collect()));

            foreach ($balance as $line) {
                $expanded[] = $row + [
                    'year' => $year,
                    'leave_type' => $line['label'],
                    'allowance' => $line['allowance'],
                    'adjusted' => $line['adjusted'],
                    'taken' => $line['taken'],
                    'waiting' => $line['waiting'],
                    'left' => $line['left'],
                    'available' => $line['available'],
                ];
            }
        }

        return $expanded;
    }
}
