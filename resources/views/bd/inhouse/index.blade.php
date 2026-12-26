@extends('layouts.app')

@section('title', 'In-house Projects')
@section('workspace-title', 'In-house Projects')
@section('workspace-subtitle', 'Approved In-house jobs')

@section('content')
    <livewire:bd.task-kanban :inhouse="true" />
@endsection
