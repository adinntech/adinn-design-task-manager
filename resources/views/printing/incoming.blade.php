@extends('layouts.app')
@section('title', 'Printing Team - Incoming Jobs')
@section('workspace-title', 'Incoming Jobs')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <span aria-current="page">Incoming Jobs</span>
@endsection
@include('printing.partials.head')
@include('printing.partials.live')

@section('content')
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $filtered = array_filter($filters) !== [];
@endphp
<div class="ops sj aj cm pt">
    <header class="sj-head">
        <div class="sj-title"><h1>Incoming Jobs</h1></div>
        <p>Approved In-house jobs. Open a job to allocate a machine.</p>
    </header>
    @include('printing.partials.flash')

    <section class="sj-card sj-jobs" data-live="{{ md5(json_encode(array_map(fn ($r) => [$r['task_id'], $r['method'], $r['deadline_label']], $rows))) }}">
        <form class="pt-filters" method="GET" action="{{ route('printing.incoming.index') }}" role="search">
            <strong>{{ count($rows) }} {{ count($rows) === 1 ? 'job' : 'jobs' }}</strong>
            <select name="media" aria-label="Media Type" onchange="this.form.submit()"><option value="">All media types</option>@foreach($medias as $m)<option @selected($filters['media'] === $m)>{{ $m }}</option>@endforeach</select>
            <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Search Job ID, project or client" aria-label="Search" maxlength="100" autocomplete="off">
            @if($filtered)<a href="{{ route('printing.incoming.index') }}">Clear</a>@endif
        </form>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-table" data-testid="pt-incoming">
                <thead><tr><th>Print Job ID</th><th>Zoho Project Number</th><th>Client / Task</th><th>Media Type</th><th>Total Sq. Ft.</th><th>Flex Ready Deadline</th><th>Production Method</th><th>Submission Date</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr data-row="{{ $row['task_id'] }}">
                            @include('printing.partials.job-cells', ['planned' => 'Total Sq. Ft.'])
                            @include('printing.partials.deadline-cell')
                            <td data-label="Production Method">{{ $row['method'] }}</td>
                            <td data-label="Submission Date">{{ $row['approved_at'] ?? $dash }}</td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('printing.job.show', $row['task_id']) }}" aria-label="View {{ $row['print_id'] }}">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="9"><div class="sj-empty">
                            <strong>{{ $filtered ? 'No jobs match these filters.' : 'No new jobs.' }}</strong>
                            <span>{{ $filtered ? 'Clear the filters to see every incoming job.' : 'Jobs appear here as soon as the Operational Team approves them.' }}</span>
                        </div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
