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
    $tabs = $own ? ['machine' => 'Machine-wise Performance', 'printer' => 'Operator-wise Performance'] : ['machine' => 'Machine Performance', 'printer' => 'Printing Operator Performance'];
    $who = $tab === 'machine' ? 'machine' : 'Printing Operator';
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    // A colour belongs to one machine or operator in every chart of the tab.
    $colours = ['#C62828', '#1A73E8', '#B45309', '#2E7D32', '#8E24AA', '#00838F'];
    $rows = collect($report['rows'])->values()->map(fn ($r, $i) => $r + ['colour' => $colours[$i % 6]]);
    $series = fn (string $key) => $rows->map(fn ($r) => ['name' => $r['name'], 'colour' => $r['colour'], 'values' => $r[$key]]);
    // An operator sees only their own jobs: by machine (bars), or their own total over time (columns).
    $charts = $own && $tab === 'printer' ? [
        ['jobs', 'columns', 'Jobs completed: '.$report['completed'], 'Jobs completed', $series('trend')],
        ['sqft', 'columns', 'Printed Sq. Ft.: '.rtrim(rtrim(number_format($report['sq_ft'], 2), '0'), '.'), 'Printed Sq. Ft.', $series('sq_ft_trend')],
    ] : [
        ['jobs', 'bar', ($own ? 'My jobs completed on each ' : 'Jobs completed by each ').$who.($own ? ': '.$report['completed'] : ''), 'Jobs completed', $rows->map(fn ($r) => ['name' => $r['name'], 'colour' => $r['colour'], 'value' => $r['completed']])],
        ['sqft', 'bar', ($own ? 'My printed Sq. Ft. on each ' : 'Actual printed Sq. Ft. by each ').$who.($own ? ': '.$num($report['sq_ft']) : ''), 'Printed Sq. Ft.', $rows->map(fn ($r) => ['name' => $r['name'], 'colour' => $r['colour'], 'value' => $r['sq_ft']])],
    ];
@endphp
<div class="ops sj aj pt">
    <header class="sj-head pp-head">
        <div class="sj-title"><h1>{{ $page }}</h1></div>
        <a class="rv-btn rv-btn-ghost pp-export" href="{{ route('printing.performance.export', $filters) }}" data-testid="pp-export">
            <svg viewBox="0 0 24 24" aria-hidden="true" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="m8 13 4 4 4-4"/><path d="M12 17V9"/></svg>
            Export to Excel</a>
    </header>

    <nav class="aj-tabs pp-tabs" aria-label="Performance">
        @foreach($tabs as $key => $label)
            <a class="aj-tab {{ $tab === $key ? 'is-active' : '' }}" href="{{ route('printing.performance', ['tab' => $key] + $filters) }}" @if($tab === $key) aria-current="page" @endif data-testid="pp-tab-{{ $key }}">{{ $label }}</a>
        @endforeach
    </nav>

    <form class="sj-card pt-filters pt-filters-bar" method="GET" action="{{ route('printing.performance') }}" x-data="{ period: @js($filters['period']) }">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <select name="period" aria-label="Period" x-model="period" @change="$nextTick(() => period !== 'custom' && $el.form.submit())">@foreach($periods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
        <input type="date" name="date" value="{{ $filters['date'] }}" aria-label="Date" x-show="period !== 'custom'" :disabled="period === 'custom'" @change="$el.value && $el.form.submit()" data-testid="pp-date">
        <label x-show="period === 'custom'" x-cloak>From <input type="date" name="from" value="{{ $filters['from'] }}" :disabled="period !== 'custom'" @change="$el.form.from.value && $el.form.to.value && $el.form.submit()" data-testid="pp-from"></label>
        <label x-show="period === 'custom'" x-cloak>To <input type="date" name="to" value="{{ $filters['to'] }}" :disabled="period !== 'custom'" @change="$el.form.from.value && $el.form.to.value && $el.form.submit()" data-testid="pp-to"></label>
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

    @if($tab === 'printer')
        {{-- Individual Printing Operator performance: jobs, Sq. Ft. and the different machines each operator printed on. --}}
        <section class="sj-card sj-jobs pp-people" data-testid="pp-printers">
            <header class="sj-jobs-head"><div><h2>{{ $own ? 'My printing performance' : 'Individual Printing Operator performance' }}</h2><p class="pc-collectors-sub">{{ $title }}</p></div></header>
            <div class="sj-table-wrap">
                <table class="sj-table aj-table pt-table">
                    <thead><tr><th>Printing Operator</th><th>Jobs Completed</th><th>Printed Sq. Ft.</th><th>Machines Used</th></tr></thead>
                    <tbody>
                        @foreach($rows as $r)
                            <tr data-printer="{{ $r['key'] }}">
                                <td class="sj-strong" data-label="Printing Operator">{{ $r['name'] }}</td>
                                <td data-label="Jobs Completed">{{ $r['completed'] }}</td>
                                <td data-label="Printed Sq. Ft.">{{ $num($r['sq_ft']) }}</td>
                                <td data-label="Machines Used"><b data-testid="pp-machines-count">{{ count($r['machines']) }}</b>@if($r['machines'])<small class="pp-machines"> &middot; {{ implode(', ', $r['machines']) }}</small>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
@endsection
