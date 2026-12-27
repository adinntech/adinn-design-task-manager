<?php

namespace App\Services\Printing;

use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Models\User;
use App\Notifications\PrintingUpdateNotification;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Bell alerts of the Printing Team, one per event, sent after the change is saved. A failed alert never undoes the work. */
class PrintingNotifier
{
    public function approved(DesignTask $task, User $by): void
    {
        $this->toRole('printing_manager', $by, 'New approved job', $this->ref($task).' was approved by Operations for '.($task->printing_method === 'outsource' ? 'Outsource' : 'In-house').'.', $task, 'approved');
    }

    /** In-house Projects: BD checked the job and moved it to Print File (no Operations review). */
    public function inhouseFromBd(DesignTask $task, User $by): void
    {
        $this->toRole('printing_manager', $by, 'New In-house project job', $this->ref($task).' was checked by '.$by->name.' (BD) and moved to Print File.', $task, 'approved');
    }

    public function allocated(PrintingAllocation $allocation, User $by, bool $changed = false): void
    {
        $this->toRole('printer', $by, $changed ? 'Machine changed' : 'New printing job',
            $this->ref($allocation->task).($changed ? ' is now on ' : ' is ready to print on ').$allocation->machineName().($allocation->passesLabel() ? ' ('.$allocation->passesLabel().')' : '').'.', $allocation->task, $changed ? 'machine_reallocated' : 'machine_allocated');
    }

    public function production(PrintingAllocation $allocation, User $by, string $action, ?string $reason): void
    {
        $this->toRole('printing_manager', $by, 'Printing '.($action === 'stopped' ? 'paused' : $action), $this->ref($allocation->task).' on '.$allocation->machineName().' by '.$by->name.'.'
            .($action === 'stopped' ? ' Reason: '.$reason : ''), $allocation->task, $action);
    }

    /**
     * Operations Head Hold / Continue / Abort: the vertical's Operations Executives are told, and the
     * Printing Manager too once the job is approved for printing.
     */
    public function headControl(DesignTask $task, User $by, string $action, string $reason): void
    {
        [$title, $what] = match ($action) {
            'hold' => ['Job put On Hold', ' was put On Hold by the Operations Head ('.$by->name.'). Reason: '.$reason.'. It cannot continue until the Operations Head continues it.'],
            'released' => ['Job continued', ' was continued by the Operations Head ('.$by->name.') after being On Hold. It can continue.'],
            default => ['Job aborted', ' was aborted permanently by the Operations Head ('.$by->name.'). Reason: '.$reason.'. No further action is possible on it.'],
        };
        foreach (app(IncomingSubmissionService::class)->recipientsFor($task) as $user) {
            $this->send($user, $title, $this->ref($task).$what, $task, 'head_'.$action);
        }
        if (\App\Services\Operations\PrintQueueService::destination($task) !== null) {
            $this->toRole('printing_manager', $by, $title, $this->ref($task).$what, $task, 'head_'.$action);
        }
        // The Printing Operator(s) assigned to the job: whoever started its printing.
        $printerIds = \App\Models\PrintingAllocation::query()->where('design_task_id', $task->id)->whereNotNull('started_by')->pluck('started_by')->unique();
        foreach (User::query()->whereIn('id', $printerIds)->where('role', 'printer')->where('is_active', true)->whereKeyNot($by->id)->get() as $printer) {
            $this->send($printer, $title, $this->ref($task).$what, $task, 'head_'.$action);
        }
    }

    /** Pause with the shift over: the job goes first in the next printer's queue. */
    public function handedOver(PrintingAllocation $allocation, User $by, User $to, string $reason): void
    {
        $this->send($to, 'Job handed over to you', $this->ref($allocation->task).' on '.$allocation->machineName().' was paused by '.$by->name.' ('.$reason.') and handed over to you. Resume it from Printing Jobs.', $allocation->task, 'handed_over');
    }

    public function collected(DesignTask $task, User $by, PrintingCollection $entry): void
    {
        $full = $entry->status === 'full';
        $this->toRole('printing_manager', $by, $full ? 'Job collected' : 'Job partially collected',
            $this->ref($task).($full ? ' was fully collected by ' : ' was partially collected by ').$entry->employee_name.' ('.$entry->employee_id.').', $task, 'collected');
    }

    /** Operations approved this job as In-house, so its Executives are told about the new route. */
    public function outsourced(DesignTask $task, User $by, string $reason): void
    {
        foreach (app(IncomingSubmissionService::class)->recipientsFor($task) as $user) {
            $this->send($user, 'Job moved to Outsource', $this->ref($task).' was moved from In-house to Outsource by '.$by->name.'. Reason: '.$reason.'.', $task, 'route_changed');
        }
    }

    public function schedule(User $by, string $message): void
    {
        $this->toRole('printer', $by, 'Shift timings changed', $message, null, 'schedule');
    }

    private function toRole(string $role, User $by, string $title, string $message, ?DesignTask $task, string $event): void
    {
        foreach (User::query()->where('role', $role)->where('is_active', true)->whereKeyNot($by->id)->get() as $user) {
            $this->send($user, $title, $message, $task, $event);
        }
    }

    private function send(User $user, string $title, string $message, ?DesignTask $task, string $event): void
    {
        try {
            $user->notify(new PrintingUpdateNotification($title, $message, $task, $event));
        } catch (Throwable $e) {
            Log::warning('Printing alert failed', ['user_id' => $user->id, 'event' => $event, 'error' => $e->getMessage()]);
        }
    }

    private function ref(DesignTask $task): string
    {
        return IncomingSubmissionService::printIdOf($task).' - '.$task->task_name;
    }
}
