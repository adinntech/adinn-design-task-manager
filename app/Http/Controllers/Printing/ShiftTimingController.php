<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Services\Printing\ShiftScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Printing Manager -> Shift Timings: the regular week, special days and the change history. */
class ShiftTimingController extends Controller
{
    public function __construct(private readonly ShiftScheduleService $shifts) {}

    public function index(): View
    {
        return view('printing.shifts', [
            'days' => ShiftScheduleService::DAYS,
            'week' => $this->shifts->week(),
            'special' => $this->shifts->specialDays(),
            'history' => $this->shifts->history(),
        ]);
    }

    public function saveDay(Request $request, string $day): RedirectResponse
    {
        $this->shifts->saveWeekday($request->user(), $day, (array) $request->input('printers', []));

        return redirect()->route('printing.shifts.index')->with('printing_status', (ShiftScheduleService::DAYS[$day] ?? $day).' timings are saved.');
    }

    public function saveSpecial(Request $request): RedirectResponse
    {
        $date = $request->input('date');
        $note = $request->input('note');
        $this->shifts->saveSpecialDay($request->user(), is_string($date) ? $date : null, (array) $request->input('printers', []), is_string($note) ? $note : null);

        return redirect()->route('printing.shifts.index')->with('printing_status', 'The special-day timing is saved. The regular week is unchanged.');
    }

    public function removeSpecial(Request $request, string $date): RedirectResponse
    {
        $this->shifts->removeSpecialDay($request->user(), $date);

        return redirect()->route('printing.shifts.index')->with('printing_status', 'The special day is removed. The regular weekly timing applies.');
    }
}
