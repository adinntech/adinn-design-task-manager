@extends('layouts.app')
@section('title', 'Operations Head - Rejected Jobs')
@section('workspace-title', 'Rejected Jobs')
@section('workspace-subtitle', 'Operations Head')
@section('ops-crumbs')
    <span aria-current="page">Rejected Jobs</span>
@endsection
@include('operations-head.partials.head')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops sj oh">
    <header class="sj-head">
        <div class="sj-title"><h1>Rejected Jobs</h1></div>
        <p>Jobs you rejected, with their full history.</p>
    </header>
    <section class="sj-card sj-jobs">
        <form class="pt-filters oh-filters" method="GET" action="{{ route('ops-head.rejected.index') }}" role="search">
            <strong>{{ $rows->count() }} {{ $rows->count() === 1 ? 'job' : 'jobs' }}</strong>
            <input type="search" name="search" value="{{ $search }}" placeholder="Task ID, task name or client" aria-label="Search" maxlength="100" autocomplete="off">
            <button type="submit" class="oh-go">Search</button>
            @if($search !== '')<a href="{{ route('ops-head.rejected.index') }}">Clear</a>@endif
        </form>
        <div class="sj-table-wrap">
            <table class="sj-table oh-table" data-testid="oh-rejected">
                <thead><tr><th>Task ID</th><th>Task Name / Client</th><th>Vertical</th><th>Rejected</th><th>Reason</th><th><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr data-row="{{ $row['task_id'] }}">
                            <td data-label="Task ID"><span><b>{{ $row['task_id'] }}</b><small class="rw-time">{{ $row['print_id'] }}</small></span></td>
                            <td data-label="Task Name / Client"><span>{{ $row['task_name'] }}<small class="rw-time">{{ $row['client'] ?: $dash }}</small></span></td>
                            <td data-label="Vertical">{{ $row['vertical_label'] }}</td>
                            <td data-label="Rejected"><span>{{ $row['task']->head_control_at?->format('d M Y, h:i A') }}<small class="rw-time">{{ $names[$row['task']->head_control_by] ?? $dash }}</small></span></td>
                            <td data-label="Reason" class="oh-reason-cell">{{ $row['task']->head_control_reason }}</td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('ops-head.jobs.show', $row['task_id']) }}" data-testid="oh-view">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="6"><div class="sj-empty"><strong>No rejected jobs.</strong><span>A job you reject on its page is moved here.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
