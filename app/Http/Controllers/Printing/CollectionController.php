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
 * Collection: the Printer Operators make entries and see their own (Collection); the Printing Manager and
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

        return view('printing.collections', [
            'records' => $this->collections->records($user, $filters),
            'filters' => $filters,
            'statuses' => PrintingCollection::STATUSES,
            'verticals' => $verticals,
            'printers' => $printers,
            'canAdd' => $canAdd,
            'draft' => $canAdd ? $this->collections->draftOf($user) : null,
            'team' => $user->isPrintingTeam() ? 'Printing Team' : 'Operational Team',
        ]);
    }

    public function task(Request $request): JsonResponse
    {
        $task = $this->collections->printedJob($request->user(), $this->text($request, 'task_id'));

        return response()->json([
            'task_id' => $task->task_id, 'task_name' => $task->task_name,
            'vertical' => User::OPERATION_VERTICALS[$task->vertical] ?? ucwords(str_replace('_', ' ', (string) $task->vertical)),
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

    /** Only these four come from the form; the vertical, the operator and the time never do. */
    private function fields(Request $request): array
    {
        return collect(['task_id', 'employee_name', 'employee_id', 'status'])
            ->mapWithKeys(fn ($k) => [$k => is_string($v = $request->input($k)) ? $v : null])->all();
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }
}
