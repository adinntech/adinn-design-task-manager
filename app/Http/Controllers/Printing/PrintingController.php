<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Operations\PrintQueueService;
use App\Services\Printing\MachineCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Printing Team lists. Rows come from PrintQueueService (the jobs Operations approved). A job is in
 * exactly one place: Incoming Jobs until its route is confirmed, then Printing Jobs (a machine is
 * allocated) or Outsource Jobs. Outsource jobs of Operations are in Outsource Jobs from the start.
 */
class PrintingController extends Controller
{
    public function __construct(private readonly PrintQueueService $queue) {}

    public function home(Request $request): RedirectResponse
    {
        return redirect()->route($request->user()->role === 'printer' ? 'printing.jobs.index' : 'printing.incoming.index');
    }

    public function incoming(Request $request): View
    {
        // In-house jobs waiting for a machine only; Outsource jobs are on the Outsource Jobs page.
        $waiting = $this->rows($request->user(), $this->text($request, 'search'))->filter(fn ($r) => $r['method'] === 'In-house' && $r['allocation'] === null);

        $media = $this->pick($request, 'media', $waiting->pluck('media_type_label')->filter()->unique()->all());

        return view('printing.incoming', [
            'rows' => $waiting->when($media, fn ($c) => $c->where('media_type_label', $media))
                ->sortByDesc('approved_ts')->values()->all(),
            'medias' => $waiting->pluck('media_type_label')->filter()->unique()->sort()->values()->all(),
            'filters' => ['search' => $this->text($request, 'search'), 'media' => $media],
        ]);
    }

    /** In-house jobs with a machine. The operators see the same jobs; printed ones are in their history. */
    public function jobs(Request $request): View
    {
        $rows = $this->rows($request->user(), $this->text($request, 'search'))->filter(fn ($r) => $r['allocation'] !== null);
        $statuses = array_keys(PrintingAllocation::STATUSES);
        $operator = $request->user()->role === 'printer';
        if ($operator) {
            $statuses = PrintingAllocation::OPEN;
        }
        // Printing Operators: also the jobs completed with some Print Details artworks not printed.
        $partial = $operator ? $this->partiallyPrinted($rows) : collect();
        $choices = $operator ? [...$statuses, 'partial'] : $statuses;
        $status = $this->pick($request, 'status', $choices);
        $machine = $this->pick($request, 'machine', array_keys(MachineCatalog::names()));
        $counts = $rows->countBy(fn ($r) => $r['allocation']->stage())->put('partial', $partial->count());

        // Without a status filter: every status of the role (operators: still to print), the one printing now first.
        $order = ['printing' => 0, 'stopped' => 1, 'ready' => 2, 'completed' => 3, 'collected' => 4];
        // A paused job handed over at the end of a shift: the printer it went to sees it first.
        $handovers = $this->handovers($rows);
        $me = $request->user()->id;
        $rows = $rows->map(fn ($r) => $r + ['handover' => $handovers->get($r['id']), 'partial' => $partial->get($r['id'])]);

        return view('printing.jobs', [
            'rows' => $rows->filter(fn ($r) => match ($status) {
                'partial' => $r['partial'] !== null,
                '' => in_array($r['allocation']->stage(), $statuses, true),
                default => $r['allocation']->stage() === $status,
            })
                ->when($machine, fn ($c) => $c->filter(fn ($r) => $r['allocation']->machine === $machine))
                ->sortBy(fn ($r) => [($r['handover']['to_id'] ?? null) === $me ? 0 : 1, $order[$r['allocation']->status] ?? 9, $r['deadline_at']?->getTimestamp() ?? PHP_INT_MAX])->values()->all(),
            'me' => $me,
            'counts' => collect($choices)->mapWithKeys(fn ($s) => [$s => $counts->get($s, 0)])->all(),
            'statuses' => array_intersect_key(PrintingAllocation::STATUSES, array_flip($statuses))
                + ($operator ? ['partial' => ['label' => 'Partially Printed', 'tone' => 'rework']] : []),
            'machines' => MachineCatalog::names(),
            'filters' => ['search' => $this->text($request, 'search'), 'status' => $status, 'machine' => $machine],
        ]);
    }

    /**
     * Completed jobs where the Printing Operator ticked fewer Print Details artworks than the job has, by task id.
     * Read from the completion event that ticking writes ("Artworks 01, 02 (2 of 4), ..."), so jobs
     * completed by quantity, before the tick list, are never counted.
     *
     * @return Collection<int, array{printed: int, total: int}>
     */
    private function partiallyPrinted(Collection $rows): Collection
    {
        $done = $rows->filter(fn ($r) => $r['allocation']->status === 'completed')->pluck('id');
        if ($done->isEmpty()) {
            return collect();
        }

        return PrintingEvent::query()->whereIn('design_task_id', $done)->where('action', 'completed')->where('new_value', 'like', 'Artworks %')
            ->orderBy('id')->get(['design_task_id', 'new_value'])->keyBy('design_task_id') // the latest completion of each job
            ->map(fn ($e) => preg_match('/\((\d+) of (\d+)\)/', (string) $e->new_value, $m) ? ['printed' => (int) $m[1], 'total' => (int) $m[2]] : null)
            ->filter(fn ($p) => $p !== null && $p['printed'] < $p['total']);
    }

    /**
     * Paused jobs whose last pause handed them to another Printing Operator (shift over), by task id.
     *
     * @return Collection<int, array{to_id: int, to: ?string, by: ?string, reason: ?string}>
     */
    private function handovers(Collection $rows): Collection
    {
        $paused = $rows->filter(fn ($r) => $r['allocation']->status === 'stopped')->pluck('id');
        if ($paused->isEmpty()) {
            return collect();
        }
        $last = PrintingEvent::query()->whereIn('design_task_id', $paused)->where('action', 'stopped')->orderBy('created_at')->orderBy('id')->get()->keyBy('design_task_id');
        $names = User::query()->whereIn('id', $last->map->handedOverTo()->filter()->unique())->pluck('name', 'id');

        return $last->filter(fn (PrintingEvent $e) => $e->handedOverTo() !== null)
            ->map(fn (PrintingEvent $e) => ['to_id' => $e->handedOverTo(), 'to' => $names[$e->handedOverTo()] ?? null, 'by' => $e->user_name, 'reason' => $e->reason]);
    }

    /** Two tabs: jobs Operations marked Outsource, and jobs the Printing Manager moved to Outsource. */
    public function outsource(Request $request): View
    {
        $search = $this->text($request, 'search');
        $rows = $this->rows($request->user(), $search)->where('method', 'Outsource');
        $moved = PrintingEvent::query()->whereIn('design_task_id', $rows->pluck('id'))->where('action', 'route_changed')->get()->keyBy('design_task_id');
        $tab = $request->query('tab') === 'printing' ? 'printing' : 'operations';
        [$printing, $operations] = $rows->map(fn ($r) => $r + ['moved' => $moved->get($r['id'])])->partition(fn ($r) => $r['moved'] !== null);

        return view('printing.outsource', [
            'tab' => $tab,
            'rows' => ($tab === 'printing' ? $printing : $operations)->sortByDesc(fn ($r) => $r['moved']?->created_at->getTimestamp() ?? $r['approved_ts'])->values()->all(),
            'counts' => ['operations' => $operations->count(), 'printing' => $printing->count()],
            'filters' => ['search' => $search],
        ]);
    }

    /** Approved jobs the user may see, each with its machine allocation (or null). */
    private function rows(User $user, string $search): Collection
    {
        $rows = collect($this->queue->collection($user, $search !== '' ? ['search' => $search] : [])['rows']);
        $allocations = $this->queue->allocations($rows->map(fn ($r) => (new DesignTask)->forceFill(['id' => $r['id']])));

        return $rows->map(fn ($r) => $r + ['allocation' => $allocations->get($r['id'])]);
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }

    private function pick(Request $request, string $key, array $allowed): string
    {
        $value = $this->text($request, $key);

        return in_array($value, $allowed, true) ? $value : '';
    }
}
