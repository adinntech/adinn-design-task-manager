@extends('layouts.app')
@section('title', 'Operations Head - Dashboard')
@section('workspace-title', 'Dashboard')
@section('workspace-subtitle', 'Operations Head')
@section('ops-crumbs')
    <span aria-current="page">Dashboard</span>
@endsection
@include('operations-head.partials.head')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops sj oh">
    <header class="sj-head">
        <div class="sj-title"><h1>Dashboard</h1></div>
        <p>All verticals. Select a status to see its jobs.</p>
    </header>

    <div class="oh-cards" data-testid="oh-counts">
        @foreach($statuses as $key => $status)
            <a class="oh-card oh-c-{{ $status['tone'] }}" href="{{ route('ops-head.jobs.index', ['status' => $key]) }}" data-testid="oh-card-{{ $key }}">
                <span><i aria-hidden="true"></i>{{ $status['label'] }}</span><b data-testid="oh-count-{{ $key }}">{{ $counts[$key] }}</b>
            </a>
        @endforeach
    </div>

    <section class="sj-card">
        <header class="oh-card-head"><h2>Recently updated</h2><a href="{{ route('ops-head.jobs.index') }}">All Jobs</a></header>
        <div class="sj-table-wrap">
            <table class="sj-table oh-table" data-testid="oh-recent">
                <thead><tr><th>Task ID</th><th>Task Name / Client</th><th>Vertical</th><th>Method</th><th>Current Stage</th><th>Job Status</th><th>Last Updated</th><th><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                    @forelse($recent as $row)
                        <tr data-row="{{ $row['task_id'] }}">
                            <td data-label="Task ID"><span><b>{{ $row['task_id'] }}</b><small class="rw-time">{{ $row['print_id'] }}</small></span></td>
                            <td data-label="Task Name / Client"><span>{{ $row['task_name'] }}<small class="rw-time">{{ $row['client'] ?: $dash }}</small></span></td>
                            <td data-label="Vertical">{{ $row['vertical_label'] }}</td>
                            <td data-label="Method">{{ $row['method'] ?: $dash }}</td>
                            <td data-label="Current Stage">{{ $row['stage']['label'] }}</td>
                            <td data-label="Job Status">@include('operations-head.partials.status', ['status' => $row['status']])</td>
                            <td data-label="Last Updated"><span>{{ $row['updated_at']?->format('d M Y') }}<small class="rw-time">{{ $row['updated_at']?->format('h:i A') }}</small></span></td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('ops-head.jobs.show', $row['task_id']) }}" aria-label="View {{ $row['task_id'] }}" data-testid="oh-mini-row">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="8"><div class="sj-empty"><strong>No jobs have reached the Operational Team yet.</strong></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    @if($rejectedCount > 0)
        <p class="oh-foot"><a href="{{ route('ops-head.rejected.index') }}">{{ $rejectedCount }} rejected {{ $rejectedCount === 1 ? 'job' : 'jobs' }}</a> are kept on the Rejected Jobs page.</p>
    @endif
</div>
@endsection
