@extends('layouts.app')
@section('title', 'Rework')
@section('workspace-title', 'Rework')
@section('ops-crumbs')
    <span aria-current="page">Rework</span>
@endsection
@section('workspace-subtitle', 'Jobs returned to the Designer Team for correction.')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations.css') }}?v={{ @filemtime(public_path('css/operations.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-submission-job.css') }}?v={{ @filemtime(public_path('css/operations-submission-job.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-submission-page.css') }}?v={{ @filemtime(public_path('css/operations-submission-page.css')) }}">
@endpush

@section('content')
    @livewire('operations.rework-jobs')
    @include('operations.partials.combo-script')
@endsection
