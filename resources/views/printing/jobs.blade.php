@extends('layouts.app')
@section('title', 'Printing Team - Printing Jobs')
@section('workspace-title', 'Printing Jobs')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <span aria-current="page">Printing Jobs</span>
@endsection
@include('printing.partials.head')
@include('printing.partials.live')

@section('content')
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $operator = auth()->user()->role === 'printer';
    $filtered = array_filter($filters) !== [];
@endphp
<div class="ops sj aj cm pt">
    <header class="sj-head">
        <div class="sj-title"><h1>Printing Jobs</h1></div>
        <p>{{ $operator ? 'Your jobs on the machines.' : 'Jobs with a machine allocated.' }}</p>
    </header>
    @include('printing.partials.flash')

    <div data-live="{{ md5(json_encode([$counts, array_map(fn ($r) => [$r['task_id'], $r['allocation']->status, $r['allocation']->machine, $r['deadline_label']], $rows)])) }}">
        <div class="aj-cards pt-cards" data-testid="pt-counts">
            @foreach($statuses as $key => $status)
                @continue(! $operator && $key === 'collected') {{-- Printing Manager: no Collected card (see Collection Monitoring) --}}
                <a class="aj-card {{ $filters['status'] === $key ? 'is-on' : '' }}" href="{{ route('printing.jobs.index', array_filter(['status' => $filters['status'] === $key ? null : $key, 'machine' => $filters['machine']])) }}"><span>{{ $status['label'] }}</span><b data-testid="pt-count-{{ $key }}">{{ $counts[$key] }}</b></a>
            @endforeach
        </div>

        <section class="sj-card sj-jobs">
            <form class="pt-filters" method="GET" action="{{ route('printing.jobs.index') }}" role="search">
                <strong>{{ count($rows) }} {{ count($rows) === 1 ? 'job' : 'jobs' }}</strong>
                <select name="status" aria-label="Status" onchange="this.form.submit()"><option value="">All statuses</option>@foreach($statuses as $key => $status)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $status['label'] }}</option>@endforeach</select>
                <select name="machine" aria-label="Machine" onchange="this.form.submit()"><option value="">All machines</option>@foreach($machines as $key => $name)<option value="{{ $key }}" @selected($filters['machine'] === $key)>{{ $name }}</option>@endforeach</select>
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Search Job ID, project or client" aria-label="Search" maxlength="100" autocomplete="off">
                @if($filtered)<a href="{{ route('printing.jobs.index') }}">Clear</a>@endif
            </form>
            <div class="sj-table-wrap">
                <table class="sj-table aj-table pt-table" data-testid="pt-jobs">
                    <thead><tr><th>Print Job ID</th><th>Zoho Project Number</th><th>Client / Task</th><th>Media Type</th><th>Planned Sq. Ft.</th><th>Flex Ready Deadline</th><th>Assigned Machine</th><th>Current Status</th><th>Action</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr data-row="{{ $row['task_id'] }}">
                                @include('printing.partials.job-cells', ['planned' => 'Planned Sq. Ft.'])
                                @include('printing.partials.deadline-cell')
                                <td data-label="Assigned Machine">{{ $row['allocation']->machineName() }}@if($row['allocation']->passesLabel())<small class="rw-time" data-testid="pt-row-passes">{{ $row['allocation']->passesLabel() }}</small>@endif</td>
                                <td data-label="Current Status"><span class="pt-status-cell"><span class="sj-status sj-st-{{ $row['allocation']->tone() }}">{{ $row['allocation']->statusLabel() }}</span>
                                    @if($row['partial'] ?? null)<small class="pt-partial" data-testid="pt-partial">Partially printed &middot; {{ $row['partial']['printed'] }} of {{ $row['partial']['total'] }} artworks</small>@endif
                                    @if($row['handover'] ?? null)<small class="pt-handover {{ $row['handover']['to_id'] === $me ? 'is-mine' : '' }}" data-testid="pt-handover" title="{{ $row['handover']['reason'] }}">{{ $row['handover']['to_id'] === $me ? 'Handed over to you' : 'Handed over to '.($row['handover']['to'] ?? 'another Printing Operator') }} by {{ $row['handover']['by'] }}</small>@endif</span></td>
                                <td data-label="Action"><a class="sj-view" href="{{ route('printing.job.show', $row['task_id']) }}" aria-label="Open {{ $row['print_id'] }}">Open</a></td>
                            </tr>
                        @empty
                            <tr class="sj-empty-row"><td colspan="9"><div class="sj-empty">
                                <strong>{{ $filtered ? 'No jobs match these filters.' : 'No printing jobs.' }}</strong>
                                <span>{{ $filtered ? 'Clear the filters to see every job.' : ($operator ? 'Jobs appear here once the Printing Manager allocates a machine to them.' : 'Allocate a machine in Incoming Jobs and the job appears here.') }}</span>
                            </div></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>
@endsection
