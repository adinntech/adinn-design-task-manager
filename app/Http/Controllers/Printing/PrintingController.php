<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Printing Team home. The Printing Manager and the Printing Operator work from the Printing calendar:
 * a job click opens the job popup. The old page addresses (Printing Jobs, History, Collection,
 * Performance, the job page) are routed here, so their links still land on the calendar.
 */
class PrintingController extends Controller
{
    public function home(Request $request): RedirectResponse
    {
        // The Printing Manager and the Printing Operator land on the Printing calendar.
        return redirect()->route('printing.calendar');
    }
}
