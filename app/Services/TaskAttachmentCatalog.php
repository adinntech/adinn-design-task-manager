<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskCommentAttachment;
use App\Models\DesignTaskEodRecord;
use Illuminate\Support\Str;

/**
 * Read-only index of every file already attached to a task (original ticket
 * requirement uploads — creative/sample/size-Excel/etc — comment attachments and
 * Designer progress ZIPs), so Operations sees them without copying anything.
 * Used by the Operations page and its download whitelist.
 */
class TaskAttachmentCatalog
{
    /** @return array<int, array{group:string,name:string,path:string,disk:string}> */
    public function for(DesignTask $task): array
    {
        $items = [];

        $walk = function ($value, string $group) use (&$walk, &$items): void {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    $walk($item, is_string($key) && ! is_numeric($key) && ! str_starts_with($key, '_') ? $key : $group);
                }

                return;
            }

            if (! is_string($value)) {
                return;
            }

            $value = trim($value);

            if ($value === '' || filter_var($value, FILTER_VALIDATE_URL) || ! str_contains($value, '/') || pathinfo($value, PATHINFO_EXTENSION) === '') {
                return;
            }

            $items[] = ['group' => Str::headline($group), 'name' => basename($value), 'path' => $value, 'disk' => 'spaces'];
        };

        foreach ($task->printing_attachments ?? [] as $file) {
            $items[] = ['group' => 'Printing Files', 'name' => $file['name'], 'path' => $file['path'], 'disk' => $file['disk'] ?? 'spaces'];
        }

        $walk($task->requirements ?? [], 'Task Attachments');

        DesignTaskCommentAttachment::query()
            ->whereHas('comment', fn ($q) => $q->where('design_task_id', $task->id))
            ->get()
            ->each(function ($a) use (&$items) {
                $items[] = ['group' => 'Comment Attachments', 'name' => $a->original_name ?: basename($a->path), 'path' => $a->path, 'disk' => $a->disk ?: 'spaces'];
            });

        DesignTaskEodRecord::query()->where('design_task_id', $task->id)->whereNotNull('attachment_path')->get()
            ->each(function ($r) use (&$items) {
                $items[] = ['group' => 'Creative Files (Designer Updates)', 'name' => $r->attachment_original_name ?: basename($r->attachment_path), 'path' => $r->attachment_path, 'disk' => $r->attachment_disk ?: 'spaces'];
            });

        $seen = [];

        return array_values(array_filter($items, function ($i) use (&$seen) {
            $k = $i['disk'].'|'.$i['path'];

            return isset($seen[$k]) ? false : ($seen[$k] = true);
        }));
    }

    /** @return array{path:string,disk:string,name:string}|null */
    public function find(DesignTask $task, string $path): ?array
    {
        foreach ($this->for($task) as $item) {
            if ($item['path'] === $path) {
                return $item;
            }
        }

        return null;
    }
}
