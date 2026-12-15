@extends('layouts.app')
@section('title', $task->task_id.' - Operations')
@section('workspace-title', 'Operations Task')
@section('workspace-subtitle', $task->task_id.' — '.$task->display_task_name)
@section('content')
<div style="margin-bottom:12px"><a href="{{ route('operations.tasks.index') }}" class="btn btn-secondary">← Back to Operations</a></div>
@include('partials.operations-panel', ['task' => $task, 'canEditLinks' => true])

<div class="panel" style="margin-bottom:14px">
    <div class="panel-header"><div class="panel-title">Project Details</div></div>
    <div class="panel-body">
        <div class="info-grid">
            @foreach([
                'Task ID' => $task->task_id, 'Task Name' => $task->display_task_name, 'Client' => $task->party_name,
                'Vertical' => ucwords(str_replace('_',' ',$task->vertical)), 'Task Nature' => ucwords(str_replace('_',' ',(string) $task->task_nature)),
                'Priority' => ucfirst((string) $task->priority), 'Due' => optional($task->due_at)->format('d M Y'), 'Creatives' => $task->total_creatives,
                'BD' => $task->assigner->name ?? '—', 'Designer' => $task->designer->name ?? '—', 'Zoho Project No.' => $task->zoho_project_number ?: '—',
            ] as $k => $v)
                <div class="info-item"><span>{{ $k }}</span><strong>{{ $v }}</strong></div>
            @endforeach
        </div>
    </div>
</div>

<div class="panel" style="margin-bottom:14px">
    <div class="panel-header"><div class="panel-title">Files &amp; Attachments</div></div>
    <div class="panel-body">
        @forelse($attachments as $group => $files)
            <div class="label" style="margin-top:8px">{{ $group }}</div>
            @foreach($files as $f)
                <div style="margin-bottom:5px"><a class="file-link" href="{{ route('operations.tasks.attachments.download', ['task' => $task, 'file' => base64_encode($f['path'])]) }}">{{ $f['name'] }}</a></div>
            @endforeach
        @empty
            <div class="empty-state">No files attached to this task.</div>
        @endforelse
    </div>
</div>

<div class="panel">
    <div class="panel-header"><div class="panel-title">Task History</div></div>
    <div class="panel-body">
        <div class="activity-list">
            @foreach($histories as $h)
                <div class="activity-item">
                    <strong>{{ \App\Services\DesignTaskStatusService::STATUSES[$h->to_status] ?? ucwords(str_replace('_',' ',$h->to_status)) }}</strong>
                    <p>{{ $h->note }} — {{ $h->changedBy->name ?? 'System' }}, {{ $h->created_at->format('d M Y, h:i A') }}</p>
                </div>
            @endforeach
        </div>
    </div>
</div>
@endsection
