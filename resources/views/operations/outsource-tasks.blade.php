@extends('layouts.app')
@section('title', 'Operational Team - Outsource Tasks')
@section('workspace-title', 'Outsource Tasks')
@section('ops-crumbs')
    <a href="{{ route('operations.queue', ['tab' => 'outsource']) }}">Approved Jobs</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <span aria-current="page">Outsource Tasks</span>
@endsection
@section('workspace-subtitle', 'Operational Team')
@include('operations.partials.head')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="ops opsr jr">
    <header class="jr-head"><h1>Outsource Tasks</h1><p class="opsr-muted">Outsource jobs that passed operational verification: waiting for outsource details, or sent to the Printing Head.</p></header>
    <section class="ops-card jr-card" data-testid="outsource-tasks">
        <div class="jr-table-wrap">
            <table class="jr-table">
                <thead><tr><th>Task ID</th><th>Client Name</th><th>Zoho Project Number</th><th>Media Type</th><th>Square Feet</th><th>Vendor</th><th>Outsource Deadline</th><th>Approval Date</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <td class="ops-strong" data-label="Task ID">{{ $row['task_id'] }}<small class="jr-printid">{{ $row['print_id'] }}</small></td>
                            <td data-label="Client">{{ $row['client'] ?: $dash }}</td>
                            <td data-label="Zoho Project Number">{{ $row['project_number'] ?: $dash }}</td>
                            <td data-label="Media Type">{{ $row['media_type_label'] ?? $dash }}</td>
                            <td data-label="Square Feet">{{ $row['sq_ft'] ?? $dash }}</td>
                            <td data-label="Vendor">{{ $row['vendor'] ?? $dash }}</td>
                            <td data-label="Deadline">@if($row['outsource_deadline'] ?? null)<span @if($row['deadline_over']) style="color:#b91c1c;font-weight:600" @endif>{{ $row['outsource_deadline'] }}</span>@else{{ $dash }}@endif</td>
                            <td data-label="Approved">{{ $row['approved_at'] ?? $dash }}</td>
                            <td data-label="Status"><span class="ops-badge ops-badge-{{ $row['job'] ? 'green' : 'purple' }}">{{ $row['outsource_status'] }}</span></td>
                            <td><a class="ops-view" href="{{ $row['details_url'] }}">{{ $row['job'] ? 'View Details' : 'Fill Details' }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="10"><div class="ops-empty"><strong>No outsource jobs yet.</strong><span>Outsource jobs appear here after they pass every review stage.</span></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
