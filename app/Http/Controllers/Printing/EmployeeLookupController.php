<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Services\Printing\EmployeeDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Handover form: employee suggestions by Employee ID or Employee Name (EmployeeDirectory, the Admin user records). */
class EmployeeLookupController extends Controller
{
    public function __invoke(Request $request, EmployeeDirectory $directory): JsonResponse
    {
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 60);

        return response()->json(['employees' => $directory->search($term)]);
    }
}
