{{-- Operations handover info, the Designer's submission and the WeTransfer artwork links. Expects $task; optional $canEditLinks (bool). --}}
@php($links = $task->wetransfer_links ?? [])
{{-- A completed task is a record: nothing on this tab can be edited, whoever opens it. --}}
@php($canEditLinks = ($canEditLinks ?? false) && $task->status !== 'completed')
<div class="panel" style="margin-bottom:14px">
    <div class="panel-header">
        <div class="panel-title">Operations</div>
        @if($task->operations_status)
            <span class="badge badge-warning">{{ \App\Models\DesignTask::OPERATIONS_STATUSES[$task->operations_status] ?? ucwords(str_replace('_',' ',$task->operations_status)) }}</span>
        @endif
    </div>
    <div class="panel-body">
        @if($task->operations_status)
            <p style="font-size:11px;color:#667085;margin:0 0 12px">
                Handed over to Operations {{ optional($task->operations_handed_over_at)->format('d M Y, h:i A') }}@if($task->operationsHandedOverBy) by {{ $task->operationsHandedOverBy->name }}@endif.
                {{ $task->hasOpenOperationsCorrection() && $task->status !== 'completed' ? 'Operations returned it for rework.' : 'The design work is completed; the Operations workflow continues separately.' }}
            </p>
            @include('partials.operations-submission', ['task' => $task])
        @else
            <p style="font-size:11px;color:#667085;margin:0 0 12px">This task has not been moved to Operations yet.</p>
        @endif

        <div class="label">WeTransfer Artwork Link</div>
        @forelse($links as $i => $url)
            <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px">
                <a class="file-link" href="{{ $url }}" target="_blank" rel="noopener noreferrer" style="word-break:break-all">{{ $url }}</a>
                @if($canEditLinks)
                    <form method="POST" action="{{ route('tasks.wetransfer-links.destroy', [$task, $i]) }}" onsubmit="return confirm('Remove this link?')">
                        @csrf @method('DELETE')
                        <button class="btn btn-danger" style="padding:4px 8px;font-size:10px">Remove</button>
                    </form>
                @endif
            </div>
        @empty
            <div style="font-size:11px;color:#98a2b3;margin-bottom:6px">No WeTransfer link added yet.</div>
        @endforelse

        @if(!empty($task->printing_attachments))
            <div class="label" style="margin-top:12px">Printing Files</div>
            @foreach($task->printing_attachments as $i => $file)
                <div style="display:flex;gap:8px;align-items:center;margin-bottom:6px;font-size:11px">
                    <span style="word-break:break-all">{{ $file['name'] }}</span>
                    <span class="badge">{{ strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                    <a class="file-link" href="{{ route('tasks.printing-attachments.download', [$task, $i]) }}">Download</a>
                </div>
            @endforeach
        @endif

        @if($canEditLinks)
            <form method="POST" action="{{ route('tasks.wetransfer-links.store', $task) }}" style="display:flex;gap:8px;margin-top:8px">
                @csrf
                <input class="premium-input" name="link" placeholder="https://we.tl/…" value="{{ old('link') }}" required>
                <button class="btn btn-primary" type="submit">Add Link</button>
            </form>
            @error('link')<div style="color:#b4232f;font-size:11px;margin-top:5px">{{ $message }}</div>@enderror
        @endif
    </div>
</div>
