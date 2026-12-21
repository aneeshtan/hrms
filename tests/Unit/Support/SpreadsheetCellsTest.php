<?php

namespace Tests\Unit\Support;

use App\Support\SpreadsheetCells;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell\BooleanCell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SpreadsheetCellsTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function formulaLookingText(): array
    {
        return [
            'formula' => ['=HYPERLINK("https://evil.example","Open")'],
            'dde' => ['=cmd|\' /C calc\'!A0'],
            'plus' => ['+1+1'],
            'minus' => ['-2+3'],
            'at' => ['@SUM(A1)'],
            'tab' => ["\t=1+1"],
            'carriage return' => ["\r=1+1"],
        ];
    }

    #[DataProvider('formulaLookingText')]
    public function test_text_that_excel_would_run_as_a_formula_is_written_as_text(string $text): void
    {
        $cell = SpreadsheetCells::cell($text);

        $this->assertInstanceOf(StringCell::class, $cell);
        $this->assertNotInstanceOf(FormulaCell::class, $cell);
        $this->assertSame($text, $cell->getValue(), 'The visible value is left as it was.');
    }

    public function test_openspout_on_its_own_would_have_written_the_formula(): void
    {
        $this->assertInstanceOf(FormulaCell::class, Row::fromValues(['=HYPERLINK("https://evil.example","Open")'])->cells[0]);
    }

    public function test_other_values_keep_their_native_cell_types(): void
    {
        $date = new DateTimeImmutable('2026-09-29');
        $row = SpreadsheetCells::row(['Acme', 12, 4.5, true, null, '', $date]);

        $this->assertInstanceOf(StringCell::class, $row->cells[0]);
        $this->assertInstanceOf(NumericCell::class, $row->cells[1]);
        $this->assertInstanceOf(NumericCell::class, $row->cells[2]);
        $this->assertInstanceOf(BooleanCell::class, $row->cells[3]);
        $this->assertInstanceOf(EmptyCell::class, $row->cells[4]);
        $this->assertInstanceOf(EmptyCell::class, $row->cells[5]);
        $this->assertInstanceOf(DateTimeCell::class, $row->cells[6]);
        $this->assertSame(['Acme', 12, 4.5, true, null, '', $date], array_map(fn ($cell) => $cell->getValue(), $row->cells));
    }

    public function test_a_row_reindexes_its_cells_and_applies_one_style_to_all_of_them(): void
    {
        $style = (new Style)->withFontBold(true);
        $row = SpreadsheetCells::row(['name' => 'Acme', 'count' => 3], $style);

        $this->assertSame([0, 1], array_keys($row->cells));
        $this->assertSame($style, $row->cells[0]->style);
        $this->assertSame($style, $row->cells[1]->style);
    }
}
