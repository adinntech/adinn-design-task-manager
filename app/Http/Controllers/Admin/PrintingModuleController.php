<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\PrintingMachine;
use App\Services\Operations\OperationsCalendarService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Admin > Printing Module: the printing machines as a flow chart, each with its speed (sq. ft. per hour). */
class PrintingModuleController extends Controller
{
    public function index(): View
    {
        return view('admin.printing-module', [
            'machines' => PrintingMachine::orderBy('id')->get()->map->toNode(),
            'knownMedia' => array_values(array_column(DesignTask::MEDIA_TYPES, 'label')),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $machine = PrintingMachine::create($this->details($request) + ['created_by' => $request->user()->id]);

        return response()->json($machine->toNode(), 201);
    }

    public function update(Request $request, PrintingMachine $machine): JsonResponse
    {
        $machine->update($this->details($request, $machine));

        return response()->json($machine->toNode());
    }

    public function speed(Request $request, PrintingMachine $machine): JsonResponse
    {
        $machine->update($request->validate(
            ['sq_ft_per_hour' => ['required', 'numeric', 'min:1', 'max:99999']],
            [], ['sq_ft_per_hour' => 'sq.ft per hour'],
        ));

        return response()->json($machine->toNode());
    }

    /**
     * The machine's jobs by status, as on the Printing Calendar: deadlines from 90 days ago to a year ahead.
     * Jobs still to be printed come earliest first, the others latest first.
     */
    public function jobs(Request $request, PrintingMachine $machine, OperationsCalendarService $calendar): JsonResponse
    {
        $today = CarbonImmutable::today();
        $jobs = $machine->machine_key === null ? collect()
            : $calendar->events($request->user(), $today->subDays(90), $today->addYear()->endOfDay(), false, true, ['machine' => $machine->machine_key], true);

        return response()->json(collect(OperationsCalendarService::HEAD_STATUSES)->map(function (array $status, string $key) use ($jobs) {
            $list = $jobs->where('key', $key)->sortBy('date')->values();
            $open = in_array($key, ['yet_to_print', 'in_progress', 'on_hold'], true);

            return $status + ['key' => $key, 'jobs' => ($open ? $list : $list->reverse()->values())->all()];
        })->filter(fn (array $status) => $status['jobs'] !== [])->values());
    }

    public function destroy(PrintingMachine $machine): Response
    {
        $machine->delete();

        return response()->noContent();
    }

    private function details(Request $request, ?PrintingMachine $machine = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'model_name' => ['required', 'string', 'max:80'],
            'serial_number' => ['required', 'string', 'max:80', Rule::unique('printing_machines')->ignore($machine)->withoutTrashed()],
            'max_width_ft' => ['required', 'numeric', 'min:0.5', 'max:100'],
            'media_types' => ['required', 'array', 'min:1', 'max:30'],
            'media_types.*' => ['required', 'string', 'max:60'],
        ], [
            'serial_number.unique' => 'Another machine already has this serial number.',
            'media_types.required' => 'Add at least one media type.',
        ], ['name' => 'machine name', 'max_width_ft' => 'print width', 'media_types.*' => 'media type']);

        $data['media_types'] = collect($data['media_types'])->map(fn ($m) => trim($m))->unique(fn ($m) => mb_strtolower($m))->values()->all();

        return $data;
    }
}
