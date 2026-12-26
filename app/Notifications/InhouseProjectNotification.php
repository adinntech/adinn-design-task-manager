<?php

namespace App\Notifications;

use App\Models\DesignTask;
use App\Models\User;
use App\Notifications\Concerns\BroadcastsSynchronously;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * In-house Projects: a new In-house task is waiting for the Designer Head, or the Head approved,
 * rejected or aborted it (see InhouseProjectService).
 */
class InhouseProjectNotification extends Notification
{
    use BroadcastsSynchronously;

    /** @param  string  $event  submitted | approved | rejected | aborted | sent_to_bd | print_rework | sent_to_print */
    public function __construct(private DesignTask $task, private string $event, private User $actor, private ?string $reason = null) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        $name = $this->task->display_task_name ?? $this->task->task_name;
        $sqFt = $this->task->inhouse_sq_ft !== null ? ' ('.rtrim(rtrim(number_format((float) $this->task->inhouse_sq_ft, 2), '0'), '.').' Sq. Ft.)' : '';
        $why = $this->reason ? ' Reason: '.Str::limit($this->reason, 140) : '';

        [$title, $message] = match ($this->event) {
            'approved' => ['In-house project approved', "{$this->task->task_id}: {$this->actor->name} approved \"{$name}\". It is now in the designer's New Assignments."],
            'rejected' => ['In-house project rejected', "{$this->task->task_id}: {$this->actor->name} rejected \"{$name}\".{$why}"],
            'sent_to_bd' => ['In-house project ready for review', "{$this->task->task_id}: {$this->actor->name} sent the printing files of \"{$name}\". Check them and move the job to Print File."],
            'print_rework' => ['In-house project returned for rework', "{$this->task->task_id}: {$this->actor->name} returned the printing files of \"{$name}\" for rework.{$why} Fix them in the Print File tab and move the job to BD again."],
            'sent_to_print' => ['In-house project moved to Print File', "{$this->task->task_id}: {$this->actor->name} checked \"{$name}\" and moved it to Print File. It is now with the Printing Team."],
            'aborted' => ['In-house project aborted', "{$this->task->task_id}: {$this->actor->name} aborted \"{$name}\". Work on it has stopped.{$why}"],
            default => ['In-house project waiting for approval', "{$this->task->task_id}: {$this->actor->name} created \"{$name}\"{$sqFt}. Approve or reject it in In-house Projects."],
        };

        return [
            'title' => $title,
            'message' => $message,
            'task_id' => $this->task->id,
            'task_ref' => $this->task->task_id,
            'task_name' => $name,
            'category' => 'inhouse_project',
            'event' => $this->event,
        ];
    }
}
