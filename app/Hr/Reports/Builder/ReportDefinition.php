<?php

namespace App\Hr\Reports\Builder;

use App\Models\Department;
use App\Models\HrCompany;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * What a report asks for, checked against the catalogue for the person running it: one dataset, its columns, the
 * standard filters (company or branch, country, department, from and to dates, status, year), up to five conditions on
 * catalogue columns, an optional grouping with a count, sum or average, and a sort.
 *
 * Built from a form it is strict: anything not in the catalogue, or a column the person may not see, is refused with a
 * message. Built from a saved report it is lenient: whatever the person running it may not see is left out and listed
 * in $dropped, so a report shared by someone who sees more still runs, with less.
 */
final readonly class ReportDefinition
{
    public const MAX_COLUMNS = 30;

    public const MAX_CONDITIONS = 5;

    public const AGGREGATES = ['count' => 'Count', 'sum' => 'Sum', 'avg' => 'Average'];

    /** The extra sort keys of a grouped report: the group, the count and the sum or average. */
    public const GROUP_SORTS = ['_group', '_count', '_value'];

    /**
     * @param  list<string>  $columns
     * @param  list<array{column: string, op: string, value: string|null}>  $conditions
     * @param  list<string>  $dropped  Labels of what was left out because the person may not see it.
     */
    public function __construct(
        public Dataset $dataset,
        public array $columns,
        public ?int $companyId = null,
        public ?string $country = null,
        public ?int $departmentId = null,
        public ?CarbonImmutable $dateFrom = null,
        public ?CarbonImmutable $dateTo = null,
        public ?string $status = null,
        public ?int $year = null,
        public array $conditions = [],
        public ?string $groupBy = null,
        public string $aggregate = 'count',
        public ?string $aggregateColumn = null,
        public ?string $sort = null,
        public string $direction = 'asc',
        public array $dropped = [],
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException when strict and something is not allowed
     * @throws ReportUnavailable when the dataset is not open to the person
     */
    public static function parse(array $input, Catalogue $catalogue, Audience $audience, bool $strict = true): self
    {
        $errors = [];
        $dropped = [];
        $refuse = function (string $field, string $message, ?string $droppedLabel = null) use ($strict, &$errors, &$dropped): void {
            if ($strict) {
                $errors[$field][] = $message;
            } elseif ($droppedLabel !== null) {
                $dropped[] = $droppedLabel;
            }
        };

        $dataset = is_string($input['dataset'] ?? null) ? $catalogue->find($input['dataset']) : null;

        if ($dataset === null || ! $audience->opens($dataset)) {
            if ($strict) {
                throw ValidationException::withMessages(['dataset' => 'Choose one of the datasets listed.']);
            }

            throw new ReportUnavailable('This report is built on data you cannot use.');
        }

        $all = $dataset->columns($audience);
        $visible = $catalogue->columnsFor($dataset, $audience);
        $usable = function (mixed $key, string $field) use ($all, $visible, $refuse): ?Column {
            if (! is_string($key) || ! isset($all[$key])) {
                $refuse($field, 'Choose a column from the list.');

                return null;
            }

            if (! isset($visible[$key])) {
                $refuse($field, 'You cannot use the column "'.$all[$key]->label.'".', $all[$key]->label);

                return null;
            }

            return $visible[$key];
        };

        $columns = [];

        foreach (array_slice(array_values((array) ($input['columns'] ?? [])), 0, self::MAX_COLUMNS + 1) as $key) {
            if ($usable($key, 'columns') !== null && ! in_array($key, $columns, true)) {
                $columns[] = $key;
            }
        }

        if (count((array) ($input['columns'] ?? [])) > self::MAX_COLUMNS) {
            $refuse('columns', 'Choose at most '.self::MAX_COLUMNS.' columns.');
            $columns = array_slice($columns, 0, self::MAX_COLUMNS);
        }

        $companyId = self::integer($input['company_id'] ?? null);

        if ($companyId !== null && ! HrCompany::query()->whereKey($companyId)->exists()) {
            $refuse('company_id', 'Choose a company from the list.');
            $companyId = null;
        }

        $country = is_string($input['country'] ?? null) && $input['country'] !== '' ? strtoupper($input['country']) : null;

        if ($country !== null && preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            $refuse('country', 'Choose a country from the list.');
            $country = null;
        }

        $departmentId = self::integer($input['department_id'] ?? null);

        if ($departmentId !== null && ! Department::query()->whereKey($departmentId)->exists()) {
            $refuse('department_id', 'Choose a department from the list.');
            $departmentId = null;
        }

        $dateFrom = self::date($input['date_from'] ?? null);
        $dateTo = self::date($input['date_to'] ?? null);

        foreach (['date_from' => $dateFrom, 'date_to' => $dateTo] as $field => $parsed) {
            if ($parsed === false) {
                $refuse($field, 'Enter the date as a day of the calendar.');
            }
        }

        $dateFrom = $dateFrom ?: null;
        $dateTo = $dateTo ?: null;

        if ($dataset->dateColumn() === null) {
            $dateFrom = $dateTo = null;
        }

        if ($dateFrom !== null && $dateTo !== null && $dateFrom->gt($dateTo)) {
            $refuse('date_to', 'The "to" date is before the "from" date.');
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }

        if ($dataset->maxDays() !== null && $dateFrom !== null) {
            $end = $dateTo ?? $audience->today;

            if ($dateFrom->diffInDays($end) + 1 > $dataset->maxDays()) {
                $refuse('date_from', $dataset->label().' covers at most '.$dataset->maxDays().' days at a time.');
                $dateFrom = $end->subDays($dataset->maxDays() - 1);
            }
        }

        $status = is_string($input['status'] ?? null) && $input['status'] !== '' ? $input['status'] : null;
        $statusColumn = $dataset->statusColumn() === null ? null : ($all[$dataset->statusColumn()] ?? null);

        if ($status !== null && ($statusColumn === null || ! isset($statusColumn->options[$status]))) {
            $refuse('status', 'Choose a status from the list.');
            $status = null;
        }

        $year = $dataset->usesYear() ? self::integer($input['year'] ?? null) : null;

        if ($year !== null && ($year < 2000 || $year > $audience->today->year + 1)) {
            $refuse('year', 'Choose a year from the list.');
            $year = null;
        }

        $conditions = [];
        $given = array_values(array_filter((array) ($input['conditions'] ?? []), fn (mixed $condition): bool => is_array($condition) && ($condition['column'] ?? '') !== ''));

        if (count($given) > self::MAX_CONDITIONS) {
            $refuse('conditions', 'Add at most '.self::MAX_CONDITIONS.' conditions.');
            $given = array_slice($given, 0, self::MAX_CONDITIONS);
        }

        foreach ($given as $index => $condition) {
            $field = 'conditions.'.$index;
            $column = $usable($condition['column'] ?? null, $field.'.column');

            if ($column === null) {
                continue;
            }

            $operator = is_string($condition['op'] ?? null) ? $condition['op'] : '';

            if (! isset($column->operators()[$operator])) {
                $refuse($field.'.op', 'Choose how to compare "'.$column->label.'".');

                continue;
            }

            $value = null;

            if (Column::needsValue($operator)) {
                $value = self::conditionValue($column, $condition['value'] ?? null);

                if ($value === null) {
                    $refuse($field.'.value', 'Enter a '.match ($column->type) {
                        Column::NUMBER, Column::MONEY => 'number',
                        Column::DATE => 'date',
                        Column::ENUM => 'value from the list',
                        default => 'text of up to 100 characters',
                    }.' for "'.$column->label.'".');

                    continue;
                }
            }

            $conditions[] = ['column' => $column->key, 'op' => $operator, 'value' => $value];
        }

        $groupBy = null;
        $groupKey = $input['group_by'] ?? null;

        if (is_string($groupKey) && $groupKey !== '') {
            $column = $usable($groupKey, 'group_by');

            if ($column !== null && ! $column->isGroupable()) {
                $refuse('group_by', 'Rows cannot be grouped by "'.$column->label.'".');
            } elseif ($column !== null) {
                $groupBy = $column->key;
            }
        }

        $aggregate = is_string($input['aggregate'] ?? null) && isset(self::AGGREGATES[$input['aggregate']]) ? $input['aggregate'] : 'count';
        $aggregateColumn = null;

        if ($groupBy !== null && $aggregate !== 'count') {
            $column = $usable($input['aggregate_column'] ?? null, 'aggregate_column');

            if ($column !== null && $column->type !== Column::NUMBER) {
                $refuse('aggregate_column', 'Choose a column of numbers (not amounts of money) to add up or average.');
                $column = null;
            }

            if ($column === null) {
                $aggregate = 'count';
            } else {
                $aggregateColumn = $column->key;
            }
        }

        if ($groupBy === null) {
            $aggregate = 'count';
        }

        if ($groupBy === null && $columns === []) {
            $refuse('columns', 'Choose at least one column.');
        }

        $sort = is_string($input['sort'] ?? null) && $input['sort'] !== '' ? $input['sort'] : null;

        if ($sort !== null) {
            $sortable = $groupBy !== null ? self::GROUP_SORTS : array_keys($visible);

            if (! in_array($sort, $sortable, true)) {
                if (! isset($all[$sort]) || $groupBy !== null) {
                    $refuse('sort', 'Choose a column to sort by from the list.');
                }

                $sort = null;
            }
        }

        $direction = ($input['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($groupBy === null && $columns === []) {
            throw new ReportUnavailable('None of the columns of this report are open to you.');
        }

        return new self($dataset, $columns, $companyId, $country, $departmentId, $dateFrom, $dateTo, $status, $year,
            $conditions, $groupBy, $aggregate, $aggregateColumn, $sort, $direction, array_values(array_unique($dropped)));
    }

    /**
     * The definition as it is saved: catalogue keys and plain values only.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dataset' => $this->dataset->key(),
            'columns' => $this->columns,
            'company_id' => $this->companyId,
            'country' => $this->country,
            'department_id' => $this->departmentId,
            'date_from' => $this->dateFrom?->toDateString(),
            'date_to' => $this->dateTo?->toDateString(),
            'status' => $this->status,
            'year' => $this->year,
            'conditions' => $this->conditions,
            'group_by' => $this->groupBy,
            'aggregate' => $this->aggregate,
            'aggregate_column' => $this->aggregateColumn,
            'sort' => $this->sort,
            'direction' => $this->direction,
        ];
    }

    /** The same report without its grouping: the rows behind the figures. */
    public function ungrouped(): self
    {
        return new self($this->dataset, $this->columns, $this->companyId, $this->country, $this->departmentId, $this->dateFrom,
            $this->dateTo, $this->status, $this->year, $this->conditions, null, 'count', null,
            in_array($this->sort, self::GROUP_SORTS, true) ? null : $this->sort, $this->direction, $this->dropped);
    }

    /**
     * The run of days a day-by-day dataset covers: as asked, else from the first of the month to today, never longer
     * than the dataset allows.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function days(CarbonImmutable $today, ?int $maxDays): array
    {
        $to = $this->dateTo ?? $today;
        $from = $this->dateFrom ?? $to->startOfMonth();

        if ($maxDays !== null && $from->diffInDays($to) + 1 > $maxDays) {
            $from = $to->subDays($maxDays - 1);
        }

        return [$from, $to];
    }

    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @return CarbonImmutable|false|null False when something was given that is not a date. */
    private static function date(mixed $value): CarbonImmutable|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');

        return $date === false || $date->format('Y-m-d') !== $value ? false : $date;
    }

    /** A condition's value as the column's type wants it, or null when it does not fit. */
    private static function conditionValue(Column $column, mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return match ($column->type) {
            Column::NUMBER, Column::MONEY => is_numeric($value) && strlen($value) <= 20 ? $value : null,
            Column::DATE => self::date($value) ? $value : null,
            Column::ENUM => isset($column->options[$value]) ? $value : null,
            default => $value !== '' && mb_strlen($value) <= 100 ? $value : null,
        };
    }
}
