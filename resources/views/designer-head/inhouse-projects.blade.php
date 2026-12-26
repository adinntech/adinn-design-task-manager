@extends('layouts.app')

@section('title', 'In-house Projects')
@section('workspace-title', 'In-house Projects')
@section('workspace-subtitle', 'Approve BD and Designer jobs')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/inhouse-projects.css') }}?v={{ @filemtime(public_path('css/inhouse-projects.css')) }}">
@endpush

@section('content')
@php
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $cardList = [
        'total' => ['Total Sq. Ft.', 'Every In-house project', '<path d="M3 3h18v18H3z"/><path d="M3 9h18M9 21V9"/>'],
        'approved' => ['Approved Sq. Ft.', 'Approved by you', '<path d="M20 6 9 17l-5-5"/>'],
        'rejected' => ['Rejected Sq. Ft.', 'Rejected before any work', '<circle cx="12" cy="12" r="9"/><path d="m15 9-6 6M9 9l6 6"/>'],
        'completed' => ['Completed Sq. Ft.', 'Approved and printed', '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6z"/>'],
        'aborted' => ['Aborted Sq. Ft.', 'Stopped after work started', '<circle cx="12" cy="12" r="9"/><path d="M10 15V9M14 15V9"/>'],
    ];
    $verticalLabel = fn ($v) => \App\Models\User::OPERATION_VERTICALS[$v] ?? ucwords(str_replace('_', ' ', (string) $v));
@endphp
<div class="ihp" x-data="{ act: null, task: '', name: '', url: '' }" @keydown.escape.window="act = null">
    @if($errors->any())
        <div class="ihp-flash is-bad" role="alert" data-testid="ihp-error">{{ $errors->first() }}</div>
    @endif

    <div class="ihp-cards" role="group" aria-label="In-house project Sq. Ft.">
        @foreach($cardList as $key => [$label, $help, $icon])
            <a class="ihp-card is-{{ $key }} {{ ($stage === $key || ($key === 'total' && $stage === '')) ? 'is-active' : '' }}"
               href="{{ route('designer-head.inhouse.index', $key === 'total' ? [] : ['stage' => $key]) }}" data-testid="ihp-card-{{ $key }}">
                <span class="ihp-card-ico" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $icon !!}</svg></span>
                <span class="ihp-card-body">
                    <span>{{ $label }}</span>
                    <b data-testid="ihp-sqft-{{ $key }}">{{ $num($cards[$key]['sq_ft']) }}</b>
                    <small>{{ $cards[$key]['jobs'] }} {{ $cards[$key]['jobs'] === 1 ? 'job' : 'jobs' }} &middot; {{ $help }}</small>
                </span>
            </a>
        @endforeach
    </div>

    <section class="ihp-panel">
        <form class="ihp-filters" method="GET" action="{{ route('designer-head.inhouse.index') }}" role="search">
            <nav class="ihp-tabs" aria-label="Stage">
                <a href="{{ route('designer-head.inhouse.index', array_filter(['search' => $search])) }}" class="{{ $stage === '' ? 'is-active' : '' }}">All</a>
                @foreach($stages as $key => $label)
                    <a href="{{ route('designer-head.inhouse.index', array_filter(['stage' => $key, 'search' => $search])) }}" class="{{ $stage === $key ? 'is-active' : '' }}" data-testid="ihp-tab-{{ $key }}">{{ $label }}@if($key === 'pending' && $cards['pending']['jobs'])<i>{{ $cards['pending']['jobs'] }}</i>@endif</a>
                @endforeach
            </nav>
            @if($stage !== '')<input type="hidden" name="stage" value="{{ $stage }}">@endif
            <input type="search" name="search" value="{{ $search }}" placeholder="Search Task ID or Task Name" aria-label="Search Task ID or Task Name" maxlength="100" autocomplete="off">
        </form>

        <div class="ihp-table-wrap">
            <table class="ihp-table" data-testid="ihp-table">
                <thead><tr><th>Task</th><th>Vertical</th><th>Created By</th><th>Created On</th><th>Designer</th><th class="is-num">Sq. Ft.</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                    @forelse($projects as $p)
                        @php
                            $st = \App\Services\InhouseProjectService::stageOf($p);
                            $creator = \App\Services\InhouseProjectService::creatorOf($p);
                        @endphp
                        <tr data-project="{{ $p->task_id }}">
                            {{-- Every listed project opens its Overview. --}}
                            <td data-label="Task"><a class="ihp-task" href="{{ route('designer-head.inhouse.show', $p) }}" data-testid="ihp-open"><b>{{ $p->task_name }}</b><small>{{ $p->task_id }}</small></a></td>
                            <td data-label="Vertical">{{ $verticalLabel($p->vertical) }}</td>
                            <td data-label="Created By">{{ $creator?->name ?? '—' }}<small class="ihp-sub">{{ $p->bd_approval_status !== null ? 'Designer · confirmed by BD' : 'BD' }}</small></td>
                            <td data-label="Created On">{{ $p->created_at?->format('d M Y') }}<small class="ihp-sub">{{ $p->created_at?->format('h:i A') }}</small></td>
                            <td data-label="Designer">{{ $p->designer?->name ?? '—' }}</td>
                            <td data-label="Sq. Ft." class="is-num">{{ $p->inhouse_sq_ft !== null ? $num($p->inhouse_sq_ft) : '—' }}</td>
                            <td data-label="Status"><span class="ihp-st is-{{ $st }}">{{ $stages[$st] }}</span>
                                @if($p->dh_reason && in_array($st, ['rejected', 'aborted'], true))<small class="ihp-sub" title="{{ $p->dh_reason }}">{{ \Illuminate\Support\Str::limit($p->dh_reason, 60) }}</small>@endif
                                @if($p->dh_decided_at && $st !== 'pending')<small class="ihp-sub">{{ $p->dh_decided_at->format('d M Y, h:i A') }}</small>@endif
                            </td>
                            <td class="ihp-act">
                                <a class="ihp-btn is-ghost is-link" href="{{ route('designer-head.inhouse.show', $p) }}" data-testid="ihp-view">Overview</a>
                                @if($st === 'pending')
                                    <form method="POST" action="{{ route('designer-head.inhouse.approve', $p) }}" onsubmit="return confirm('Approve {{ $p->task_id }}? It goes to {{ addslashes($p->designer?->name ?? 'the designer') }} as a New Assignment.')">@csrf
                                        <button type="submit" class="ihp-btn is-ok" data-testid="ihp-approve">Approve</button>
                                    </form>
                                    <button type="button" class="ihp-btn is-bad" @click="act = 'reject'; task = @js($p->task_id); name = @js($p->task_name); url = @js(route('designer-head.inhouse.reject', $p)); $nextTick(() => $refs.reason.focus())" data-testid="ihp-reject">Reject</button>
                                @elseif(\App\Services\InhouseProjectService::canAbort($p))
                                    <button type="button" class="ihp-btn is-ghost" @click="act = 'abort'; task = @js($p->task_id); name = @js($p->task_name); url = @js(route('designer-head.inhouse.abort', $p)); $nextTick(() => $refs.reason.focus())" data-testid="ihp-abort">Abort</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8"><div class="ihp-empty"><strong>{{ $search !== '' ? 'No projects match this search.' : 'No In-house projects here yet.' }}</strong><span>In-house tasks created by BD and Designers appear here for your approval.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($projects->hasPages())
            <nav class="ihp-pager" aria-label="Pages"><span>Page {{ $projects->currentPage() }} of {{ $projects->lastPage() }}</span><span>
                @if($projects->previousPageUrl())<a href="{{ $projects->previousPageUrl() }}">Previous</a>@endif
                @if($projects->nextPageUrl())<a href="{{ $projects->nextPageUrl() }}">Next</a>@endif
            </span></nav>
        @endif
    </section>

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
