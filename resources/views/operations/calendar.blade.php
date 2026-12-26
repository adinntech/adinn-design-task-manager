@extends('layouts.app')
@section('title', ($printingTeam ? 'Printing Team' : 'Operational Team').' - Calendar')
@section('workspace-title', 'Calendar')
@section('workspace-subtitle', $printingTeam ? 'Printing Team' : 'Operational Team')
@section('ops-crumbs')
    <span aria-current="page">Calendar</span>
@endsection
@if($printingTeam)
    @include('printing.partials.head')
@else
    @include('operations.partials.head')
@endif
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations-calendar.css') }}?v={{ @filemtime(public_path('css/operations-calendar.css')) }}">
@endpush

@section('content')
@php
    $link = fn (string $v, $d) => route($routeName, ['view' => $v, 'date' => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : $d] + ($filters ?? [])); // the Head's filters stay on when moving around
    $rangeLink = function (int $dir) use ($range, $routeName, $filters) {
        $len = $range[0]->diffInDays($range[1]) + 1;

        return route($routeName, ['from' => $range[0]->addDays($dir * $len)->format('Y-m-d'), 'to' => $range[1]->addDays($dir * $len)->format('Y-m-d')] + ($filters ?? []));
    };
    $all = $events->flatten(1);
    $json = $all->keyBy('id')->toJson(JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // Month view: the day listed beside the calendar at first (today, or the first day with jobs).
    $selected = $today->isSameMonth($date) ? $today->format('Y-m-d') : ($events->keys()->first(fn ($k) => str_starts_with($k, $date->format('Y-m'))) ?? $date->startOfMonth()->format('Y-m-d'));
    $unit = $view === 'month' ? 'month' : 'week';
@endphp
<div class="gcal gcal-head {{ auth()->user()->role === 'printer' ? 'gcal-printer' : '' }}" x-data="opsCalendar({{ ($headView ?? false) ? 'true' : 'false' }})" @keydown.escape.window="close()" data-testid="cal-page" data-view="{{ $view }}" data-live="{{ md5($json) }}">
    <script type="application/json" x-ref="data">{!! $json !!}</script>
    <header class="gcal-bar">
        <div class="gcal-bar-left">
            <h1 class="gcal-title" data-testid="cal-title">{{ $title }}</h1>
            <a class="gcal-arrow" href="{{ ($range ?? null) ? $rangeLink(-1) : $link($view, $prev) }}" aria-label="Previous {{ $unit }}" title="Previous {{ $unit }}" data-testid="cal-prev"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg></a>
            @unless($headView ?? false)<a class="gcal-today" href="{{ $link($view, $today) }}" data-testid="cal-today">Today</a>@endunless
            <a class="gcal-arrow" href="{{ ($range ?? null) ? $rangeLink(1) : $link($view, $next) }}" aria-label="Next {{ $unit }}" title="Next {{ $unit }}" data-testid="cal-next"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
            @unless($headView ?? false)<form method="GET" action="{{ route($routeName) }}"><input type="hidden" name="view" value="{{ $view }}"><input class="gcal-date" type="date" name="date" value="{{ $date->format('Y-m-d') }}" aria-label="Go to date" onchange="this.value && this.form.submit()" data-testid="cal-date"></form>@endunless
        </div>
        @if($headView ?? false)
        <label class="gcal-search" :class="sq && 'is-on'">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" x-model="sq" @input.debounce.120ms="mark()" placeholder="Search task ID, print ID, name, client…" autocomplete="off" aria-label="Search jobs" data-testid="cal-f-search">
            <small x-show="sq" x-cloak x-text="hits + (hits === 1 ? ' day' : ' days')"></small>
        </label>
        @endif
        @if($headView ?? false)
        {{-- Operations Head: the filter icon opens the filter panel over the page; every change applies at once (no Apply button). --}}
        <div class="gcal-fwrap" @click.outside="filters = false">
            <button type="button" class="gcal-fbtn" :class="filters && 'is-on'" @click="filters = !filters" :aria-expanded="filters.toString()" aria-controls="gcalFilters" title="Filters" data-testid="cal-filter-btn">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18l-7 8.5V19l-4 2v-7.5L3 5z"/></svg>
                <span>Filters</span>
                @if($headBar['active'] > 0)<b data-testid="cal-filter-count">{{ $headBar['active'] }}</b>@endif
            </button>
            <form id="gcalFilters" class="gcal-filters" method="GET" action="{{ route($routeName) }}" role="search" x-show="filters" x-cloak x-transition.origin.top.right.duration.180ms data-testid="cal-filters">
                <input type="hidden" name="view" value="{{ $view }}">
                <input type="hidden" name="date" value="{{ $date->format('Y-m-d') }}">
                @if(($filters['status'] ?? '') !== '')<input type="hidden" name="status" value="{{ $filters['status'] }}">@endif
                <div class="gcal-fhead"><strong>Filters</strong>@if($headBar['filtered'])<a class="gcal-f-reset" href="{{ $headBar['reset'] }}" data-testid="cal-f-reset"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18l-7 8.5V19l-4 2v-7.5L3 5z"/><path d="m16 15 5 5M21 15l-5 5"/></svg>Clear all</a>@endif</div>
                @php
                    $chev = '<svg class="gcal-sel-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
                    $tick = '<svg class="gcal-opt-tick" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
                    $periodLabel = $headBar['period'] === 'custom' ? $title : ($headBar['periods'][$headBar['period']]['label'] ?? $title);
                @endphp
                {{-- Custom dropdowns (a styled list instead of the browser's plain one). --}}
                <div class="gcal-f" x-data="rangePick({ from: @js(($range ?? null) ? $range[0]->format('Y-m-d') : null), to: @js(($range ?? null) ? $range[1]->format('Y-m-d') : null), url: @js(route($routeName, $filters ?? [])) })" @click.outside="o = false; r = false" @keydown.escape.stop="o = false; r = false"><span>Period</span>
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="r = false; o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-period"><em>{{ $periodLabel }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        @foreach($headBar['periods'] as $key => $p)
                            <li><a href="{{ $p['url'] }}" role="option" class="{{ $headBar['period'] === $key ? 'is-sel' : '' }}"><span>{{ $p['label'] }}</span>{!! $tick !!}</a></li>
                        @endforeach
                    
                        <li><button type="button" role="option" class="{{ ($range ?? null) ? 'is-sel' : '' }}" @click="o = false; r = true"><span>Custom range…</span>{!! $tick !!}</button></li>
                    </ul>
                    <div class="gcal-range" x-show="r" x-cloak x-transition.origin.top.duration.160ms data-testid="cal-range">
                        <div class="gcal-range-nav">
                            <button type="button" @click="shift(-1)" :aria-label="pickMonth ? 'Previous year' : 'Previous month'"><svg viewBox="0 0 24 24"><path d="m15 6-6 6 6 6"/></svg></button>
                            <button type="button" class="gcal-range-title" @click="pickMonth = !pickMonth" :aria-expanded="pickMonth.toString()" title="Choose month and year"><span x-text="title()"></span><svg viewBox="0 0 24 24" :class="pickMonth && 'is-up'"><path d="m6 9 6 6 6-6"/></svg></button>
                            <button type="button" @click="shift(1)" :aria-label="pickMonth ? 'Next year' : 'Next month'"><svg viewBox="0 0 24 24"><path d="m9 6 6 6-6 6"/></svg></button>
                        </div>
                        <div class="gcal-range-months" x-show="pickMonth" x-cloak>
                            <template x-for="(mn, i) in monthNames()" :key="i"><button type="button" :class="monthCls(i)" @click="setMonth(i)" x-text="mn"></button></template>
                        </div>
                        <div class="gcal-range-grid" x-show="!pickMonth">
                            <template x-for="w in ['M','T','W','T','F','S','S']"><i x-text="w"></i></template>
                            <template x-for="c in cells()" :key="c.d">
                                <button type="button" :class="c.cls" @click="pick(c.d)" @mouseenter="hov = c.d" @mouseleave="hov = null" x-text="c.n"></button>
                            </template>
                        </div>
                        <p class="gcal-range-hint" x-show="!pickMonth" x-text="hint()"></p>
                    </div>
                </div>
                <div class="gcal-f" x-data="{ o: false }" @click.outside="o = false" @keydown.escape.stop="o = false"><span>Vertical</span>
                    <input type="hidden" name="vertical" value="{{ $filters['vertical'] ?? '' }}" x-ref="v">
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-vertical"><em>{{ $headBar['verticals'][$filters['vertical'] ?? ''] ?? 'All verticals' }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        <li><button type="button" role="option" class="{{ ($filters['vertical'] ?? '') === '' ? 'is-sel' : '' }}" @click="$refs.v.value = ''; $el.form.submit()"><span>All verticals</span>{!! $tick !!}</button></li>
                        @foreach($headBar['verticals'] as $key => $label)
                            <li><button type="button" role="option" class="{{ ($filters['vertical'] ?? '') === $key ? 'is-sel' : '' }}" @click="$refs.v.value = '{{ $key }}'; $el.form.submit()"><span>{{ $label }}</span>{!! $tick !!}</button></li>
                        @endforeach
                    </ul>
                </div>
                <div class="gcal-f" x-data="{ o: false }" @click.outside="o = false" @keydown.escape.stop="o = false"><span>Machine</span>
                    <input type="hidden" name="machine" value="{{ $filters['machine'] ?? '' }}" x-ref="m">
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-machine"><em>{{ $headBar['machines'][$filters['machine'] ?? ''] ?? 'All machines' }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        <li><button type="button" role="option" class="{{ ($filters['machine'] ?? '') === '' ? 'is-sel' : '' }}" @click="$refs.m.value = ''; $el.form.submit()"><span>All machines</span>{!! $tick !!}</button></li>
                        @foreach($headBar['machines'] as $key => $label)
                            <li><button type="button" role="option" class="{{ ($filters['machine'] ?? '') === $key ? 'is-sel' : '' }}" @click="$refs.m.value = '{{ $key }}'; $el.form.submit()"><span>{{ $label }}</span>{!! $tick !!}</button></li>
                        @endforeach
                    </ul>
                </div>
            </form>
        </div>
        @endif
        <nav class="gcal-views" aria-label="Calendar view">
            @foreach($views as $key => $label)
                <a href="{{ $link($key, $date) }}" class="{{ $view === $key ? 'is-on' : '' }}" @if($view === $key) aria-current="page" @endif data-testid="cal-view-{{ $key }}">{{ $label }}</a>
            @endforeach
        </nav>
    </header>

    @if($headView ?? false)
        {{-- Operations Head: status cards (click one to show only that status) and the filter bar. --}}
        <section class="gcal-cards" aria-label="Jobs by status" data-testid="cal-cards">
            @foreach($headBar['cards'] as $key => $card)
                <button type="button" class="gcal-card gcal-t-{{ $card['tone'] }} {{ $card['active'] ? 'is-on' : '' }}" data-testid="cal-status-{{ $key }}" @click="openList('{{ $key }}')" aria-haspopup="dialog" title="View {{ $card['label'] }} jobs">
                    <span class="gcal-card-top"><i class="gcal-dot" aria-hidden="true"></i>{{ $card['label'] }}</span>
                    <strong data-testid="cal-count-{{ $key }}">{{ $card['count'] }}</strong>
                    
                </button>
            @endforeach
        </section>
    @else
    {{-- Colour legend of the three print statuses (no filters). --}}
    <div class="gcal-legend" data-testid="cal-statuses">
        <ul aria-label="Status colours">
            @foreach($statuses as $key => $status)
                <li class="gcal-t-{{ $status['tone'] }}" data-testid="cal-status-{{ $key }}"><i class="gcal-dot" aria-hidden="true"></i>{{ $status['label'] }}</li>
            @endforeach
        </ul>
        <p class="gcal-help">Each job is on its planned date (Flex Ready Deadline) and stays there when its status changes.</p>
    </div>
    @endif
    @if($view === 'week')
        <section class="gcal-week" aria-label="{{ $title }}" data-testid="cal-grid">
            @foreach($days as $d)
                @php $list = $events->get($d->format('Y-m-d'), collect()); @endphp
                <div class="gcal-col {{ $d->isSameDay($today) ? 'is-today' : '' }}" data-date="{{ $d->format('Y-m-d') }}">
                    @if($headView ?? false)
                        {{-- Operations Head: click the day to list its jobs in the side panel. --}}
                        <h2 class="gcal-col-pick" role="button" tabindex="0" @click="pick('{{ $d->format('Y-m-d') }}')" @keydown.enter="pick('{{ $d->format('Y-m-d') }}')" :class="day === '{{ $d->format('Y-m-d') }}' && panel && 'is-sel'" data-testid="cal-pick-day"><span>{{ $d->format('l') }}</span><b>{{ $d->format('j') }}<small>{{ $d->format('M') }}</small></b><em class="gcal-col-n">{{ $list->count() }}</em></h2>
                    @else
                    <h2><span>{{ $d->format('l') }}</span><b>{{ $d->format('j') }}<small>{{ $d->format('M') }}</small></b><em class="gcal-col-n">{{ $list->count() }}</em></h2>
                    @endif
                    <div class="gcal-tags">
                        @forelse($list as $ev)
                            @include('operations.partials.calendar-event')
                        @empty
                            <p class="gcal-none">No jobs</p>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </section>
    @else
        <div class="gcal-body">
            <section class="gcal-main" aria-label="{{ $title }}" data-testid="cal-grid">
                <div class="gcal-month" style="--weeks: {{ intdiv(count($days), 7) }}">
                    @foreach(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $w)<div class="gcal-dow">{{ $w }}</div>@endforeach
                    @foreach($days as $d)
                        @php $list = $events->get($d->format('Y-m-d'), collect()); @endphp
                        <div class="gcal-cell {{ ($range ?? null) ? (($d->lt($range[0]) || $d->gt($range[1])) ? 'is-out' : '') : ($d->month !== $date->month ? 'is-out' : '') }} {{ $d->isSameDay($today) ? 'is-today' : '' }}" :class="day === '{{ $d->format('Y-m-d') }}' && 'is-sel'" data-date="{{ $d->format('Y-m-d') }}" @click="pick('{{ $d->format('Y-m-d') }}')">
                            <button type="button" class="gcal-daynum" aria-label="{{ $d->format('l, d F Y') }}, {{ $list->count() }} {{ $list->count() === 1 ? 'job' : 'jobs' }}" :aria-pressed="(day === '{{ $d->format('Y-m-d') }}').toString()">{{ $d->day === 1 ? $d->format('j M') : $d->day }}</button>
                            <div class="gcal-rows">
                                @foreach($list->take(3) as $ev)
                                    @include('operations.partials.calendar-event', ['row' => true])
                                @endforeach
                            </div>
                            @if($list->count() > 3)
                                <button type="button" class="gcal-more" aria-label="{{ $list->count() - 3 }} more jobs" data-testid="cal-more">+{{ $list->count() - 3 }} more</button>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
            @unless($headView ?? false)
            {{-- Every job of the clicked date. --}}
            <aside class="gcal-day" x-ref="day" aria-live="polite" data-testid="cal-day">
                <header><h3 x-text="dayTitle()"></h3><p :class="dayJobs().length === 0 && 'is-none'" x-text="dayJobs().length + (dayJobs().length === 1 ? ' job' : ' jobs')"></p></header>
                <div class="gcal-tags">
                    <template x-for="job in dayJobs()" :key="job.id">
                        <button type="button" class="gcal-row gcal-row-lg" :class="'gcal-t-' + job.tone" @click="ev = job" :title="job.task_id + ' - ' + job.task_name + ' (' + job.status + ')'" data-testid="cal-day-job"><i class="gcal-dot" aria-hidden="true"></i><b x-text="job.task_id"></b><em class="gcal-row-st" x-text="job.status"></em><span x-text="job.task_name"></span></button>
                    </template>
                    <p class="gcal-none" x-show="dayJobs().length === 0">No jobs on this date.</p>
                </div>
            </aside>
            @endunless
        </div>
    @endif
    @if($headView ?? false)
        {{-- Operations Head: the jobs of the clicked date, in a side panel that opens only on a click (Month and Week). --}}
        <div class="gcal-drawer-back" x-show="panel" x-cloak x-transition.opacity.duration.250ms @click="panel = false"></div>
        <aside class="gcal-day gcal-drawer" x-show="panel" x-cloak
               x-transition:enter="gcal-slide-on" x-transition:enter-start="gcal-slide-off" x-transition:enter-end="gcal-slide-in"
               x-transition:leave="gcal-slide-on" x-transition:leave-start="gcal-slide-in" x-transition:leave-end="gcal-slide-off"
               :data-open="panel" role="dialog" aria-label="Jobs of the selected date" aria-live="polite" data-testid="cal-day">
            {{-- Close arrow: a tab on the panel's edge, in the middle. --}}
            <button type="button" class="gcal-drawer-close" @click="panel = false" aria-label="Close panel" title="Close" data-testid="cal-day-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
            <header>
                <p class="gcal-drawer-eyebrow" x-text="dayWeekday()"></p>
                <h3 x-text="dayLabel()"></h3>
                <div class="gcal-drawer-sum">
                    <span class="gcal-drawer-count" :class="dayJobs().length === 0 && 'is-none'" x-text="dayJobs().length + (dayJobs().length === 1 ? ' job' : ' jobs')"></span>
                    <template x-for="s in daySummary()" :key="s.label"><span class="gcal-drawer-chip" :class="'gcal-t-' + s.tone"><i class="gcal-dot" aria-hidden="true"></i><span x-text="s.n + ' ' + s.label"></span></span></template>
                </div>
            </header>
            <div class="gcal-tags">
                <template x-for="job in dayJobs()" :key="job.id">
                    <button type="button" class="gcal-row gcal-row-lg" :class="'gcal-t-' + job.tone" @click="ev = job" :title="job.task_id + ' - ' + job.task_name + ' (' + job.status + ')'" data-testid="cal-day-job"><i class="gcal-dot" aria-hidden="true"></i><b x-text="job.task_id"></b><em class="gcal-row-st" x-text="job.status"></em><span x-text="job.task_name"></span></button>
                </template>
                <p class="gcal-none gcal-drawer-empty" x-show="dayJobs().length === 0">No jobs on this date.</p>
            </div>
        </aside>
    @endif
    @if($all->isEmpty() && auth()->user()->role === 'printer')
        <p class="gcal-help" data-testid="cal-empty">Jobs appear here once the Printing Manager allocates a machine to them.</p>
    @endif

    @if($headView ?? false)
    {{-- Operations Head: a status card opens this table of its jobs (own search + filters; the calendar is not filtered). --}}
    <div class="gcal-list-back" x-show="list" x-cloak x-transition.opacity @click="list = null"></div>
    <div class="gcal-list" x-show="list" x-cloak x-transition:enter="gcal-list-in" x-transition:enter-start="gcal-list-from" x-transition:enter-end="gcal-list-to" x-transition:leave="gcal-list-out" x-transition:leave-start="gcal-list-to" x-transition:leave-end="gcal-list-from" role="dialog" aria-modal="true" aria-label="Jobs by status" data-testid="cal-list">
        <header class="gcal-list-head">
            <h2><span class="gcal-list-dot" :class="'gcal-t-' + listTone()"></span><span x-text="listLabel()"></span> <em x-text="'(' + listRows().length + ')'"></em></h2>
            <button type="button" class="gcal-pop-x" @click="list = null" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </header>
        <div class="gcal-list-tools">
            <input type="search" x-model="lf.q" placeholder="Search task ID, print ID, name, client…" data-testid="cal-list-search">
            <select x-model="lf.vertical"><option value="">All verticals</option>@foreach($headBar['verticals'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <select x-model="lf.machine"><option value="">All machines</option>@foreach($headBar['machines'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <button type="button" class="gcal-f-reset" @click="lf = {q:'',vertical:'',machine:''}">Clear</button>
        </div>
        <div class="gcal-list-body">
            <table>
                <thead><tr><th>Task ID</th><th>Print ID</th><th>Task name</th><th>Client</th><th>Vertical</th><th>Machine</th><th>Date</th><th>Status</th></tr></thead>
                <tbody>
                    <template x-for="r in listRows()" :key="r.id">
                        <tr @click="ev = r" tabindex="0" @keydown.enter="ev = r">
                            <td x-text="r.task_id"></td><td x-text="r.print_id || '—'"></td><td class="is-name" x-text="r.task_name"></td><td x-text="r.client || '—'"></td>
                            <td x-text="r.vertical_label"></td><td x-text="r.machine || '—'"></td>
                            <td x-text="fmt(r.date)"></td><td><span class="gcal-list-pill" :class="'gcal-t-' + r.tone" x-text="r.status"></span></td>
                        </tr>
                    </template>
                    <tr x-show="listRows().length === 0"><td colspan="8" class="gcal-list-empty">No jobs match.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- Job overview. --}}
    <div class="gcal-pop-back" x-show="ev && !list" x-cloak @click="close()"></div>
    <div class="gcal-pop" :class="{ 'is-stacked': list, 'is-out': out }" x-show="ev" x-cloak :data-open="!! ev" role="dialog" aria-modal="true" aria-labelledby="gcalPopTitle" data-testid="cal-popup">
        <template x-if="ev">
            <div>
                <header class="gcal-pop-head">
                    <button type="button" class="gcal-pop-x gcal-pop-bk" x-show="list" @click="back()" aria-label="Back to table"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
                    <div style="flex:1"><h2 id="gcalPopTitle" x-text="ev.task_name"></h2><p x-text="ev.task_id"></p></div>
                    <button type="button" class="gcal-pop-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                </header>
                <p class="gcal-pop-status"><span class="gcal-status" :class="'gcal-t-' + ev.tone" x-text="ev.status"></span><span class="gcal-late" x-show="ev.overdue">Overdue</span></p>
                <p class="gcal-hold" x-show="ev.hold_reason" data-testid="cal-hold-reason"><b>On Hold:</b> <span x-text="ev.hold_reason"></span></p>
                <dl class="gcal-pop-dl">
                    <template x-for="[label, value] in details()" :key="label"><div><dt x-text="label"></dt><dd x-text="value || '&mdash;'"></dd></div></template>
                </dl>
                <h3 class="gcal-pop-h" @if($headView ?? false) x-show="ev.timeline && ev.timeline.length" @endif>Timeline</h3>
                <ol class="gcal-steps" @if($headView ?? false) x-show="ev.timeline && ev.timeline.length" @endif data-testid="cal-steps">
                    @if($headView ?? false)
                        {{-- Operations Head: action, the user who did it, date and time, note. --}}
                        <template x-for="(step, i) in ev.timeline" :key="step.label"><li class="gcal-step" :class="i === ev.timeline.length - 1 && 'is-latest'">
                            <div class="gcal-step-top"><b x-text="step.label"></b><time x-show="step.at" x-text="step.at"></time></div>
                            <div class="gcal-step-by" x-show="step.by"><i x-text="(step.by || '').split(' ').filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()" aria-hidden="true"></i><span>by <strong x-text="step.by"></strong></span></div>
                            <p class="gcal-step-note" x-show="step.note" x-text="step.note"></p>
                        </li></template>
                    @else
                    <template x-for="step in ev.timeline" :key="step.label"><li><b x-text="step.label"></b><span x-text="[step.at, step.note].filter(Boolean).join(' · ')"></span></li></template>
                    @endif
                </ol>
                <a class="gcal-pop-open" :href="ev.url" x-show="ev.url" data-testid="cal-popup-open">{{ $printingTeam || $routeName === 'ops-head.calendar' ? 'Open Job' : 'Open Job Review' }}</a>
                @if($routeName === 'ops-head.calendar')
                {{-- Operations Head: Hold (reason), Continue, Abort (reason, permanent). Aborted: both buttons are off; the record stays. --}}
                <section class="gcal-ctl" data-testid="cal-ctl">
                    <p class="gcal-ctl-banner is-hold" x-show="ev.held && !ev.aborted" x-cloak><b>On Hold</b><span x-text="ev.hold_reason"></span></p>
                    <p class="gcal-ctl-banner is-abort" x-show="ev.aborted" x-cloak><b>Aborted</b><span x-text="ev.abort_reason"></span></p>
                    <div class="gcal-ctl-btns">
                        <button type="button" class="gcal-ctl-btn is-hold" x-show="!ev.held || ev.aborted" :disabled="!ev.can_control || ctl.busy" @click="ctlOpen('hold')" data-testid="cal-hold"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14M16 5v14"/></svg>Hold</button>
                        <button type="button" class="gcal-ctl-btn is-continue" x-show="ev.held && !ev.aborted" x-cloak :disabled="!ev.can_control || ctl.busy" @click="ctlSubmit('resume')" data-testid="cal-continue"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5l12 7-12 7z"/></svg>Continue</button>
                        <button type="button" class="gcal-ctl-btn is-abort" :disabled="!ev.can_control || ctl.busy" @click="ctlOpen('abort')" data-testid="cal-abort"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="m8 8 8 8"/></svg>Abort</button>
                    </div>
                    <form class="gcal-ctl-form" x-show="ctl.mode" x-cloak x-transition @submit.prevent="ctlSubmit(ctl.mode)">
                        <label><span x-text="ctl.mode === 'abort' ? 'Reason for aborting' : 'Reason for the hold'"></span> <i>*</i>
                            <textarea rows="2" maxlength="500" x-model="ctl.reason" x-ref="ctlReason" placeholder="Enter the reason (required)" data-testid="cal-ctl-reason"></textarea></label>
                        <p class="gcal-ctl-warn" x-show="ctl.mode === 'abort'">Aborting is permanent: the job never continues and cannot be undone. Its records are kept and the Printing Manager and Printer are told.</p>
                        <p class="gcal-ctl-warn" x-show="ctl.mode === 'hold'">Printing pauses until you press Continue. The Printing Manager and Printer are told.</p>
                        <p class="gcal-ctl-err" x-show="ctl.error" x-text="ctl.error" role="alert"></p>
                        <div class="gcal-ctl-foot">
                            <button type="button" class="gcal-ctl-cancel" @click="ctl.mode = ''">Cancel</button>
                            <button type="submit" class="gcal-ctl-go" :class="ctl.mode === 'abort' && 'is-abort'" :disabled="ctl.busy || !ctl.reason.trim()" x-text="ctl.busy ? 'Please wait…' : (ctl.mode === 'abort' ? 'Abort job' : 'Hold job')" data-testid="cal-ctl-submit"></button>
                        </div>
                    </form>
                </section>
                @endif
            </div>
        </template>
    </div>
</div>

<script>
    // head = the Operations Head calendar: no day is selected and no panel is shown until a date is clicked.
    // Operations Head: pick a custom period on a small calendar (click the first and the last day).
    function rangePick(init) {
        const pad = (n) => String(n).padStart(2, '0');
        const key = (d) => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        const parse = (s) => new Date(s + 'T00:00');
        const fmt = (s) => parse(s).toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
        const start = init.from ? parse(init.from) : new Date();
        return {
            o: false, r: false, pickMonth: false, a: init.from, b: init.to, hov: null, m: new Date(start.getFullYear(), start.getMonth(), 1),
            title() { return this.pickMonth ? String(this.m.getFullYear()) : this.m.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }); },
            shift(n) { this.m = this.pickMonth ? new Date(this.m.getFullYear() + n, this.m.getMonth(), 1) : new Date(this.m.getFullYear(), this.m.getMonth() + n, 1); },
            monthNames() { return Array.from({ length: 12 }, (_, i) => new Date(2000, i, 1).toLocaleDateString('en-GB', { month: 'short' })); },
            monthCls(i) { const t = new Date(); return (i === this.m.getMonth() ? 'is-cur ' : '') + (i === t.getMonth() && this.m.getFullYear() === t.getFullYear() ? 'is-today' : ''); },
            setMonth(i) { this.m = new Date(this.m.getFullYear(), i, 1); this.pickMonth = false; },
            cells() {
                const first = new Date(this.m), lead = (first.getDay() + 6) % 7, out = [];
                const lo = this.a && (this.b || (this.hov && this.hov >= this.a ? this.hov : this.a)), today = key(new Date());
                for (let i = -lead; i < 42 - lead; i++) {
                    const d = new Date(first.getFullYear(), first.getMonth(), 1 + i), k = key(d);
                    const cls = [d.getMonth() !== first.getMonth() ? 'is-out' : '', k === today ? 'is-today' : '',
                        this.a && k === this.a ? 'is-start' : '', lo && k === lo ? 'is-end' : '', this.a && lo && k > this.a && k < lo ? 'is-mid' : ''].join(' ');
                    out.push({ d: k, n: d.getDate(), cls });
                }
                return out;
            },
            hint() { return !this.a || this.b ? (this.a && this.b ? fmt(this.a) + ' – ' + fmt(this.b) : 'Click the first day') : fmt(this.a) + ' – click the last day'; },
            pick(d) {
                if (!this.a || this.b) { this.a = d; this.b = null; return; }
                if (d < this.a) { this.b = this.a; this.a = d; } else { this.b = d; }
                const u = new URL(init.url, window.location.origin);
                u.searchParams.set('from', this.a); u.searchParams.set('to', this.b);
                window.location.href = u.toString();
            },
        };
    }
    function opsCalendar(head = false) {
        return {
            ev: null, out: false, jobs: {}, head, panel: false, filters: false, ctl: { mode: '', reason: '', busy: false, error: '' }, sq: '', hits: 0, list: null, lf: {q:'',vertical:'',machine:''}, day: head ? null : (window.opsCalendarDay || @js($selected)),
            init() {
                this.startLive();
                if (head) {
                    this.$watch('ev', () => { this.ctl = { mode: '', reason: '', busy: false, error: '' }; });
                    this.filters = sessionStorage.getItem('opsCalFilters') === '1';
                    this.$watch('filters', (v) => sessionStorage.setItem('opsCalFilters', v ? '1' : '0'));
                    if (sessionStorage.getItem('opsCalFocus') === 'q') { sessionStorage.removeItem('opsCalFocus'); this.$nextTick(() => { const q = this.$root.querySelector('[data-testid=cal-f-search]'); if (q) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); } }); }
                }
                this.jobs = JSON.parse(this.$refs.data.textContent);
                const reopen = sessionStorage.getItem('opsCalOpen'); // after Hold / Continue / Abort the page reloads: show the job again
                if (reopen) { sessionStorage.removeItem('opsCalOpen'); if (this.jobs[reopen]) this.$nextTick(() => { this.ev = this.jobs[reopen]; }); }
                if (!head) this.$watch('day', (day) => { window.opsCalendarDay = day; }); // kept when the page refreshes itself
            },
            show(id) { this.ev = this.jobs[id]; },
            details() {
                const e = this.ev, done = (label) => e.timeline.find((s) => s.label === label)?.at;
                return [['Zoho Project Number', e.project_number], ['Client Name', e.client], ['Media Type', e.media], ['Material', e.material], ['Planned Sq. Ft.', e.sq_ft],
                    ['Flex Ready Deadline', e.when], ['Assigned Machine', e.machine], ['Production Progress', e.progress],
                    ...[['Printing Started', done('Printing Started')], ['Printing Completed', done('Printing Completed')], ['Collected', done('Collection Confirmed')]].filter((r) => r[1])];
            },
            dayJobs() {
                const order = { urgent: 0, high: 1, medium: 2, low: 3 };
                return Object.values(this.jobs).filter((j) => j.date === this.day).sort((a, b) => (order[a.priority] ?? 4) - (order[b.priority] ?? 4));
            },
            // Operations Head panel: weekday, "20 December 2026" and a count per status.
            dayWeekday() { return this.day ? new Date(this.day + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long' }) : ''; },
            dayLabel() { return this.day ? new Date(this.day + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }) : ''; },
            daySummary() {
                const by = {};
                this.dayJobs().forEach((j) => { (by[j.status] ||= { label: j.status, tone: j.tone, n: 0 }).n++; });
                return Object.values(by);
            },
            dayTitle() { return this.day ? new Date(this.day + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' }) : ''; },
            pick(day) {
                this.day = day;
                if (this.head) { this.panel = true; return; } // the Head's panel opens on the click
                // On a phone the list is under the calendar.
                if (window.innerWidth <= 1024) this.$nextTick(() => this.$refs.day.scrollIntoView({ block: 'start' }));
            },
            // Escape / close: the job overview first, then (Operations Head) the date panel.
            // Real time: the server pushes "changed" over Reverb; a slow check every 15 s is the fallback.
            // Only then the cards, the calendar grid and the job data are refreshed in place. Nothing else on the page is touched.
            startLive() {
                let seen = null, busy = false;
                const url = @js(route($routeName.'.version'));
                const tick = async () => {
                    if (document.hidden || busy) return;
                    busy = true;
                    try {
                        const res = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                        if (!res.ok || res.redirected) return;
                        const v = (await res.json()).v;
                        if (seen === null) { seen = v; return; }
                        if (v !== seen) { seen = v; await this.refreshData(); }
                    } catch (e) { /* offline: the next round tries again */ } finally { busy = false; }
                };
                // Real time over Reverb (the server pushes "changed"); the slow check below is only the safety net
                // for a socket that is down, and it also covers the moment before the socket is connected.
                let wait = null, ws = null;
                const onChange = () => { clearTimeout(wait); wait = setTimeout(() => { tick(); }, 250); };
                const listen = () => {
                    if (!window.AdinnPusher || ws) return;
                    ws = window.AdinnPusher.subscribe('private-operations-calendar');
                    ws.bind('changed', () => { seen = null; clearTimeout(wait); wait = setTimeout(() => this.refreshData(), 250); });
                };
                listen();
                window.addEventListener('adinn-pusher-ready', listen);
                setInterval(tick, 15000);
                window.addEventListener('adinn-notification', onChange);
                document.addEventListener('visibilitychange', tick);
            },
            async refreshData() {
                const res = await fetch(location.href, { headers: { 'X-Requested-With': 'live' } });
                if (!res.ok || res.redirected) return;
                const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
                const data = doc.querySelector('script[x-ref="data"]');
                if (!data) return;
                const open = this.ev ? this.ev.id : null, before = this.ev ? JSON.stringify(this.ev) : null;
                this.$refs.data.textContent = data.textContent;
                this.jobs = JSON.parse(data.textContent);
                ['.gcal-cards', '.gcal-main', '.gcal-week'].forEach((sel) => {
                    const now = this.$root.querySelector(sel), next = doc.querySelector(sel);
                    if (now && next) now.innerHTML = next.innerHTML;
                });
                if (open !== null) { const job = this.jobs[open] || null; if (JSON.stringify(job) !== before) this.ev = job; } // an open popup follows the change
                if (this.sq) this.$nextTick(() => this.mark());
            },
            // Operations Head job controls (popup): Hold / Abort ask for a reason first; Continue goes straight through.
            ctlOpen(mode) { this.ctl = { mode, reason: '', busy: false, error: '' }; this.$nextTick(() => this.$refs.ctlReason && this.$refs.ctlReason.focus()); },
            async ctlSubmit(action) {
                if (!this.ev || !this.ev.ctl || this.ctl.busy) return;
                this.ctl.busy = true; this.ctl.error = '';
                try {
                    const res = await fetch(this.ev.ctl[action], { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ reason: this.ctl.reason }) });
                    if (res.ok) { sessionStorage.setItem('opsCalOpen', String(this.ev.id)); window.location.reload(); return; }
                    const data = await res.json().catch(() => ({}));
                    this.ctl.error = (data.errors && Object.values(data.errors)[0][0]) || data.message || 'Could not save. Please try again.';
                } catch (e) { this.ctl.error = 'Could not reach the server. Please try again.'; }
                this.ctl.busy = false;
            },
            // Header search: glow every date that has a matching job (month cells and week columns).
            mark() {
                const q = this.sq.trim().toLowerCase(), days = new Set();
                if (q) Object.values(this.jobs).forEach((j) => { if ([j.task_id, j.print_id, j.task_name, j.client, j.project_number].join(' ').toLowerCase().includes(q)) days.add(j.date); });
                this.hits = days.size;
                this.$root.classList.toggle('is-searching', !!q);
                this.$root.querySelectorAll('[data-date]').forEach((el) => el.classList.toggle('is-hit', days.has(el.dataset.date)));
                const first = [...days].sort()[0];
                if (first) { const el = this.$root.querySelector('[data-date="' + first + '"]'); if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
            },
            openList(key) { this.lf = {q:'',vertical:'',machine:''}; this.list = key; },
            listRows() {
                const q = this.lf.q.trim().toLowerCase(), f = this.lf;
                return Object.values(this.jobs).filter((j) => j.key === this.list
                    && (!f.vertical || j.vertical === f.vertical) && (!f.machine || j.machine_key === f.machine)
                    && (!q || [j.task_id, j.print_id, j.task_name, j.client, j.project_number].join(' ').toLowerCase().includes(q)))
                    .sort((a, b) => a.date.localeCompare(b.date));
            },
            listLabel() { const j = Object.values(this.jobs).find((x) => x.key === this.list); return j ? j.status : ({yet_to_print:'Yet to Print',printed:'Printed',collected:'Collected',in_review:'In Review',on_hold:'On Hold',aborted:'Aborted'})[this.list] || ''; },
            listTone() { const j = Object.values(this.jobs).find((x) => x.key === this.list); return j ? j.tone : ''; },
            fmt(d) { return d ? new Date(d + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'; },
            back() { if (this.out) return; this.out = true; setTimeout(() => { this.ev = null; this.out = false; }, 280); },
            close() { if (this.ev) { if (this.list) this.back(); else this.ev = null; } else if (this.sq) { this.sq = ''; this.mark(); } else if (this.list) this.list = null; else if (this.panel) this.panel = false; else this.filters = false; },
        };
    }
</script>
@endsection
