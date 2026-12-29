<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsActivityLogger;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\PrintQueueService;
use App\Support\Operations\OperationsTaskWriter;
use App\Support\Printing\Duration;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Every write of the Printing Manager and the Printing Operators. Each action checks the role, locks
 * the job row (so two people cannot do the same thing at once), checks the present state from the
 * database, writes printing_events and, after the commit, sends the alerts.
 *
 * In-house: approved -> machine allocated (ready) -> printing <-> stopped -> completed.
 */
class PrintingWorkflowService
{
    /** Pause reasons offered to the operator. Shift time over hands the job to another Printing Operator. */
    public const PAUSE_REASONS = [
        'shift_over' => 'Shift time over',
        'ink_refill' => 'Ink refill',
        'media_jam' => 'Media jam',
        'power_cut' => 'Power cut',
        'machine_issue' => 'Machine issue',
        'other' => 'Other',
    ];

    public const DOCUMENT_TYPES = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'jpg', 'jpeg', 'png', 'webp', 'zip'];

    public function __construct(
        private readonly MachineCatalog $machines,
        private readonly OutsourceDetailsService $outsource,
        private readonly OperationsActivityLogger $activity,
        private readonly PrintingNotifier $notifier,
    ) {}

    // ------------------------------------------------------------------ Printing Manager

    /** Confirms the In-house route and allocates the machine. $note is required when the machine does not fit. */
    public function allocate(DesignTask $task, User $user, ?string $machine, ?string $note = null, int|string|null $passes = null): PrintingAllocation
    {
        $this->role($user, 'printing_manager');
        $option = $this->machine($task, $machine, $note);
        $passes = $passes === null ? null : $this->passes($passes);

        $allocation = DB::transaction(function () use ($task, $user, $option, $note, $passes) {
            $locked = $this->lock($task, 'in_house');
            if (PrintingAllocation::query()->where('design_task_id', $locked->id)->live()->lockForUpdate()->exists()) {
                $this->fail('machine', 'A machine is already allocated to this job.');
            }

            $allocation = PrintingAllocation::query()->create([
                'design_task_id' => $locked->id, 'machine' => $option['key'], 'print_passes' => $passes, 'status' => 'ready', 'planned_sq_ft' => $locked->print_sq_ft,
                'allocated_by' => $user->id, 'allocated_at' => now(),
            ]);
            $this->event($locked, $user, 'route_confirmed', ['previous_value' => 'In-house', 'new_value' => 'In-house']);
            $this->event($locked, $user, 'machine_allocated', ['machine' => $option['key'], 'new_value' => $option['name'].($passes ? ' · '.$passes.' Pass' : ''), 'reason' => $this->text($note)]);

            return $allocation;
        });
        $this->notifier->allocated($allocation->fresh('task'), $user);

        return $allocation;
    }

    /** Another machine for a job that is not printing now (ready or stopped). The reason is required. */
    public function reallocate(DesignTask $task, User $user, ?string $machine, ?string $reason, int|string|null $passes = null): PrintingAllocation
    {
        $this->role($user, 'printing_manager');
        $reason = $this->text($reason) ?? $this->fail('note', 'Enter the reason for changing the machine.');
        $option = $this->machine($task, $machine, $reason);
        $passes = $passes === null ? null : $this->passes($passes);

        $allocation = DB::transaction(function () use ($task, $user, $option, $reason, $passes) {
            $locked = $this->lock($task, 'in_house');
            $allocation = $this->allocation($locked);
            if (! in_array($allocation->status, ['ready', 'stopped'], true)) {
                $this->fail('machine', $allocation->status === 'printing' ? 'This job is printing now. The operator must pause it before the machine can be changed.' : 'This job is already printed.');
            }
            if ($allocation->machine === $option['key']) {
                $this->fail('machine', 'This job is already on '.$option['name'].'.');
            }
            $before = $allocation->machineName();
            $allocation->update(['machine' => $option['key'], 'print_passes' => $passes ?? $allocation->print_passes]);
            $this->event($locked, $user, 'machine_reallocated', ['machine' => $option['key'], 'previous_value' => $before, 'new_value' => $option['name'].($allocation->print_passes ? ' · '.$allocation->print_passes.' Pass' : ''), 'reason' => $reason]);

            return $allocation;
        });
        $this->notifier->allocated($allocation->fresh('task'), $user, true);

        return $allocation;
    }

    /** The Printing Manager accepts the Outsource route Operations approved. Nothing else to enter. */
    public function confirmOutsourceRoute(DesignTask $task, User $user): void
    {
        $this->role($user, 'printing_manager');
        DB::transaction(function () use ($task, $user) {
            $locked = $this->lock($task, 'outsource');
            if ($this->routeConfirmed($locked->id)) {
                $this->fail('route', 'The route of this job is already confirmed.');
            }
            $this->event($locked, $user, 'route_confirmed', ['previous_value' => 'Outsource', 'new_value' => 'Outsource']);
        });
    }

    /**
     * Authorised route change, In-house -> Outsource, before printing has started. The Operations
     * approval stays as it is; the original route, the new one, the reason, the user and the time are
     * kept in the printing history and in the Operations history.
     *
     * @param  array<string, mixed>  $data  outsource_reason, vendor_name, vendor_contact (phone), vendor_address, zoho_url
     */
    public function routeToOutsource(DesignTask $task, User $user, array $data, ?UploadedFile $document = null): OperationsOutsourceJob
    {
        $this->role($user, 'printing_manager');
        $valid = $this->validateOutsource($data, $document);
        $stored = $this->outsource->storeDetailFiles($task, $document ? ['zoho_po_document' => $document] : []);

        try {
            $job = DB::transaction(function () use ($task, $user, $valid, $stored) {
                $locked = $this->lock($task, 'in_house');
                $allocation = PrintingAllocation::query()->where('design_task_id', $locked->id)->lockForUpdate()->first();
                if ($allocation && $allocation->status !== 'ready') {
                    $this->fail('route', 'Printing has already started for this job, so its route cannot be changed.');
                }

                $cycle = $this->outsource->verifiedCycle($locked);
                $file = collect($this->outsource->approvedFiles($locked))->first();
                $creative = $file ? (array) array_values($locked->printing_attachments ?? [])[$file['index']] : null;
                $allocation?->update(['status' => 'cancelled']);
                OperationsTaskWriter::update($locked, ['printing_method' => 'outsource']);

                $job = $this->outsource->writeDetails($locked, $user, $cycle, $valid + [
                    'media_type' => (string) $locked->mediaType(),
                    'square_feet' => (float) $locked->print_sq_ft,
                    // The approved creative itself: no copy is made and the original is not touched.
                    'design_file' => $creative ? ['source' => 'designer', 'name' => $file['name'], 'path' => $creative['path'], 'disk' => $creative['disk'] ?? 'spaces', 'version' => $file['version']] : [],
                ], $stored['files'], true);

                $reason = $job->reasonLabel();
                $this->event($locked, $user, 'route_changed', ['machine' => $allocation?->machine, 'previous_value' => 'In-house', 'new_value' => 'Outsource', 'reason' => $reason]);
                $this->event($locked, $user, 'outsource_confirmed', ['new_value' => $job->vendor_name, 'reason' => $reason]);
                $this->activity->log($locked, 'approval', 'route_changed_by_printing', 'Production route changed from In-house to Outsource by '.$user->name.' (Printing Manager). Reason: '.$reason.'. The Operations approval is unchanged.', $user, $cycle);

                return $job;
            });
        } catch (\Throwable $e) {
            $this->outsource->discard($stored['paths']);

            throw $e;
        }
        $this->notifier->outsourced($task->fresh(), $user, $job->reasonLabel());

        return $job;
    }

    /** @return array{outsource_reason: string, vendor_name: string, vendor_contact: string, vendor_address: string, zoho_url: string} */
    private function validateOutsource(array $data, ?UploadedFile $document): array
    {
        $data = array_map(fn ($v) => is_string($v) ? trim($v) : null, array_intersect_key($data, array_flip(['outsource_reason', 'vendor_name', 'vendor_contact', 'vendor_address', 'zoho_url', 'outsource_deadline'])));

        $valid = validator($data + ['zoho_document' => $document], [
            'outsource_reason' => ['required', Rule::in(array_keys(OperationsOutsourceJob::PRINTING_REASONS))],
            ...OutsourceDetailsService::vendorRules(), // name, phone number and address: the same rules as Operations
            'zoho_url' => ['required', 'max:1000', 'url:http,https'],
            'zoho_document' => ['nullable', 'file', 'max:'.OutsourceDetailsService::FILE_MAX_KB, function ($attr, $value, $fail) {
                if ($value instanceof UploadedFile && ! in_array(strtolower($value->getClientOriginalExtension()), self::DOCUMENT_TYPES, true)) {
                    $fail('Attach a PDF, Word, Excel, image or ZIP file.');
                }
            }],
        ], [
            'outsource_reason.required' => 'Select the reason.', 'outsource_reason.in' => 'Select a reason from the list.',
            ...OutsourceDetailsService::vendorMessages(),
            'zoho_url.required' => 'Enter the Zoho PO URL.', 'zoho_url.url' => 'Enter a valid Zoho PO URL starting with http:// or https://.',
            'zoho_document.max' => 'The document may not be larger than 50 MB.',
        ])->after(OutsourceDetailsService::deadlineCheck($data))->validate();
        unset($valid['zoho_document']);
        $valid['outsource_deadline_at'] = OutsourceDetailsService::deadline($data['outsource_deadline'] ?? null);
        $valid['vendor_contact'] = preg_replace('/\s+/', ' ', $valid['vendor_contact']);
        $valid['vendor_address'] = preg_replace('/[ \t]+/', ' ', $valid['vendor_address']);

        return $valid;
    }

    // ------------------------------------------------------------------ Printing Operators

    public function start(DesignTask $task, User $user): PrintingAllocation
    {
        return $this->transition($task, $user, 'started', 'ready', fn () => ['status' => 'printing', 'started_by' => $user->id, 'started_at' => now()], 'This job cannot be started.');
    }

    /**
     * Pause from the operator's form: reason_key (PAUSE_REASONS), reason (details; required for Other),
     * hand_over_to (an active printer, required when the shift is over). Without reason_key, reason is
     * the free-text reason of earlier clients.
     */
    public function pause(DesignTask $task, User $user, array $data): PrintingAllocation
    {
        $this->role($user, 'printer');
        $key = is_string($data['reason_key'] ?? null) ? $data['reason_key'] : null;
        $details = $this->text(is_string($data['reason'] ?? null) ? $data['reason'] : null);
        // Optional voice note of the pause (already stored by the caller), kept on the 'stopped' event.
        $voice = is_array($data['voice'] ?? null) ? array_intersect_key($data['voice'], array_flip(['voice_path', 'voice_mime', 'voice_size'])) : [];
        if ($key === null) {
            return $this->stop($task, $user, $details, null, $voice);
        }
        if (! array_key_exists($key, self::PAUSE_REASONS)) {
            $this->fail('reason_key', 'Select the reason for pausing.');
        }
        if ($key === 'other' && $details === null) {
            $this->fail('reason', 'Enter the reason for pausing.');
        }
        $handOver = null;
        if ($key === 'shift_over' && ! ($shift = app(ShiftScheduleService::class)->shiftOver($user))['available']) {
            // Only after the operator's own shift has ended (Shift Timings), checked here so no client can skip it.
            $this->fail('reason_key', 'Shift time over can be selected only after your shift ends ('.$shift['shift'].'). It is available from '.$shift['from']->format('g:i A').'.');
        }
        if ($key === 'shift_over') {
            $handOver = is_numeric($data['hand_over_to'] ?? null) ? (int) $data['hand_over_to'] : $this->fail('hand_over_to', 'Select the Printing Operator who continues this job.');
        }
        $reason = $key === 'other' ? $details : self::PAUSE_REASONS[$key].($details ? ': '.$details : '');

        return $this->stop($task, $user, $reason, $handOver, $voice);
    }

    /** Pause. $handOverTo: the printer who continues the job (its queue lists it first). $voice: optional voice note of the pause. */
    public function stop(DesignTask $task, User $user, ?string $reason, ?int $handOverTo = null, array $voice = []): PrintingAllocation
    {
        $this->role($user, 'printer');
        $reason = $this->text($reason) ?? $this->fail('reason', 'Enter the reason for pausing.');
        $next = null;
        if ($handOverTo !== null) {
            $next = User::query()->whereKey($handOverTo)->where('role', 'printer')->where('is_active', true)->first();
            if (! $next || $next->id === $user->id) {
                $this->fail('hand_over_to', 'Select another active Printing Operator to continue this job.');
            }
        }

        $allocation = $this->transition($task, $user, 'stopped', 'printing', fn () => ['status' => 'stopped'], 'This job is not printing now.', $reason, $next ? (string) $next->id : null, $voice);
        if ($next) {
            $this->notifier->handedOver($allocation->fresh('task'), $user, $next, $reason);
        }

        return $allocation;
    }

    /** Active printers other than $user, for the hand-over list. @return array<int, string> */
    public static function otherPrinters(User $user): array
    {
        return User::query()->where('role', 'printer')->where('is_active', true)->whereKeyNot($user->id)->orderBy('name')->pluck('name', 'id')->all();
    }

    public function resume(DesignTask $task, User $user): PrintingAllocation
    {
        return $this->transition($task, $user, 'resumed', 'stopped', fn () => ['status' => 'printing'], 'This job is not paused.');
    }

    /** The actual quantity and Sq. Ft. always come from the operator; the planned value is never used. */
    public function complete(DesignTask $task, User $user, array $data): PrintingAllocation
    {
        $this->role($user, 'printer');
        $plan = self::plan($task->fresh());
        if ($plan['rows'] !== []) {
            return $this->completeByRows($task, $user, $data, $plan['rows']);
        }
        $valid = validator($data, [
            'printed_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            // Calculated from the overview; typed only when the overview has no Sq. Ft.
            'printed_sq_ft' => $plan['sq_ft'] === null ? ['required', 'numeric', 'gt:0', 'max:9999999'] : ['exclude'],
            'completion_remarks' => ['nullable', 'string', 'max:2000'],
        ], [
            'printed_quantity.required' => 'Enter the actual printed quantity.',
            'printed_quantity.integer' => 'The quantity must be a whole number.', 'printed_quantity.min' => 'The quantity must be 1 or more.',
            'printed_sq_ft.required' => 'Enter the actual printed Sq. Ft.',
            'printed_sq_ft.numeric' => 'Sq. Ft. must be a number.', 'printed_sq_ft.gt' => 'Sq. Ft. must be more than 0.',
        ])->validate();
        $remarks = $this->text($valid['completion_remarks'] ?? null);
        $quantity = (int) $valid['printed_quantity'];
        $sqFt = round($plan['sq_ft'] === null ? (float) $valid['printed_sq_ft'] : $plan['sq_ft'] / ($plan['quantity'] ?? $quantity) * $quantity, 2);
        if ($sqFt > 9999999) {
            $this->fail('printed_quantity', 'This quantity is too large for the Sq. Ft. of the job. Check the quantity.');
        }

        return $this->transition($task, $user, 'completed', 'printing', fn () => [
            'status' => 'completed', 'completed_by' => $user->id, 'completed_at' => now(), 'printed_quantity' => $quantity,
            'printed_sq_ft' => $sqFt, 'completion_remarks' => $remarks,
        ], 'Only a job that is printing can be completed.', $remarks, 'Quantity '.$quantity.', '.Duration::number($sqFt).' sq. ft.');
    }

    /**
     * A job with Print Details rows (extracted by the Designer): the Printing Operator ticks the artworks that were
     * printed. The quantity is the number of ticked rows and the Sq. Ft. is their total, both worked out
     * here from the stored rows (never typed). No tick list sent means every row was printed.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function completeByRows(DesignTask $task, User $user, array $data, array $rows): PrintingAllocation
    {
        $valid = validator($data, [
            'printed_rows' => ['sometimes', 'array', 'min:1', 'max:300'],
            'printed_rows.*' => ['integer', 'distinct', 'in:'.implode(',', array_keys($rows))],
            'completion_remarks' => ['nullable', 'string', 'max:2000'],
        ], [
            'printed_rows.min' => 'Tick at least one printed artwork.',
            'printed_rows.array' => 'Tick at least one printed artwork.',
            'printed_rows.*.in' => 'A ticked artwork is not part of this job. Reload the page and try again.',
            'printed_rows.*.integer' => 'A ticked artwork is not part of this job. Reload the page and try again.',
            'printed_rows.*.distinct' => 'An artwork was ticked twice. Reload the page and try again.',
        ])->validate();
        $picked = array_key_exists('printed_rows', $valid) ? array_map('intval', $valid['printed_rows']) : array_keys($rows);
        sort($picked);
        $quantity = count($picked);
        $sqFt = round(array_sum(array_map(fn ($i) => $rows[$i]['sq_ft'], $picked)), 2);
        $remarks = $this->text($valid['completion_remarks'] ?? null);
        $names = implode(', ', array_map(fn ($i) => $rows[$i]['sno'] !== '' ? $rows[$i]['sno'] : (string) ($i + 1), $picked));

        return $this->transition($task, $user, 'completed', 'printing', fn () => [
            'status' => 'completed', 'completed_by' => $user->id, 'completed_at' => now(), 'printed_quantity' => $quantity,
            'printed_sq_ft' => $sqFt, 'completion_remarks' => $remarks,
        ], 'Only a job that is printing can be completed.', $remarks,
            'Artworks '.$names.' ('.$quantity.' of '.count($rows).'), '.Duration::number($sqFt).' sq. ft.');
    }

    /**
     * The Print Details rows that can be printed: every stored row with a Sq. Ft., keyed like
     * CollectionService::rowsOf() (array_values of the stored rows), so row numbers match everywhere.
     *
     * @return array<int, array{sno: string, file_name: string, print_type: string, section: string, width: ?float, height: ?float, sq_ft: float}>
     */
    public static function printRows(DesignTask $task): array
    {
        $out = [];
        foreach (array_values(array_filter((array) ($task->print_detail_rows ?? []), 'is_array')) as $i => $r) {
            $sq = $r['sq_ft'] ?? null;
            if (! is_numeric($sq) || (float) $sq <= 0) {
                continue;
            }
            $out[$i] = [
                'sno' => trim((string) ($r['sno'] ?? '')), 'file_name' => trim((string) ($r['file_name'] ?? '')),
                'print_type' => trim((string) ($r['print_type'] ?? '')), 'section' => trim((string) ($r['section'] ?? '')),
                'width' => is_numeric($r['width'] ?? null) ? (float) $r['width'] : null,
                'height' => is_numeric($r['height'] ?? null) ? (float) $r['height'] : null,
                'sq_ft' => round((float) $sq, 2),
            ];
        }

        return $out;
    }

    /**
     * Total Sq. Ft. and Quantity of the job overview. The Sq. Ft. printed is this total for the full
     * quantity, and in proportion for any other quantity. A job with Print Details rows is completed
     * by ticking rows instead (see completeByRows).
     *
     * @return array{sq_ft: ?float, quantity: ?int, rows: array<int, array<string, mixed>>}
     */
    public static function plan(DesignTask $task): array
    {
        $quantity = data_get($task->requirements, 'vehicle_quantity') ?: $task->total_creatives;

        return [
            'sq_ft' => (float) $task->print_sq_ft > 0 ? (float) $task->print_sq_ft : null,
            'quantity' => is_numeric($quantity) && (int) $quantity > 0 ? (int) $quantity : null,
            'rows' => self::printRows($task),
        ];
    }

    private function transition(DesignTask $task, User $user, string $action, string $from, Closure $changes, string $refused, ?string $reason = null, ?string $value = null, array $extra = []): PrintingAllocation
    {
        $this->role($user, 'printer');
        $allocation = DB::transaction(function () use ($task, $user, $action, $from, $changes, $refused, $reason, $value, $extra) {
            $locked = $this->lock($task, 'in_house', $action !== 'stopped'); // a held job may still be paused
            $allocation = $this->allocation($locked);
            if ($allocation->status !== $from) {
                $this->fail('status', $refused.' Its status is now '.$allocation->statusLabel().'.');
            }
            $before = $allocation->statusLabel();
            $allocation->update($changes());
            $this->event($locked, $user, $action, $extra + ['machine' => $allocation->machine, 'previous_value' => $before, 'new_value' => $value ?? $allocation->statusLabel(), 'reason' => $reason]);

            return $allocation;
        });
        $this->notifier->production($allocation->fresh('task'), $user, $action, $reason);

        return $allocation;
    }

    // ------------------------------------------------------------------ helpers

    public function routeConfirmed(int $taskId): bool
    {
        return PrintingEvent::query()->where('design_task_id', $taskId)->whereIn('action', ['route_confirmed', 'route_changed'])->exists();
    }

    private function role(User $user, string $role): void
    {
        // The Printing Manager's actions are also the Designer Head's (User::actsAsPrintingManager).
        $allowed = $role === 'printing_manager' ? $user->actsAsPrintingManager() : ($user->role === $role && $user->is_active);
        if (! $allowed) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }

    /** The job row locked for this transaction, still approved and still on the expected route. */
    private function lock(DesignTask $task, string $route, bool $headCheck = true): DesignTask
    {
        $locked = DesignTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
        // Operations Head Hold / Reject: no allocation, machine change, route change, start, resume or completion.
        if ($headCheck && ($block = $locked->headControlBlock())) {
            $this->fail('head_control', $block);
        }
        if (PrintQueueService::destination($locked) !== $route) {
            $this->fail('route', $route === 'in_house' ? 'This job is no longer an approved In-house job.' : 'This job is not an approved Outsource job.');
        }

        return $locked;
    }

    private function allocation(DesignTask $task): PrintingAllocation
    {
        return PrintingAllocation::query()->where('design_task_id', $task->id)->live()->lockForUpdate()->first()
            ?? $this->fail('machine', 'No machine is allocated to this job yet.');
    }

    /** Number of passes chosen with the machine: 3 or 4. */
    private function passes(int|string $value): int
    {
        $passes = filter_var($value, FILTER_VALIDATE_INT);

        return in_array($passes, PrintingAllocation::PASSES, true) ? $passes : $this->fail('passes', 'Select 1 to '.max(PrintingAllocation::PASSES).' passes.');
    }

    private function machine(DesignTask $task, ?string $key, ?string $note): array
    {
        $option = $this->machines->optionsFor($task)[(string) $key] ?? $this->fail('machine', 'Select a machine.');
        if (! $option['active']) {
            $this->fail('machine', $option['name'].' is not available.');
        }
        if ($option['level'] === 'bad' && $this->text($note) === null) {
            $this->fail('note', implode(' ', $option['notes']).' To use it anyway, write how the job will be printed.');
        }

        return $option;
    }

    private function event(DesignTask $task, User $user, string $action, array $values = []): void
    {
        PrintingEvent::query()->create($values + [
            'design_task_id' => $task->id, 'print_id' => IncomingSubmissionService::printIdOf($task), 'task_ref' => $task->task_id, 'action' => $action,
            'user_id' => $user->id, 'user_name' => $user->name, 'user_role' => $user->role, 'created_at' => now(),
        ]);
    }

    private function text(?string $value): ?string
    {
        $value = mb_substr(trim((string) $value), 0, 2000);

        return $value === '' ? null : $value;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
