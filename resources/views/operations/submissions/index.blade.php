@extends('layouts.app')
@section('title', 'Submission Jobs')
@section('workspace-title', 'Submission Jobs')
@section('workspace-subtitle', 'Manage and review incoming printing jobs submitted by the Designer Team.')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations.css') }}?v={{ @filemtime(public_path('css/operations.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-submission-job.css') }}?v={{ @filemtime(public_path('css/operations-submission-job.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-submission-page.css') }}?v={{ @filemtime(public_path('css/operations-submission-page.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-submission-bd.css') }}?v={{ @filemtime(public_path('css/operations-submission-bd.css')) }}">
@endpush

@section('content')
    @if(! $verticalLabels)
        <div class="flash flash-error" role="alert">No verticals are assigned to your account yet, so no submissions can be shown. Please ask an Admin to assign your verticals.</div>
    @endif

    @livewire('operations.incoming-submissions')

    @include('operations.partials.combo-script')
@endsection
