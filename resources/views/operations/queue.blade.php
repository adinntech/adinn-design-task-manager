@extends('layouts.app')
@section('title', 'Operational Team - Approved Jobs')
@section('workspace-title', 'Approved Jobs')
@section('workspace-subtitle', 'Operational Team')
@section('ops-crumbs')
    <span aria-current="page">Approved Jobs</span>
@endsection
@include('operations.partials.head')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations-submission-job.css') }}?v={{ @filemtime(public_path('css/operations-submission-job.css')) }}">
@endpush

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops sj aj">
    <header class="sj-head">
        <div class="sj-title"><h1>Approved Jobs</h1></div>
        <p>Jobs you approved for printing.</p>
    </header>

    <div class="aj-cards" data-testid="aj-cards">
        <div class="aj-card"><span>Total Approved Printing</span><b data-testid="aj-total">{{ $counts['total'] }}</b></div>
        <div class="aj-card"><span>In-house Printing</span><b data-testid="aj-in-house">{{ $counts['in_house'] }}</b></div>
        <div class="aj-card"><span>Outsource Printing</span><b data-testid="aj-outsource">{{ $counts['outsource'] }}</b></div>
    </div>

    <section class="sj-card sj-jobs">
        <div class="sj-jobs-head aj-head">
            <nav class="aj-tabs" aria-label="Approved Jobs">
                @foreach($tabs as $key => $label)
                    <a href="{{ route('operations.queue', array_filter(['tab' => $key, 'search' => $search])) }}" class="aj-tab {{ $tab === $key ? 'is-active' : '' }}" @if($tab === $key) aria-current="page" @endif data-tab="{{ $key }}">
                        {{ $label }} <span class="aj-tab-count">{{ $key === 'in_house' ? $counts['in_house'] : $counts['outsource'] }}</span></a>
                @endforeach
            </nav>
            <form class="sj-input sj-search" method="GET" action="{{ route('operations.queue') }}" role="search">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="search" value="{{ $search }}" placeholder="Search Task ID, Print ID or client" aria-label="Search by Task ID, Print ID, Zoho Project Number or client" maxlength="100" autocomplete="off">
            </form>
        </div>

        <div class="sj-table-wrap" data-testid="queue-{{ $tab }}">
            <table class="sj-table aj-table">
                <thead>
                    <tr>
                        <th>Task ID / Print ID</th><th>Zoho Project Number</th><th>Client Name</th><th>Media Type</th><th>Sq/Ft</th><th>Production Method</th>
                        @if($tab === 'in_house')<th>Flex Ready Deadline</th>@else<th>Vendor Details</th>@endif
                        <th>Approved Date</th><th>Approved By</th><th>Current Printing Status</th><th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @php $rows = $tab === 'in_house' ? $inHouse : $outsource; @endphp
                    @forelse($rows as $row)
                        <tr>
                            <td data-label="Task ID / Print ID"><b class="sj-strong">{{ $row['task_id'] }}</b><small class="rw-time">{{ $row['print_id'] }}</small></td>
                            <td class="sj-mono" data-label="Zoho Project Number">{{ $row['project_number'] ?: $dash }}</td>
                            <td data-label="Client Name">{{ $row['client'] ?: $dash }}</td>
                            <td data-label="Media Type">{{ $row['media_type_label'] ?? $dash }}</td>
                            <td data-label="Sq/Ft">{{ $row['sq_ft'] ?? $dash }}</td>
                            <td data-label="Production Method">{{ $tab === 'in_house' ? 'In-house' : 'Outsource' }}</td>
                            @if($tab === 'in_house')
                                <td data-label="Flex Ready Deadline">{{ $row['deadline_date'] ?? $dash }}<small class="rw-time">{{ $row['deadline_time'] }}</small></td>
                            @else
                                <td data-label="Vendor Details">
                                    @if($row['vendor'])<span class="aj-vendor">{{ $row['vendor'] }}</span>@endif
                                    @forelse($row['vendor_files'] as $f)<a class="aj-link" href="{{ $f['url'] }}">{{ $f['name'] }}</a>@empty @unless($row['vendor']){{ $dash }}@endunless @endforelse
                                </td>
                            @endif
                            <td data-label="Approved Date">{{ $row['approved_at'] ?? $dash }}</td>
                            <td data-label="Approved By">{{ $row['approved_by'] ?? $dash }}</td>
                            <td data-label="Current Printing Status"><span class="sj-status {{ ($row['needs_details'] ?? false) ? 'sj-st-out' : 'sj-st-ok' }}">{{ $row['printing_status'] }}</span></td>
                            <td data-label="Action"><a class="sj-view" href="{{ $tab === 'in_house' ? $row['view_url'] : $row['details_url'] }}">{{ ($row['needs_details'] ?? false) ? 'Fill Details' : 'View' }}</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="11"><div class="sj-empty">
                            @if($search !== '')
                                <strong>No approved jobs match &ldquo;{{ $search }}&rdquo;.</strong><span><a href="{{ route('operations.queue', ['tab' => $tab]) }}">Clear the search</a></span>
                            @else
                                <strong>No approved {{ $tab === 'in_house' ? 'In-house' : 'Outsource' }} jobs yet.</strong>
                                <span>Jobs appear here after every checklist item in all six review stages is marked &#10003; and the approval is confirmed.</span>
                            @endif
                        </div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
