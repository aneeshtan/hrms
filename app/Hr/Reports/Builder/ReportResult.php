<?php

namespace App\Hr\Reports\Builder;

/**
 * What a report run gives back: its columns in order, its rows as people read them (labels, not stored codes), how many
 * rows matched when that is known, and whether the rows stopped at the cap. For a download the rows are read as they
 * are written, so $truncated is known only once they have all been read.
 */
final class ReportResult
{
    /**
     * @param  array<string, Column>  $columns
     * @param  iterable<array<string, mixed>>  $rows
     * @param  list<string>  $notes  Things the reader should know: columns left out, rows capped.
     */
    public function __construct(
        public readonly array $columns,
        public iterable $rows,
        public ?int $total,
        public bool $truncated,
        public readonly bool $grouped,
        public array $notes = [],
    ) {}

    /** The message shown when the rows stopped at the cap. */
    public static function cappedMessage(int $cap = ReportRunner::MAX_ROWS): string
    {
        return 'Only the first '.number_format($cap).' rows are included. Narrow the filters to get the rest.';
    }
}
