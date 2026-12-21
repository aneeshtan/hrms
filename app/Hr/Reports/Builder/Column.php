<?php

namespace App\Hr\Reports\Builder;

/**
 * One column a report may show, as the catalogue defines it: its heading, what kind of value it holds, the SQL that
 * reads it (written here in code, never taken from a request) or nothing when the dataset works it out in PHP (pay,
 * attendance status, amounts held encrypted), and who may see it.
 *
 * Who may see it: TEAM columns are open to everyone who may run reports (a manager about their own team), HR columns
 * only to people who read HR records (HR and viewers), PAY columns only to people who see someone's pay, and then
 * filled only for the people whose pay they may read.
 */
final readonly class Column
{
    public const TEAM = 'team';

    public const HR = 'hr';

    public const PAY = 'pay';

    public const TEXT = 'text';

    public const NUMBER = 'number';

    public const MONEY = 'money';

    public const DATE = 'date';

    public const ENUM = 'enum';

    public const BOOL = 'bool';

    /**
     * @param  string|null  $sql  The SQL expression over the dataset's tables; null when worked out in PHP.
     * @param  array<string, string>  $options  For ENUM columns: stored value to label.
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type = self::TEXT,
        public ?string $sql = null,
        public string $audience = self::TEAM,
        public array $options = [],
        public int $width = 18,
    ) {}

    public function isDerived(): bool
    {
        return $this->sql === null;
    }

    public function isNumeric(): bool
    {
        return $this->type === self::NUMBER || $this->type === self::MONEY;
    }

    /** Whether rows may be grouped by it: a list of values, yes or no, a short text, or a date by month. */
    public function isGroupable(): bool
    {
        return in_array($this->type, [self::ENUM, self::BOOL, self::TEXT, self::DATE], true);
    }

    /** The comparisons a condition on this column may use, by key and label. @return array<string, string> */
    public function operators(): array
    {
        return match ($this->type) {
            self::NUMBER, self::MONEY => ['eq' => 'is', 'ne' => 'is not', 'gt' => 'more than', 'gte' => 'at least', 'lt' => 'less than', 'lte' => 'at most', 'empty' => 'is empty', 'filled' => 'is filled in'],
            self::DATE => ['eq' => 'on', 'lt' => 'before', 'gt' => 'after', 'lte' => 'on or before', 'gte' => 'on or after', 'empty' => 'is empty', 'filled' => 'is filled in'],
            self::ENUM => ['eq' => 'is', 'ne' => 'is not', 'empty' => 'is empty', 'filled' => 'is filled in'],
            self::BOOL => ['yes' => 'is yes', 'no' => 'is no'],
            default => ['contains' => 'contains', 'eq' => 'is', 'ne' => 'is not', 'empty' => 'is empty', 'filled' => 'is filled in'],
        };
    }

    /** Whether the comparison needs a value typed in. */
    public static function needsValue(string $operator): bool
    {
        return ! in_array($operator, ['empty', 'filled', 'yes', 'no'], true);
    }

    /** A stored value as people read it: the label of a listed value, yes or no. */
    public function display(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($this->type) {
            self::ENUM => $this->options[(string) $value] ?? (string) $value,
            self::BOOL => (bool) $value ? 'Yes' : 'No',
            self::NUMBER => is_numeric($value) ? $value + 0 : $value,
            self::MONEY => is_numeric($value) ? round((float) $value, 2) : $value,
            self::DATE => substr((string) $value, 0, 10),
            default => (string) $value,
        };
    }
}
