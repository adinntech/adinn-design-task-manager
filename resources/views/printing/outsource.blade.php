@extends('layouts.app')
@section('title', 'Printing Team - Outsource Jobs')
@section('workspace-title', 'Outsource Jobs')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <span aria-current="page">Outsource Jobs</span>
@endsection
@include('printing.partials.head')
@include('printing.partials.live')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops sj aj cm pt">
    <header class="sj-head">
        <div class="sj-title"><h1>Outsource Jobs</h1></div>
        <p>{{ $tab === 'printing' ? 'Moved to Outsource by the Printing Manager.' : 'Approved for Outsource by the Operational Team.' }}</p>
    </header>
    @include('printing.partials.flash')

    <section class="sj-card sj-jobs" data-live="{{ md5(json_encode([$counts, array_column($rows, 'task_id')])) }}">
        <div class="sj-jobs-head aj-head">
            <nav class="aj-tabs" aria-label="Outsource source">
                @foreach(['operations' => 'Operational Team Outsource', 'printing' => 'Printing Team Outsource'] as $key => $label)
                    <a class="aj-tab {{ $tab === $key ? 'is-active' : '' }}" href="{{ route('printing.outsource.index', ['tab' => $key]) }}" @if($tab === $key) aria-current="page" @endif data-testid="pt-tab-{{ $key }}">{{ $label }} <span class="aj-tab-count">{{ $counts[$key] }}</span></a>
                @endforeach
            </nav>
            <form class="sj-input sj-search" method="GET" action="{{ route('printing.outsource.index') }}" role="search">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Search Job ID, project or client" aria-label="Search" maxlength="100" autocomplete="off">
            </form>
        </div>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-table" data-testid="pt-outsource">
                <thead><tr><th>Print Job ID</th><th>Zoho Project Number</th><th>Client / Task</th><th>Media Type</th><th>Sq. Ft.</th><th>Reason</th><th>Vendor</th><th>Deadline</th><th>{{ $tab === 'printing' ? 'Confirmed' : 'Operations Approval' }}</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr data-row="{{ $row['task_id'] }}">
                            @include('printing.partials.job-cells', ['planned' => 'Sq. Ft.'])
                            <td data-label="Reason">{{ $row['reason'] ?? $dash }}</td>
                            <td data-label="Vendor"><span>{{ $row['vendor'] ?? $dash }}</span></td>
                            <td data-label="Deadline">@if($row['outsource_deadline'] ?? null)<span @if($row['deadline_over']) style="color:#b91c1c;font-weight:600" @endif>{{ $row['outsource_deadline'] }}</span>@else{{ $dash }}@endif</td>
                            <td data-label="{{ $tab === 'printing' ? 'Confirmed' : 'Operations Approval' }}"><span>
                                @if($row['moved']){{ $row['moved']->user_name }}<small class="rw-time">{{ $row['moved']->created_at->format('d M Y · h:i A') }}</small>
                                @else{{ $row['approved_by'] ?? $dash }}<small class="rw-time">{{ $row['approved_at'] }}</small>@endif
                            </span></td>
                            <td data-label="Action"><a class="sj-view" href="{{ route('printing.job.show', $row['task_id']) }}" aria-label="View {{ $row['print_id'] }}">View</a></td>
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="10"><div class="sj-empty">
                            <strong>{{ $filters['search'] !== '' ? 'No jobs match your search.' : 'No outsource jobs.' }}</strong>
                            <span>{{ $tab === 'printing' ? 'To move an approved In-house job here, open it in Incoming Jobs and choose Outsource.' : 'Jobs appear here as soon as the Operational Team approves them for Outsource.' }}</span>
                        </div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
