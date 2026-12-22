@extends('layouts.app')
@section('title', 'Operations Head - Outsource Jobs')
@section('workspace-title', 'Outsource Jobs')
@section('workspace-subtitle', 'Operations Head')
@section('ops-crumbs')
    <span aria-current="page">Outsource Jobs</span>
@endsection
@include('operations-head.partials.head')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops sj oh">
    <header class="sj-head">
        <div class="sj-title"><h1>Outsource Jobs</h1></div>
    </header>

    <div class="oh-tabs" role="tablist">
        <a role="tab" href="{{ route('ops-head.outsource.index', array_filter(['tab' => null, 'search' => $search])) }}" class="{{ $tab === 'operations' ? 'is-on' : '' }}" aria-selected="{{ $tab === 'operations' ? 'true' : 'false' }}" data-testid="oh-tab-ops">Operational Team Outsource <b>{{ $counts['operations'] }}</b></a>
        <a role="tab" href="{{ route('ops-head.outsource.index', array_filter(['tab' => 'printing', 'search' => $search])) }}" class="{{ $tab === 'printing' ? 'is-on' : '' }}" aria-selected="{{ $tab === 'printing' ? 'true' : 'false' }}" data-testid="oh-tab-printing">Printing Team Outsource <b>{{ $counts['printing'] }}</b></a>
    </div>
    <p class="oh-tab-help">{{ $tab === 'printing' ? 'Moved to Outsource by the Printing Manager.' : 'Approved for Outsource by the Operational Team.' }}</p>

    <section class="sj-card sj-jobs">
        <form class="pt-filters oh-filters" method="GET" action="{{ route('ops-head.outsource.index') }}" role="search">
            <strong>{{ count($rows) }} {{ count($rows) === 1 ? 'job' : 'jobs' }}</strong>
            @if($tab === 'printing')<input type="hidden" name="tab" value="printing">@endif
            <input type="search" name="search" value="{{ $search }}" placeholder="Task ID, task name or client" aria-label="Search" maxlength="100" autocomplete="off">
            <button type="submit" class="oh-go">Search</button>
            @if($search !== '')<a href="{{ route('ops-head.outsource.index', array_filter(['tab' => $tab === 'printing' ? 'printing' : null])) }}">Clear</a>@endif
        </form>
        <div class="sj-table-wrap">
            <table class="sj-table oh-table" data-testid="oh-outsource">
                <thead><tr><th>Task ID</th><th>Task Name / Client</th><th>Vendor</th><th>{{ $tab === 'printing' ? 'Moved by / Reason' : 'Approved by' }}</th><th>Status</th><th><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr data-row="{{ $row['task_id'] }}">
                            <td data-label="Task ID"><span><b>{{ $row['task_id'] }}</b><small class="rw-time">{{ $row['print_id'] }}</small></span></td>
                            <td data-label="Task Name / Client"><span>{{ $row['task_name'] }}<small class="rw-time">{{ $row['client'] ?: $dash }}</small></span></td>
                            <td data-label="Vendor">{{ $row['vendor'] ?? $dash }}</td>
                            <td data-label="{{ $tab === 'printing' ? 'Moved by' : 'Approved by' }}">
                                @if($tab === 'printing')<span>{{ $row['moved']->user_name }}<small class="rw-time">{{ $row['moved']->reason ?: $dash }}</small></span>
                                @else<span>{{ $row['approved_by'] ?? $dash }}<small class="rw-time">{{ $row['approved_at'] ?? '' }}</small></span>@endif
                            </td>
                            <td data-label="Status"><span class="oh-status oh-st-violet">{{ $row['outsource_status'] }}</span>@if($row['held'])<small class="pt-head-tag">On Hold</small>@endif</td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('ops-head.jobs.show', $row['task_id']) }}" data-testid="oh-view">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="6"><div class="sj-empty"><strong>No outsource jobs here.</strong><span>{{ $tab === 'printing' ? 'Jobs the Printing Manager moves to Outsource appear here.' : 'Jobs the Operational Team approves as Outsource appear here.' }}</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
