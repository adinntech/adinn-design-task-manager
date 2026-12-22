@extends('layouts.app')
@section('title', $task->task_id.' - Outsource Details')
@section('workspace-title', 'Outsource Details')
@section('ops-crumbs')
    <a href="{{ route('operations.queue', ['tab' => 'outsource']) }}">Approved Jobs</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <a href="{{ route('operations.submissions.show', $task->task_id) }}">{{ $task->task_id }}</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <span aria-current="page">Outsource Details</span>
@endsection
@section('workspace-subtitle', 'Operational Team')
@include('operations.partials.head')

@section('content')
<div class="ops opsr">
    <livewire:operations.outsource-details :task-id="$task->id" />
</div>
@endsection
