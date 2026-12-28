<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskCommentAttachment;
use App\Models\DesignTaskEodRecord;
use Illuminate\Support\Facades\Storage;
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

        foreach ($task->printing_attachments ?? [] as $file) {
            $items[] = ['group' => 'Printing Files', 'name' => $file['name'], 'path' => $file['path'], 'disk' => $file['disk'] ?? 'spaces'];
        }

        array_push($items, ...$this->referenceFiles($task));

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

    /**
     * Only the files BD attached to the original ticket (the requirements JSON), in a stable order.
     * Screen 03 shows these as "Original BD References" and addresses them by index.
     *
     * @return array<int, array{group:string,name:string,path:string,disk:string}>
     */
    public function referenceFiles(DesignTask $task): array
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

        $walk($task->requirements ?? [], 'Task Attachments');

        $seen = [];

        return array_values(array_filter($items, function ($i) use (&$seen) {
            return isset($seen[$i['path']]) ? false : ($seen[$i['path']] = true);
        }));
    }

    /**
     * Every file sent with this task's Progress Updates (first and extra files), newest update first.
     * Prepare Printing File shows them as references; the records and files are only read.
     *
     * @return array<int, array{disk:string,path:string,name:string,reference:string,url:string}>
     */
    public function progressFiles(DesignTask $task): array
    {
        $files = [];
        $count = [];

        $records = DesignTaskEodRecord::query()->where('design_task_id', $task->id)->orderBy('submitted_at')->orderBy('id')->get();
        foreach ($records as $record) {
            $label = ['rework' => 'Rework update', DesignTaskEodRecord::OPERATION_REWORK => 'Operation Rework update'][$record->update_type] ?? 'Submission'; // numbered as on the Progress Updates tab
            $count[$label] = ($count[$label] ?? 0) + 1;
            $reference = $label.' '.$count[$label].($record->submitted_at ? ' · '.$record->submitted_at->format('d M Y · h:i A') : '');

            $own = [];
            foreach ($record->storedFiles() as $file) {
                $own[$file['disk'].'|'.$file['path']] ??= $file + ['reference' => $reference, 'url' => Storage::disk($file['disk'])->url($file['path'])];
            }
            $files = $own + $files;
        }

        return array_values($files);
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
