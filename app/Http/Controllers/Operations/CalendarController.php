<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Services\Operations\OperationsCalendarService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Calendar of the approved In-house jobs on their Flex Ready Deadline (Google Calendar layout), shared by the Operational Team and the Printing Team. */
class CalendarController extends Controller
{
    public function __invoke(Request $request, OperationsCalendarService $calendar): View
    {
        $user = $request->user();
        $printingTeam = $user->isPrintingTeam();
        // The Operations Head's own calendar (read only): every job with a deadline, On Hold shown.
        $head = $user->isOperationsHead() && $request->routeIs('ops-head.*');

        return view('operations.calendar', $calendar->build($user, is_string($request->query('view')) ? $request->query('view') : 'month', is_string($request->query('date')) ? $request->query('date') : null, $printingTeam, $head) + [
            'views' => OperationsCalendarService::VIEWS,
            'statuses' => $head ? OperationsCalendarService::HEAD_STATUSES : OperationsCalendarService::PRINT_STATUSES,
            'routeName' => $head ? 'ops-head.calendar' : ($printingTeam ? 'printing.calendar' : 'operations.calendar'),
            'printingTeam' => $printingTeam,
            'headView' => $head,
            'today' => now()->toImmutable()->startOfDay(),
        ]);
    }
}
