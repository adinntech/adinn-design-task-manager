<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Collection entries: one table for the Printer Operators (they make entries and see their own), the
 * Printing Manager (sees every confirmed entry) and the Operational Team (sees the confirmed entries of
 * its verticals). Nobody but the operator who made an entry can touch it, and only before it is confirmed:
 * Submit saves it, Edit is allowed once, Confirm locks it and records the server time.
 */
class CollectionService
{
    public function __construct(
        private readonly IncomingSubmissionService $submissions,
        private readonly PrintingNotifier $notifier,
    ) {}

    /** The printed job with this Task ID (or Print Job ID), if it can still be collected. */
    public function printedJob(User $user, ?string $reference): DesignTask
    {
        $this->authorize($user);
        $reference = trim((string) $reference);
        if ($reference === '' || mb_strlen($reference) > 60) {
            $this->fail('task_id', 'Enter the Task ID.');
        }
        $task = $this->submissions->scopeFor($user)->where(fn ($q) => $q->where('task_id', $reference)->orWhere('print_id', $reference))->first();
        if (! $task) {
            $this->fail('task_id', 'No printing job has this Task ID. Check it and try again.');
        }
        $this->assertCollectable($task, PrintingAllocation::query()->live()->where('design_task_id', $task->id)->first());

        return $task;
    }

    /** This operator's entry that is submitted but not confirmed yet, if any. */
    public function draftOf(User $user): ?PrintingCollection
    {
        return PrintingCollection::query()->with('task:id,task_id,task_name,vertical')->where('recorded_by', $user->id)->whereNull('confirmed_at')->latest('id')->first();
    }

    /** Submit: the entry is saved for this operator, to be confirmed (or edited once) next. */
    public function submit(User $user, array $input): PrintingCollection
    {
        $this->authorize($user);
        if ($this->draftOf($user)) {
            $this->fail('task_id', 'Confirm or discard the entry you already submitted before adding another one.');
        }
        [$task, $fields] = $this->checked($user, $input);

        return PrintingCollection::query()->create($fields + [
            'design_task_id' => $task->id, 'vertical' => $task->vertical,
            'recorded_by' => $user->id, 'recorded_by_name' => $user->name, 'edit_count' => 0,
        ]);
    }

    /** Edit: allowed once, before the entry is confirmed. */
    public function edit(User $user, PrintingCollection $entry, array $input): PrintingCollection
    {
        $this->authorize($user);

        return DB::transaction(function () use ($user, $entry, $input) {
            // Whose entry, and whether it is still open, is checked before anything that was typed.
            $locked = $this->ownDraft($user, $entry);
            if ($locked->edit_count > 0) {
                $this->fail('entry', 'This entry was already edited once. Confirm it, or discard it and add a new entry.');
            }
            [$task, $fields] = $this->checked($user, $input);
            $locked->update($fields + ['design_task_id' => $task->id, 'vertical' => $task->vertical, 'edit_count' => 1]);

            return $locked;
        });
    }

    /** Confirm: the entry is locked for good. The job is checked again and the time is the server's. */
    public function confirm(User $user, PrintingCollection $entry): PrintingCollection
    {
        $this->authorize($user);
        $confirmed = DB::transaction(function () use ($user, $entry) {
            $draft = $this->ownDraft($user, $entry);
            $allocation = PrintingAllocation::query()->live()->where('design_task_id', $draft->design_task_id)->lockForUpdate()->first();
            $task = $draft->task()->firstOrFail();
            $this->assertCollectable($task, $allocation); // under the lock: no other entry can complete it meanwhile
            $draft->update(['confirmed_at' => $now = now(), 'collected_at' => $now]);
            PrintingEvent::query()->create([
                'design_task_id' => $task->id, 'print_id' => IncomingSubmissionService::printIdOf($task), 'task_ref' => $task->task_id,
                'action' => 'collected', 'machine' => $allocation->machine, 'user_id' => $user->id, 'user_name' => $user->name, 'user_role' => $user->role,
                'previous_value' => 'Printed', 'new_value' => $draft->statusLabel().' by '.$draft->employee_name.' ('.$draft->employee_id.')', 'created_at' => $now,
            ]);

            return $draft;
        });
        $this->notifier->collected($confirmed->task, $user, $confirmed);

        return $confirmed;
    }

    /** Discard: only an entry that is not confirmed, by the operator who made it. */
    public function discard(User $user, PrintingCollection $entry): void
    {
        $this->authorize($user);
        DB::transaction(fn () => $this->ownDraft($user, $entry)->delete());
    }

    /**
     * Confirmed entries this user may see: an operator only their own, an Operations Executive only those
     * of their verticals, the Printing Manager and the Operations Head all of them.
     *
     * @param  array{search: string, date: string, status: string, vertical: string, printer: string}  $filters
     */
    public function records(User $user, array $filters): LengthAwarePaginator
    {
        $like = '%'.addcslashes($filters['search'], '%_\\').'%';

        return $this->visibleTo($user)->with('task:id,task_id,task_name')
            ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($w) => $w->where('employee_name', 'like', $like)->orWhere('employee_id', 'like', $like)
                ->orWhereHas('task', fn ($t) => $t->where('task_id', 'like', $like)->orWhere('task_name', 'like', $like))))
            ->when($filters['date'] !== '', fn ($q) => $q->whereBetween('collected_at', [$filters['date'].' 00:00:00', $filters['date'].' 23:59:59']))
            ->when($filters['status'] !== '', fn ($q) => $q->where('status', $filters['status']))
            ->when($filters['vertical'] !== '', fn ($q) => $q->where('vertical', $filters['vertical']))
            ->when($filters['printer'] !== '' && $user->role !== 'printer', fn ($q) => $q->where('recorded_by', (int) $filters['printer']))
            ->orderByDesc('collected_at')->orderByDesc('id')->paginate(25)->withQueryString();
    }

    /** Verticals this user can filter by. @return array<string, string> */
    public function verticals(User $user): array
    {
        return match ($user->role) {
            'operations' => $user->operationVerticalOptions(),
            'printing_manager', 'operations_head' => User::OPERATION_VERTICALS,
            default => [],
        };
    }

    /** Operators who made entries, for the Printing Manager's filter. @return Collection<int, string> */
    public function printers(User $user): Collection
    {
        return $user->role === 'printer' ? collect() : $this->visibleTo($user)->whereNotNull('recorded_by')
            ->orderBy('recorded_by_name')->pluck('recorded_by_name', 'recorded_by');
    }

    private function visibleTo(User $user): Builder
    {
        $query = PrintingCollection::query()->confirmed();

        return match ($user->role) {
            'printer' => $query->where('recorded_by', $user->id),
            'operations' => $query->whereIn('vertical', $user->assignedOperationVerticals() ?: ['']),
            'printing_manager', 'operations_head' => $query,
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** @return array{0: DesignTask, 1: array{employee_name: string, employee_id: string, status: string}} */
    private function checked(User $user, array $input): array
    {
        $data = Validator::make(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $input), [
            'task_id' => ['required', 'string', 'max:60'],
            'employee_name' => ['required', 'string', 'max:120'],
            'employee_id' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\/._ ]*$/'],
            'status' => ['required', Rule::in(array_keys(PrintingCollection::STATUSES))],
        ], [
            'task_id.required' => 'Enter the Task ID.',
            'employee_name.required' => 'Enter the Employee Name.',
            'employee_id.required' => 'Enter the Employee ID.',
            'employee_id.regex' => 'The Employee ID can have letters, numbers, - / . and _ only.',
            'status.required' => 'Select the Collection Status.',
            'status.in' => 'Select Partially Collected or Fully Collected.',
        ])->validate();

        return [$this->printedJob($user, $data['task_id']), [
            'employee_name' => preg_replace('/\s+/u', ' ', $data['employee_name']),
            'employee_id' => $data['employee_id'],
            'status' => $data['status'],
        ]];
    }

    /** The entry, locked, if it is this operator's and not confirmed yet. */
    private function ownDraft(User $user, PrintingCollection $entry): PrintingCollection
    {
        $locked = PrintingCollection::query()->lockForUpdate()->find($entry->id);
        if (! $locked || (int) $locked->recorded_by !== (int) $user->id) {
            throw new AuthorizationException('This is not your collection entry.');
        }
        if ($locked->isConfirmed()) {
            $this->fail('entry', 'This entry is confirmed and cannot be changed.');
        }

        return $locked;
    }

    private function assertCollectable(DesignTask $task, ?PrintingAllocation $allocation): void
    {
        $full = PrintingCollection::query()->confirmed()->where('design_task_id', $task->id)->where('status', 'full')->first();
        if ($full) {
            $this->fail('task_id', $task->task_id.' is already Fully Collected ('.$full->employee_name.', '.$full->collected_at->format('d M Y, h:i A').').');
        }
        if ($block = $task->headControlBlock()) {
            $this->fail('task_id', $task->task_id.': '.$block);
        }
        if ($allocation?->status !== 'completed') {
            $this->fail('task_id', $task->task_id.' is not printed yet. Its status is '.($allocation?->statusLabel() ?? 'Awaiting Machine').'.');
        }
    }

    private function authorize(User $user): void
    {
        if ($user->role !== 'printer' || ! $user->is_active) {
            throw new AuthorizationException('Only a Printer Operator can make collection entries.');
        }
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
