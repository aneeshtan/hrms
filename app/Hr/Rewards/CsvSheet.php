<?php

namespace App\Hr\Rewards;

use App\Hr\LeaveDenied;

/**
 * Reading and writing the CSV files of the rewards pages, the way the employee upload does: commas or semicolons,
 * column names in any case or with spaces, Excel's byte-order mark, and a check that the columns are the expected ones.
 */
final class CsvSheet
{
    public const MAX_ROWS = 2000;

    /**
     * @param  list<string>  $allowed  The columns the file may have.
     * @param  list<string>  $required  The columns it must have.
     * @return list<array{row: int, cells: array<string, string>}>
     *
     * @throws LeaveDenied when the file cannot be used at all
     */
    public static function read(string $contents, array $allowed, array $required): array
    {
        $contents = preg_replace('/^\x{FEFF}/u', '', mb_check_encoding($contents, 'UTF-8') ? $contents : mb_convert_encoding($contents, 'UTF-8', 'Windows-1252')) ?? '';
        $firstLine = (string) strtok($contents, "\r\n");
        $separator = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $contents);
        rewind($stream);
        $heading = fgetcsv($stream, null, $separator, '"', '');

        if ($heading === false || $heading === [null]) {
            fclose($stream);

            throw new LeaveDenied('The file is empty. Download the file, fill it in and upload it again.');
        }

        $columns = array_map(fn (?string $name): string => str_replace([' ', '-'], '_', strtolower(trim((string) $name))), $heading);
        $unknown = array_values(array_diff(array_filter($columns, fn (string $name): bool => $name !== ''), $allowed));
        $missing = array_values(array_diff($required, $columns));

        if ($unknown !== [] || $missing !== []) {
            fclose($stream);

            throw new LeaveDenied(($missing !== [] ? 'The file has no column called '.implode(' or ', $missing).'. ' : 'The file has a column this upload does not use: '.implode(', ', $unknown).'. ')
                .'Keep the columns of the downloaded file without renaming them.');
        }

        $rows = [];
        $line = 1;

        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $line++;
            $named = [];

            foreach ($columns as $index => $column) {
                if ($column !== '') {
                    $named[$column] = trim((string) ($cells[$index] ?? ''));
                }
            }

            if (implode('', $named) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);

                throw new LeaveDenied('The file has more than '.number_format(self::MAX_ROWS).' rows. Split it into smaller files.');
            }

            $rows[] = ['row' => $line, 'cells' => $named];
        }

        fclose($stream);

        if ($rows === []) {
            throw new LeaveDenied('The file has column names but no rows under them.');
        }

        return $rows;
    }

    /**
     * A CSV file Excel opens as UTF-8.
     *
     * @param  list<string>  $columns
     * @param  iterable<array<int|string, mixed>>  $rows
     */
    public static function write(array $columns, iterable $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\u{FEFF}");
        fputcsv($stream, $columns, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn (mixed $cell): string => self::safe((string) $cell), array_values($row)), ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** A number from a cell: "1,234.50" or "1234.5". Null when the cell is empty or not a number. */
    public static function number(string $cell): ?float
    {
        $cell = str_replace([',', ' '], '', $cell);

        return is_numeric($cell) ? (float) $cell : null;
    }

    /** A cell a spreadsheet would run as a formula gets a leading quote; numbers and a lone dash (an empty mark) stay as they are. */
    private static function safe(string $cell): string
    {
        if ($cell === '-' || is_numeric($cell)) {
            return $cell;
        }

        return $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell;
    }
}
