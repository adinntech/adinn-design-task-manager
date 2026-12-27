<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Models\PrintingCollection;
use App\Models\User;
use App\Services\Printing\CollectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Collection: the Printing Operators make entries and see their own (Collection); the Printing Manager and
 * the Operational Team see the confirmed entries (Collection Monitoring), read only.
 */
class CollectionController extends Controller
{
    public function __construct(private readonly CollectionService $collections) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $verticals = $this->collections->verticals($user);
        $printers = $this->collections->printers($user);
        $filters = [
            'search' => $this->text($request, 'search'),
            'date' => preg_match('/^(20\d{2})-(\d{2})-(\d{2})$/', $date = $this->text($request, 'date'), $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $date : '',
            'status' => array_key_exists($status = $this->text($request, 'status'), PrintingCollection::STATUSES) ? $status : '',
            'vertical' => array_key_exists($vertical = $this->text($request, 'vertical'), $verticals) ? $vertical : '',
            'printer' => $printers->has($printer = $this->text($request, 'printer')) ? $printer : '',
        ];
        $canAdd = $user->role === 'printer';
        // Printing Operator: the job lists behind the three cards (Printed by default).
        $view = array_key_exists($v = $this->text($request, 'view'), CollectionService::JOB_VIEWS) ? $v : 'printed';

        return view('printing.collections', [
            'jobView' => $view,
            'jobViews' => CollectionService::JOB_VIEWS,
            'jobs' => $canAdd ? $this->collections->jobs($user, $view, $this->text($request, 'job')) : null,
            'jobCounts' => $canAdd ? $this->collections->jobCounts($user) : [],
            'jobSearch' => $canAdd ? $this->text($request, 'job') : '',
            'records' => $this->collections->records($user, $filters),
            // Printing Manager: Partially / Fully Collected cards; each counts its status with the other filters applied.
            'statusCounts' => $user->role === 'printing_manager'
                ? collect(PrintingCollection::STATUSES)->map(fn ($label, $key) => $this->collections->records($user, ['status' => $key] + $filters)->total())->all()
                : [],
            'filters' => $filters,
            'statuses' => PrintingCollection::STATUSES,
            'verticals' => $verticals,
            'printers' => $printers,
            'canAdd' => $canAdd,
            'draft' => $draft = $canAdd ? $this->collections->draftOf($user) : null,
            'draftChecklist' => $draft ? $this->collections->checklist($draft->task) : null,
            'draftCollector' => $draft ? $this->collections->collectorFor($draft->task) : null,
            'team' => $user->isPrintingTeam() ? 'Printing Team' : 'Operational Team',
            'collectors' => $this->collections->collectors($user),
        ]);
    }

    /** Operational Team: sets the default collector of one of its verticals (Employee ID and Name). */
    public function saveCollector(Request $request, string $vertical): RedirectResponse
    {
        $saved = $this->collections->saveCollector($request->user(), $vertical, $request->only(['employee_id', 'employee_name']));

        return redirect()->route('operations.collection.index')->with('printing_status', 'Collection person for '.(User::OPERATION_VERTICALS[$vertical] ?? $vertical).' saved: '.$saved->employee_name.' ('.$saved->employee_id.').');
    }

    /** Task ID, Print Job ID or Task Name: the job with its checklist, or the jobs whose name matches. */
    public function task(Request $request): JsonResponse
    {
        $found = $request->query('view') === '1'
            ? ['task' => $this->collections->printedJobToView($request->user(), $this->text($request, 'task_id')), 'matches' => collect()]
            : $this->collections->lookup($request->user(), $this->text($request, 'task_id'));
        $label = fn ($vertical) => User::OPERATION_VERTICALS[$vertical] ?? ucwords(str_replace('_', ' ', (string) $vertical));
        if (! $task = $found['task']) {
            return response()->json(['matches' => $found['matches']->map(fn ($t) => ['task_id' => $t->task_id, 'task_name' => $t->task_name, 'vertical' => $label($t->vertical)])->values()]);
        }

        return response()->json([
            'task_id' => $task->task_id, 'task_name' => $task->task_name,
            'vertical' => $label($task->vertical),
            // Collection Person of the vertical (set by the Operational Team): the entry always uses it.
            'collector' => $this->collections->collectorFor($task),
            // The Designer's extracted Print Details rows, collected or still to collect.
            'checklist' => $this->collections->checklist($task),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->collections->submit($request->user(), $this->fields($request));

        return redirect()->route('printing.collection.index');
    }

    public function update(Request $request, PrintingCollection $entry): RedirectResponse
    {
        $this->collections->edit($request->user(), $entry, $this->fields($request));

        return redirect()->route('printing.collection.index');
    }

    public function confirm(Request $request, PrintingCollection $entry): RedirectResponse
    {
        $entry = $this->collections->confirm($request->user(), $entry);

        return redirect()->route('printing.collection.index')
            ->with('printing_status', $entry->task->task_id.' is saved as '.$entry->statusLabel().' by '.$entry->employee_name.' ('.$entry->employee_id.').');
    }

    public function destroy(Request $request, PrintingCollection $entry): RedirectResponse
    {
        $this->collections->discard($request->user(), $entry);

        return redirect()->route('printing.collection.index')->with('printing_status', 'The entry was discarded. Nothing was saved.');
    }

    /** Only these come from the form; the vertical, the operator and the time never do. */
    private function fields(Request $request): array
    {
        return collect(['task_id', 'employee_name', 'employee_id', 'status'])
            ->mapWithKeys(fn ($k) => [$k => is_string($v = $request->input($k)) ? $v : null])->all()
            + ['items' => is_array($items = $request->input('items')) ? array_values($items) : null];
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }
}
