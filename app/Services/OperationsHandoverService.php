<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsReworkService;
use App\Services\Printing\PreviewMatchService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Operations\OperationsTaskWriter;

/**
 * The final handover ("Move to Operations"). The assigned Designer picks the Operations Team and
 * the ticket moves from Prepare Printing File straight to Completed; `operations_status=received`
 * and the handover fields record that it went to Operations. There is no Operations board in this
 * phase. The history row must have to_status=completed: the Kanban boards use it to show a ticket
 * created in an earlier month in this month's Completed column. The row lock + status check make
 * a second (or out-of-order) handover fail without writing anything.
 */
class OperationsHandoverService
{
    public function __construct(private readonly TaskNotificationService $notifications, private readonly DesignerHandoverChecklistService $checklist, private readonly PreviewMatchService $previews, private readonly OperationsReworkService $rework) {}

    /** The first verification stage that is not Verified yet, in words ("Stage 3 (Media & Material Verification) is not verified yet. "), or ''. */
    private function incompleteStage(DesignTask $task): string
    {
        $states = $this->checklist->states($task);
        $keys = \App\Support\Designer\HandoverChecklist::stageKeys();
        $open = collect($keys)->first(fn (string $k) => $states[$k]['status'] !== \App\Models\DesignerHandoverStage::VERIFIED);

        return $open === null ? '' : 'Stage '.(array_search($open, $keys, true) + 1).' ('.\App\Support\Designer\HandoverChecklist::STAGES[$open]['label'].') is not verified yet. ';
    }

    /**
     * $print holds the Printing Details from the Prepare Printing File tab (print_type, print_material,
     * print_sq_ft). When given, the first three are required and saved with the
     * handover; null keeps the older behaviour (no details written).
     */
    public function handover(DesignTask $task, User $designer, ?string $team, ?array $print = null): DesignTask
    {
        validator(
            ['operationsTeam' => $team],
            ['operationsTeam' => ['required', 'string', Rule::in(array_keys(DesignTask::OPERATIONS_TEAMS))]],
            ['operationsTeam.required' => 'Select an Operations Team.', 'operationsTeam.in' => 'Select a valid Operations Team.']
        )->validate();

        $details = $print === null ? [] : self::validatePrintDetails($print);

        $cycle = DB::transaction(function () use ($task, $designer, $team, $details) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $locked->canBePreparedForPrintingBy($designer)) {
                throw new AuthorizationException('You are not allowed to hand over this task.');
            }

            // An In-house project never goes to Operations: the Designer sends it to BD (sendToBd).
            if ($locked->isManagedInhouse()) {
                throw ValidationException::withMessages(['handover' => 'This is an In-house project. Send it to BD instead of Operations.']);
            }

            if ($locked->status !== DesignTask::STATUS_PREPARE_PRINTING_FILE) {
                throw ValidationException::withMessages(['handover' => 'This ticket is no longer in Prepare Printing File. It may have been moved to Operations already.']);
            }

            // The team always follows the ticket's own vertical (Overview): a mismatch is refused. A vertical
            // without a team of its own (Digital) keeps the Designer's choice.
            if (blank($locked->vertical)) {
                throw ValidationException::withMessages(['vertical' => 'This ticket has no vertical. Set the vertical on the Overview before handing it over.']);
            }

            $expected = DesignTask::defaultOperationsTeamFor($locked->vertical);

            if ($expected !== null && $expected !== $team) {
                throw ValidationException::withMessages(['operationsTeam' => 'The Operations Team must match the ticket vertical ('.DesignTask::OPERATIONS_TEAMS[$expected].').']);
            }

            // The Project Number is required (BD's, or the one the Designer added). Re-checked under the row lock.
            if (blank($locked->zoho_project_number)) {
                throw ValidationException::withMessages(['projectNumber' => 'Enter the Project Number. A ticket cannot move to Operations without it.', 'handover' => 'Enter the Project Number before moving this ticket to Operations.']);
            }

            // A WeTransfer link and a printing file are required as well. Re-checked under the row lock.
            $missing = array_filter([
                'linkInput' => ($locked->wetransfer_links ?? []) === [] ? 'Add at least one WeTransfer link.' : null,
                'uploadIds' => ($locked->printing_attachments ?? []) === [] ? 'Upload at least one printing file.' : null,
            ]);
            if ($missing !== []) {
                throw ValidationException::withMessages($missing + ['handover' => 'Add a WeTransfer link and upload a printing file before moving this ticket to Operations.']);
            }

            // Every artwork has its preview in the Progress Updates, or the Designer settled it.
            $this->previews->assertSettled($locked);

            // All six Designer verification stages must be saved as Verified. Re-checked under the row lock.
            if (! $this->checklist->isComplete($locked)) {
                throw ValidationException::withMessages(['handover' => $this->incompleteStage($locked).'Complete all six verification stages before moving this ticket to Operations.']);
            }

            // Operation Rework: Operations already has this job, so it goes back as the next review cycle.
            if ($locked->hasOpenOperationsCorrection()) {
                return $this->rework->handBack($locked, $designer, $details);
            }

            OperationsTaskWriter::update($locked, [
                'status' => 'completed',
                'operations_status' => 'received',
                // Print ID: given once, when the job is first received; rework never changes it.
                'print_id' => $locked->print_id ?: IncomingSubmissionService::printId((string) $locked->task_id),
                'operations_team' => $team,
                'operations_handed_over_at' => now(),
                'operations_handed_over_by' => $designer->id,
            ] + $details);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => DesignTask::STATUS_PREPARE_PRINTING_FILE,
                'to_status' => 'completed',
                'changed_by' => $designer->id,
                'change_source' => 'moved_to_operations',
                'note' => 'Moved to Operations ('.DesignTask::OPERATIONS_TEAMS[$team].') from Prepare Printing File and marked Completed. Designer verification: 6 of 6 stages verified.',
            ]);

            return null;
        });

        $fresh = $task->fresh();
        $cycle ? $this->notifications->operationsReworkResubmitted($fresh, $designer, $cycle->rework_no) : $this->notifications->movedToOperations($fresh, $designer);

        return $fresh;
    }

    /**
     * In-house Projects job (Designer Head approved): instead of Move to Operations, the Designer sends the printing
     * files to BD (status inhouse_print_review). Same checks as the handover (Print Details, a WeTransfer link, a
     * printing file, all six verification stages), no Operations Team. BD then checks it and moves it to Print File.
     */
    /** In-house: an active printing file BD has not received yet (uploaded after BD returned the job). */
    public static function hasNewInhouseFile(DesignTask $task): bool
    {
        return collect($task->printing_attachments ?? [])->contains(fn ($f) => is_array($f) && empty($f['removed_at']) && empty($f['sent_to_bd_at']));
    }

    public function sendToBd(DesignTask $task, User $designer, array $print): DesignTask
    {
        $details = self::validatePrintDetails($print);

        DB::transaction(function () use ($task, $designer, $details) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $locked->canBePreparedForPrintingBy($designer)) {
                throw new AuthorizationException('You are not allowed to send this task to BD.');
            }
            if (! $locked->isManagedInhouse()) {
                throw ValidationException::withMessages(['handover' => 'Only an In-house project is sent to BD. Move this ticket to Operations.']);
            }
            // From Prepare Printing File, or from BD Rework after BD returned the files.
            $from = $locked->status;
            if (! in_array($from, [DesignTask::STATUS_PREPARE_PRINTING_FILE, DesignTask::STATUS_INHOUSE_PRINT_REWORK], true)) {
                throw ValidationException::withMessages(['handover' => 'This ticket is no longer in Prepare Printing File. It may have been moved to BD already.']);
            }

            $active = array_values(array_filter($locked->printing_attachments ?? [], fn ($f) => empty($f['removed_at'])));
            $missing = array_filter([
                'linkInput' => ($locked->wetransfer_links ?? []) === [] ? 'Add at least one WeTransfer link.' : null,
                'uploadIds' => $active === [] ? 'Upload at least one printing file.' : null,
            ]);
            if ($missing !== []) {
                throw ValidationException::withMessages($missing + ['handover' => 'Add a WeTransfer link and upload a printing file before moving this ticket to BD.']);
            }
            // After BD returned it to correction, a new (corrected) printing file must be uploaded first.
            if ($from === DesignTask::STATUS_INHOUSE_PRINT_REWORK && ! self::hasNewInhouseFile($locked)) {
                throw ValidationException::withMessages(['uploadIds' => 'Upload the corrected printing file.', 'handover' => 'BD returned this job to correction. Upload the corrected printing file before moving it to BD again.']);
            }
            $this->previews->assertSettled($locked);
            if (! $this->checklist->isComplete($locked)) {
                throw ValidationException::withMessages(['handover' => 'Complete all six verification stages before moving this ticket to BD.']);
            }

            // Files BD receives now are kept from here on: removing one later only takes it out of the active set.
            $files = array_map(fn ($f) => empty($f['removed_at']) && empty($f['sent_to_bd_at']) ? $f + ['sent_to_bd_at' => now()->toIso8601String()] : $f, $locked->printing_attachments ?? []);
            OperationsTaskWriter::update($locked, ['status' => DesignTask::STATUS_INHOUSE_PRINT_REVIEW, 'printing_attachments' => $files] + $details);
            // BD's open rework remarks are answered by this resubmission (the remarks themselves are kept).
            \App\Models\InhouseReviewRemark::query()->where('design_task_id', $locked->id)->whereNull('resolved_at')->update(['resolved_at' => now()]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => $from,
                'to_status' => DesignTask::STATUS_INHOUSE_PRINT_REVIEW,
                'changed_by' => $designer->id,
                'change_source' => 'inhouse_sent_to_bd',
                'note' => ($from === DesignTask::STATUS_INHOUSE_PRINT_REWORK ? 'In-house project: corrected printing files moved to BD again.' : 'In-house project: printing files moved to BD for review.').' Designer verification: 6 of 6 stages verified.',
            ]);
        });

        $fresh = $task->fresh();
        app(InhouseProjectService::class)->sentToBd($fresh, $designer);

        return $fresh;
    }

    /**
     * Validates the Printing Details and returns them as design_tasks columns. Error keys match
     * the Livewire properties (printType, printMaterial, printSqFt, requestedDeliveryAt).
     *
     * @return array{print_type: string, print_material: string, print_sq_ft: float, requested_delivery_at: Carbon}
     */
    public static function validatePrintDetails(array $print): array
    {
        // Designer flow: print type and area are derived from the OCR table, so there is no Material / fixed type list.
        if (! empty($print['from_rows'])) {
            validator($print, ['print_type' => ['required', 'string', 'max:60'], 'print_sq_ft' => ['required', 'numeric', 'gt:0', 'max:99999999']], [
                'print_type.required' => 'The Print Details table has no Print Type.',
                'print_sq_ft.gt' => 'The Print Details table must total more than 0 Sq. Ft.',
            ])->validate();

            return ['print_type' => $print['print_type'], 'print_material' => null, 'print_sq_ft' => round((float) $print['print_sq_ft'], 2)];
        }

        $data = [
            'printType' => is_string($print['print_type'] ?? null) ? trim($print['print_type']) : ($print['print_type'] ?? null),
            'printMaterial' => is_string($print['print_material'] ?? null) ? trim($print['print_material']) : ($print['print_material'] ?? null),
            'printSqFt' => is_string($print['print_sq_ft'] ?? null) ? trim($print['print_sq_ft']) : ($print['print_sq_ft'] ?? null),
            'requestedDeliveryAt' => $print['requested_delivery_at'] ?? null,
        ];

        validator($data, [
            'printType' => ['required', 'string', Rule::in(array_keys(DesignTask::PRINT_TYPES))],
            'printMaterial' => ['required', 'string', 'max:120'],
            'printSqFt' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'requestedDeliveryAt' => ['nullable', 'date'],
        ], [
            'printType.required' => 'Select a Print Type.',
            'printType.in' => 'Select a valid Print Type.',
            'printMaterial.required' => 'Enter the Material.',
            'printMaterial.max' => 'Material may not be longer than 120 characters.',
            'printSqFt.required' => 'Enter the Sq. Ft.',
            'printSqFt.numeric' => 'Sq. Ft. must be a number.',
            'printSqFt.gt' => 'Sq. Ft. must be greater than 0.',
            'printSqFt.max' => 'Sq. Ft. is too large.',
            'requestedDeliveryAt.required' => 'Enter the Requested Delivery Date & Time.',
            'requestedDeliveryAt.date' => 'Enter a valid Requested Delivery Date & Time.',
        ])->validate();

        $out = [
            'print_type' => $data['printType'],
            'print_material' => $data['printMaterial'],
            'print_sq_ft' => round((float) $data['printSqFt'], 2),
        ];

        // The Designer no longer sets a delivery date: only a caller that passes one writes it.
        if (filled($data['requestedDeliveryAt'])) {
            $out['requested_delivery_at'] = Carbon::parse($data['requestedDeliveryAt']);
        }

        return $out;
    }
}
