<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Services\Printing\MachineCatalog;
use App\Services\Printing\PrintingReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Printing Performance charts (Printing Manager: everyone; Printer Operator: only their own) and Printing History (Printer Operators). Read only. */
class PrintingReportController extends Controller
{
    public function __construct(private readonly PrintingReportService $reports) {}

    public function performance(Request $request): View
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
        $tab = $own || $this->text($request, 'tab') === 'printer' ? 'printer' : 'machine';
        [$start, $end] = PrintingReportService::range($period, $date, $from, $to);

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
