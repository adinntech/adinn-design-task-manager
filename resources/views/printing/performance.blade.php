@extends('layouts.app')
@php $page = $own ? 'Performance' : 'Printing Performance'; @endphp
@section('title', 'Printing Team - '.$page)
@section('workspace-title', $page)
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <span aria-current="page">{{ $page }}</span>
@endsection
@include('printing.partials.head')
@push('scripts')
    <script src="{{ asset('js/printing-charts.js') }}?v={{ @filemtime(public_path('js/printing-charts.js')) }}"></script>
@endpush

@section('content')
@php
    $tabs = ['machine' => 'Machine Performance', 'printer' => 'Printer Performance'];
    $who = $tab === 'machine' ? 'machine' : 'printer operator';
    // A colour belongs to one machine or operator in every chart of the tab.
    $colours = ['#C62828', '#1A73E8', '#B45309', '#2E7D32', '#8E24AA', '#00838F'];
    $rows = collect($report['rows'])->values()->map(fn ($r, $i) => $r + ['colour' => $colours[$i % 6]]);
    $series = fn (string $key) => $rows->map(fn ($r) => ['name' => $r['name'], 'colour' => $r['colour'], 'values' => $r[$key]]);
    // An operator sees only their own jobs: the total of the period in the heading, and when it was done.
    $charts = $own ? [
        ['jobs', 'columns', 'Jobs completed: '.$report['completed'], 'Jobs completed', $series('trend')],
        ['sqft', 'columns', 'Printed Sq. Ft.: '.rtrim(rtrim(number_format($report['sq_ft'], 2), '0'), '.'), 'Printed Sq. Ft.', $series('sq_ft_trend')],
    ] : [
        ['jobs', 'bar', 'Jobs completed by each '.$who, 'Jobs completed', $rows->map(fn ($r) => ['name' => $r['name'], 'colour' => $r['colour'], 'value' => $r['completed']])],
        ['sqft', 'bar', 'Actual printed Sq. Ft. by each '.$who, 'Printed Sq. Ft.', $rows->map(fn ($r) => ['name' => $r['name'], 'colour' => $r['colour'], 'value' => $r['sq_ft']])],
    ];
@endphp
<div class="ops sj aj pt">
    <header class="sj-head"><div class="sj-title"><h1>{{ $page }}</h1></div></header>

    @unless($own)
    <nav class="aj-tabs pp-tabs" aria-label="Performance">
        @foreach($tabs as $key => $label)
            <a class="aj-tab {{ $tab === $key ? 'is-active' : '' }}" href="{{ route('printing.performance', ['tab' => $key] + $filters) }}" @if($tab === $key) aria-current="page" @endif data-testid="pp-tab-{{ $key }}">{{ $label }}</a>
        @endforeach
    </nav>
    @endunless

    <form class="sj-card pt-filters pt-filters-bar" method="GET" action="{{ route('printing.performance') }}" x-data="{ period: @js($filters['period']) }">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <select name="period" aria-label="Period" x-model="period" @change="$nextTick(() => period !== 'custom' && $el.form.submit())">@foreach($periods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
        <input type="date" name="date" value="{{ $filters['date'] }}" aria-label="Date" x-show="period !== 'custom'" :disabled="period === 'custom'">
        <label x-show="period === 'custom'" x-cloak>From <input type="date" name="from" value="{{ $filters['from'] }}" :disabled="period !== 'custom'"></label>
        <label x-show="period === 'custom'" x-cloak>To <input type="date" name="to" value="{{ $filters['to'] }}" :disabled="period !== 'custom'"></label>
        <button type="submit" class="sj-view">Show</button>
        <strong data-testid="pt-period">{{ $title }}</strong>
        @if($note)<small>{{ $note }}</small>@endif
    </form>

    <div class="pp-grid">
        @foreach($charts as [$id, $type, $heading, $axis, $data])
            <section class="sj-card pp-card {{ $type !== 'bar' ? 'is-wide' : '' }}" data-testid="pp-{{ $id }}">
                <h2>{{ $heading }}</h2>
                <p>{{ $title }}@if($id === 'jobs' && $tab === 'printer') &middot; {{ $own ? 'A job shared by two operators counts for the one who printed it longest.' : 'A job counts once, for the operator who printed it longest.' }}@endif</p>
                <div class="pp-chart" data-chart="{{ $type }}" data-axis="{{ $axis }}" data-buckets="{{ json_encode($report['buckets']) }}" data-rows="{{ json_encode($data->values()) }}"></div>
                <div class="pp-sr"><table><caption>{{ $heading }}, {{ $title }}</caption>
                    @if($type === 'bar')
                        <tr><th>{{ ucfirst($who) }}</th><th>{{ $axis }}</th></tr>@foreach($data as $r)<tr data-name="{{ $r['name'] }}" data-value="{{ $r['value'] }}"><td>{{ $r['name'] }}</td><td>{{ $r['value'] }}</td></tr>@endforeach
                    @else
                        <tr><th>Time</th>@foreach($data as $r)<th>{{ $r['name'] }}</th>@endforeach</tr>@foreach($report['buckets'] as $i => $b)<tr><td>{{ $b }}</td>@foreach($data as $r)<td>{{ $r['values'][$i] }}</td>@endforeach</tr>@endforeach
                    @endif
                </table></div>
            </section>
        @endforeach
    </div>
</div>
@endsection
