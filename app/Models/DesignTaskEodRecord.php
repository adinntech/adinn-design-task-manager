<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DesignTaskEodRecord extends Model
{
    /** New creatives after an Operations correction; never counted in the overall progress. rework_count_snapshot = its round. */
    public const OPERATION_REWORK = 'operation_rework';

    protected $fillable = [
        'design_task_id',
        'designer_id',
        'update_type',
        'completed_count',
        'total_creatives_snapshot',
        'cumulative_completed',
        'remaining_creatives',
        'rework_count_snapshot',
        'attachment_disk',
        'attachment_path',
        'attachment_original_name',
        'extra_attachments',
        'submitted_at',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'extra_attachments' => 'array',
        ];
    }

    public function task()
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function designer()
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    /**
     * Every file of this submission, primary first, as [['url' => ..., 'name' => ...], ...].
     * Rows saved before multi-file support simply return their one file.
     */
    public function getAttachmentLinksAttribute(): array
    {
        $links = [];

        if ($this->attachment_url) {
            $links[] = ['url' => $this->attachment_url, 'name' => $this->attachment_original_name ?? 'Download'];
        }

        foreach ((array) $this->extra_attachments as $extra) {
            if (! empty($extra['path'])) {
                $links[] = [
                    'url' => \Illuminate\Support\Facades\Storage::disk($extra['disk'] ?? 'spaces')->url($extra['path']),
                    'name' => $extra['name'] ?? basename($extra['path']),
                ];
            }
        }

        return $links;
    }

    /** The same files where they are stored, for reading them on the server. */
    public function storedFiles(): array
    {
        $first = ['disk' => $this->attachment_disk, 'path' => $this->attachment_path, 'name' => $this->attachment_original_name];

        return collect([$first, ...(array) $this->extra_attachments])
            ->filter(fn ($file) => is_array($file) && ! empty($file['path']))
            ->map(fn (array $file) => [
                'disk' => ($file['disk'] ?? null) ?: 'spaces',
                'path' => $file['path'],
                'name' => ($file['name'] ?? null) ?: basename($file['path']),
            ])
            ->values()
            ->all();
    }

    public function getAttachmentUrlAttribute(): ?string
    {
        if (! $this->attachment_path) {
            return null;
        }

        return \Illuminate\Support\Facades\Storage::disk($this->attachment_disk ?: 'spaces')
            ->url($this->attachment_path);
    }
}
