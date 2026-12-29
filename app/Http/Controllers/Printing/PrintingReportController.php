<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Services\Printing\PrintingReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use App\Services\Printing\PerformanceWorkbook;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Printing Performance Excel export (Printing Manager: everyone; Printing Operator: only their own). The Performance and History pages are gone: the Printing Team works from the calendar. */
class PrintingReportController extends Controller
{
    public function __construct(private readonly PrintingReportService $reports) {}


    /**
     * Excel workbook of the period's completed jobs: Printing Performance Dashboard (first and open),
     * Printing Operator Performance, Machine Performance and Printing Manager Performance. A Printing Operator's
     * workbook holds only their own share of the jobs.
     */
    public function export(Request $request): StreamedResponse
    {
        [$own, , , , , , $start, $end] = $this->period($request);
        $workbook = new PerformanceWorkbook;
        $book = $workbook->build($this->reports->performanceRecords($start, $end, $own), $start, $end, $own ? 'Jobs printed by '.$own->name : 'All Printing Operators');
        $writer = (new Xlsx($book))->setIncludeCharts(true)->setPreCalculateFormulas($workbook->precalculate());
        $name = 'printing-performance-'.($own ? 'my-jobs-' : '').$start->format('Y-m-d').($start->isSameDay($end) ? '' : '-to-'.$end->format('Y-m-d')).'.xlsx';

        return response()->streamDownload(fn () => $writer->save('php://output'), $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Period from the filters (Day, Week, Month or a custom range). */
    private function period(Request $request): array
    {
        $own = $request->user()->role === 'printer' ? $request->user() : null;
        $period = array_key_exists((string) $this->text($request, 'period'), PrintingReportService::PERIODS) ? $this->text($request, 'period') : ($own ? 'weekly' : 'daily');
        $date = $this->date($request, 'date') ?? CarbonImmutable::today();
        $from = $this->date($request, 'from') ?? CarbonImmutable::today()->startOfMonth();
        $to = $this->date($request, 'to') ?? CarbonImmutable::today();
        $note = null;
        if ($period === 'custom') {
            if ($to->lt($from)) {
                [$from, $to] = [$to, $from];
            }
            if ($from->diffInDays($to) > 366) {
                $from = $to->subDays(366);
                $note = 'At most one year can be shown at a time.';
            }
        }
        [$start, $end] = PrintingReportService::range($period, $date, $from, $to);

        return [$own, $period, $date, $from, $to, $note, $start, $end];
    }


    private function date(Request $request, string $key): ?CarbonImmutable
    {
        $value = $this->text($request, $key);
        if (! preg_match('/^(20\d{2})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value);
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }
}
