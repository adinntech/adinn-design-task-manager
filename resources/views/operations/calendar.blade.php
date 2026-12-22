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
@include('printing.partials.live')

@section('content')
@php
    $link = fn (string $v, $d) => route($routeName, ['view' => $v, 'date' => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : $d]);
    $all = $events->flatten(1);
    $json = $all->keyBy('id')->toJson(JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // Month view: the day listed beside the calendar at first (today, or the first day with jobs).
    $selected = $today->isSameMonth($date) ? $today->format('Y-m-d') : ($events->keys()->first(fn ($k) => str_starts_with($k, $date->format('Y-m'))) ?? $date->startOfMonth()->format('Y-m-d'));
    $unit = $view === 'month' ? 'month' : 'week';
@endphp
<div class="gcal" x-data="opsCalendar()" @keydown.escape.window="close()" data-testid="cal-page" data-view="{{ $view }}" data-live="{{ md5($json) }}">
    <script type="application/json" x-ref="data">{!! $json !!}</script>
    <header class="gcal-bar">
        <div class="gcal-bar-left">
            <h1 class="gcal-title" data-testid="cal-title">{{ $title }}</h1>
            <a class="gcal-arrow" href="{{ $link($view, $prev) }}" aria-label="Previous {{ $unit }}" title="Previous {{ $unit }}" data-testid="cal-prev"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg></a>
            <a class="gcal-today" href="{{ $link($view, $today) }}" data-testid="cal-today">Today</a>
            <a class="gcal-arrow" href="{{ $link($view, $next) }}" aria-label="Next {{ $unit }}" title="Next {{ $unit }}" data-testid="cal-next"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
            <form method="GET" action="{{ route($routeName) }}"><input type="hidden" name="view" value="{{ $view }}"><input class="gcal-date" type="date" name="date" value="{{ $date->format('Y-m-d') }}" aria-label="Go to date" onchange="this.value && this.form.submit()" data-testid="cal-date"></form>
        </div>
        <nav class="gcal-views" aria-label="Calendar view">
            @foreach($views as $key => $label)
                <a href="{{ $link($key, $date) }}" class="{{ $view === $key ? 'is-on' : '' }}" @if($view === $key) aria-current="page" @endif data-testid="cal-view-{{ $key }}">{{ $label }}</a>
            @endforeach
        </nav>
    </header>

    {{-- Colour legend of the three print statuses (no filters). --}}
    <div class="gcal-legend" data-testid="cal-statuses">
        <ul aria-label="Status colours">
            @foreach($statuses as $key => $status)
                <li class="gcal-t-{{ $status['tone'] }}" data-testid="cal-status-{{ $key }}"><i class="gcal-dot" aria-hidden="true"></i>{{ $status['label'] }}</li>
            @endforeach
        </ul>
        <p class="gcal-help">Each job is on its planned date (Flex Ready Deadline) and stays there when its status changes.</p>
    </div>
    @if($view === 'week')
        <section class="gcal-week" aria-label="{{ $title }}" data-testid="cal-grid">
            @foreach($days as $d)
                @php $list = $events->get($d->format('Y-m-d'), collect()); @endphp
                <div class="gcal-col {{ $d->isSameDay($today) ? 'is-today' : '' }}" data-date="{{ $d->format('Y-m-d') }}">
                    <h2><span>{{ $d->format('l') }}</span><b>{{ $d->format('j M') }}</b></h2>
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
                    @foreach(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $w)<div class="gcal-dow">{{ $w }}</div>@endforeach
                    @foreach($days as $d)
                        @php $list = $events->get($d->format('Y-m-d'), collect()); @endphp
                        <div class="gcal-cell {{ $d->month !== $date->month ? 'is-out' : '' }} {{ $d->isSameDay($today) ? 'is-today' : '' }}" :class="day === '{{ $d->format('Y-m-d') }}' && 'is-sel'" data-date="{{ $d->format('Y-m-d') }}" @click="pick('{{ $d->format('Y-m-d') }}')">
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
        </div>
    @endif
    @if($all->isEmpty() && auth()->user()->role === 'printer')
        <p class="gcal-help" data-testid="cal-empty">Jobs appear here once the Printing Manager allocates a machine to them.</p>
    @endif

    {{-- Job overview. --}}
    <div class="gcal-pop-back" x-show="ev" x-cloak @click="close()"></div>
    <div class="gcal-pop" x-show="ev" x-cloak :data-open="!! ev" role="dialog" aria-modal="true" aria-labelledby="gcalPopTitle" data-testid="cal-popup">
        <template x-if="ev">
            <div>
                <header class="gcal-pop-head">
                    <div><h2 id="gcalPopTitle" x-text="ev.task_name"></h2><p x-text="ev.task_id"></p></div>
                    <button type="button" class="gcal-pop-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                </header>
                <p class="gcal-pop-status"><span class="gcal-status" :class="'gcal-t-' + ev.tone" x-text="ev.status"></span><span class="gcal-late" x-show="ev.overdue">Overdue</span></p>
                <p class="gcal-hold" x-show="ev.hold_reason" data-testid="cal-hold-reason"><b>On Hold:</b> <span x-text="ev.hold_reason"></span></p>
                <dl class="gcal-pop-dl">
                    <template x-for="[label, value] in details()" :key="label"><div><dt x-text="label"></dt><dd x-text="value || '&mdash;'"></dd></div></template>
                </dl>
                <h3 class="gcal-pop-h">Timeline</h3>
                <ol class="gcal-steps" data-testid="cal-steps">
                    <template x-for="step in ev.timeline" :key="step.label"><li><b x-text="step.label"></b><span x-text="[step.at, step.note].filter(Boolean).join(' · ')"></span></li></template>
                </ol>
                <a class="gcal-pop-open" :href="ev.url" data-testid="cal-popup-open">{{ $printingTeam || ($headView ?? false) ? 'Open Job' : 'Open Job Review' }}</a>
            </div>
        </template>
    </div>
</div>

<script>
    function opsCalendar() {
        return {
            ev: null, jobs: {}, day: window.opsCalendarDay || @js($selected),
            init() {
                this.jobs = JSON.parse(this.$refs.data.textContent);
                this.$watch('day', (day) => { window.opsCalendarDay = day; }); // kept when the page refreshes itself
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
            dayTitle() { return new Date(this.day + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' }); },
            pick(day) {
                this.day = day;
                // On a phone the list is under the calendar.
                if (window.innerWidth <= 1024) this.$nextTick(() => this.$refs.day.scrollIntoView({ block: 'start' }));
            },
            close() { this.ev = null; },
        };
    }
</script>
@endsection
