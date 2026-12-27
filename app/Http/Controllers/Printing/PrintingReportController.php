<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Services\Printing\MachineCatalog;
use App\Services\Printing\PrintingReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Services\Printing\PerformanceWorkbook;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Printing Performance charts (Printing Manager: everyone; Printing Operator: only their own) and Printing History (Printing Operators). Read only. */
class PrintingReportController extends Controller
{
    public function __construct(private readonly PrintingReportService $reports) {}

    public function performance(Request $request): View
    {
        [$own, $period, $date, $from, $to, $note, $start, $end] = $this->period($request);
        // Machine-wise and Operator-wise for both roles; an operator's figures are only their own jobs.
        $tab = $this->text($request, 'tab') === 'printer' || ($own && $this->text($request, 'tab') !== 'machine') ? 'printer' : 'machine';

        return view('printing.performance', [
            'report' => $this->reports->performance($tab, $start, $end, $own),
            'own' => $own !== null,
            'periods' => PrintingReportService::PERIODS,
            'tab' => $tab,
            'filters' => ['period' => $period, 'date' => $date->format('Y-m-d'), 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
            'title' => $start->isSameDay($end) ? $start->format('l, d M Y') : $start->format('d M Y').' – '.$end->format('d M Y'),
            'note' => $note,
        ]);
    }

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

    public function history(Request $request): View
    {
        $status = $this->text($request, 'status');
        $filters = [
            'search' => $this->text($request, 'search'),
            'machine' => $this->machine($request),
            'status' => array_key_exists($status, PrintingReportService::HISTORY_STATUSES) ? $status : 'completed',
            'from' => $this->date($request, 'from')?->format('Y-m-d') ?? '',
            'to' => $this->date($request, 'to')?->format('Y-m-d') ?? '',
        ];
        $jobs = $this->reports->history($request->user(), $filters);

        return view('printing.history', [
            'jobs' => $jobs,
            'durations' => $jobs->getCollection()->mapWithKeys(fn ($a) => [$a->id => $this->reports->durations($a)]),
            'filters' => $filters,
            'machines' => MachineCatalog::names(),
            'statuses' => PrintingReportService::HISTORY_STATUSES,
        ]);
    }

    private function machine(Request $request): string
    {
        $value = $this->text($request, 'machine');

        return array_key_exists($value, MachineCatalog::names()) ? $value : '';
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
