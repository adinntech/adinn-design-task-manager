<?php

namespace App\Http\Middleware;

use App\Support\Printing\PrintingSetup;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Printing pages show a short notice, not an error, until their migration has been run. */
class EnsurePrintingReady
{
    public function handle(Request $request, Closure $next, string $part = 'printing'): Response
    {
        return ($part === 'collections' ? PrintingSetup::collections() : PrintingSetup::ready()) ? $next($request) : response()->view('printing.setup', [], 503);
    }
}
