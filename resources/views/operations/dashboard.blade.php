@extends('layouts.app')
@section('title', 'Operational Team - Dashboard')
@section('workspace-title', 'Dashboard')
@section('workspace-subtitle', 'Operational Team')
@include('operations.partials.head')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations-pages.css') }}?v={{ @filemtime(public_path('css/operations-pages.css')) }}">
@endpush

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
@php
    // One Lucide outline icon per status card.
    $statusIcons = [
        'received' => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'under_review' => '<path d="M5 22h14"/><path d="M5 2h14"/><path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22"/><path d="M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2"/>',
        'correction_required' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
        'hold' => '<circle cx="12" cy="12" r="10"/><line x1="10" x2="10" y1="15" y2="9"/><line x1="14" x2="14" y1="15" y2="9"/>',
        'resubmitted' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 12v6"/><path d="m15 15-3-3-3 3"/>',
        'approved' => '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
    ];
@endphp
<div class="ops opsr jr dbx">
    <header class="jr-head dbx-head"><h1>Dashboard</h1><p class="opsr-muted">Jobs in your verticals.</p></header>

    <section class="jr-stats" aria-label="Status counts" data-testid="ops-dashboard-counts">
        {{-- The two Outsource statuses have no card here: those jobs are in Approved Jobs > Outsource Printing. --}}
        @foreach(\Illuminate\Support\Arr::except($workflow, ['outsource_details_pending', 'outsource_pending']) as $key => $meta)
            @php
                $href = match ($key) {
                    'approved' => route('operations.queue'),
                    default => route('operations.submissions.index', ['status' => $key]),
                };
            @endphp
            <a class="ops-card jr-stat jr-stat-{{ $meta['tone'] }} dbx-stat" href="{{ $href }}" data-status="{{ $key }}">
                <span class="dbx-ico" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $statusIcons[$key] ?? '<circle cx="12" cy="12" r="10"/>' !!}</svg></span>
                <span class="dbx-stat-body"><b data-count="{{ $counts[$key] ?? 0 }}">{{ $counts[$key] ?? 0 }}</b><span>{{ $meta['label'] }}</span></span>
                <svg class="dbx-go" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
            </a>
        @endforeach
    </section>

    <section class="ops-card jr-card dbx-panel">
        <h2>Recent Activity <a class="jr-more" href="{{ route('operations.submissions.index') }}">All jobs &rarr;</a></h2>
        <div class="jr-table-wrap">
            <table class="jr-table">
                <thead><tr><th>Task ID</th><th>Print ID</th><th>Client</th><th>Designer</th><th>Status</th><th>Updated</th><th></th></tr></thead>
                <tbody>
                    @forelse($recent as $task)
                        @php $b = $task->operationsStageBadge(); @endphp
                        <tr>
                            <td class="ops-strong" data-label="Task ID">{{ $task->task_id }}</td>
                            <td data-label="Print ID">{{ \App\Services\Operations\IncomingSubmissionService::printIdOf($task) }}</td>
                            <td data-label="Client">{{ $task->party_name ?: $dash }}</td>
                            <td data-label="Designer">{{ $task->designer?->name ?? $dash }}</td>
                            <td data-label="Status"><span class="ops-badge ops-badge-{{ $b['tone'] }}">{{ $b['label'] }}</span></td>
                            <td data-label="Updated">{{ $task->updated_at?->format('d M Y, h:i A') }}</td>
                            <td><a class="ops-view" href="{{ route('operations.submissions.show', $task->task_id) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>View</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="opsr-muted">No jobs in your verticals yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
