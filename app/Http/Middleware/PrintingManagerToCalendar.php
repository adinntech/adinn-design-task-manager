<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Printing Team works from the Printing calendar only (the job popup): the former pages (Printing Jobs,
 * Printing History, Collection, Performance, the job page) send the Printing Manager and the Printing
 * Operator to the calendar instead. A notification link to a job page lands there too. Only GET pages
 * are sent there; the actions themselves are checked by their services.
 */
class PrintingManagerToCalendar
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && in_array($request->user()?->role, ['printing_manager', 'printer'], true)) {
            return redirect()->route('printing.calendar');
        }

        return $next($request);
    }
}
