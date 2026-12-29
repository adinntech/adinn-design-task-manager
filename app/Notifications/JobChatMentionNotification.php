<?php

namespace App\Notifications;

use App\Models\DesignTask;
use App\Models\User;
use App\Notifications\Concerns\BroadcastsSynchronously;
use App\Notifications\Concerns\TruncatesText;
use Illuminate\Notifications\Notification;

/** An operations role user was tagged (@mention) in a job's chat. The bell opens that job's chat (TaskNotificationUrlResolver). */
class JobChatMentionNotification extends Notification
{
    use BroadcastsSynchronously, TruncatesText;

    public function __construct(
        private DesignTask $task,
        private User $author,
        private string $comment,
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'You were mentioned in Job Chat',
            'message' => ($this->task->display_task_name ?? $this->task->task_name).' • '.$this->author->name.': '.$this->truncateWords($this->comment, 30),
            'task_id' => $this->task->id,
            'task_ref' => $this->task->task_id,
            'task_name' => $this->task->display_task_name ?? $this->task->task_name,
            'category' => 'job_chat',
        ];
    }
}
