<?php

namespace App\Support;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;

/**
 * Rows for the Excel downloads, with every text cell written as text. OpenSpout's Row::fromValues() turns a string
 * that starts with "=" into a live formula, and contact names, company names and remarks arrive from inbound email,
 * so a sender could plant =HYPERLINK(...) or a DDE call that runs when a colleague opens the download. A StringCell
 * is stored as a string whatever it begins with, and the visible value is unchanged.
 */
final class SpreadsheetCells
{
    /**
     * @param  array<array-key, mixed>  $values
     */
    public static function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_values(array_map(fn (mixed $value): Cell => self::cell($value, $style), $values)));
    }

    /**
     * Text becomes a StringCell; numbers, booleans, dates and empty values keep their native cell type.
     */
    public static function cell(mixed $value, ?Style $style = null): Cell
    {
        if (is_string($value) && $value !== '') {
            return new StringCell($value, $style);
        }

        return Cell::fromValue($value, $style);
    }
}
