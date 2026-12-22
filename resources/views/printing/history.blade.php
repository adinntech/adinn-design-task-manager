@extends('layouts.app')
@section('title', 'Printing Team - Printing History')
@section('workspace-title', 'Printing History')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <span aria-current="page">Printing History</span>
@endsection
@include('printing.partials.head')

@section('content')
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $num = fn ($v) => \App\Support\Printing\Duration::number($v);
    $filtered = $filters['search'] !== '' || $filters['machine'] !== '' || $filters['from'] !== '' || $filters['to'] !== '' || $filters['status'] !== 'completed';
@endphp
<div class="ops sj aj pt">
    <header class="sj-head">
        <div class="sj-title"><h1>Printing History</h1></div>
        <p>Printed jobs of both operators.</p>
    </header>

    <section class="sj-card sj-jobs">
        <form class="pt-filters" method="GET" action="{{ route('printing.history') }}" role="search">
            <strong>{{ $jobs->total() }} {{ $jobs->total() === 1 ? 'job' : 'jobs' }}</strong>
            <select name="status" aria-label="Status" onchange="this.form.submit()">@foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>@endforeach</select>
            <select name="machine" aria-label="Machine" onchange="this.form.submit()"><option value="">All machines</option>@foreach($machines as $key => $name)<option value="{{ $key }}" @selected($filters['machine'] === $key)>{{ $name }}</option>@endforeach</select>
            <label>From <input type="date" name="from" value="{{ $filters['from'] }}" onchange="this.form.submit()"></label>
            <label>To <input type="date" name="to" value="{{ $filters['to'] }}" onchange="this.form.submit()"></label>
            <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Search Job ID, Task ID, project or client" aria-label="Search" maxlength="100" autocomplete="off">
            @if($filtered)<a href="{{ route('printing.history') }}">Clear</a>@endif
        </form>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-table" data-testid="pt-history">
                <thead><tr><th>Print Job ID</th><th>Task ID</th><th>Client / Task</th><th>Machine</th><th>Media Type</th><th>Started</th><th>Completed</th><th>Actual Sq. Ft. / Quantity</th><th>Printing Time</th><th>Final Status</th><th>Operator</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse($jobs as $a)
                        <tr data-row="{{ $a->task->task_id }}">
                            <td data-label="Print Job ID"><span><b>{{ $a->task->print_id ?: $a->task->task_id }}</b><small class="rw-time">{{ $a->task->zoho_project_number }}</small></span></td>
                            <td class="sj-mono pt-tid" data-label="Task ID">{{ $a->task->task_id }}</td>
                            <td data-label="Client / Task"><span>{{ $a->task->party_name ?: $dash }}<small class="rw-time">{{ $a->task->task_name }}</small></span></td>
                            <td data-label="Machine">{{ $a->machineName() }}</td>
                            <td data-label="Media Type">{{ $a->task->mediaTypeLabel() ?: $dash }}</td>
                            <td data-label="Started">{{ $a->started_at->format('d M Y, h:i A') }}</td>
                            <td data-label="Completed">{{ $a->completed_at?->format('d M Y, h:i A') ?? $dash }}</td>
                            <td data-label="Actual Sq. Ft. / Quantity"><span>{{ $a->printed_sq_ft !== null ? $num($a->printed_sq_ft).' sq. ft.' : $dash }}@if($a->printed_quantity)<small class="rw-time">Qty {{ $num($a->printed_quantity) }}</small>@endif</span></td>
                            <td data-label="Printing Time">{{ $durations[$a->id]['active'] }}</td>
                            <td data-label="Final Status"><span class="sj-status sj-st-{{ $a->tone() }}">{{ $a->statusLabel() }}</span></td>
                            <td data-label="Operator">{{ $a->starter?->name ?? $a->completer?->name ?? $dash }}</td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('printing.job.show', $a->task->task_id) }}" aria-label="View {{ $a->task->print_id }}">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="12"><div class="sj-empty"><strong>{{ $filtered ? 'No jobs match these filters.' : 'No printed jobs yet.' }}</strong><span>{{ $filtered ? '' : 'A job moves here when you confirm Printing Complete.' }}</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($jobs->hasPages())
            <nav class="sj-pager" aria-label="Pages"><span class="sj-showing">Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span><span class="sj-pager-right">
                @if($jobs->previousPageUrl())<a class="sj-view" href="{{ $jobs->previousPageUrl() }}">Previous</a>@endif
                @if($jobs->nextPageUrl())<a class="sj-view" href="{{ $jobs->nextPageUrl() }}">Next</a>@endif
            </span></nav>
        @endif
    </section>
</div>
@endsection
