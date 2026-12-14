<?php

namespace App\Reports\Export;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One worksheet: a header row, then one row per report row. Quantities are
 * numbers (the cell's `value`), everything else the text shown on screen.
 * Arabic exports are right-to-left. A grouped sheet (GroupedRows) gets
 * collapsible groups, bold totals and filter buttons on its header. A list
 * of blocks (rows sharing cells, e.g. a trip and its Delivery notes; see
 * ExportTable) gets those cells merged and centred, every cell bordered, each
 * block boxed with a strong line and every other block shaded, so a reader
 * sees at once which rows go together.
 */
final class ReportSheet implements FromArray, ShouldAutoSize, WithEvents, WithHeadings, WithTitle
{
    /**
     * @param  list<string>  $headings
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<array{int, int}>  $blocks  sheet rows (1 = header) of each block: [first, last]
     * @param  list<array{int, int, int}>  $merges  cells to merge down: [column (1 = A), sheet row, rows]
     */
    public function __construct(
        private readonly string $title,
        private readonly array $headings,
        private readonly array $rows,
        private readonly bool $rtl,
        // Grouped like a pivot table (Report::excelGrouping()): $rows are its rows.
        private readonly ?GroupedRows $grouped = null,
        private readonly array $blocks = [],
        private readonly array $merges = [],
    ) {}

    /**
     * @return list<list<string|int|float|null>>
     */
    public function array(): array
    {
        return $this->rows;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        // Excel sheet names: at most 31 characters, none of []:*?/\
        return mb_substr(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $this->title), 0, 31);
    }

    /**
     * @return array<class-string, callable>
     */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->setRightToLeft($this->rtl);
                $sheet->getStyle('1:1')->getFont()->setBold(true);
                $sheet->freezePane('A2');

                if ($this->grouped !== null) {
                    $this->applyGroups($sheet);
                }

                if ($this->blocks !== []) {
                    $this->applyBlocks($sheet);
                }
            },
        ];
    }

    /** Light grey of the shaded blocks and the header; borders: thin grey, strong near-black. */
    private const SHADE = 'F1F3F5';

    private const LINE = 'C9CDD2';

    private const STRONG = '374151';

    private function applyBlocks(Worksheet $sheet): void
    {
        $lastRow = count($this->rows) + 1;
        $lastColumn = Coordinate::stringFromColumnIndex(max(1, count($this->headings)));
        $all = 'A1:'.$lastColumn.$lastRow;

        $sheet->getStyle($all)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle($all)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB(self::LINE);

        $header = $sheet->getStyle('A1:'.$lastColumn.'1');
        $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SHADE);
        $header->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::STRONG);
        $sheet->getRowDimension(1)->setRowHeight(22);

        foreach ($this->blocks as $i => [$first, $last]) {
            $range = 'A'.$first.':'.$lastColumn.$last;

            if ($i % 2 === 1) {
                $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SHADE);
            }

            $sheet->getStyle($range)->getBorders()->getOutline()
                ->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::STRONG);
        }

        foreach ($this->merges as [$column, $row, $span]) {
            $letter = Coordinate::stringFromColumnIndex($column);
            $sheet->mergeCells($letter.$row.':'.$letter.($row + $span - 1));
            $sheet->getStyle($letter.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
    }

    private function applyGroups(Worksheet $sheet): void
    {
        $grouped = $this->grouped;
        $lastRow = count($this->rows) + 1;
        $lastColumn = Coordinate::stringFromColumnIndex(max(1, count($this->headings)));

        $sheet->setAutoFilter('A1:'.$lastColumn.$lastRow);
        // The 'Total' row under each group carries its collapse button.
        $sheet->setShowSummaryBelow(true);

        foreach ($grouped->details as $row) {
            $sheet->getRowDimension($row)->setOutlineLevel(1);
        }

        foreach ($grouped->totals as $row) {
            $sheet->getStyle('A'.$row.':'.$lastColumn.$row)->getFont()->setBold(true);
        }

        foreach ($grouped->firsts as $row) {
            foreach ($grouped->groupColumns as $column) {
                $sheet->getStyle(Coordinate::stringFromColumnIndex($column + 1).$row)->getFont()->setBold(true);
            }
        }
    }
}
