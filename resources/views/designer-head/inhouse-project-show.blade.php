@extends('layouts.app')

@section('title', $task->task_id.' · In-house Project')
@section('workspace-title', 'Project Overview')
@section('workspace-subtitle', 'In-house project')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/inhouse-projects.css') }}?v={{ @filemtime(public_path('css/inhouse-projects.css')) }}">
@endpush

@section('content')
@php
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $label = fn ($v) => \Illuminate\Support\Str::headline(str_replace('_', ' ', (string) $v));
    $verticalLabel = fn ($v) => \App\Models\User::OPERATION_VERTICALS[$v] ?? $label($v);
    $statusLabels = \App\Services\DesignTaskStatusService::STATUSES + \App\Models\DesignTask::INHOUSE_STATUS_LABELS
        + ['pending_bd_approval' => 'Awaiting BD Approval', 'bd_rejected' => 'Rejected by BD', 'draft' => 'Draft', 'prepare_printing_file' => 'Prepare Printing File', 'operations' => 'Operations'];
    $statusOf = fn ($s) => $s === null ? null : ($statusLabels[$s] ?? $label($s));
    $sourceLabels = [
        'task_created' => 'Created', 'designer' => 'Moved by Designer', 'draft_created' => 'Saved as draft', 'bd_approval' => 'BD decision',
        'designer_head_approved' => 'Approved by Designer Head', 'designer_head_rejected' => 'Rejected by Designer Head', 'designer_head_aborted' => 'Aborted by Designer Head',
    ];
    $description = trim((string) ($task->requirements['description'] ?? ''));
    $priority = strtolower((string) $task->priority);
    $icon = [
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'file' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>',
        'open' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
        'down' => '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/>',
        'area' => '<path d="M3 3h18v18H3z"/><path d="M3 9h18M9 21V9"/>',
    ];
    $svg = fn ($k) => '<svg viewBox="0 0 24 24" aria-hidden="true">'.$icon[$k].'</svg>';
@endphp
<div class="ihp ihv" x-data="{ act: null, task: @js($task->task_id), name: @js($task->task_name), url: '' }" @keydown.escape.window="act = null">
    @if($errors->any())
        <div class="ihp-flash is-bad" role="alert" data-testid="ihp-error">{{ $errors->first() }}</div>
    @endif

    <a class="ihv-back-link" href="{{ route('designer-head.inhouse.index') }}" data-testid="ihv-back">{!! $svg('back') !!}In-house Projects</a>

    {{-- Head: name, ID, status and the decision buttons. --}}
    <header class="ihv-head" data-testid="ihv-head" data-project="{{ $task->task_id }}">
        <div class="ihv-title">
            <span class="ihv-id">{{ $task->task_id }}</span>
            <h1>{{ $task->task_name }}</h1>
            <div class="ihv-meta">
                <span class="ihp-st is-{{ $stage }}" data-testid="ihv-stage">{{ $stages[$stage] }}</span>
                <span>Status: <b>{{ $statusOf($task->status) }}</b></span>
                @if($ownTeam && $stage !== 'pending')<a href="{{ route('designer-head.tasks.show', $task) }}" data-testid="ihv-task-page">Open task page</a>@endif
            </div>
        </div>
        <div class="ihv-actions">
            @if($stage === 'pending')
                <form method="POST" action="{{ route('designer-head.inhouse.approve', $task) }}" onsubmit="return confirm('Approve {{ $task->task_id }}? It goes to {{ addslashes($task->designer?->name ?? 'the designer') }} as a New Assignment.')">@csrf
                    <button type="submit" class="ihp-btn is-ok is-lg" data-testid="ihp-approve">Approve</button>
                </form>
                <button type="button" class="ihp-btn is-bad is-lg" @click="act = 'reject'; url = @js(route('designer-head.inhouse.reject', $task)); $nextTick(() => $refs.reason.focus())" data-testid="ihp-reject">Reject</button>
            @elseif($canAbort)
                <button type="button" class="ihp-btn is-ghost is-lg" @click="act = 'abort'; url = @js(route('designer-head.inhouse.abort', $task)); $nextTick(() => $refs.reason.focus())" data-testid="ihp-abort">Abort</button>
            @endif
        </div>
    </header>

    {{-- Key figures. --}}
    <section class="ihv-facts" aria-label="Key details">
        <div class="ihv-fact is-area"><span class="ihv-fact-ico">{!! $svg('area') !!}</span><div><small>Total Sq. Ft.</small><b data-testid="ihv-sqft">{{ $task->inhouse_sq_ft !== null ? $num($task->inhouse_sq_ft) : '—' }}</b></div></div>
        <div class="ihv-fact"><div><small>Vertical</small><b>{{ $verticalLabel($task->vertical) }}</b></div></div>
        <div class="ihv-fact"><div><small>Task Nature</small><b>{{ $label($task->task_nature) }}</b></div></div>
        <div class="ihv-fact"><div><small>Total Creatives</small><b>{{ $task->total_creatives }}</b></div></div>
        <div class="ihv-fact"><div><small>Priority</small><b class="ihv-pri is-{{ $priority }}">{{ $priority !== '' ? ucfirst($priority) : '—' }}</b></div></div>
        <div class="ihv-fact"><div><small>Due Date</small><b>{{ $task->due_at?->format('d M Y') ?? '—' }}</b>@if($task->due_at)<em>{{ $task->due_at->format('h:i A') }}</em>@endif</div></div>
    </section>

    <div class="ihv-grid">
        <div class="ihv-main">
            <section class="ihv-card" data-testid="ihv-description">
                <h2>Description</h2>
                @if($description !== '')<p class="ihv-desc">{{ $description }}</p>@else<p class="ihv-muted">No description given.</p>@endif
            </section>

            <section class="ihv-card" data-testid="ihv-files">
                <h2>Attachments <span class="ihv-count">{{ count($files) }}</span></h2>
                @forelse($files as $file)
                    <div class="ihv-file" data-testid="ihv-file">
                        <span class="ihv-file-ico">{!! $svg('file') !!}<i>{{ $file['ext'] }}</i></span>
                        <span class="ihv-file-name" title="{{ $file['name'] }}">{{ $file['name'] }}</span>
                        <a class="ihp-btn is-ghost is-link" href="{{ $file['url'] }}" target="_blank" rel="noopener">{!! $svg('open') !!}Open</a>
                        <a class="ihp-btn is-ghost is-link" href="{{ $file['url'] }}" download>{!! $svg('down') !!}Download</a>
                    </div>
                @empty
                    <p class="ihv-muted">No files were attached to this job.</p>
                @endforelse
            </section>

            <section class="ihv-card" data-testid="ihv-timeline">
                <h2>History</h2>
                {{-- One short card per step, latest first (the BD task page's Pipeline History look). --}}
                @include('partials.inhouse-history', ['history' => $history, 'rounds' => $rounds, 'style' => 'cards'])
            </section>
        </div>

        <aside class="ihv-side">
            <section class="ihv-card" data-testid="ihv-people">
                <h2>People</h2>
                <dl class="ihv-people">
                    <div><dt>Created By</dt><dd data-testid="ihv-creator">{{ $creator?->name ?? '—' }}<small>{{ $bd ? 'Designer' : 'BD' }} &middot; {{ $task->created_at?->format('d M Y, h:i A') }}</small></dd></div>
                    @if($bd)
                        <div><dt>Confirmed By BD</dt><dd>{{ $bd->name }}<small>{{ $task->bd_decided_at?->format('d M Y, h:i A') ?? '—' }}</small>@if(filled($task->bd_approval_comment))<small>&ldquo;{{ $task->bd_approval_comment }}&rdquo;</small>@endif</dd></div>
                    @endif
                    <div><dt>Designer</dt><dd>{{ $task->designer?->name ?? '—' }}</dd></div>
                </dl>
            </section>

            <section class="ihv-card ihv-decision is-{{ $stage }}" data-testid="ihv-decision">
                <h2>Designer Head Decision</h2>
                @if($stage === 'pending')
                    <p class="ihv-muted">Waiting for your approval. Once approved, it reaches {{ $task->designer?->name ?? 'the designer' }} as a New Assignment.</p>
                @else
                    <p><span class="ihp-st is-{{ $stage }}">{{ $stages[$stage] }}</span></p>
                    <dl class="ihv-people">
                        <div><dt>By</dt><dd>{{ $decider?->name ?? '—' }}<small>{{ $task->dh_decided_at?->format('d M Y, h:i A') }}</small></dd></div>
                        @if(filled($task->dh_reason))<div><dt>Reason</dt><dd data-testid="ihv-reason">{{ $task->dh_reason }}</dd></div>@endif
                    </dl>
                @endif
            </section>
        </aside>
    </div>

    {{-- Reject / Abort: the reason is required and is sent to the creator (and the designer for Abort). --}}
    <div class="ihp-back" x-show="act" x-cloak @click.self="act = null">
        <form class="ihp-modal" method="POST" :action="url" role="dialog" aria-modal="true" aria-labelledby="ihpModalTitle" data-testid="ihp-modal">@csrf
            <h2 id="ihpModalTitle" x-text="(act === 'abort' ? 'Abort ' : 'Reject ') + task"></h2>
            <p x-text="name"></p>
            <p class="ihp-note" x-text="act === 'abort' ? 'Work on this project stops and it leaves the designer\'s Kanban. This cannot be undone.' : 'The project will not be worked on. This cannot be undone.'"></p>
            <label for="ihpReason">Reason <i>*</i></label>
            <textarea id="ihpReason" name="reason" x-ref="reason" rows="3" maxlength="2000" required placeholder="Why is this project being stopped?" data-testid="ihp-reason"></textarea>
            <div class="ihp-modal-foot">
                <button type="button" class="ihp-btn is-ghost" @click="act = null">Cancel</button>
                <button type="submit" class="ihp-btn is-bad" x-text="act === 'abort' ? 'Abort Project' : 'Reject Project'" data-testid="ihp-confirm"></button>
            </div>
        </form>
    </div>
</div>
@endsection
