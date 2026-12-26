@extends('layouts.app')

@section('title', 'In-house Projects')
@section('workspace-title', 'In-house Projects')
@section('workspace-subtitle', 'Approved In-house jobs')

@section('content')
    @livewire('designer.task-kanban', ['inhouse' => true])
@endsection
