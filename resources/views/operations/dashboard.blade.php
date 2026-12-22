@extends('layouts.app')
@section('title', 'Operational Team - Dashboard')
@section('workspace-title', 'Dashboard')
@section('workspace-subtitle', 'Operational Team')
@include('operations.partials.head')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops opsr jr">
    <header class="jr-head"><h1>Dashboard</h1><p class="opsr-muted">Jobs in your verticals.</p></header>

    <section class="jr-stats" aria-label="Status counts" data-testid="ops-dashboard-counts">
        {{-- The two Outsource statuses have no card here: those jobs are in Approved Jobs > Outsource Printing. --}}
        @foreach(\Illuminate\Support\Arr::except($workflow, ['outsource_details_pending', 'outsource_pending']) as $key => $meta)
            @php
                $href = match ($key) {
                    'approved' => route('operations.queue'),
                    default => route('operations.submissions.index', ['status' => $key]),
                };
            @endphp
            <a class="ops-card jr-stat jr-stat-{{ $meta['tone'] }}" href="{{ $href }}" data-status="{{ $key }}">
                <b>{{ $counts[$key] ?? 0 }}</b><span>{{ $meta['label'] }}</span>
            </a>
        @endforeach
    </section>

    <section class="ops-card jr-card">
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
                            <td><a class="ops-view" href="{{ route('operations.submissions.show', $task->task_id) }}">View</a></td>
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
