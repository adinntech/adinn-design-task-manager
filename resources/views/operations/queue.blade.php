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
    <link rel="stylesheet" href="{{ asset('css/operations-approved-page.css') }}?v={{ @filemtime(public_path('css/operations-approved-page.css')) }}">
@endpush

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops sj aj ajx">
    <header class="sj-head">
        <div class="sj-title"><h1>Approved Jobs</h1></div>
        <p>Jobs you approved for printing.</p>
    </header>

    {{-- Count cards: each has its own colour and a glass icon. In-house / Outsource open their tab. --}}
    <div class="aj-cards ajx-cards" data-testid="aj-cards">
        <div class="aj-card ajx-card is-red">
            <span class="ajx-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"/><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"/></svg></span>
            <span class="ajx-card-body"><span>Total Approved Printing</span><b data-testid="aj-total" data-count="{{ $counts['total'] }}">{{ $counts['total'] }}</b></span>
        </div>
        <a class="aj-card ajx-card is-amber {{ $tab === 'in_house' ? 'is-active' : '' }}" href="{{ route('operations.queue', ['tab' => 'in_house']) }}">
            <span class="ajx-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg></span>
            <span class="ajx-card-body"><span>In-house Printing</span><b data-testid="aj-in-house" data-count="{{ $counts['in_house'] }}">{{ $counts['in_house'] }}</b></span>
        </a>
        <a class="aj-card ajx-card is-violet {{ $tab === 'outsource' ? 'is-active' : '' }}" href="{{ route('operations.queue', ['tab' => 'outsource']) }}">
            <span class="ajx-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/></svg></span>
            <span class="ajx-card-body"><span>Outsource Printing</span><b data-testid="aj-outsource" data-count="{{ $counts['outsource'] }}">{{ $counts['outsource'] }}</b></span>
        </a>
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
                            <td data-label="Client Name" class="ajx-clip" title="{{ $row['client'] }}">{{ $row['client'] ?: $dash }}</td>
                            <td data-label="Media Type">{{ $row['media_type_label'] ?? $dash }}</td>
                            <td data-label="Sq/Ft">{{ $row['sq_ft'] ?? $dash }}</td>
                            <td data-label="Production Method"><span class="ajx-method {{ $tab === 'in_house' ? 'is-in' : 'is-out' }}">@if($tab === 'in_house')<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8" rx="1"/></svg>{{ 'In-house' }}@else<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.624l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/></svg>{{ 'Outsource' }}@endif</span></td>
                            @if($tab === 'in_house')
                                <td data-label="Flex Ready Deadline">{{ $row['deadline_date'] ?? $dash }}<small class="rw-time">{{ $row['deadline_time'] }}</small></td>
                            @else
                                <td data-label="Vendor Details">
                                    @if($row['vendor'])<span class="aj-vendor">{{ $row['vendor'] }}</span>@endif
                                    @forelse($row['vendor_files'] as $f)<a class="aj-link" href="{{ $f['url'] }}">{{ $f['name'] }}</a>@empty @unless($row['vendor']){{ $dash }}@endunless @endforelse
                                </td>
                            @endif
                            @php [$apDate, $apTime] = array_pad(explode(' · ', (string) ($row['approved_at'] ?? '')), 2, null); @endphp
                            <td data-label="Approved Date">{{ $apDate ?: $dash }}@if($apTime)<small class="rw-time">{{ $apTime }}</small>@endif</td>
                            <td data-label="Approved By" class="ajx-clip" title="{{ $row['approved_by'] }}">{{ $row['approved_by'] ?? $dash }}</td>
                            @php
                                $st = strtolower((string) $row['printing_status']);
                                $stClass = ($row['needs_details'] ?? false) ? 'sj-st-out'
                                    : (preg_match('/printed|collected|completed|delivered|done/', $st) ? 'sj-st-ok'
                                    : (preg_match('/ready|verified|pending/', $st) ? 'ajx-st-wait' : 'ajx-st-run'));
                            @endphp
                            <td data-label="Current Printing Status"><span class="sj-status {{ $stClass }}">{{ $row['printing_status'] }}</span></td>
                            <td data-label="Action"><a class="sj-view" href="{{ $tab === 'in_house' ? $row['view_url'] : $row['details_url'] }}">@unless($row['needs_details'] ?? false)<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/></svg>@endunless{{ ($row['needs_details'] ?? false) ? 'Fill Details' : 'View' }}</a></td>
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
