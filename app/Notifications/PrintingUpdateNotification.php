<?php

namespace App\Notifications;

use App\Models\DesignTask;
use App\Notifications\Concerns\BroadcastsSynchronously;
use Illuminate\Notifications\Notification;

class PrintingUpdateNotification extends Notification
{
    use BroadcastsSynchronously;

    public function __construct(private string $title, private string $message, private ?DesignTask $task, public readonly string $event) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'task_id' => $this->task?->id,
            'task_ref' => $this->task?->task_id,
            'task_name' => $this->task?->task_name,
            'category' => 'printing',
            'printing_event' => $this->event,
        ];
    }
}
