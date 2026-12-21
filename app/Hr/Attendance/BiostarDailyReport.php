<?php

namespace App\Hr\Attendance;

/**
 * Reads the "Daily" report of the Suprema BioStar 2 Time & Attendance module, as exported from its web console:
 * `Date,Name,User ID,Department,Shift,Leave,In,Out,Exception,Regular hours,Overtime hours,Total Work Hours`.
 *
 * Dates are YYYY/MM/DD (also accepted: YYYY-MM-DD, DD/MM/YYYY and MM/DD/YYYY), times HH:MM:SS or "-", hours H:MM:SS
 * and the exceptions a comma-separated list. A UTF-8 byte order mark, Windows line ends and ";" between columns are
 * accepted. A person is known only by the scanner's User ID, kept trimmed and in lower case so "A1" and "a1" are one
 * person; the Name column is read for the error report and never used to match anyone. When a file holds the same
 * User ID and day twice, the later line wins.
 *
 * Year-last dates are read in one order for the whole file: day-first when some date's first part is over 12,
 * month-first when some date's second part is, and the "scanner date order" setting when no date decides it. A file
 * where both happen is refused.
 */
final class BiostarDailyReport
{
    /** Columns the file must have, by their header in lower case. */
    private const REQUIRED = ['date', 'user id', 'in', 'out'];

    public const DAY_FIRST = 'dmy';

    public const MONTH_FIRST = 'mdy';

    /** @var array<string, string> */
    public const DATE_ORDERS = [self::DAY_FIRST => 'Day first (DD/MM/YYYY)', self::MONTH_FIRST => 'Month first (MM/DD/YYYY)'];

    /** A year-last date: two parts of one or two digits, then the year. */
    private const YEAR_LAST = '#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{4})$#';

    /**
     * @param  string  $fallbackOrder  self::DAY_FIRST or self::MONTH_FIRST, used when no date in the file decides it.
     * @return array{rows: array<string, array{line: int, scanner_user_id: string, name: string, department: string, work_date: string, first_in: string|null, last_out: string|null, regular_minutes: int, overtime_minutes: int, total_minutes: int, scanner_exceptions: string|null, scanner_leave: string|null}>, read: int, errors: list<array{line: int, message: string}>, date_order: string|null, date_order_from: 'file'|'setting'|null}
     */
    public function parse(string $contents, string $fallbackOrder = self::DAY_FIRST): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);

        if (str_contains($contents, "\0") || ! mb_check_encoding($contents, 'UTF-8')) {
            return self::refused('This is not a text CSV file. Export the Daily report from BioStar as CSV.');
        }

        $lines = explode("\n", $contents);
        $headerLine = (string) array_shift($lines);
        $delimiter = substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';
        $header = array_map(fn (string $cell): string => mb_strtolower(trim($cell)), str_getcsv($headerLine, $delimiter, '"', ''));
        $columns = array_flip($header);
        $missing = array_diff(self::REQUIRED, $header);

        if ($missing !== []) {
            return self::refused('The first line must be the column headings of the BioStar Daily report. Missing: '.implode(', ', array_map('ucfirst', $missing)).'.');
        }

        $dateColumn = $columns['date'];
        $lines = array_filter($lines, fn (string $line): bool => trim($line) !== '');
        [$order, $orderFrom] = self::dateOrder(array_map(
            fn (string $line): string => trim((string) (str_getcsv($line, $delimiter, '"', '')[$dateColumn] ?? '')),
            $lines,
        ), $fallbackOrder);

        if ($order === false) {
            return self::refused('Some dates in this file are day first and others month first, so none of them can be trusted. Export the file again with one date format, ideally YYYY/MM/DD.');
        }

        $rows = [];
        $errors = [];
        $read = 0;

        foreach ($lines as $index => $line) {
            $read++;
            $number = $index + 2;
            $cells = str_getcsv($line, $delimiter, '"', '');
            $cell = fn (string $name): string => isset($columns[$name]) ? trim((string) ($cells[$columns[$name]] ?? '')) : '';
            $scannerId = self::scannerId($cell('user id'));
            $label = 'User ID '.($scannerId === '' ? '(blank)' : $scannerId).($cell('name') === '' ? '' : ' ('.mb_substr($cell('name'), 0, 60).')');

            if ($scannerId === '' || preg_match('/^[A-Za-z0-9._-]{1,40}$/', $scannerId) !== 1) {
                $errors[] = ['line' => $number, 'message' => $label.': the User ID is blank or not a scanner ID.'];

                continue;
            }

            $date = self::date($cell('date'), $order ?? $fallbackOrder);

            if ($date === null) {
                $errors[] = ['line' => $number, 'message' => $label.': "'.mb_substr($cell('date'), 0, 20).'" is not a date. Use YYYY/MM/DD.'];

                continue;
            }

            $in = self::time($cell('in'));
            $out = self::time($cell('out'));

            if ($in === false || $out === false) {
                $errors[] = ['line' => $number, 'message' => $label.' on '.$date.': the In or Out time is not a time like 08:30:00.'];

                continue;
            }

            $rows[$scannerId.'|'.$date] = [
                'line' => $number,
                'scanner_user_id' => $scannerId,
                'name' => mb_substr($cell('name'), 0, 120),
                'department' => mb_substr($cell('department'), 0, 120),
                'work_date' => $date,
                'first_in' => $in,
                'last_out' => $out,
                'regular_minutes' => self::minutes($cell('regular hours')),
                'overtime_minutes' => self::minutes($cell('overtime hours')),
                'total_minutes' => self::minutes($cell('total work hours')),
                'scanner_exceptions' => self::listOrNull($cell('exception')),
                'scanner_leave' => self::listOrNull($cell('leave')),
            ];
        }

        return ['rows' => $rows, 'read' => $read, 'errors' => $errors, 'date_order' => $order, 'date_order_from' => $orderFrom];
    }

    /** A scanner User ID as it is kept and compared: trimmed and in lower case. */
    public static function scannerId(string $value): string
    {
        return strtolower(trim($value));
    }

    /**
     * The order of the year-last dates in a file: what the dates themselves show, else the fallback. False when some
     * dates can only be day first and others only month first. Null when the file has no year-last dates.
     *
     * @param  array<int, string>  $values
     * @return array{0: string|false|null, 1: 'file'|'setting'|null}
     */
    private static function dateOrder(array $values, string $fallbackOrder): array
    {
        $yearLast = false;
        $dayFirst = false;
        $monthFirst = false;

        foreach ($values as $value) {
            if (preg_match(self::YEAR_LAST, $value, $m) !== 1) {
                continue;
            }

            $yearLast = true;
            $dayFirst = $dayFirst || (int) $m[1] > 12;
            $monthFirst = $monthFirst || (int) $m[2] > 12;
        }

        return match (true) {
            ! $yearLast => [null, null],
            $dayFirst && $monthFirst => [false, null],
            $dayFirst => [self::DAY_FIRST, 'file'],
            $monthFirst => [self::MONTH_FIRST, 'file'],
            default => [$fallbackOrder === self::MONTH_FIRST ? self::MONTH_FIRST : self::DAY_FIRST, 'setting'],
        };
    }

    /**
     * @return array{rows: array{}, read: int, errors: list<array{line: int, message: string}>, date_order: null, date_order_from: null}
     */
    private static function refused(string $message): array
    {
        return ['rows' => [], 'read' => 0, 'errors' => [['line' => 1, 'message' => $message]], 'date_order' => null, 'date_order_from' => null];
    }

    /**
     * "2026/12/15", "2026-12-15", or a year-last date in the given order, as Y-m-d; null when it is not a real date.
     *
     * @param  string  $order  self::DAY_FIRST or self::MONTH_FIRST.
     */
    private static function date(string $value, string $order): ?string
    {
        if (preg_match('#^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$#', $value, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match(self::YEAR_LAST, $value, $m) === 1) {
            [$day, $month, $year] = $order === self::MONTH_FIRST ? [(int) $m[2], (int) $m[1], (int) $m[3]] : [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** "08:03:48" or "8:03" as H:i:s; null for "-" or blank; false when it is not a time. */
    private static function time(string $value): string|false|null
    {
        if ($value === '' || $value === '-') {
            return null;
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 59 || (int) ($m[3] ?? 0) > 59) {
            return false;
        }

        return sprintf('%02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) ($m[3] ?? 0));
    }

    /** "2:27:31" as 147 whole minutes; anything unreadable as 0. */
    private static function minutes(string $value): int
    {
        if (preg_match('/^(\d{1,3}):(\d{2})(?::(\d{2}))?$/', $value, $m) !== 1) {
            return 0;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /** A comma-separated list tidied to "A, B"; null for "-" or blank. Unknown values are kept as written. */
    private static function listOrNull(string $value): ?string
    {
        $items = array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $item): bool => $item !== '' && $item !== '-'));

        return $items === [] ? null : mb_substr(implode(', ', $items), 0, 1000);
    }
}
