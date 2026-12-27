<?php

namespace App\Services\Printing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Chart\Axis;
use PhpOffice\PhpSpreadsheet\Chart\Chart;
use PhpOffice\PhpSpreadsheet\Chart\DataSeries;
use PhpOffice\PhpSpreadsheet\Chart\DataSeriesValues;
use PhpOffice\PhpSpreadsheet\Chart\Legend;
use PhpOffice\PhpSpreadsheet\Chart\PlotArea;
use PhpOffice\PhpSpreadsheet\Chart\Title;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Table;
use PhpOffice\PhpSpreadsheet\Worksheet\Table\TableStyle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Printing performance workbook: a dynamic dashboard, then the Printing Operator, Machine and Printing Manager
 * sheets, built from PrintingReportService::performanceRecords().
 *
 * The dashboard's filter cells (dropdowns) drive an "included" flag on every record of the hidden Data
 * sheet; its KPI cards, summary tables and charts are formulas over the included records, so Excel
 * updates them whenever a filter changes. Distinct counts use first-occurrence flag columns.
 */
class PerformanceWorkbook
{
    public const DASHBOARD = 'Printing Performance Dashboard';

    public const PRINTER = 'Printing Operator Performance';

    public const MACHINE = 'Machine Performance';

    public const MANAGER = 'Printing Manager Performance';

    private const RED = 'E53935';

    private const INK = '171717';

    private const GREEN = '2E7D32';

    private const AMBER = 'F59E0B';

    private const GREY = 'F5F5F5';

    private const BORDER = 'E5E5E5';

    private const DATE_TIME = 'dd-mmm-yyyy hh:mm AM/PM';

    private const DATE = 'dd-mmm-yyyy';

    private const SQ_FT = '#,##0.00';

    private const HOURS = '[h]:mm';

    /** Dashboard filter cells (column C) and the record field each one filters. */
    private const FILTERS = [
        5 => ['Date From', null], 6 => ['Date To', null], 7 => ['Task ID', 'task_id'], 8 => ['Task Name', 'task_name'],
        9 => ['Material Name', 'material'], 10 => ['Machine Name', 'machine'], 11 => ['Printing Manager', 'manager'], 12 => ['Printing Operator', 'operator'],
    ];

    /**
     * Columns of the hidden Data sheet. Keys of "pair" columns join two fields, for distinct counts
     * within a group (tasks per operator, materials per machine...).
     */
    private const DATA = [
        'A' => 'Completed', 'B' => 'Task ID', 'C' => 'Task Name', 'D' => 'Client', 'E' => 'Material', 'F' => 'Machine', 'G' => 'Operator',
        'H' => 'Manager', 'I' => 'Sq.Ft', 'J' => 'Run', 'K' => 'Pause', 'L' => 'Pauses',
        'M' => 'Task|Material', 'N' => 'Task|Machine', 'O' => 'Operator|Task', 'P' => 'Operator|Material', 'Q' => 'Manager|Task',
        'R' => 'Manager|Material', 'S' => 'Machine|Task', 'T' => 'Machine|Material', 'U' => 'Included',
        // First included record of each (filtered by the dashboard)
        'V' => 'F Task', 'W' => 'F Material', 'X' => 'F Machine', 'Y' => 'F Operator', 'Z' => 'F Operator|Task', 'AA' => 'F Operator|Material',
        'AB' => 'F Manager|Task', 'AC' => 'F Manager|Material', 'AD' => 'F Task|Material', 'AE' => 'F Task|Machine',
        // First record of each (whole export, for the detail sheets' summaries)
        'AF' => 'S Task', 'AG' => 'S Material', 'AH' => 'S Machine', 'AI' => 'S Machine|Task', 'AJ' => 'S Machine|Material',
        'AK' => 'S Operator|Task', 'AL' => 'S Operator|Material', 'AM' => 'S Manager|Task', 'AN' => 'S Manager|Material',
    ];

    /** Flag column => [key column, filtered?] */
    private const FLAGS = [
        'V' => ['B', true], 'W' => ['E', true], 'X' => ['F', true], 'Y' => ['G', true], 'Z' => ['O', true], 'AA' => ['P', true],
        'AB' => ['Q', true], 'AC' => ['R', true], 'AD' => ['M', true], 'AE' => ['N', true],
        'AF' => ['B', false], 'AG' => ['E', false], 'AH' => ['F', false], 'AI' => ['S', false], 'AJ' => ['T', false],
        'AK' => ['O', false], 'AL' => ['P', false], 'AM' => ['Q', false], 'AN' => ['R', false],
    ];

    private Spreadsheet $book;

    /** @var array<int, array<string, mixed>> */
    private array $records;

    private int $last; // last record row of the Data sheet (2 when there are none)

    /**
     * @param  array{records: array<int, array<string, mixed>>, jobs: int, printed_sq_ft: float}  $data
     */
    public function build(array $data, CarbonImmutable $from, CarbonImmutable $to, string $scope): Spreadsheet
    {
        $this->book = new Spreadsheet;
        $this->book->getProperties()->setTitle('Printing Performance')->setCreator('ADINN Design Task Manager');
        $this->records = $data['records'];
        $this->last = max(2, count($this->records) + 1);

        $dashboard = $this->book->getActiveSheet()->setTitle(self::DASHBOARD);
        $printer = $this->book->createSheet()->setTitle(self::PRINTER);
        $machine = $this->book->createSheet()->setTitle(self::MACHINE);
        $manager = $this->book->createSheet()->setTitle(self::MANAGER);
        $dataSheet = $this->book->createSheet()->setTitle('Data');
        $lists = $this->book->createSheet()->setTitle('Lists');

        $this->dataSheet($dataSheet);
        $this->lists($lists);
        $this->dashboard($dashboard, $data, $from, $to, $scope);
        $this->printerSheet($printer, $from, $to, $scope);
        $this->machineSheet($machine, $from, $to, $scope);
        $this->managerSheet($manager, $from, $to, $scope);

        $dataSheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $lists->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $dashboard->getTabColor()->setRGB(self::RED);
        $printer->getTabColor()->setRGB(self::INK);
        $machine->getTabColor()->setRGB(self::GREEN);
        $manager->getTabColor()->setRGB(self::AMBER);
        $this->book->setActiveSheetIndex(0);

        return $this->book;
    }

    /** Formulas are worked out before saving for an ordinary export; a very large one is left to Excel. */
    public function precalculate(): bool
    {
        return count($this->records) <= 800;
    }

    // ------------------------------------------------------------------ Data (hidden)

    private function dataSheet(Worksheet $s): void
    {
        $s->fromArray([array_values(self::DATA)]);
        $r = 2;
        foreach ($this->records as $rec) {
            $s->fromArray([[
                $this->excelTime($rec['completed_at']), $rec['task_id'], $rec['task_name'], $rec['client'], $rec['material'], $rec['machine'],
                $rec['operator'], $rec['manager'], $rec['sq_ft'], $rec['run'] / 86400, $rec['pause'] / 86400, $rec['pauses'],
                $rec['task_id'].'|'.$rec['material'], $rec['task_id'].'|'.$rec['machine'], $rec['operator'].'|'.$rec['task_id'],
                $rec['operator'].'|'.$rec['material'], $rec['manager'].'|'.$rec['task_id'], $rec['manager'].'|'.$rec['material'],
                $rec['machine'].'|'.$rec['task_id'], $rec['machine'].'|'.$rec['material'],
            ]], null, 'A'.$r, true);
            $s->setCellValue('U'.$r, $this->includedFormula($r));
            foreach (self::FLAGS as $col => [$key, $filtered]) {
                $notRecorded = in_array($key, ['G'], true) ? ',$G'.$r.'<>"Not recorded"' : '';
                $s->setCellValue($col.$r, $filtered
                    ? "=IF(AND(\$U{$r}=1{$notRecorded},COUNTIFS(\${$key}\$2:\${$key}{$r},\${$key}{$r},\$U\$2:\$U{$r},1)=1),1,0)"
                    : "=IF(COUNTIF(\${$key}\$2:\${$key}{$r},\${$key}{$r})=1,1,0)");
            }
            $r++;
        }
        $s->getStyle('A2:A'.$this->last)->getNumberFormat()->setFormatCode(self::DATE_TIME);
    }

    /** 1 when the record passes every dashboard filter ("All" or an empty date passes everything). */
    private function includedFormula(int $r): string
    {
        $d = "'".self::DASHBOARD."'!";
        $cols = ['task_id' => 'B', 'task_name' => 'C', 'material' => 'E', 'machine' => 'F', 'manager' => 'H', 'operator' => 'G'];
        $parts = ["OR({$d}\$C\$5=\"\",\$A{$r}>={$d}\$C\$5)", "OR({$d}\$C\$6=\"\",\$A{$r}<{$d}\$C\$6+1)"];
        foreach (self::FILTERS as $row => [, $field]) {
            if ($field) {
                $parts[] = "OR({$d}\$C\${$row}=\"All\",\${$cols[$field]}{$r}={$d}\$C\${$row})";
            }
        }

        return '=IF(AND('.implode(',', $parts).'),1,0)';
    }

    private function lists(Worksheet $s): void
    {
        foreach (['A' => 'task_id', 'B' => 'task_name', 'C' => 'material', 'D' => 'machine', 'E' => 'manager', 'F' => 'operator'] as $col => $field) {
            $values = ['All', ...$this->distinct($field)];
            foreach ($values as $i => $v) {
                $s->setCellValueExplicit($col.($i + 1), $v, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
    }

    // ------------------------------------------------------------------ Dashboard

    private function dashboard(Worksheet $s, array $data, CarbonImmutable $from, CarbonImmutable $to, string $scope): void
    {
        $s->setShowGridlines(false);
        $s->getColumnDimension('A')->setWidth(2);
        foreach (['B' => 26, 'C' => 22, 'D' => 18, 'E' => 18, 'F' => 18, 'G' => 18, 'H' => 18, 'I' => 3] as $c => $w) {
            $s->getColumnDimension($c)->setWidth($w);
        }
        foreach (range('J', 'R') as $c) {
            $s->getColumnDimension($c)->setWidth(12);
        }
        $s->setCellValue('B1', 'Printing Performance Dashboard');
        $s->getStyle('B1')->getFont()->setBold(true)->setSize(18)->getColor()->setRGB(self::INK);
        $s->setCellValue('B2', $this->periodLabel($from, $to).' · '.$scope.' · Generated '.now()->format('d M Y, h:i A'));
        $s->getStyle('B2')->getFont()->setSize(10)->getColor()->setRGB('666666');

        // Filters
        $s->setCellValue('B4', 'Filters');
        $s->setCellValue('C4', 'Choose a value; "All" shows everything');
        $s->getStyle('B4')->getFont()->setBold(true)->setSize(12);
        $s->getStyle('C4')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('666666');
        $listCols = ['task_id' => 'A', 'task_name' => 'B', 'material' => 'C', 'machine' => 'D', 'manager' => 'E', 'operator' => 'F'];
        foreach (self::FILTERS as $row => [$label, $field]) {
            $s->setCellValue('B'.$row, $label);
            $cell = $s->getCell('C'.$row);
            if ($field === null) {
                $cell->setValue(ExcelDate::PHPToExcel(($row === 5 ? $from : $to)->startOfDay()));
                $s->getStyle('C'.$row)->getNumberFormat()->setFormatCode(self::DATE);
                $v = $cell->getDataValidation();
                $v->setType(DataValidation::TYPE_DATE)->setOperator(DataValidation::OPERATOR_GREATERTHANOREQUAL)->setFormula1('1')
                    ->setAllowBlank(true)->setShowErrorMessage(true)->setErrorTitle('Date')->setError('Enter a date, or clear the cell for no limit.');
            } else {
                $cell->setValue('All');
                $count = count($this->distinct($field)) + 1;
                $v = $cell->getDataValidation();
                $v->setType(DataValidation::TYPE_LIST)->setFormula1('Lists!$'.$listCols[$field].'$1:$'.$listCols[$field].'$'.$count)
                    ->setAllowBlank(false)->setShowDropDown(true)->setShowErrorMessage(true)->setErrorTitle($label)->setError('Pick a value from the list.');
            }
        }
        $s->getStyle('B5:B12')->getFont()->setBold(true)->getColor()->setRGB('333333');
        $this->box($s, 'C5:C12', 'FFFFFF', 'BDBDBD');
        $s->getStyle('C5:C12')->getFont()->setBold(true);
        $s->getStyle('C5:C12')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        // Data check: the material rows add up to the jobs' own printed Sq. Ft.
        $recordSq = round(array_sum(array_column($this->records, 'sq_ft')), 2);
        $check = $scope === 'All Printing Operators'
            ? (abs($recordSq - $data['printed_sq_ft']) < 0.01 ? 'Data check: material rows total '.number_format($recordSq, 2).' sq. ft., matching the '.$data['jobs'].' completed jobs.' : 'Data check: material rows total '.number_format($recordSq, 2).' sq. ft. but the jobs record '.number_format($data['printed_sq_ft'], 2).' sq. ft.')
            : 'Your share of '.$data['jobs'].' completed job(s) in the period: '.number_format($recordSq, 2).' sq. ft.';
        $s->setCellValue('E5', $check);
        $s->setCellValue('E6', 'Run and pause time of a job are shared over its materials by Sq. Ft.; its Sq. Ft. over its operators and machines by running time.');
        $s->setCellValue('E7', 'Paused time is never counted as running time. Missing names or times show as "Not recorded".');
        $s->getStyle('E5:E7')->getFont()->setSize(9)->getColor()->setRGB('555555');
        $s->getStyle('E5')->getFont()->setBold(true)->getColor()->setRGB(abs($recordSq - $data['printed_sq_ft']) < 0.01 || $scope !== 'All Printing Operators' ? self::GREEN : self::RED);

        // KPI cards
        $kpis = [
            'B' => ['Total Tasks Printed', '=SUM(Data!$V$2:$V$'.$this->last.')', '#,##0'],
            'C' => ['Total Materials Used', '=SUM(Data!$W$2:$W$'.$this->last.')', '#,##0'],
            'D' => ['Machines Utilized', '=SUM(Data!$X$2:$X$'.$this->last.')', '#,##0'],
            'E' => ['Total Printed Sq.Ft', '=SUMIFS(Data!$I$2:$I$'.$this->last.',Data!$U$2:$U$'.$this->last.',1)', self::SQ_FT],
            'F' => ['Machine Running Hours', '=SUMIFS(Data!$J$2:$J$'.$this->last.',Data!$U$2:$U$'.$this->last.',1)', self::HOURS],
            'G' => ['Total Pause Hours', '=SUMIFS(Data!$K$2:$K$'.$this->last.',Data!$U$2:$U$'.$this->last.',1)', self::HOURS],
            'H' => ['Printing Employees', '=SUM(Data!$Y$2:$Y$'.$this->last.')', '#,##0'],
        ];
        foreach ($kpis as $col => [$label, $formula, $format]) {
            $s->setCellValue($col.'14', $label);
            $s->setCellValue($col.'15', $this->records === [] ? 0 : $formula);
            $s->getStyle($col.'15')->getNumberFormat()->setFormatCode($format);
        }
        $this->box($s, 'B14:H15', self::GREY, self::BORDER);
        $s->getStyle('B14:H14')->getFont()->setBold(true)->setSize(9)->getColor()->setRGB('555555');
        $s->getStyle('B14:H14')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $s->getStyle('B15:H15')->getFont()->setBold(true)->setSize(18)->getColor()->setRGB(self::INK);
        $s->getStyle('B15:H15')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $s->getStyle('B14:H14')->getBorders()->getTop()->setBorderStyle(Border::BORDER_THICK)->getColor()->setRGB(self::RED);
        $s->getRowDimension(14)->setRowHeight(28);
        $s->getRowDimension(15)->setRowHeight(32);

        if ($this->records === []) {
            $s->setCellValue('B18', 'No completed printing jobs in this period.');
            $s->getStyle('B18')->getFont()->setBold(true)->setSize(12)->getColor()->setRGB('666666');

            return;
        }

        $row = 18;
        $range = fn (string $col) => 'Data!$'.$col.'$2:$'.$col.'$'.$this->last;
        $inc = $range('U');

        // 1. Material consumption
        $materials = $this->ranked('material');
        $row = $this->section($s, $row, 'Chart 1 · Material Consumption', ['Material Name', 'Printed Sq.Ft', 'Share'], $materials,
            fn ($m, $r) => [$m, "=SUMIFS({$range('I')},{$range('E')},B{$r},{$inc},1)", "=IFERROR(C{$r}/SUM(C\$".($row + 2).':C$'.($row + 1 + count($materials))."),0)"],
            ['C' => self::SQ_FT, 'D' => '0.0%'],
            [['Printed Sq.Ft', 'C', self::RED]], 'Material-wise printed Sq.Ft', false);

        // 2. Machine performance (Sq. Ft.) and 6. utilization (running vs pause)
        $machines = $this->ranked('machine');
        $start = $row;
        $row = $this->section($s, $row, 'Chart 2 · Machine Performance', ['Machine Name', 'Printed Sq.Ft', 'Running Time', 'Pause Time', 'Utilization %'], $machines,
            fn ($m, $r) => [$m, "=SUMIFS({$range('I')},{$range('F')},B{$r},{$inc},1)", "=SUMIFS({$range('J')},{$range('F')},B{$r},{$inc},1)", "=SUMIFS({$range('K')},{$range('F')},B{$r},{$inc},1)", "=IFERROR(D{$r}/(D{$r}+E{$r}),0)"],
            ['C' => self::SQ_FT, 'D' => self::HOURS, 'E' => self::HOURS, 'F' => '0.0%'],
            [['Printed Sq.Ft', 'C', self::RED]], 'Machine-wise printed Sq.Ft', false);
        $row = $this->chartOnly($s, $row, $start, count($machines), 'Chart 6 · Machine Utilization: running vs pause time',
            [['Running Time', 'D', self::GREEN], ['Pause Time', 'E', self::AMBER]], true);

        // 3. Task performance
        $tasks = $this->ranked('task_id');
        $names = collect($this->records)->pluck('task_name', 'task_id');
        $row = $this->section($s, $row, 'Chart 3 · Task Performance', ['Task ID', 'Task Name', 'Printed Sq.Ft', 'Materials Used', 'Machines Used'], $tasks,
            fn ($t, $r) => [$t, $names[$t] ?? '', "=SUMIFS({$range('I')},{$range('B')},B{$r},{$inc},1)", "=SUMIFS({$range('AD')},{$range('B')},B{$r})", "=SUMIFS({$range('AE')},{$range('B')},B{$r})"],
            ['D' => self::SQ_FT, 'E' => '#,##0', 'F' => '#,##0'],
            [['Printed Sq.Ft', 'D', self::RED]], 'Task-wise printed Sq.Ft'.(count($tasks) > 25 ? ' (top 25 tasks)' : ''), false);

        // 4. Employee performance
        $operators = $this->ranked('operator');
        $row = $this->section($s, $row, 'Chart 4 · Employee Performance (Printing Operators)', ['Printing Operator', 'Printed Sq.Ft', 'Tasks Handled', 'Materials Handled'], $operators,
            fn ($o, $r) => [$o, "=SUMIFS({$range('I')},{$range('G')},B{$r},{$inc},1)", "=SUMIFS({$range('Z')},{$range('G')},B{$r})", "=SUMIFS({$range('AA')},{$range('G')},B{$r})"],
            ['C' => self::SQ_FT, 'D' => '#,##0', 'E' => '#,##0'],
            [['Printed Sq.Ft', 'C', self::INK]], 'Employee-wise printed Sq.Ft', false);

        // 5. Printing manager performance
        $managers = $this->ranked('manager');
        $this->section($s, $row, 'Chart 5 · Printing Manager Performance', ['Printing Manager', 'Tasks Handled', 'Materials Used', 'Printed Sq.Ft'], $managers,
            fn ($m, $r) => [$m, "=SUMIFS({$range('AB')},{$range('H')},B{$r})", "=SUMIFS({$range('AC')},{$range('H')},B{$r})", "=SUMIFS({$range('I')},{$range('H')},B{$r},{$inc},1)"],
            ['C' => '#,##0', 'D' => '#,##0', 'E' => self::SQ_FT],
            [['Printed Sq.Ft', 'E', self::INK]], 'Manager-wise printed Sq.Ft', false);

        $s->freezePane('A4');
        $s->setSelectedCell('C7');
    }

    /**
     * A summary table (column B onwards) with its chart to the right. Returns the next free row.
     *
     * @param  array<int, string>  $keys
     * @param  array<int, array{0: string, 1: string, 2: string}>  $series  [name, value column, colour]
     */
    private function section(Worksheet $s, int $row, string $title, array $headers, array $keys, callable $line, array $formats, array $series, string $chartTitle, bool $stacked): int
    {
        $s->setCellValue('B'.$row, $title);
        $s->getStyle('B'.$row)->getFont()->setBold(true)->setSize(13)->getColor()->setRGB(self::INK);
        $head = $row + 1;
        $s->fromArray([$headers], null, 'B'.$head);
        $lastCol = Coordinate::stringFromColumnIndex(1 + count($headers));
        $this->header($s, 'B'.$head.':'.$lastCol.$head, self::INK);
        $r = $head + 1;
        foreach ($keys as $key) {
            $s->fromArray([$line($key, $r)], null, 'B'.$r, true);
            $r++;
        }
        $end = $r - 1;
        foreach ($formats as $col => $format) {
            $s->getStyle($col.($head + 1).':'.$col.$end)->getNumberFormat()->setFormatCode($format);
        }
        $this->box($s, 'B'.($head + 1).':'.$lastCol.$end, 'FFFFFF', self::BORDER);
        $this->chart($s, $title, $chartTitle, $head, min(count($keys), 25), $series, $stacked, 'J'.$row);

        return max($end, $row + 17) + 3;
    }

    /** A second chart over the rows of the table just above it (Chart 6 over the machine table). */
    private function chartOnly(Worksheet $s, int $row, int $tableRow, int $count, string $title, array $series, bool $stacked): int
    {
        $s->setCellValue('B'.$row, $title);
        $s->getStyle('B'.$row)->getFont()->setBold(true)->setSize(13)->getColor()->setRGB(self::INK);
        $s->setCellValue('B'.($row + 1), 'Running and pause time of each machine (from the table above), and its utilization % = running / (running + pause).');
        $s->getStyle('B'.($row + 1))->getFont()->setSize(9)->getColor()->setRGB('555555');
        $this->chart($s, $title, 'Running vs pause time (hours:minutes)', $tableRow + 1, min($count, 25), $series, $stacked, 'B'.($row + 2), 'H'.($row + 19));

        return $row + 22;
    }

    private function chart(Worksheet $s, string $name, string $title, int $headRow, int $count, array $series, bool $stacked, string $topLeft, ?string $bottomRight = null): void
    {
        if ($count === 0) {
            return;
        }
        $q = "'".self::DASHBOARD."'!";
        $first = $headRow + 1;
        $lastRow = $headRow + $count;
        $labels = $values = [];
        foreach ($series as [$label, $col, $color]) {
            $labels[] = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $q.'$'.$col.'$'.$headRow, null, 1);
            $v = new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_NUMBER, $q.'$'.$col.'$'.$first.':$'.$col.'$'.$lastRow, null, $count);
            $v->setFillColor($color);
            $values[] = $v;
        }
        $categories = [new DataSeriesValues(DataSeriesValues::DATASERIES_TYPE_STRING, $q.'$B$'.$first.':$B$'.$lastRow, null, $count)];
        $ds = new DataSeries(DataSeries::TYPE_BARCHART, $stacked ? DataSeries::GROUPING_STACKED : DataSeries::GROUPING_CLUSTERED, range(0, count($values) - 1), $labels, $categories, $values);
        $ds->setPlotDirection(DataSeries::DIRECTION_BAR);
        if ($stacked) {
            $ds->setPlotGrouping(DataSeries::GROUPING_STACKED);
        }
        $yAxis = new Axis;
        if ($stacked) {
            $yAxis->setAxisNumberProperties(self::HOURS);
        }
        $chart = new Chart(preg_replace('/\W+/', '_', $name), new Title($title), count($series) > 1 ? new Legend(Legend::POSITION_BOTTOM, null, false) : null, new PlotArea(null, [$ds]), true, DataSeries::EMPTY_AS_GAP, null, null, null, $yAxis);
        $chart->setTopLeftPosition($topLeft);
        $chart->setBottomRightPosition($bottomRight ?? 'R'.($headRow + max(16, min($count, 25) + 2)));
        $s->addChart($chart);
    }

    // ------------------------------------------------------------------ Detail sheets

    private function printerSheet(Worksheet $s, CarbonImmutable $from, CarbonImmutable $to, string $scope): void
    {
        $rows = $this->sorted(['task_id', 'material', 'machine', 'operator']);
        $headers = ['S.No', 'Task ID', 'Task Name', 'Client Name', 'Material Name', 'Machine Name', 'Total Printed Sq.Ft', 'Print Start Time', 'Print End Time', 'Total Run Time', 'Printing Operator'];
        $end = $this->detail($s, 'PrintingOperatorPerformance', 'Printing Operator Performance', 'Task-wise material consumption: one row per task, material, machine and Printing Operator.', $from, $to, $scope, $headers, $rows,
            fn ($r, $i) => [$i, $r['task_id'], $r['task_name'], $r['client'], $r['material'], $r['machine'], $r['sq_ft'], $this->time($r['start']), $this->time($r['end']), $r['run'] / 86400, $r['operator']],
            ['G' => self::SQ_FT, 'H' => self::DATE_TIME, 'I' => self::DATE_TIME, 'J' => self::HOURS], ['G', 'J'], self::INK);

        $this->summary($s, $end + 3, 'Summary', [
            ['Total number of tasks', '=SUM(Data!$AF$2:$AF$'.$this->last.')', '#,##0'],
            ['Total different materials used', '=SUM(Data!$AG$2:$AG$'.$this->last.')', '#,##0'],
            ['Total machines utilized', '=SUM(Data!$AH$2:$AH$'.$this->last.')', '#,##0'],
            ['Total printed Sq.Ft', '=SUM(G4:G'.$end.')', self::SQ_FT],
            ['Total machine running hours', '=SUM(J4:J'.$end.')', self::HOURS],
        ]);
    }

    private function machineSheet(Worksheet $s, CarbonImmutable $from, CarbonImmutable $to, string $scope): void
    {
        $rows = $this->sorted(['machine', 'task_id', 'material', 'operator']);
        $headers = ['S.No', 'Machine Name', 'Task ID', 'Task Name', 'Material Name', 'Operator Name', 'Print Start Time', 'Print End Time', 'Total Run Time', 'Total Pause Time', 'Number of Pauses', 'Pause Reason', 'Printed Sq.Ft', 'Total Machine Sq.Ft'];
        $first = 4;
        $last = $first + max(1, count($rows)) - 1;
        $end = $this->detail($s, 'MachinePerformance', 'Machine Performance', 'Machine utilization: one row per machine, task, material and operator. Running time excludes every pause.', $from, $to, $scope, $headers, $rows,
            fn ($r, $i, $row) => [$i, $r['machine'], $r['task_id'], $r['task_name'], $r['material'], $r['operator'], $this->time($r['start']), $this->time($r['end']), $r['run'] / 86400, $r['pause'] / 86400, $r['pauses'], $r['reasons'], $r['sq_ft'], "=SUMIFS(\$M\${$first}:\$M\${$last},\$B\${$first}:\$B\${$last},B{$row})"],
            ['G' => self::DATE_TIME, 'H' => self::DATE_TIME, 'I' => self::HOURS, 'J' => self::HOURS, 'K' => '#,##0', 'M' => self::SQ_FT, 'N' => self::SQ_FT], ['I', 'J', 'K', 'M'], self::GREEN);

        $next = $this->summary($s, $end + 3, 'Summary', [
            ['Total machine running hours', '=SUM(I4:I'.$end.')', self::HOURS],
            ['Total pause hours', '=SUM(J4:J'.$end.')', self::HOURS],
            ['Total printed Sq.Ft', '=SUM(M4:M'.$end.')', self::SQ_FT],
            ['Total tasks handled', '=SUM(Data!$AF$2:$AF$'.$this->last.')', '#,##0'],
            ['Total materials handled', '=SUM(Data!$AG$2:$AG$'.$this->last.')', '#,##0'],
        ]);
        $this->groupTable($s, $next + 1, 'Machine-wise production', ['Machine Name', 'Tasks', 'Materials', 'Printed Sq.Ft', 'Running Time', 'Pause Time', 'Utilization %'], $this->ranked('machine'),
            fn ($m, $r) => [$m, "=SUMIFS(Data!\$AI\$2:\$AI\${$this->last},Data!\$F\$2:\$F\${$this->last},B{$r})", "=SUMIFS(Data!\$AJ\$2:\$AJ\${$this->last},Data!\$F\$2:\$F\${$this->last},B{$r})",
                "=SUMIFS(\$M\$4:\$M\${$end},\$B\$4:\$B\${$end},B{$r})", "=SUMIFS(\$I\$4:\$I\${$end},\$B\$4:\$B\${$end},B{$r})", "=SUMIFS(\$J\$4:\$J\${$end},\$B\$4:\$B\${$end},B{$r})", "=IFERROR(F{$r}/(F{$r}+G{$r}),0)"],
            ['C' => '#,##0', 'D' => '#,##0', 'E' => self::SQ_FT, 'F' => self::HOURS, 'G' => self::HOURS, 'H' => '0.0%'], ['C', 'D', 'E', 'F', 'G'], self::GREEN);
    }

    private function managerSheet(Worksheet $s, CarbonImmutable $from, CarbonImmutable $to, string $scope): void
    {
        $rows = $this->sorted(['manager', 'task_id', 'machine', 'material', 'operator']);
        $headers = ['S.No', 'Printing Manager Name', 'Employee ID', 'Task ID', 'Task Name', 'Client Name', 'Machine Name', 'Material Name', 'Number of Materials', 'Operator Name', 'Operator Employee ID', 'Printed Sq.Ft', 'Task Start Date', 'Task Completion Date', 'Task Status'];
        $end = $this->detail($s, 'ManagerPerformance', 'Printing Manager Performance', 'Printing Manager = who allocated the job to the machine; Operator = the Printing Operator who actually ran it.', $from, $to, $scope, $headers, $rows,
            fn ($r, $i) => [$i, $r['manager'], $r['manager_code'], $r['task_id'], $r['task_name'], $r['client'], $r['machine'], $r['material'], $r['materials_in_task'], $r['operator'], $r['operator_code'], $r['sq_ft'], $this->time($r['task_start']), $this->time($r['task_end']), $r['status']],
            ['I' => '#,##0', 'L' => self::SQ_FT, 'M' => self::DATE_TIME, 'N' => self::DATE_TIME], ['L'], 'B26B00');

        $next = $this->groupTable($s, $end + 3, 'Manager-wise production', ['Printing Manager', 'Tasks Handled', 'Materials Used', 'Printed Sq.Ft'], $this->ranked('manager'),
            fn ($m, $r) => [$m, "=SUMIFS(Data!\$AM\$2:\$AM\${$this->last},Data!\$H\$2:\$H\${$this->last},B{$r})", "=SUMIFS(Data!\$AN\$2:\$AN\${$this->last},Data!\$H\$2:\$H\${$this->last},B{$r})", "=SUMIFS(\$L\$4:\$L\${$end},\$B\$4:\$B\${$end},B{$r})"],
            ['C' => '#,##0', 'D' => '#,##0', 'E' => self::SQ_FT], ['C', 'D', 'E'], 'B26B00');
        $this->groupTable($s, $next + 1, 'Employee-wise production (Printing Operators)', ['Printing Operator', 'Tasks Handled', 'Materials Handled', 'Printed Sq.Ft'], $this->ranked('operator'),
            fn ($o, $r) => [$o, "=SUMIFS(Data!\$AK\$2:\$AK\${$this->last},Data!\$G\$2:\$G\${$this->last},B{$r})", "=SUMIFS(Data!\$AL\$2:\$AL\${$this->last},Data!\$G\$2:\$G\${$this->last},B{$r})", "=SUMIFS(\$L\$4:\$L\${$end},\$J\$4:\$J\${$end},B{$r})"],
            ['C' => '#,##0', 'D' => '#,##0', 'E' => self::SQ_FT], ['C', 'D', 'E'], 'B26B00');
    }

    /**
     * A detail sheet: title, an Excel table from row 3 (header frozen, filters on), and a Total row with
     * SUBTOTAL so it follows the table's filters. Returns the last record row.
     */
    private function detail(Worksheet $s, string $tableName, string $title, string $about, CarbonImmutable $from, CarbonImmutable $to, string $scope, array $headers, array $rows, callable $line, array $formats, array $totals, string $color): int
    {
        $s->setCellValue('A1', $title);
        $s->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB(self::INK);
        $s->setCellValue('A2', $this->periodLabel($from, $to).' · '.$scope.' · '.$about);
        $s->getStyle('A2')->getFont()->setSize(9)->getColor()->setRGB('555555');
        $s->fromArray([$headers], null, 'A3');
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));

        if ($rows === []) {
            $s->setCellValue('A4', 'No completed printing jobs in this period.');
            $s->getStyle('A4')->getFont()->setItalic(true)->getColor()->setRGB('666666');
            $this->header($s, 'A3:'.$lastCol.'3', $color);
            $this->widths($s, $headers, []);

            return 4;
        }

        $r = 4;
        $values = [];
        foreach ($rows as $i => $rec) {
            $line_ = $line($rec, $i + 1, $r);
            $values[] = $line_;
            $s->fromArray([$line_], null, 'A'.$r, true);
            $r++;
        }
        $end = $r - 1;
        foreach ($formats as $col => $format) {
            $s->getStyle($col.'4:'.$col.$end)->getNumberFormat()->setFormatCode($format);
        }
        $table = new Table('A3:'.$lastCol.$end, $tableName);
        $table->getStyle()->setTheme(TableStyle::TABLE_STYLE_LIGHT1)->setShowRowStripes(true);
        $s->addTable($table);
        $this->header($s, 'A3:'.$lastCol.'3', $color);

        // Total row, just below the table: SUBTOTAL(109) adds only the rows the table's filters show.
        $total = $end + 1;
        $s->setCellValue('A'.$total, 'Total');
        foreach ($totals as $col) {
            $s->setCellValue($col.$total, "=SUBTOTAL(109,{$col}4:{$col}{$end})");
            $s->getStyle($col.$total)->getNumberFormat()->setFormatCode($formats[$col] ?? '#,##0');
        }
        $s->getStyle('A'.$total.':'.$lastCol.$total)->getFont()->setBold(true);
        $s->getStyle('A'.$total.':'.$lastCol.$total)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FDE7E7');
        $s->getStyle('A'.$total.':'.$lastCol.$total)->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::RED);

        $s->freezePane('A4');
        $this->widths($s, $headers, $values);

        return $end;
    }

    /** Label / value rows. Returns the next free row. */
    private function summary(Worksheet $s, int $row, string $title, array $lines): int
    {
        $s->setCellValue('B'.$row, $title);
        $s->getStyle('B'.$row)->getFont()->setBold(true)->setSize(12)->getColor()->setRGB(self::INK);
        foreach ($lines as $i => [$label, $formula, $format]) {
            $r = $row + 1 + $i;
            $s->setCellValue('B'.$r, $label);
            $s->setCellValue('C'.$r, $this->records === [] ? 0 : $formula);
            $s->getStyle('C'.$r)->getNumberFormat()->setFormatCode($format);
        }
        $end = $row + count($lines);
        $this->box($s, 'B'.($row + 1).':C'.$end, self::GREY, self::BORDER);
        $s->getStyle('C'.($row + 1).':C'.$end)->getFont()->setBold(true);
        $s->getStyle('C'.($row + 1).':C'.$end)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        return $end + 2;
    }

    /** A group summary table with a highlighted Total row. Returns the next free row. */
    private function groupTable(Worksheet $s, int $row, string $title, array $headers, array $keys, callable $line, array $formats, array $totals, string $color): int
    {
        $s->setCellValue('B'.$row, $title);
        $s->getStyle('B'.$row)->getFont()->setBold(true)->setSize(12)->getColor()->setRGB(self::INK);
        $head = $row + 1;
        $s->fromArray([$headers], null, 'B'.$head);
        $lastCol = Coordinate::stringFromColumnIndex(1 + count($headers));
        $this->header($s, 'B'.$head.':'.$lastCol.$head, $color);
        if ($keys === []) {
            $s->setCellValue('B'.($head + 1), 'No records.');

            return $head + 3;
        }
        $r = $head + 1;
        foreach ($keys as $key) {
            $s->fromArray([$line($key, $r)], null, 'B'.$r, true);
            $r++;
        }
        $end = $r - 1;
        $s->setCellValue('B'.$r, 'Total');
        foreach ($totals as $col) {
            $s->setCellValue($col.$r, "=SUM({$col}".($head + 1).":{$col}{$end})");
        }
        if (isset($formats['H']) && in_array('F', $totals, true) && in_array('G', $totals, true)) {
            $s->setCellValue('H'.$r, "=IFERROR(F{$r}/(F{$r}+G{$r}),0)");
        }
        foreach ($formats as $col => $format) {
            $s->getStyle($col.($head + 1).':'.$col.$r)->getNumberFormat()->setFormatCode($format);
        }
        $this->box($s, 'B'.($head + 1).':'.$lastCol.$end, 'FFFFFF', self::BORDER);
        $s->getStyle('B'.$r.':'.$lastCol.$r)->getFont()->setBold(true);
        $s->getStyle('B'.$r.':'.$lastCol.$r)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FDE7E7');
        $s->getStyle('B'.$r.':'.$lastCol.$r)->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::RED);

        return $r + 2;
    }

    // ------------------------------------------------------------------ Helpers

    private function header(Worksheet $s, string $range, string $color): void
    {
        $style = $s->getStyle($range);
        $style->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }

    private function box(Worksheet $s, string $range, string $fill, string $border): void
    {
        $style = $s->getStyle($range);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fill);
        $style->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB($border);
    }

    /** Column widths from the header and the longest value, kept between 8 and 42 characters. */
    private function widths(Worksheet $s, array $headers, array $rows): void
    {
        foreach ($headers as $i => $header) {
            $len = mb_strlen($header);
            foreach ($rows as $row) {
                $v = $row[$i] ?? '';
                $len = max($len, match (true) {
                    is_float($v) && $v > 30000 => 20, // a date and time
                    is_string($v) && str_starts_with($v, '=') => 12,
                    is_float($v) => 12,
                    default => mb_strlen((string) $v),
                });
            }
            $s->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth(min(42, max(8, $len + 2)));
        }
    }

    /** Distinct values of a record field, in order of the most Sq. Ft. first. @return array<int, string> */
    private function ranked(string $field): array
    {
        return collect($this->records)->groupBy($field)->map(fn ($g) => $g->sum('sq_ft'))->sortDesc()->keys()->map(fn ($k) => (string) $k)->values()->all();
    }

    /** @return array<int, string> */
    private function distinct(string $field): array
    {
        return collect($this->records)->pluck($field)->map(fn ($v) => (string) $v)->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    private function sorted(array $fields): array
    {
        $rows = $this->records;
        usort($rows, function ($a, $b) use ($fields) {
            foreach ($fields as $f) {
                if (($c = strnatcasecmp((string) $a[$f], (string) $b[$f])) !== 0) {
                    return $c;
                }
            }

            return 0;
        });

        return $rows;
    }

    private function time(?CarbonInterface $at): float|string
    {
        return $at ? $this->excelTime($at) : 'Not recorded';
    }

    private function excelTime(CarbonInterface $at): float
    {
        return (float) ExcelDate::PHPToExcel($at->copy()->setTimezone(config('app.timezone')));
    }

    private function periodLabel(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->isSameDay($to) ? $from->format('d M Y') : $from->format('d M Y').' – '.$to->format('d M Y');
    }
}
