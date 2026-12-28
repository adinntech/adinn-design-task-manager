<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Everything the Designer "My Tasks" board shows, in one place. Extracted from
 * Livewire\Designer\TaskKanban::render() (and its helpers) so the web board and the mobile API are built
 * by the same code. $filters is the component's filterArray():
 * search, vertical, priority, designerId, bdId, projectNumber, period, dateFrom, dateTo, overdue.
 */
class DesignerBoardService
{
    /** Board column only (not a status): rework sent back by the Operational Team. */
    public const OPERATIONAL_REWORK = 'operational_rework';

    /** @return array<string, mixed> the variables the `livewire.designer.task-kanban` view receives (minus appliedFilters) */
    public function build(User $designer, array $filters): array
    {
        $bds = $this->relatedBds($designer);
        $board = app(DesignerHeadTaskBoardService::class)->build($filters);

        $ownTasks = $board['tasks'];
        $visibleOwnTasks = $board['visibleTasks'];
        $periodStart = $board['periodStart'];

        $periodLabel = $filters['period'] === 'custom'
            ? $periodStart->format('d M Y').' – '.$board['periodEnd']->format('d M Y')
            : $periodStart->format('M Y');

        $statuses = $board['statuses'];
        unset($statuses['decline_tasks']);
        $statuses['self_declined'] = 'Self Declined';

        // Tasks this Designer created themselves and submitted for BD confirmation — deliberately excluded from
        // the shared board query (see DesignerHeadTaskBoardService) so they only ever show here, as the first
        // Kanban columns, until the BD decides.
        // (Not on the In-house Projects Kanban: those jobs reach it only after the Designer Head approves them.)
        $inhouseBoard = ($filters['inhouse'] ?? null) === true;
        $ownPendingConfirmations = $inhouseBoard ? new Collection : DesignTask::query()
            ->with(['assigner:id,name'])
            ->whereIn('status', ['pending_bd_approval', 'bd_rejected'])
            ->where('designer_id', $designer->id)
            ->orderByDesc('created_at')
            ->get();

        if (! $inhouseBoard) {
            $statuses = [
                'pending_bd_approval' => 'Awaiting BD Approval',
                'bd_rejected' => 'Rejected by BD',
            ] + $statuses;
        }

        $tasks = $visibleOwnTasks->concat($this->selfDeclinedTasks($designer, $filters))->concat($ownPendingConfirmations);

        // Web My Tasks only: Prepare Printing File has its own column before Completed. Move to Operations now
        // completes a ticket, so the Operations column appears only while a ticket handed over under the old
        // flow is still waiting for this Designer's link. Neither is period-scoped.
        // (The mobile API board does not pass this flag, so its columns are unchanged.)
        if (! empty($filters['includeOperations'])) {
            $handover = $this->handoverTasks($designer, $filters);
            $columns = DesignTask::HANDOVER_STAGE_LABELS;
            if ($inhouseBoard) {
                // In-house: after Prepare Printing File the files go to BD (Send to BD), never to Operations.
                $columns = [DesignTask::STATUS_PREPARE_PRINTING_FILE => $columns[DesignTask::STATUS_PREPARE_PRINTING_FILE], DesignTask::STATUS_INHOUSE_PRINT_REVIEW => 'Sent to BD (Review)'];
            } elseif (! isset($filters['inhouse'])) {
                // Main Kanban with In-house jobs: their Sent to BD (Review) stage follows Prepare Printing File.
                $columns = array_slice($columns, 0, 1, true) + [DesignTask::STATUS_INHOUSE_PRINT_REVIEW => 'Sent to BD (Review)'] + array_slice($columns, 1, null, true);
            }
            unset($columns[DesignTask::STATUS_OPERATION_REWORK_REVIEW]); // placed next to Operation Rework below
            if (! $handover->contains('status', DesignTask::STATUS_OPERATIONS)) {
                unset($columns[DesignTask::STATUS_OPERATIONS]);
            }
            $statuses = $this->withHandoverColumns($statuses, $columns);
            // Rework is shown in two columns: rework asked by the BD, and corrections sent by the Operational
            // Team (status rework with operations_status correction_required). The status itself is unchanged.
            // In-house never involves Operations: only BD Rework, which also holds print files BD sent back.
            $statuses = $this->withReworkColumns($statuses, ! $inhouseBoard, $handover->contains('status', DesignTask::STATUS_OPERATION_REWORK_REVIEW));
            // The shared board query is period-scoped and already returns some Operations tickets; replace them
            // with the always-visible set so each ticket appears exactly once.
            $tasks = $tasks->reject(fn (DesignTask $t) => array_key_exists($t->status, DesignTask::HANDOVER_STAGE_LABELS) || in_array($t->status, [DesignTask::STATUS_INHOUSE_PRINT_REVIEW, DesignTask::STATUS_INHOUSE_PRINT_REWORK], true))
                ->concat($handover);
        }

        return [
            'statuses' => $statuses,
            'tasks' => $tasks,
            'splitLogRows' => $board['splitLogRows'],
            'splitBoardRows' => $board['splitBoardRows'],
            'taskTags' => $this->buildTaskTags($designer, $tasks),
            'bds' => $bds,
            'periodLabel' => $periodLabel,
            'activeBreakdown' => $board['activeBreakdown'],
            'stats' => [
                'total' => $ownTasks->count() + $ownPendingConfirmations->count(),
                'active' => $ownTasks->whereNotIn('status', ['completed'])->count(),
                'waiting' => $ownTasks->where('status', 'waiting_confirmation')->count(),
                'completed' => $ownTasks->where('status', 'completed')->count(),
            ],
        ];
    }

    /**
     * "Rework" becomes "BD Rework", followed by "Operation Rework" (unless $operational is false) and, only while a
     * corrected ticket is with BD, a read-only "Operation Rework Review".
     */
    private function withReworkColumns(array $statuses, bool $operational = true, bool $withBd = false): array
    {
        $result = [];
        foreach ($statuses as $key => $label) {
            $result[$key] = $key === 'rework' ? 'BD Rework' : $label;
            if ($key === 'rework' && $operational) {
                $result[self::OPERATIONAL_REWORK] = 'Operation Rework';
                if ($withBd) {
                    $result[DesignTask::STATUS_OPERATION_REWORK_REVIEW] = 'Operation Rework Review (BD)';
                }
            }
        }

        return $result;
    }

    /** Inserts the handover-stage columns immediately before Completed. */
    private function withHandoverColumns(array $statuses, array $columns): array
    {
        $result = [];

        foreach ($statuses as $key => $label) {
            if ($key === 'completed') {
                $result += $columns;
            }
            $result[$key] = $label;
        }

        return $result + $columns;
    }

    /** This Designer's own tickets in Prepare Printing File or still with Operations. */
    private function handoverTasks(User $designer, array $filters): Collection
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $vertical = (string) ($filters['vertical'] ?? '');
        $priority = (string) ($filters['priority'] ?? '');
        $bdId = (string) ($filters['bdId'] ?? '');

        return DesignTask::query()
            ->with(['assigner:id,name'])
            ->where('designer_id', $designer->id)
            ->where(fn ($q) => $q->where('status', DesignTask::STATUS_PREPARE_PRINTING_FILE)->orWhere(fn ($w) => $w->inOperations())
                ->orWhereIn('status', [DesignTask::STATUS_INHOUSE_PRINT_REVIEW, DesignTask::STATUS_INHOUSE_PRINT_REWORK, DesignTask::STATUS_OPERATION_REWORK_REVIEW]))
            ->when(isset($filters['inhouse']), fn ($q) => $filters['inhouse'] ? $q->managedInhouse() : $q->notManagedInhouse())
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('task_id', 'like', "%{$search}%")
                ->orWhere('task_name', 'like', "%{$search}%")->orWhere('party_name', 'like', "%{$search}%")))
            ->when($vertical !== '', fn ($q) => $q->where('vertical', $vertical))
            ->when(! in_array($priority, ['', 'overdue'], true), fn ($q) => $q->where('priority', $priority))
            ->when($bdId !== '', fn ($q) => $q->where('assigned_by', $bdId))
            ->orderByDesc('operations_handed_over_at')
            ->get();
    }

    /**
     * Tasks this Designer declined that Designer Head approved for reassignment. Shown as a read-only
     * "Self Declined" column; the real designer_id no longer points at this Designer, so status is
     * overridden in-memory only.
     */
    public function selfDeclinedTasks(User $designer, array $filters): Collection
    {
        $search = (string) ($filters['search'] ?? '');
        $vertical = (string) ($filters['vertical'] ?? '');
        $priority = (string) ($filters['priority'] ?? '');
        $bdId = (string) ($filters['bdId'] ?? '');

        return DesignTask::query()
            ->with(['designer:id,name'])
            ->where('designer_id', '!=', $designer->id)
            ->whereHas('requests', function ($query) use ($designer) {
                $query->where('request_type', 'decline')
                    ->where('requested_by', $designer->id)
                    ->where('overall_status', 'approved');
            })
            ->when($search !== '', function ($query) use ($search) {
                $term = '%'.trim($search).'%';

                $query->where(function ($query) use ($term) {
                    $query->where('task_id', 'like', $term)
                        ->orWhere('task_name', 'like', $term)
                        ->orWhere('party_name', 'like', $term)
                        ->orWhere('vertical', 'like', $term)
                        ->orWhere('task_nature', 'like', $term)
                        ->orWhereHas('designer', fn ($designerQuery) => $designerQuery->where('name', 'like', $term))
                        ->orWhereHas('assigner', fn ($assignerQuery) => $assignerQuery->where('name', 'like', $term));
                });
            })
            ->when($vertical !== '', fn ($query) => $query->where('vertical', $vertical))
            ->when(! in_array($priority, ['', 'overdue'], true), fn ($query) => $query->where('priority', $priority))
            ->when($bdId !== '', fn ($query) => $query->where('assigned_by', $bdId))
            ->orderBy('due_at')
            ->get()
            ->each(fn (DesignTask $task) => $task->status = 'self_declined');
    }

    /**
     * One compact request-status badge per visible card, from the latest Decline / Split / Swap / status-change
     * request, so the card stays clean while still showing where the request stands.
     *
     * @return SupportCollection<int, array<int, array<string, string>>> keyed by task id
     */
    public function buildTaskTags(User $designer, Collection|SupportCollection $tasks): SupportCollection
    {
        if ($tasks->isEmpty()) {
            return collect();
        }

        $requests = DesignTaskRequest::query()
            ->whereIn('design_task_id', $tasks->pluck('id'))
            ->whereIn('request_type', ['decline', 'split', 'swap', 'status_change'])
            ->latest('created_at')
            ->get()
            ->groupBy('design_task_id');

        return $tasks->mapWithKeys(function (DesignTask $task) use ($requests, $designer) {
            if (data_get($task->requirements, '_split_from_task_id')) {
                return [$task->id => [[
                    'key' => 'latest-request',
                    'label' => 'Split Task',
                    'class' => 'task-request-status task-request-approved',
                ]]];
            }

            $latestRequest = $requests->get($task->id, collect())->first();

            if (! $latestRequest) {
                return [$task->id => []];
            }

            if ($latestRequest->request_type === 'split' && $latestRequest->overall_status === 'approved') {
                return [$task->id => [[
                    'key' => 'latest-request',
                    'label' => 'Split Task',
                    'class' => 'task-request-status task-request-approved',
                ]]];
            }

            $isPending = in_array(
                $latestRequest->overall_status,
                ['pending_approval', 'pending_designer_head', 'pending_admin'],
                true
            );

            if ($latestRequest->request_type === 'status_change' && $isPending) {
                return [$task->id => [[
                    'key' => 'latest-request',
                    'label' => '⏳ Approval Pending',
                    'title' => 'Waiting for Status Change Approval',
                    'class' => 'task-request-status task-request-pending',
                ]]];
            }

            $typeLabel = match ($latestRequest->request_type) {
                'split' => 'Split',
                'swap' => 'Swap',
                'decline' => 'Decline',
                'status_change' => 'Status Change',
                default => 'Request',
            };

            $isDecline = $latestRequest->request_type === 'decline';

            if ($isDecline && $latestRequest->overall_status === 'approved' && (int) $latestRequest->requested_by !== (int) $designer->id) {
                return [
                    $task->id => [[
                        'key' => 'latest-request',
                        'label' => 'Transferred',
                        'class' => 'task-request-status task-request-approved',
                    ]],
                ];
            }

            $statusLabel = $isPending
                ? 'Pending'
                : ($latestRequest->overall_status === 'approved' ? 'Approved' : ($isDecline ? 'Rejected' : 'Declined'));

            $statusClass = $isPending
                ? 'task-request-pending'
                : ($latestRequest->overall_status === 'approved'
                    ? 'task-request-approved'
                    : 'task-request-declined');

            $separator = ($isDecline && ! $isPending) ? ' ' : ' · ';

            return [
                $task->id => [[
                    'key' => 'latest-request',
                    'label' => $typeLabel.$separator.$statusLabel,
                    'class' => 'task-request-status '.$statusClass,
                ]],
            ];
        });
    }

    /**
     * BD users who actually assigned/own a task related to this Designer — currently assigned to them, or
     * self-declined away from them — never the full BD user list.
     */
    public function relatedBds(User $designer): SupportCollection
    {
        return User::query()
            ->where('role', 'bd')
            ->where('is_active', true)
            ->where(function ($query) use ($designer) {
                $query->whereHas('createdTasks', fn ($q) => $q->where('designer_id', $designer->id))
                    ->orWhereHas('createdTasks', function ($q) use ($designer) {
                        $q->whereHas('requests', function ($requestQuery) use ($designer) {
                            $requestQuery->where('request_type', 'decline')
                                ->where('requested_by', $designer->id)
                                ->where('overall_status', 'approved');
                        });
                    });
            })
            ->orderBy('name')
            ->get(['id', 'name']);
    }
}
