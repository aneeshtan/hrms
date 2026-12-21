<?php

namespace App\Hr\Reports\Builder;

use App\Models\HrCompany;
use Generator;
use Illuminate\Database\Query\Builder;

/**
 * Runs a checked report definition for one person. Every query starts from the dataset's own SQL narrowed to the
 * runner's scope (Audience::constrain) before any filter, grouping or sort is added, so no filter or grouping can reach
 * rows outside it. Values from the report are only ever bound; column SQL comes from the catalogue.
 *
 * Filters, grouping and sorting on catalogue columns read by SQL run in the database. Columns worked out in PHP (pay,
 * amounts held encrypted, leave balances, attendance statuses) are filled a chunk of rows at a time and filtered,
 * grouped or sorted in PHP as the rows stream past. Rows stop at MAX_ROWS (50,000).
 */
final class ReportRunner
{
    public const MAX_ROWS = 50000;

    public const SCREEN_ROWS = 200;

    public const MAX_GROUPS = 2000;

    /** How many rows are read from the database at a time. */
    private const CHUNK = 500;

    /** How many people a day-by-day or per-year dataset reads at a time. */
    private const PEOPLE_CHUNK = 200;

    private const NOT_SET = 'Not set';

    /** The most rows a run gives; MAX_ROWS unless lowered with capAt(). */
    private int $maxRows = self::MAX_ROWS;

    /** The same runner with a lower row cap. */
    public function capAt(int $rows): self
    {
        $copy = clone $this;
        $copy->maxRows = max(1, min(self::MAX_ROWS, $rows));

        return $copy;
    }

    /**
     * Runs a report for the page: the first rows and how many there are in all.
     */
    public function run(ReportDefinition $definition, Audience $audience, int $show = self::SCREEN_ROWS): ReportResult
    {
        $result = $this->export($definition, $audience);
        $rows = [];
        $count = 0;

        foreach ($result->rows as $row) {
            if ($count < $show) {
                $rows[] = $row;
            }

            $count++;

            if ($result->total !== null && $count >= $show) {
                break;
            }
        }

        $result->rows = $rows;
        $result->total ??= $count;

        if ($result->truncated && ! in_array(ReportResult::cappedMessage($this->maxRows), $result->notes, true)) {
            $result->notes[] = ReportResult::cappedMessage($this->maxRows);
        }

        return $result;
    }

    /**
     * Runs a report for a download: the rows are read and given back one at a time, up to MAX_ROWS.
     */
    public function export(ReportDefinition $definition, Audience $audience): ReportResult
    {
        $dataset = $definition->dataset;
        $columns = $dataset->columns($audience);
        $notes = $definition->dropped === [] ? [] : ['Left out because you cannot see them: '.implode(', ', $definition->dropped).'.'];

        if (! $audience->opens($dataset)) {
            throw new ReportUnavailable('This report is built on data you cannot use.');
        }

        [$query, $inPhp] = $this->filtered($definition, $audience, $columns);

        if ($definition->groupBy !== null) {
            return $this->grouped($definition, $audience, $columns, $query, $inPhp, $notes);
        }

        $output = [];

        foreach ($definition->columns as $key) {
            $output[$key] = $columns[$key];
        }

        $sortKey = $definition->sort ?? (isset($columns[(string) $dataset->defaultSort()]) && $audience->sees($columns[(string) $dataset->defaultSort()]) ? $dataset->defaultSort() : null);
        $sortColumn = $sortKey === null ? null : $columns[$sortKey];
        $sortsInPhp = $sortColumn !== null && $sortColumn->isDerived();

        if ($sortColumn !== null && ! $sortsInPhp) {
            $query->orderByRaw('('.$sortColumn->sql.') '.$definition->direction);
        }

        foreach ($dataset->stableOrder() as $expression) {
            $query->orderByRaw($expression.' asc');
        }

        $needed = array_values(array_unique(array_filter([
            ...$definition->columns,
            ...array_column($inPhp, 'column'),
            $sortKey,
        ])));
        $this->select($query, $dataset, $columns, $needed);

        $countable = $inPhp === [] && ! $dataset->isGenerated();
        $result = new ReportResult($output, [], $countable ? (clone $query)->reorder()->count() : null, false, false, $notes);

        if ($result->total !== null && $result->total > $this->maxRows) {
            $result->truncated = true;
            $result->notes[] = ReportResult::cappedMessage($this->maxRows);
        }

        $result->rows = $this->displayed($this->capped($sortsInPhp
            ? $this->sortedInPhp($this->rawRows($definition, $audience, $columns, $query, $needed, $inPhp), $sortColumn, $definition->direction, $result)
            : $this->rawRows($definition, $audience, $columns, $query, $needed, $inPhp), $result), $output);

        return $result;
    }

    /**
     * The dataset's query narrowed to the runner's scope and to the report's filters. Filters on columns worked out in
     * PHP are given back to apply to each row.
     *
     * @param  array<string, Column>  $columns
     * @return array{0: Builder, 1: list<array{column: string, op: string, value: string|null}>}
     */
    private function filtered(ReportDefinition $definition, Audience $audience, array $columns): array
    {
        $dataset = $definition->dataset;
        $query = $audience->constrain($dataset->query($audience, $definition), $dataset);
        $inPhp = [];

        if ($definition->companyId !== null) {
            $query->whereIn($dataset->companyExpression(), $this->withBranches($definition->companyId));
        }

        if ($definition->country !== null) {
            $query->whereIn($dataset->companyExpression(), HrCompany::query()->where('country', $definition->country)->pluck('id')->all());
        }

        if ($definition->departmentId !== null) {
            $query->where($dataset->departmentExpression(), $definition->departmentId);
        }

        $conditions = $definition->conditions;

        if ($dataset->dateColumn() !== null && ! $dataset->isGenerated()) {
            if ($definition->dateFrom !== null) {
                $conditions[] = ['column' => $dataset->dateColumn(), 'op' => 'gte', 'value' => $definition->dateFrom->toDateString()];
            }

            if ($definition->dateTo !== null) {
                $conditions[] = ['column' => $dataset->dateColumn(), 'op' => 'lte', 'value' => $definition->dateTo->toDateString()];
            }
        }

        if ($definition->status !== null && $dataset->statusColumn() !== null) {
            $conditions[] = ['column' => $dataset->statusColumn(), 'op' => 'eq', 'value' => $definition->status];
        }

        foreach ($conditions as $condition) {
            $column = $columns[$condition['column']];

            if ($column->isDerived()) {
                $inPhp[] = $condition;
            } else {
                $this->whereSql($query, $column, $condition['op'], $condition['value']);
            }
        }

        return [$query, $inPhp];
    }

    /** Adds one condition on a column read by SQL. The column's SQL is the catalogue's; the value is bound. */
    private function whereSql(Builder $query, Column $column, string $operator, ?string $value): void
    {
        $sql = '('.$column->sql.')';
        $text = $column->type === Column::TEXT;

        match ($operator) {
            'contains' => $query->whereRaw('lower('.$sql.') like ?', ['%'.addcslashes(mb_strtolower((string) $value), '%_\\').'%']),
            'eq' => $text ? $query->whereRaw('lower('.$sql.') = ?', [mb_strtolower((string) $value)]) : $query->whereRaw($sql.' = ?', [$value]),
            'ne' => $query->where(fn (Builder $either) => $either->whereRaw($sql.' is null')->orWhereRaw(($text ? 'lower('.$sql.')' : $sql).' <> ?', [$text ? mb_strtolower((string) $value) : $value])),
            'gt' => $query->whereRaw($sql.' > ?', [$value]),
            'gte' => $query->whereRaw($sql.' >= ?', [$value]),
            'lt' => $query->whereRaw($sql.' < ?', [$value]),
            'lte' => $query->whereRaw($sql.' <= ?', [$value]),
            'empty' => $text ? $query->whereRaw('('.$sql.' is null or '.$sql." = '')") : $query->whereRaw($sql.' is null'),
            'filled' => $text ? $query->whereRaw('('.$sql.' is not null and '.$sql." <> '')") : $query->whereRaw($sql.' is not null'),
            'yes' => $query->whereRaw($sql.' = 1'),
            'no' => $query->whereRaw('('.$sql.' = 0 or '.$sql.' is null)'),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Whether a row passes a condition on a column worked out in PHP.
     *
     * @param  array{column: string, op: string, value: string|null}  $condition
     */
    private function passes(mixed $value, Column $column, array $condition): bool
    {
        $wanted = $condition['value'];
        $empty = $value === null || $value === '';

        if ($column->type === Column::BOOL) {
            return $condition['op'] === 'yes' ? (bool) $value : ! $value;
        }

        if ($condition['op'] === 'empty' || $condition['op'] === 'filled') {
            return ($condition['op'] === 'empty') === $empty;
        }

        if ($condition['op'] === 'ne' && $empty) {
            return true;
        }

        if ($empty) {
            return false;
        }

        if ($column->type === Column::TEXT) {
            $value = mb_strtolower((string) $value);
            $wanted = mb_strtolower((string) $wanted);

            return match ($condition['op']) {
                'contains' => str_contains($value, $wanted),
                'eq' => $value === $wanted,
                'ne' => $value !== $wanted,
                default => false,
            };
        }

        $left = $column->isNumeric() ? (float) $value : (string) $value;
        $right = $column->isNumeric() ? (float) $wanted : (string) $wanted;

        return match ($condition['op']) {
            'eq' => $left == $right,
            'ne' => $left != $right,
            'gt' => $left > $right,
            'gte' => $left >= $right,
            'lt' => $left < $right,
            'lte' => $left <= $right,
            default => false,
        };
    }

    /**
     * Selects the columns read by SQL under safe aliases, with the row's id, person and company.
     *
     * @param  array<string, Column>  $columns
     * @param  list<string>  $keys
     */
    private function select(Builder $query, Dataset $dataset, array $columns, array $keys): void
    {
        $query->selectRaw($dataset->idExpression().' as _id')
            ->selectRaw($dataset->personExpression().' as _uid')
            ->selectRaw($dataset->companyExpression().' as _company');

        foreach ($keys as $key) {
            if (! $columns[$key]->isDerived()) {
                $query->selectRaw('('.$columns[$key]->sql.') as c_'.$key);
            }
        }
    }

    /**
     * The rows, read a chunk at a time, with the columns worked out in PHP filled in and the PHP conditions applied.
     *
     * @param  array<string, Column>  $columns
     * @param  list<string>  $needed
     * @param  list<array{column: string, op: string, value: string|null}>  $inPhp
     * @return Generator<int, array<string, mixed>>
     */
    private function rawRows(ReportDefinition $definition, Audience $audience, array $columns, Builder $query, array $needed, array $inPhp): Generator
    {
        $dataset = $definition->dataset;
        $chunk = $dataset->isGenerated() ? self::PEOPLE_CHUNK : self::CHUNK;
        $derived = array_values(array_filter($needed, fn (string $key): bool => $columns[$key]->isDerived()));
        $offset = 0;

        while (true) {
            $batch = (clone $query)->offset($offset)->limit($chunk)->get();

            if ($batch->isEmpty()) {
                return;
            }

            $rows = $batch->map(function (object $record): array {
                $row = [];

                foreach ((array) $record as $alias => $value) {
                    $row[str_starts_with($alias, 'c_') ? substr($alias, 2) : $alias] = $value;
                }

                return $row;
            })->all();

            if ($derived !== [] || $dataset->isGenerated()) {
                $rows = $dataset->derive($rows, $derived, $audience, $definition);
            }

            foreach ($rows as $row) {
                foreach ($inPhp as $condition) {
                    if (! $this->passes($row[$condition['column']] ?? null, $columns[$condition['column']], $condition)) {
                        continue 2;
                    }
                }

                yield $row;
            }

            if ($batch->count() < $chunk) {
                return;
            }

            $offset += $chunk;
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @return Generator<int, array<string, mixed>>
     */
    private function capped(iterable $rows, ReportResult $result): Generator
    {
        $count = 0;

        foreach ($rows as $row) {
            if ($count >= $this->maxRows) {
                if (! $result->truncated) {
                    $result->truncated = true;
                    $result->notes[] = ReportResult::cappedMessage($this->maxRows);
                }

                return;
            }

            $count++;

            yield $row;
        }
    }

    /**
     * Sorts rows on a column worked out in PHP. At most MAX_ROWS rows are held and sorted.
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return Generator<int, array<string, mixed>>
     */
    private function sortedInPhp(iterable $rows, Column $column, string $direction, ReportResult $result): Generator
    {
        $held = [];

        foreach ($rows as $row) {
            if (count($held) > $this->maxRows) {
                $result->notes[] = 'More than '.number_format($this->maxRows).' rows matched: the first ones found were sorted.';

                break;
            }

            $held[] = $row;
        }

        usort($held, function (array $a, array $b) use ($column, $direction): int {
            $left = $a[$column->key] ?? null;
            $right = $b[$column->key] ?? null;
            $order = $left === null || $right === null
                ? ($left === null) <=> ($right === null)
                : ($column->isNumeric() ? (float) $left <=> (float) $right : strnatcasecmp((string) $left, (string) $right));

            return $direction === 'desc' ? -$order : $order;
        });

        yield from $held;
    }

    /**
     * The rows as people read them, with only the report's columns.
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @param  array<string, Column>  $output
     * @return Generator<int, array<string, mixed>>
     */
    private function displayed(iterable $rows, array $output): Generator
    {
        foreach ($rows as $row) {
            $shown = [];

            foreach ($output as $key => $column) {
                $shown[$key] = $column->display($row[$key] ?? null);
            }

            yield $shown;
        }
    }

    /**
     * A grouped report: one row per value of the group column with the count and the sum or average asked for.
     *
     * @param  array<string, Column>  $columns
     * @param  list<array{column: string, op: string, value: string|null}>  $inPhp
     * @param  list<string>  $notes
     */
    private function grouped(ReportDefinition $definition, Audience $audience, array $columns, Builder $query, array $inPhp, array $notes): ReportResult
    {
        $dataset = $definition->dataset;
        $group = $columns[$definition->groupBy];
        $measure = $definition->aggregateColumn === null ? null : $columns[$definition->aggregateColumn];
        $output = [
            '_group' => new Column('_group', $group->label.($group->type === Column::DATE ? ' (month)' : ''), Column::TEXT, '', width: 28),
            '_count' => new Column('_count', 'Count', Column::NUMBER, '', width: 10),
        ];

        if ($measure !== null) {
            $output['_value'] = new Column('_value', ReportDefinition::AGGREGATES[$definition->aggregate].' of '.lcfirst($measure->label), Column::NUMBER, '', width: 16);
        }

        $inSql = $inPhp === [] && ! $dataset->isGenerated() && ! $group->isDerived() && ($measure === null || ! $measure->isDerived());
        $groups = [];
        $truncated = false;

        if ($inSql) {
            $expression = $group->type === Column::DATE ? 'substr('.$group->sql.', 1, 7)' : '('.$group->sql.')';
            $query->selectRaw($expression.' as g')->selectRaw('count(*) as n')->groupByRaw($expression)->orderByRaw($expression)->limit(self::MAX_GROUPS + 1);

            if ($measure !== null) {
                $query->selectRaw(($definition->aggregate === 'avg' ? 'avg' : 'sum').'(('.$measure->sql.')) as v');
            }

            foreach ($query->get() as $row) {
                $groups[$this->groupKey($group, $row->g)] = ['n' => (int) $row->n, 'v' => $measure === null || $row->v === null ? null : (float) $row->v];
            }

            $truncated = count($groups) > self::MAX_GROUPS;
        } else {
            $needed = array_values(array_unique(array_filter([$group->key, $measure?->key, ...array_column($inPhp, 'column')])));

            foreach ($dataset->stableOrder() as $expression) {
                $query->orderByRaw($expression.' asc');
            }

            $this->select($query, $dataset, $columns, $needed);
            $sums = [];
            $counted = 0;

            foreach ($this->rawRows($definition, $audience, $columns, $query, $needed, $inPhp) as $row) {
                $key = $this->groupKey($group, $row[$group->key] ?? null);
                $groups[$key] ??= ['n' => 0, 'v' => null];
                $groups[$key]['n']++;

                if ($measure !== null && is_numeric($row[$measure->key] ?? null)) {
                    $sums[$key] = ($sums[$key] ?? ['sum' => 0.0, 'n' => 0]);
                    $sums[$key]['sum'] += (float) $row[$measure->key];
                    $sums[$key]['n']++;
                }

                if (++$counted >= $this->maxRows * 4) {
                    $truncated = true;

                    break;
                }
            }

            foreach ($sums as $key => $sum) {
                $groups[$key]['v'] = $definition->aggregate === 'avg' ? $sum['sum'] / max(1, $sum['n']) : $sum['sum'];
            }
        }

        $rows = [];

        foreach (array_slice($groups, 0, self::MAX_GROUPS, true) as $key => $figures) {
            $row = ['_key' => (string) $key, '_group' => $this->groupLabel($group, (string) $key), '_count' => $figures['n']];

            if ($measure !== null) {
                $row['_value'] = $figures['v'] === null ? null : round($figures['v'], 2);
            }

            $rows[] = $row;
        }

        $sort = $definition->sort ?? '_group';
        usort($rows, function (array $a, array $b) use ($sort, $definition, $group): int {
            $order = match (true) {
                $sort !== '_group' => ($a[$sort] ?? 0) <=> ($b[$sort] ?? 0),
                $a['_key'] === '' || $b['_key'] === '' => ($a['_key'] === '') <=> ($b['_key'] === ''),
                $group->type === Column::DATE => strcmp($a['_key'], $b['_key']),
                default => strnatcasecmp((string) $a['_group'], (string) $b['_group']),
            };

            return $definition->direction === 'desc' ? -$order : $order;
        });
        $rows = array_map(function (array $row): array {
            unset($row['_key']);

            return $row;
        }, $rows);

        if ($truncated) {
            $notes[] = 'There are too many rows or groups to count them all here. Narrow the filters.';
        }

        return new ReportResult($output, $rows, count($rows), $truncated, true, $notes);
    }

    /** The value a row is grouped under. */
    private function groupKey(Column $group, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($group->type) {
            Column::DATE => substr((string) $value, 0, 7),
            Column::BOOL => (bool) $value ? '1' : '0',
            default => (string) $value,
        };
    }

    private function groupLabel(Column $group, string $key): string
    {
        if ($key === '') {
            return self::NOT_SET;
        }

        if ($group->type === Column::DATE) {
            $month = \DateTimeImmutable::createFromFormat('!Y-m', $key);

            return $month === false ? $key : $month->format('M Y');
        }

        return (string) $group->display($key);
    }

    /**
     * A company with every branch under it, however deep.
     *
     * @return list<int>
     */
    private function withBranches(int $companyId): array
    {
        $children = HrCompany::query()->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [];
        $queue = [$companyId];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (in_array($id, $ids, true)) {
                continue;
            }

            $ids[] = $id;

            foreach ($children->get($id, collect()) as $child) {
                $queue[] = (int) $child->id;
            }
        }

        return $ids;
    }
}
