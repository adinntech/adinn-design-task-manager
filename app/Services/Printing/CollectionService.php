<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\OperationsVerticalCollector;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use App\Support\Printing\PrintingVoice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Collection entries: one table for the Printing Operators (they make entries and see their own), the
 * Printing Manager (sees every confirmed entry) and the Operational Team (sees the confirmed entries of
 * its verticals). Nobody but the operator who made an entry can touch it, and only before it is confirmed:
 * Submit saves it, Edit is allowed until it is confirmed, Confirm locks it and records the server time.
 *
 * Checklist: a job whose Designer extracted Print Details rows (design_tasks.print_detail_rows) is
 * collected item by item. The operator ticks the rows that were collected; every row collected means
 * Fully Collected, otherwise Partially Collected (worked out here, never typed). Rows collected by a
 * confirmed entry stay collected; the next entry can only tick the remaining ones. A job without rows
 * keeps the manual Partially / Fully Collected choice.
 *
 * Collection Person: when the Operational Team set one for the job's vertical, the entry always takes
 * that Employee Name and ID (on Submit, and again on Confirm, so a change by Operations is followed).
 */
class CollectionService
{
    public function __construct(
        private readonly IncomingSubmissionService $submissions,
        private readonly PrintingNotifier $notifier,
    ) {}

    public const JOB_VIEWS = ['printed' => 'Printed', 'partial' => 'Partially Collected', 'full' => 'Fully Collected'];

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
            $this->fail('task_id', 'No printing job has this Task ID or Task Name. Check it and try again.');
        }
        $this->assertCollectable($task, PrintingAllocation::query()->live()->where('design_task_id', $task->id)->first());

        return $task;
    }

    /**
     * Lookup by Task ID / Print Job ID, or else by Task Name among the jobs still to be collected.
     * One match: that job. Several: the matches, for the operator to pick one.
     *
     * @return array{task: ?DesignTask, matches: Collection<int, DesignTask>}
     */
    public function lookup(User $user, ?string $reference): array
    {
        $this->authorize($user);
        $reference = trim((string) $reference);
        if ($reference === '' || mb_strlen($reference) > 60) {
            $this->fail('task_id', 'Enter the Task ID.');
        }
        $exact = $this->submissions->scopeFor($user)->where(fn ($q) => $q->where('task_id', $reference)->orWhere('print_id', $reference))->exists();
        if ($exact || mb_strlen($reference) < 3) {
            return ['task' => $this->printedJob($user, $reference), 'matches' => collect()];
        }
        $like = '%'.addcslashes($reference, '%_\\').'%';
        $matches = $this->jobsQuery($user, 'printed')->where('task_name', 'like', $like)->orderBy('task_name')->limit(8)->get(['id', 'task_id', 'task_name', 'vertical']);
        if ($matches->count() === 1) {
            return ['task' => $this->printedJob($user, $matches->first()->task_id), 'matches' => collect()];
        }
        if ($matches->isEmpty()) {
            $this->fail('task_id', 'No printing job has this Task ID or Task Name. Check it and try again.');
        }

        return ['task' => null, 'matches' => $matches];
    }

    /** A printed job this operator can see, collectable or not (to show the items of a Fully Collected job). */
    public function printedJobToView(User $user, ?string $reference): DesignTask
    {
        $this->authorize($user);
        $reference = trim((string) $reference);
        $task = $reference === '' ? null : $this->jobsQuery($user, 'all')->where(fn ($q) => $q->where('task_id', $reference)->orWhere('print_id', $reference))->first();

        return $task ?? $this->fail('task_id', 'No printing job has this Task ID or Task Name. Check it and try again.');
    }

    /**
     * The checklist of a job: its Print Details rows, each with the confirmed entry that collected it.
     *
     * @return array{items: array<int, array{row: int, file_name: string, print_type: string, size: string, sq_ft: ?float, section: string, collected: bool, collected_at: ?string, collected_by: ?string}>, total: int, collected: int, stage: string, stage_label: string}
     */
    public function checklist(DesignTask $task): array
    {
        $entries = PrintingCollection::query()->confirmed()->where('design_task_id', $task->id)->orderBy('collected_at')->orderBy('id')->get();
        $by = [];
        $remarks = [];
        foreach ($entries as $entry) {
            foreach ((array) $entry->collected_items as $item) {
                if (isset($item['row'])) {
                    $by[(int) $item['row']] ??= $entry;
                    $remarks[(int) $item['row']] ??= $item['remark'] ?? null;
                }
            }
        }
        $items = [];
        foreach (array_values(self::rowsOf($task)) as $i => $row) {
            $w = $row['width'] ?? null;
            $h = $row['height'] ?? null;
            $done = $by[$i] ?? null;
            $items[] = [
                'row' => $i,
                'file_name' => trim((string) ($row['file_name'] ?? '')) ?: 'Item '.($i + 1),
                'print_type' => trim((string) ($row['print_type'] ?? '')),
                'size' => is_numeric($w) && is_numeric($h) ? rtrim(rtrim(number_format((float) $w, 2), '0'), '.').' × '.rtrim(rtrim(number_format((float) $h, 2), '0'), '.') : '',
                'sq_ft' => is_numeric($row['sq_ft'] ?? null) ? round((float) $row['sq_ft'], 2) : null,
                'section' => trim((string) ($row['section'] ?? '')),
                'collected' => $done !== null,
                'collected_at' => $done?->collected_at?->format('d M Y, h:i A'),
                'collected_by' => $done?->employee_name,
                'collected_by_id' => $done?->employee_id,
                'remark' => $remarks[$i] ?? null,
            ];
        }
        $stage = $entries->contains('status', 'full') ? 'full' : ($entries->isNotEmpty() ? 'partial' : 'printed');

        return [
            'items' => $items, 'total' => count($items), 'collected' => count($by),
            'stage' => $stage, 'stage_label' => $stage === 'printed' ? 'Not collected yet' : PrintingCollection::STATUSES[$stage],
        ];
    }

    /** The Print Details rows of a job (the Designer's extracted printing file names). */
    public static function rowsOf(DesignTask $task): array
    {
        return array_values(array_filter((array) ($task->print_detail_rows ?? []), 'is_array'));
    }

    /**
     * Printing Operator's job lists: printed and not Fully Collected yet (partially collected ones too),
     * Partially Collected, or Fully Collected.
     */
    public function jobs(User $user, string $view, string $search = ''): LengthAwarePaginator
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return $this->jobsQuery($user, $view)
            ->with(['printingAllocations' => fn ($q) => $q->live()->latest('id'), 'printingCollections' => fn ($q) => $q->confirmed()->orderBy('collected_at')])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('task_id', 'like', $like)->orWhere('print_id', 'like', $like)->orWhere('task_name', 'like', $like)))
            ->orderByDesc(PrintingAllocation::query()->select('completed_at')->whereColumn('design_task_id', 'design_tasks.id')->live()->latest('id')->limit(1))
            ->orderByDesc('id')->paginate(15, ['*'], 'jobs_page')->withQueryString();
    }

    /** @return array{printed: int, partial: int, full: int} */
    public function jobCounts(User $user): array
    {
        return collect(array_keys(self::JOB_VIEWS))->mapWithKeys(fn ($v) => [$v => $this->jobsQuery($user, $v)->count()])->all();
    }

    private function jobsQuery(User $user, string $view): Builder
    {
        $printed = fn ($q) => $q->live()->where('status', 'completed');
        $full = fn ($q) => $q->confirmed()->where('status', 'full');

        return $this->submissions->scopeFor($user)->whereHas('printingAllocations', $printed)
            ->when($view === 'printed', fn ($q) => $q->whereDoesntHave('printingCollections', $full))
            ->when($view === 'partial', fn ($q) => $q->whereDoesntHave('printingCollections', $full)->whereHas('printingCollections', fn ($c) => $c->confirmed()))
            ->when($view === 'full', fn ($q) => $q->whereHas('printingCollections', $full));
    }

    /** This operator's entry that is submitted but not confirmed yet, if any. */
    public function draftOf(User $user): ?PrintingCollection
    {
        return PrintingCollection::query()->with('task:id,task_id,task_name,vertical,print_detail_rows')->where('recorded_by', $user->id)->whereNull('confirmed_at')->latest('id')->first();
    }

    /** Submit: the entry is saved for this operator, to be confirmed (or edited) next. */
    public function submit(User $user, array $input): PrintingCollection
    {
        $this->authorize($user);
        if ($this->draftOf($user)) {
            $this->fail('task_id', 'Confirm or discard the entry you already submitted before adding another one.');
        }
        [$task, $fields, $voice] = $this->checked($user, $input);
        $stored = $voice ? PrintingVoice::store($voice, 'handover/'.$task->task_id) : null;
        try {
            return PrintingCollection::query()->create($fields + ($stored ?? []) + [
                'design_task_id' => $task->id, 'vertical' => $task->vertical,
                'recorded_by' => $user->id, 'recorded_by_name' => $user->name, 'edit_count' => 0,
            ]);
        } catch (\Throwable $e) {
            PrintingVoice::forget($stored);
            throw $e;
        }
    }

    /** Edit: allowed any number of times until the entry is confirmed (edit_count counts the edits). */
    public function edit(User $user, PrintingCollection $entry, array $input): PrintingCollection
    {
        $this->authorize($user);

        $stored = null;
        try {
            return DB::transaction(function () use ($user, $entry, $input, &$stored) {
                // Whose entry, and whether it is still open, is checked before anything that was typed.
                $locked = $this->ownDraft($user, $entry);
                [$task, $fields, $voice] = $this->checked($user, $input);
                // Voice note: a new recording replaces the earlier one, "remove" clears it, otherwise it is kept.
                // The earlier file itself is left on the disk (files are never deleted).
                $stored = $voice ? PrintingVoice::store($voice, 'handover/'.$task->task_id) : null;
                $voiceFields = $stored ?? (! empty($input['voice_remove']) ? ['voice_path' => null, 'voice_mime' => null, 'voice_size' => null] : []);
                $locked->update($fields + $voiceFields + ['design_task_id' => $task->id, 'vertical' => $task->vertical, 'edit_count' => (int) $locked->edit_count + 1]);

                return $locked;
            });
        } catch (\Throwable $e) {
            PrintingVoice::forget($stored);
            throw $e;
        }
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
            $changes = [];
            if ($draft->collected_items !== null) {
                // Rows another entry collected meanwhile cannot be collected twice; the status follows the rows.
                $taken = collect($this->checklist($task)['items'])->where('collected', true)->pluck('row')->all();
                $mine = array_map(fn ($i) => (int) $i['row'], $draft->collected_items);
                if ($clash = array_intersect($mine, $taken)) {
                    $this->fail('entry', count($clash).' of the ticked items were collected in another entry meanwhile. Edit this entry or discard it.');
                }
                $changes['status'] = count(array_unique([...$taken, ...$mine])) >= count(self::rowsOf($task)) ? 'full' : 'partial';
            }
            if ($collector = $this->collectorFor($task)) {
                $changes += $collector; // the vertical's Collection Person, as Operations has it now
            }
            $draft->update($changes + ['confirmed_at' => $now = now(), 'collected_at' => $now]);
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
            'printing_manager', 'operations_head', 'designer_head' => User::OPERATION_VERTICALS,
            default => [],
        };
    }

    /**
     * Default collector per vertical (Collection Monitoring > Collection Person). The Operational Team
     * sees and edits only its own verticals; one person per vertical.
     *
     * @return array<string, array{label: string, collector: ?OperationsVerticalCollector}>
     */
    public function collectors(User $user): array
    {
        if ($user->role !== 'operations') {
            return [];
        }
        $saved = OperationsVerticalCollector::query()->with('updater:id,name')->whereIn('vertical', array_keys($user->operationVerticalOptions()))->get()->keyBy('vertical');

        return collect($user->operationVerticalOptions())->map(fn ($label, $key) => ['label' => $label, 'collector' => $saved->get($key)])->all();
    }

    /** Sets or changes the default collector of one of the user's verticals. */
    public function saveCollector(User $user, string $vertical, array $input): OperationsVerticalCollector
    {
        if ($user->role !== 'operations' || ! $user->is_active || ! in_array($vertical, $user->assignedOperationVerticals(), true)) {
            throw new AuthorizationException('You can set the collector only for your own verticals.');
        }
        $data = Validator::make(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $input), [
            'employee_id' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\/._ ]*$/'],
            'employee_name' => ['required', 'string', 'max:120'],
        ], [
            'employee_id.required' => 'Enter the Employee ID.',
            'employee_id.regex' => 'The Employee ID can have letters, numbers, - / . and _ only.',
            'employee_name.required' => 'Enter the Employee Name.',
        ])->validateWithBag('collector');

        return DB::transaction(fn () => OperationsVerticalCollector::query()->updateOrCreate(['vertical' => $vertical], [
            'employee_id' => $data['employee_id'],
            'employee_name' => preg_replace('/\s+/u', ' ', $data['employee_name']),
            'updated_by' => $user->id,
        ]));
    }

    /** The default collector of a job's vertical, for the Printing Operator's entry form. */
    public function collectorFor(DesignTask $task): ?array
    {
        $c = OperationsVerticalCollector::query()->where('vertical', $task->vertical)->first();

        return $c ? ['employee_id' => $c->employee_id, 'employee_name' => $c->employee_name] : null;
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
            'printing_manager', 'operations_head', 'designer_head' => $query,
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** @return array{0: DesignTask, 1: array{employee_name: string, employee_id: string, status: string, collected_items: ?array, remarks: ?string}, 2: ?\Illuminate\Http\UploadedFile} */
    private function checked(User $user, array $input): array
    {
        $input = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $input);
        $voice = PrintingVoice::validated($input['voice'] ?? null);
        unset($input['voice'], $input['voice_remove']);
        $task = is_string($input['task_id'] ?? null) && $input['task_id'] !== '' ? $this->submissions->scopeFor($user)
            ->where(fn ($q) => $q->where('task_id', $input['task_id'])->orWhere('print_id', $input['task_id']))->first() : null;
        $collector = $task ? $this->collectorFor($task) : null;
        $rows = $task ? self::rowsOf($task) : [];
        $employee = $collector ? ['nullable'] : ['required'];

        $data = Validator::make($input, [
            'task_id' => ['required', 'string', 'max:60'],
            'employee_name' => [...$employee, 'string', 'max:120'],
            'employee_id' => [...$employee, 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\/._ ]*$/'],
            'status' => [$rows === [] ? 'required' : 'nullable', Rule::in(array_keys(PrintingCollection::STATUSES))],
            'items' => [$rows === [] ? 'nullable' : 'required', 'array', 'max:'.max(1, count($rows))],
            'items.*' => ['integer', 'distinct', 'min:0', 'max:'.max(0, count($rows) - 1)],
            'remark' => ['nullable', 'string', 'max:1000'],
        ], [
            'task_id.required' => 'Enter the Task ID.',
            'employee_name.required' => 'Enter the Employee Name.',
            'employee_id.required' => 'Enter the Employee ID.',
            'employee_id.regex' => 'The Employee ID can have letters, numbers, - / . and _ only.',
            'status.required' => 'Select the Collection Status.',
            'status.in' => 'Select Partially Collected or Fully Collected.',
            'items.required' => 'Tick the items that were collected.',
            'items.*' => 'Tick only items from the list.',
            'remark.max' => 'The remark may have up to 1000 characters.',
        ])->validate();

        $task = $this->printedJob($user, $data['task_id']);
        // Typed employee: the Employee ID and Name must be the same employee of the Admin user records (EmployeeDirectory).
        if (! $collector) {
            $employee = app(EmployeeDirectory::class)->byId((string) $data['employee_id']);
            if (! $employee) {
                throw ValidationException::withMessages(['employee_id' => 'No employee has the Employee ID "'.$data['employee_id'].'". Pick the employee from the suggestions.']);
            }
            if (! EmployeeDirectory::sameName((string) $data['employee_name'], (string) $employee->name)) {
                throw ValidationException::withMessages(['employee_name' => 'Employee ID '.$employee->employee_code.' belongs to '.$employee->name.'. Correct the Employee ID or the Employee Name.']);
            }
            $data['employee_id'] = (string) $employee->employee_code;
            $data['employee_name'] = (string) $employee->name;
        }
        $fields = ($collector ?? [
            'employee_name' => preg_replace('/\s+/u', ' ', $data['employee_name']),
            'employee_id' => $data['employee_id'],
        ]) + ['remarks' => filled($data['remark'] ?? null) ? preg_replace('/[ \t]+/', ' ', $data['remark']) : null];
        if ($rows === []) {
            return [$task, $fields + ['status' => $data['status'], 'collected_items' => null], $voice];
        }

        $list = collect($this->checklist($task)['items'])->keyBy('row');
        $picked = collect($data['items'])->map(fn ($i) => (int) $i)->unique()->sort()->values();
        if ($picked->contains(fn ($i) => $list[$i]['collected'] ?? true)) {
            $this->fail('items', 'Some of the ticked items are already collected. Tick only the remaining items.');
        }
        $remaining = $list->where('collected', false)->count();

        return [$task, $fields + [
            'status' => $picked->count() >= $remaining ? 'full' : 'partial',
            'collected_items' => $picked->map(fn ($i) => ['row' => $i, 'file_name' => $list[$i]['file_name'], 'print_type' => $list[$i]['print_type'], 'sq_ft' => $list[$i]['sq_ft']])->all(),
        ], $voice];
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
            throw new AuthorizationException('Only a Printing Operator can make collection entries.');
        }
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
