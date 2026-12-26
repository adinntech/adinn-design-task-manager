@extends('layouts.app')
@section('title', 'Operations Head - All Jobs')
@section('workspace-title', 'All Jobs')
@section('workspace-subtitle', 'Operations Head')
@section('ops-crumbs')
    <span aria-current="page">All Jobs</span>
@endsection
@include('operations-head.partials.head')

@section('content')
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $filtered = array_filter($filters) !== [];
@endphp
<div class="ops sj oh">
    <header class="sj-head">
        <div class="sj-title"><h1>All Jobs</h1></div>
        <p>Every job sent to the Operational Team.</p>
    </header>

    <div class="oh-chips" role="list" aria-label="Job status">
        <a role="listitem" class="oh-chip {{ $filters['status'] === '' ? 'is-on' : '' }}" href="{{ route('ops-head.jobs.index', array_filter([...$filters, 'status' => null])) }}">All <b>{{ $counts['total'] }}</b></a>
        @foreach($statuses as $key => $status)
            <a role="listitem" class="oh-chip oh-c-{{ $status['tone'] }} {{ $filters['status'] === $key ? 'is-on' : '' }}" href="{{ route('ops-head.jobs.index', array_filter([...$filters, 'status' => $key])) }}" data-testid="oh-chip-{{ $key }}"><i aria-hidden="true"></i>{{ $status['label'] }} <b>{{ $counts[$key] }}</b></a>
        @endforeach
    </div>

    <section class="sj-card sj-jobs">
        <form class="pt-filters oh-filters" method="GET" action="{{ route('ops-head.jobs.index') }}" role="search" data-testid="oh-filters">
            <strong>{{ $jobs->total() }} {{ $jobs->total() === 1 ? 'job' : 'jobs' }}</strong>
            <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Task ID, Print ID, task name or client" aria-label="Search Task ID or Task Name" maxlength="100" autocomplete="off">
            <select name="vertical" aria-label="Vertical" onchange="this.form.submit()"><option value="">All verticals</option>@foreach($verticals as $key => $label)<option value="{{ $key }}" @selected($filters['vertical'] === $key)>{{ $label }}</option>@endforeach</select>
            <select name="stage" aria-label="Current stage" onchange="this.form.submit()"><option value="">All stages</option>@foreach($stages as $key => $label)<option value="{{ $key }}" @selected($filters['stage'] === $key)>{{ $label }}</option>@endforeach</select>
            <select name="status" aria-label="Job status" onchange="this.form.submit()"><option value="">All statuses</option>@foreach($statuses as $key => $status)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $status['label'] }}</option>@endforeach</select>
            <select name="method" aria-label="Production method" onchange="this.form.submit()"><option value="">All methods</option>@foreach($methods as $key => $label)<option value="{{ $key }}" @selected($filters['method'] === $key)>{{ $label }}</option>@endforeach</select>
            <button type="submit" class="oh-go">Search</button>
            @if($filtered)<a href="{{ route('ops-head.jobs.index') }}">Clear</a>@endif
        </form>
        <div class="sj-table-wrap">
            <table class="sj-table oh-table" data-testid="oh-jobs">
                <thead><tr><th>Task ID</th><th>Task Name / Client</th><th>Vertical</th><th>Designer</th><th>Operational Review</th><th>Current Stage</th><th>Method</th><th>Flex Ready Deadline</th><th>Job Status</th><th>Last Updated</th><th><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                    @forelse($jobs as $row)
                        <tr data-row="{{ $row['task_id'] }}">
                            <td data-label="Task ID"><span><b>{{ $row['task_id'] }}</b><small class="rw-time">{{ $row['print_id'] }}</small></span></td>
                            <td data-label="Task Name / Client"><span>{{ $row['task_name'] }}<small class="rw-time">{{ $row['client'] ?: $dash }}</small></span></td>
                            <td data-label="Vertical">{{ $row['vertical_label'] }}</td>
                            <td data-label="Designer">{{ $row['designer'] ?: $dash }}</td>
                            <td data-label="Operational Review"><span class="oh-review">{{ $row['review_status']['label'] }}</span></td>
                            <td data-label="Current Stage">{{ $row['stage']['label'] }}</td>
                            <td data-label="Method">{{ $row['method'] ?: $dash }}</td>
                            <td data-label="Flex Ready Deadline">{!! $row['deadline'] ? e($row['deadline']->format('d M Y')).'<small class="rw-time">'.e($row['deadline']->format('h:i A')).'</small>' : e($dash) !!}</td>
                            <td data-label="Job Status">@include('operations-head.partials.status', ['status' => $row['status']])</td>
                            <td data-label="Last Updated"><span>{{ $row['updated_at']?->format('d M Y') }}<small class="rw-time">{{ $row['updated_at']?->format('h:i A') }}</small></span></td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('ops-head.jobs.show', $row['task_id']) }}" aria-label="View {{ $row['task_id'] }}" data-testid="oh-view">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="11"><div class="sj-empty">
                            <strong>{{ $filtered ? 'No jobs match these filters.' : 'No jobs yet.' }}</strong>
                            <span>{{ $filtered ? 'Clear the filters to see every job.' : 'Jobs appear here when a Designer moves them to the Operational Team.' }}</span>
                        </div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($jobs->hasPages())<nav class="oh-pages" aria-label="Pages">{{ $jobs->links() }}</nav>@endif
    </section>
</div>
@endsection
