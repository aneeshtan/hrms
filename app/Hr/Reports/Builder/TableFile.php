<?php

namespace App\Hr\Reports\Builder;

use App\Support\SpreadsheetCells;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Writes report tables as an Excel workbook (one sheet per table, OpenSpout, already a dependency) or a CSV file. In
 * Excel the heading row is bold, dates are real dates, numbers are numbers and each column has a width; every text
 * cell is stored as text, so a value that starts with = + - or @ is never run as a formula. In CSV such a value is
 * written with a leading apostrophe for the same reason, and the file starts with the mark that tells Excel it is
 * UTF-8. Rows are written as they are read, so a large report is never held whole.
 */
final class TableFile
{
    public const FORMATS = ['xlsx' => 'Excel', 'csv' => 'CSV'];

    public const MIME = [
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv; charset=UTF-8',
    ];

    /**
     * A download of the tables, with the file name given and no file extension in the address.
     *
     * @param  list<array{title: string, columns: array<string, Column>, rows: iterable<array<string, mixed>>}>  $sheets
     * @param  (callable(int): void)|null  $written  Told how many rows were written, once they have been.
     */
    public function download(string $format, string $fileName, array $sheets, ?callable $written = null): StreamedResponse
    {
        return response()->streamDownload(function () use ($format, $sheets, $written): void {
            $count = $this->write($format, 'php://output', $sheets);

            if ($written !== null) {
                $written($count);
            }
        }, $fileName.'.'.$format, ['Content-Type' => self::MIME[$format], 'Cache-Control' => 'no-store, private']);
    }

    /**
     * Writes the tables to a path (or php://output).
     *
     * @param  list<array{title: string, columns: array<string, Column>, rows: iterable<array<string, mixed>>}>  $sheets
     * @return int How many data rows were written.
     */
    public function write(string $format, string $path, array $sheets): int
    {
        return $format === 'csv' ? $this->csv($path, $sheets) : $this->xlsx($path, $sheets);
    }

    /** @param  list<array{title: string, columns: array<string, Column>, rows: iterable<array<string, mixed>>}>  $sheets */
    private function xlsx(string $path, array $sheets): int
    {
        $writer = new Writer;
        $writer->openToFile($path);
        $bold = (new Style)->withFontBold(true);
        $date = (new Style)->withFormat('yyyy-mm-dd');
        $money = (new Style)->withFormat('#,##0.00');
        $count = 0;
        $used = [];

        foreach (array_values($sheets) as $index => $sheet) {
            $current = $index === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $current->setName($this->sheetName($sheet['title'], $used));
            $columns = array_values($sheet['columns']);

            foreach ($columns as $position => $column) {
                $current->setColumnWidth((float) max(8, min(60, $column->width)), $position + 1);
            }

            $writer->addRow(SpreadsheetCells::row(array_map(fn (Column $column): string => $column->label, $columns), $bold));

            foreach ($sheet['rows'] as $row) {
                $writer->addRow(new Row(array_map(fn (Column $column): Cell => $this->cell($column, $row[$column->key] ?? null, $date, $money), $columns)));
                $count++;
            }
        }

        $writer->close();

        return $count;
    }

    private function cell(Column $column, mixed $value, Style $date, Style $money): Cell
    {
        if ($value === null || $value === '') {
            return new EmptyCell(null);
        }

        if ($column->type === Column::DATE && is_string($value)) {
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

            if ($day !== false) {
                return new DateTimeCell($day, $date);
            }
        }

        if (($column->type === Column::NUMBER || $column->type === Column::MONEY) && (is_int($value) || is_float($value))) {
            return new NumericCell($value, $column->type === Column::MONEY ? $money : null);
        }

        return SpreadsheetCells::cell(is_bool($value) ? ($value ? 'Yes' : 'No') : (is_scalar($value) ? (string) $value : ''));
    }

    /** @param  list<array{title: string, columns: array<string, Column>, rows: iterable<array<string, mixed>>}>  $sheets */
    private function csv(string $path, array $sheets): int
    {
        $out = fopen($path, 'w');
        fwrite($out, "\u{FEFF}");
        $count = 0;

        foreach (array_values($sheets) as $index => $sheet) {
            if (count($sheets) > 1) {
                if ($index > 0) {
                    fputcsv($out, [], ',', '"', '');
                }

                fputcsv($out, [self::safe($sheet['title'])], ',', '"', '');
            }

            fputcsv($out, array_map(fn (Column $column): string => self::safe($column->label), array_values($sheet['columns'])), ',', '"', '');

            foreach ($sheet['rows'] as $row) {
                fputcsv($out, array_map(fn (Column $column): string => self::safe($row[$column->key] ?? null), array_values($sheet['columns'])), ',', '"', '');
                $count++;
            }
        }

        fclose($out);

        return $count;
    }

    /** A CSV cell: text a spreadsheet would run as a formula gets a leading apostrophe; numbers are written as they are. */
    public static function safe(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $text = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }

    /**
     * A sheet name Excel accepts: at most 31 characters, none of \ / ? * [ ] :, and not used twice.
     *
     * @param  array<string, true>  $used
     */
    private function sheetName(string $title, array &$used): string
    {
        $base = trim(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title), 0, 28)) ?: 'Report';
        $name = $base;
        $suffix = 2;

        while (isset($used[mb_strtolower($name)])) {
            $name = $base.' '.$suffix++;
        }

        $used[mb_strtolower($name)] = true;

        return $name;
    }
}
