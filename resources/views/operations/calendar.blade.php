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
{{-- Printing Manager only: a job click opens the centered job popup (printing.partials.pm-calendar-popup) in place of the small popup. --}}
@php $pmPopup = in_array(auth()->user()->role, ['printing_manager', 'printer', 'designer_head'], true) && $routeName === 'printing.calendar'; // the Designer Head: the Printing Manager's popup
    // The Operational Team calls the date the Printing File Deadline (as in Job Review); the Printing Team and the Head keep their word.
    $deadlineWord = $routeName === 'operations.calendar' ? 'Printing File Deadline' : 'Flex Ready Deadline'; @endphp
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations-calendar.css') }}?v={{ @filemtime(public_path('css/operations-calendar.css')) }}">
    @if($pmPopup)
        @foreach(['bd-attachments', 'printing-job-modal'] as $css)<link rel="stylesheet" href="{{ asset("css/{$css}.css") }}?v={{ @filemtime(public_path("css/{$css}.css")) }}">@endforeach
    @endif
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
    $look = 'atelier'; // the calendar's design: 'atelier', 'focus', 'press', 'command', 'studio-plain', 'studio' (with icons), 'flow' or 'lux' (css/calendar-<look>.css)
    $isStudio = str_starts_with($look, 'studio');
    $isCommand = ($headView ?? false) && in_array($look, ['atelier', 'focus', 'command', 'press'], true); // the designs with the action list
    $isAtelier = ($headView ?? false) && $look === 'atelier'; // the studio design, refined: the chosen day in a lit panel beside the month
    $isFocus = ($headView ?? false) && $look === 'focus'; // the month with one week open in full
    $actionJobs = $isCommand ? $actionList() : collect();
    $actions = $actionJobs->toJson(JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // Planned work per day in sq. ft. (aborted jobs are no work).
    $sqFt = fn ($list) => (float) $list->where('key', '!=', 'aborted')->sum(fn ($e) => (float) $e['sq_ft']);
    $busiest = max(1, $events->map($sqFt)->max() ?? 1);
    // Press: the day's halftone. Height = its sq. ft. against the busiest day; inks = late, to print, printed.
    $halftone = function ($list) use ($look, $sqFt, $busiest) {
        if ($look !== 'press' || $list->isEmpty()) {
            return '';
        }
        $inks = $list->groupBy(fn ($e) => $e['late'] ? 'late' : ($e['waiting'] === 'done' ? 'done' : 'open'))->map(fn ($jobs) => max(1, $sqFt($jobs)));

        return '<div class="gcal-halftone" style="--h:'.round(100 * $sqFt($list) / $busiest).'" aria-hidden="true">'
            .collect(['late', 'open', 'done'])->filter(fn ($k) => $inks->has($k))->map(fn ($k) => '<i class="is-'.$k.'" style="--n:'.$inks[$k].'"></i>')->implode('').'</div>';
    };
    // Studio: the day its side panel opens with (today when shown, else the first day with jobs).
    $shownDays = collect($days)->map->format('Y-m-d');
    $railDay = $shownDays->contains($today->format('Y-m-d')) ? $today->format('Y-m-d') : ($shownDays->first(fn ($k) => $events->has($k) && ($view === 'week' || str_starts_with($k, $date->format('Y-m')))) ?? $date->format('Y-m-d'));
    // Focus: the week that is open at first (the one with that day), and how each day stands against today.
    $openWeek = intdiv(max(0, (int) $shownDays->search($railDay)), 7);
    $weekCount = intdiv(count($days), 7);
    $weekTracks = 'var(--dow) '.collect(range(0, max(0, $weekCount - 1)))->map(fn ($w) => $w === $openWeek ? 'var(--oh)' : 'calc((100% - var(--dow) - var(--oh)) / '.max(1, $weekCount - 1).')')->implode(' ');
    $dayState = function ($d, $list) use ($today) {
        $n = (int) round($today->startOfDay()->diffInDays($d->startOfDay(), false));
        if ($n < 0) {
            return $list->isEmpty() ? ['', ''] : ($list->contains('late', true) ? ['is-late', $n === -1 ? '1 day late' : (-$n).' days late'] : ['is-done', 'All finished']);
        }

        return match (true) {
            $n === 0 => ['is-now', $list->isEmpty() ? 'Today' : 'Due today'],
            $list->isEmpty() => ['', ''],
            default => ['', $n === 1 ? 'Tomorrow' : 'In '.$n.' days'],
        };
    };
    // One icon per vertical, rendered once and shared by every job on the page.
    $icons = collect(array_keys(\App\Models\User::OPERATION_VERTICALS))->push('all')->mapWithKeys(fn ($v) => [$v => trim(view('operations.partials.vertical-icon', ['v' => $v])->render())]);
    $statusIcons = [
        'machine_not_assigned' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5v.5"/>',
        'in_progress' => '<circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4z"/>',
        'yet_to_print' => '<path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/>',
        'printed' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="m9 15 2 2 4-4"/>',
        'collected' => '<path d="m21 8-9-5-9 5v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>',
        'allocated' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M7 20h10"/><path d="M12 16v4"/><path d="m9 10 2 2 4-4"/>', // Printing Manager and Printing Operator
        'partially_collected' => '<path d="m21 8-9-5-9 5v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>', // Printing Operator only
        'fully_collected' => '<path d="m21 8-9-5-9 5v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>', // Printing Operator only
        'on_hold' => '<rect x="6" y="4" width="4" height="16" rx="1"/><rect x="14" y="4" width="4" height="16" rx="1"/>',
        'aborted' => '<circle cx="12" cy="12" r="9"/><path d="m5.7 5.7 12.6 12.6"/>',
    ];
    // Month: the height of each week follows its busiest day (a cell lists at most 3 jobs).
    // Atelier: a longer period does not squeeze its weeks, the month scrolls.
    $isLong = $isAtelier && $weekCount > 6;
    // Atelier month: the jobs that still need work are named, the finished ones of a day are one quiet count (unless the page shows only a finished status).
    $folds = fn ($ev) => $isAtelier && in_array($ev['key'] ?? '', ['printed', 'collected', 'fully_collected', 'aborted'], true) && ! in_array($filters['status'] ?? '', ['printed', 'collected', 'fully_collected', 'aborted'], true);
    $weekRows = collect($days)->chunk(7)->map(function ($w) use ($events, $isAtelier, $isLong, $folds) {
        $n = $w->max(function ($d) use ($events, $isAtelier, $folds) {
            [$fold, $open] = $events->get($d->format('Y-m-d'), collect())->partition($folds);

            return min(3, $open->count()) + ($isAtelier && ($fold->isNotEmpty() || $open->count() > 3) ? 1 : 0); // atelier: a last line for "+N more" and the finished jobs
        });
        if ($isLong) return ($n ? 50 + 26 * $n : 54).'px';

        return 'minmax(0,'.($isAtelier ? ($n ? 1.35 + 0.42 * $n : 1) : 1 + 0.55 * $n).'fr)';
    })->implode(' ');
    // Atelier: a day's status line, one piece per job, as wide as its print is large, in the order of the names below it.
    $strip = fn ($list) => '<div class="at-strip" aria-hidden="true">'.$list->map(fn ($ev) => '<i class="gcal-t-'.e($ev['tone']).'" data-job="'.e($ev['task_id']).'" data-state="'.(($ev['late'] ?? false) ? 'late' : 'open').'" style="--sq:'.max(1, (int) round((float) ($ev['sq_ft'] ?? 0))).'"></i>')->implode('').'</div>';
@endphp
@if($headView ?? false)
@push('calendar-look')
    @if($look === 'press')<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Archivo:wdth,wght@62..100,400..700&display=swap">@endif
    @if($isAtelier)<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mona+Sans:wdth,wght@75..125,200..900&display=swap">@endif
    <link rel="stylesheet" href="{{ asset('css/calendar-'.$look.'.css') }}?v={{ @filemtime(public_path('css/calendar-'.$look.'.css')) }}">
@endpush
@endif
<div class="gcal gcal-head {{ ($headView ?? false) ? 'gcal-'.($isStudio ? 'studio' : $look) : '' }} {{ auth()->user()->role === 'printer' ? 'gcal-printer' : '' }}" @if($isFocus) style="--weeks: {{ $weekCount }}" :class="dense && 'is-dense'" @keydown.up.window="stepWeek($event, -1)" @keydown.down.window="stepWeek($event, 1)" @endif @if($isAtelier) :style="{ '--light': (tab === 'late' ? 50 : new Date(day + 'T00:00').getDay() * 16) + '%' }" @endif x-data="opsCalendar({{ ($headView ?? false) ? 'true' : 'false' }})" @keydown.escape.window="close()" @keydown.left.window="step($event)" @keydown.right.window="step($event)" @if($isAtelier) @keydown.up.window="step($event)" @keydown.down.window="step($event)" @endif data-testid="cal-page" data-view="{{ $view }}" data-day="{{ $railDay }}" data-days="{{ $shownDays->implode(',') }}" data-live="{{ md5($json) }}">
    <div hidden x-ref="icons">@foreach($icons as $v => $icon)<i data-v="{{ $v }}">{!! $icon !!}</i>@endforeach</div>
    <script type="application/json" x-ref="data">{!! $json !!}</script>
    <script type="application/json" x-ref="actions">{!! $actions !!}</script>
    @if(($headView ?? false) && $isStudio)
    {{-- Studio: the chosen day, always open beside the calendar (on phones the day panel slides in instead). --}}
    <aside class="gcal-rail" aria-label="Chosen day" data-testid="cal-rail">
        <template x-for="d in [day]" :key="d">
            <div class="gcal-rail-day">
                <div class="gcal-rail-top">
                    <p x-text="d === @js($today->format('Y-m-d')) ? 'Today' : dayWeekday()"></p>
                    <h2><b x-text="Number(d.slice(8))"></b><span x-text="new Date(d + 'T00:00').toLocaleDateString('en-GB', { month: 'long' }) + ' ' + d.slice(0, 4)"></span></h2>
                </div>
                <div class="gcal-rail-sum" x-text="dayJobs().length ? dayJobs().length + (dayJobs().length === 1 ? ' job planned' : ' jobs planned') : 'No jobs planned'" aria-live="polite"></div>
                <div class="gcal-rail-jobs">
                    <template x-for="job in dayJobs()" :key="job.id">
                        <button type="button" class="gcal-rail-job" :class="'gcal-t-' + job.tone" @click="ev = job"><span class="gcal-rail-ico" x-html="icon(job.vertical)" aria-hidden="true"></span><span><strong x-text="job.task_name"></strong><small x-text="job.task_id + ', ' + job.status"></small></span></button>
                    </template>
                    <p class="gcal-rail-none" x-show="dayJobs().length === 0">Nothing is due on this day. Choose another date to see its jobs.</p>
                </div>
            </div>
        </template>
        <div class="gcal-rail-next" x-show="nextDays().length" x-cloak>
            <h3>Next up</h3>
            <template x-for="n in nextDays()" :key="n.date">
                <button type="button" @click="pick(n.date)"><span x-text="new Date(n.date + 'T00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' })"></span><span class="gcal-rail-icons" aria-hidden="true"><template x-for="job in n.jobs.slice(0, 4)" :key="job.id"><span :class="'gcal-t-' + job.tone" x-html="icon(job.vertical)"></span></template></span><span x-text="n.jobs.length + (n.jobs.length === 1 ? ' job' : ' jobs')"></span></button>
            </template>
        </div>
    </aside>
    @endif
    @if($isAtelier)
    {{-- Atelier: the chosen day in a dark, lit panel: its date, its jobs, then the coming week. "Late" shows the late jobs in the same place. --}}
    <aside class="at" x-ref="act" :class="{ 'is-late': tab === 'late' }" aria-label="Chosen day" data-testid="cal-actions">
        <canvas class="at-cloth" x-ref="cloth" aria-hidden="true"></canvas>
        <div class="at-top">
            <p><span x-text="tab === 'late' ? 'Past the deadline' : dayWeekday()"></span><em x-text="tab === 'late' ? '' : awayText(day)"></em></p>
            <div class="at-num" x-ref="num" aria-hidden="true"></div>
            <h2 aria-live="polite" :aria-label="tab === 'late' ? tabTitle() : dayTitle()"><span x-text="tab === 'late' ? 'Late jobs' : monthOf(day)"></span><small x-text="tab === 'late' ? sqFt(tabJobs()).slice(2) : (dayJobs().length ? jobsText(dayJobs()) : 'No jobs')"></small></h2>
            <div class="at-strip" aria-hidden="true"><template x-for="s in strip()" :key="s.key"><i :class="'gcal-t-' + s.tone" :style="{ '--sq': s.size }"></i></template></div>
        </div>
        <div class="at-list" x-ref="atList">
            <template x-for="g in tab === 'late' ? tabGroups() : [{ key: day, label: '', jobs: dayJobs() }]" :key="g.key">
                <section>
                    <h3 x-show="g.label"><span x-text="g.label"></span><small x-text="g.jobs.length"></small></h3>
                    <template x-for="job in (tab === 'late' ? shownJobs(g) : g.jobs)" :key="job.id">
                        <button type="button" class="at-job" :class="'gcal-t-' + job.tone + (stageOf(job) === 2 && job.progress === 'Printing' ? ' is-run' : '')" :style="{ '--done': stageOf(job) / 4 }" @click="ev = job" :title="job.task_id + ' - ' + job.task_name + ' (' + job.status + ')'">
                            <strong x-text="plain(job.task_name)"></strong><b x-text="tab === 'late' ? dueText(job) : sizeOf(job)"></b>
                            <small x-text="[job.task_id, job.client].filter(Boolean).join(', ')"></small><em x-text="({ urgent: 'Urgent', high: 'High' })[job.priority] || ''"></em>
                            <span x-text="job.note || job.status"></span>
                        </button>
                    </template>
                    <button type="button" class="at-all" x-show="tab === 'late' && g.jobs.length > 4" :aria-expanded="(!! open[g.key]).toString()" @click="open[g.key] = ! open[g.key]" x-text="open[g.key] ? 'Show fewer' : 'Show all ' + g.jobs.length"></button>
                    <p class="at-none" x-show="g.jobs.length === 0">Nothing is due on this day.</p>
                </section>
            </template>
        </div>
        <div class="at-foot">
            <div class="at-week" x-show="tab !== 'late'">
                <h3><span x-text="near ? nearDay(near) : 'Next 7 days'"></span><span x-text="near && ! jobsOn(near).length ? 'No jobs' : jobsText(near ? jobsOn(near) : comingWeek().flatMap((n) => n.jobs))"></span></h3>
                <div :class="! comingWeek().some((n) => n.date === day) && 'is-away'" :style="{ '--at': Math.max(0, comingWeek().findIndex((n) => n.date === day)) }" @mouseleave="near = null">
                    <s class="at-lens" data-glass="drop" aria-hidden="true"></s>
                    <template x-for="n in comingWeek()" :key="n.date">
                        <button type="button" :class="{ 'is-on': n.date === day }" @click="pick(n.date)" @mouseenter="near = n.date" @focus="near = n.date" @blur="near = null" :aria-label="nearDay(n.date) + ': ' + (n.jobs.length ? jobsText(n.jobs) : 'no jobs')">
                            <i :style="{ '--h': n.share }"><template x-for="j in n.jobs" :key="j.id"><u :style="{ '--sq': j.key === 'aborted' ? 1 : Math.max(1, Number(j.sq_ft) || 0) }"></u></template></i><span x-text="n.letter"></span><b x-text="Number(n.date.slice(8))"></b>
                        </button>
                    </template>
                </div>
            </div>
            <button type="button" class="at-late" data-glass x-show="tab !== 'late' && lateJobs().length" @click="tab = 'late'" data-testid="cal-late">
                <span x-text="lateJobs().length + (lateJobs().length === 1 ? ' late job' : ' late jobs')"></span><small x-text="sqFt(lateJobs()).slice(2)"></small><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg>
                <i class="at-strip" aria-hidden="true"><template x-for="(j, i) in lateJobs()" :key="j.id"><u :style="{ '--sq': Math.max(1, Number(j.sq_ft) || 0), '--i': i, '--age': i / lateJobs().length }"></u></template></i>
            </button>
            <button type="button" class="at-late is-back" data-glass x-show="tab === 'late'" x-cloak @click="tab = 'day'"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg><span x-text="'Back to ' + dayWeekday() + ' ' + Number(day.slice(8))"></span></button>
        </div>
    </aside>
    @endif
    @if($isCommand && ! $isAtelier)
    {{-- Command: what needs action, whichever month is open; a clicked date lists its jobs here too. --}}
    @if($isFocus)<div class="gcal-act-back" x-show="acts" x-cloak x-transition.opacity.duration.250ms @click="acts = false"></div>@endif
    <aside class="gcal-act" x-ref="act" @if($isFocus) :class="acts && 'is-open'" @endif aria-label="Jobs that need action" data-testid="cal-actions">
        <div class="gcal-act-head">
            @if($isFocus)<button type="button" class="gcal-act-x" x-ref="actClose" @click="acts = false" aria-label="Close" data-testid="cal-actions-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>@endif
            <h2 :class="tab === 'late' && tabJobs().length && 'is-late'" x-text="tabTitle()" aria-live="polite"></h2>
            <p x-text="tabHint()"></p>
            <div class="gcal-act-tabs" role="tablist">
                <button type="button" role="tab" :aria-selected="(tab === 'late').toString()" @click="tab = 'late'" x-text="'Late (' + actions.filter((j) => j.late).length + ')'"></button>
                <button type="button" role="tab" :aria-selected="(tab === 'next').toString()" @click="tab = 'next'" x-text="'Next 7 days (' + actions.filter((j) => ! j.late).length + ')'"></button>
                <button type="button" role="tab" x-show="day" x-cloak :aria-selected="(tab === 'day').toString()" @click="tab = 'day'" x-text="day ? shortDay(day) : ''"></button>
            </div>
        </div>
        <div class="gcal-act-body">
            <template x-for="g in tabGroups()" :key="tab + g.key">
                <section class="gcal-act-group">
                    <h3><b x-text="g.label"></b><span x-text="g.jobs.length + (g.jobs.length === 1 ? ' job' : ' jobs') + sqFt(g.jobs)"></span></h3>
                    <template x-for="(job, i) in shownJobs(g)" :key="job.id">
                        <button type="button" class="gcal-act-job" :class="'gcal-t-' + job.tone + (job.late ? ' is-late' : '') + (i === shownJobs(g).length - 1 ? ' is-end' : '')" @click="ev = job" :title="job.task_id + ' - ' + job.task_name + ' (' + job.status + ')'">
                            <strong x-text="job.task_name"></strong><em x-text="dueText(job)"></em>
                            <small x-text="[job.task_id, tab === 'next' || job.waiting === 'print' || job.hold_reason ? job.note : null, job.client].filter(Boolean).join(', ')"></small><small class="is-pri" x-text="({ urgent: 'Urgent', high: 'High' })[job.priority] || ''"></small>
                        </button>
                    </template>
                    <button type="button" class="gcal-act-all" x-show="tab === 'late' && g.jobs.length > 4" :aria-expanded="(!! open[g.key]).toString()" @click="open[g.key] = ! open[g.key]" x-text="open[g.key] ? 'Show fewer' : 'Show all ' + g.jobs.length"></button>
                </section>
            </template>
            <p class="gcal-act-none" x-show="tabJobs().length === 0" x-text="tab === 'late' ? 'Every job with a deadline in the last 90 days is printed.' : (tab === 'next' ? 'No job is due from today to six days ahead.' : 'No job has its deadline on this day.')"></p>
        </div>
    </aside>
    @endif
    <header class="gcal-bar">
        <div class="gcal-bar-left">
            <h1 class="gcal-title" @if($isAtelier && mb_strlen($title) > 16) data-long @endif data-testid="cal-title">{{ $title }}</h1>
            <a class="gcal-arrow" href="{{ ($range ?? null) ? $rangeLink(-1) : $link($view, $prev) }}" aria-label="Previous {{ $unit }}" title="Previous {{ $unit }}" @if($isAtelier) @pointerenter="fetchAhead($el.href)" @click="moveTo($event, -1)" @endif data-testid="cal-prev"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $isAtelier && $view === 'month' ? 'm6 15 6-6 6 6' : 'm15 6-6 6 6 6' }}"/></svg></a>
            @unless($headView ?? false)<a class="gcal-today" href="{{ $link($view, $today) }}" data-testid="cal-today">Today</a>@endunless
            <a class="gcal-arrow" href="{{ ($range ?? null) ? $rangeLink(1) : $link($view, $next) }}" aria-label="Next {{ $unit }}" title="Next {{ $unit }}" @if($isAtelier) @pointerenter="fetchAhead($el.href)" @click="moveTo($event, 1)" @endif data-testid="cal-next"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $isAtelier && $view === 'month' ? 'm6 9 6 6 6-6' : 'm9 6 6 6-6 6' }}"/></svg></a>
            @unless($headView ?? false)<form method="GET" action="{{ route($routeName) }}"><input type="hidden" name="view" value="{{ $view }}"><input class="gcal-date" type="date" name="date" value="{{ $date->format('Y-m-d') }}" aria-label="Go to date" onchange="this.value && this.form.submit()" data-testid="cal-date"></form>@endunless
            @if($isFocus)<p class="gcal-sub" x-text="weekLine()" aria-live="polite" data-testid="cal-week-line">&nbsp;</p>@endif
        </div>
        @if($headView ?? false)
        @if($isAtelier)<button type="button" class="at-chip" x-show="view === 'week' && actions.some((j) => j.late)" x-cloak @click="tab = tab === 'late' ? 'day' : 'late'; if (tab === 'late' && window.innerWidth <= 900) $nextTick(() => $refs.act.scrollIntoView({ block: 'start', behavior: 'smooth' }))" :aria-pressed="(tab === 'late').toString()" x-text="actions.filter((j) => j.late).length + (actions.filter((j) => j.late).length === 1 ? ' late job' : ' late jobs')" data-testid="cal-late-week"></button>@endif
        <label class="gcal-search" :class="sq && 'is-on'">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <input type="search" x-model="sq" @input.debounce.120ms="mark()" placeholder="Search task ID, print ID, name, client…" autocomplete="off" aria-label="Search jobs" data-testid="cal-f-search">
            <small x-show="sq" x-cloak x-text="hits + (hits === 1 ? ' day' : ' days')"></small>
        </label>
        @endif
        @if($headView ?? false)
        {{-- Operations Head: the filter icon opens the filter panel over the page; every change applies at once, without a page load, and the panel stays open. --}}
        <div class="gcal-fwrap" @click.outside="filters = false">
            <button type="button" class="gcal-fbtn" :class="filters && 'is-on'" @click="filters = !filters" :aria-expanded="filters.toString()" aria-controls="gcalFilters" title="Filters" data-testid="cal-filter-btn">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18l-7 8.5V19l-4 2v-7.5L3 5z"/></svg>
                <span>Filters</span>
                @if($headBar['active'] > 0)<b data-testid="cal-filter-count">{{ $headBar['active'] }}</b>@endif
            </button>
            <form id="gcalFilters" class="gcal-filters" method="GET" action="{{ route($routeName) }}" role="search" @submit.prevent x-show="filters" x-cloak x-transition.origin.top.right.duration.180ms data-testid="cal-filters">
                <div class="gcal-fhead"><strong>Filters</strong>@if($headBar['filtered'])<a class="gcal-f-reset" href="{{ $headBar['reset'] }}" @click.prevent="go($el.href)" data-testid="cal-f-reset"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18l-7 8.5V19l-4 2v-7.5L3 5z"/><path d="m16 15 5 5M21 15l-5 5"/></svg>Clear all</a>@endif</div>
                @php
                    $chev = '<svg class="gcal-sel-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
                    $tick = '<svg class="gcal-opt-tick" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';
                    $periodLabel = $headBar['period'] === 'custom' ? $title : ($headBar['periods'][$headBar['period']]['label'] ?? $title);
                @endphp
                {{-- Custom dropdowns (a styled list instead of the browser's plain one). --}}
                <div class="gcal-f" x-data="rangePick({ from: @js(($range ?? null) ? $range[0]->format('Y-m-d') : null), to: @js(($range ?? null) ? $range[1]->format('Y-m-d') : null) })" @click.outside="o = false; r = false" @keydown.escape.stop="o = false; r = false"><span>Period</span>
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="r = false; o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-period"><em>{{ $periodLabel }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        @foreach($headBar['periods'] as $key => $p)
                            <li><a href="{{ $p['url'] }}" @click.prevent="o = false; chosen($el); period($el.href)" role="option" class="{{ $headBar['period'] === $key ? 'is-sel' : '' }}"><span>{{ $p['label'] }}</span>{!! $tick !!}</a></li>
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
                <div class="gcal-f" x-data="{ o: false }" @click.outside="o = false" @keydown.escape.stop="o = false"><span>Status</span>
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-status"><em>{{ $statuses[$filters['status'] ?? '']['label'] ?? 'All statuses' }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        <li><button type="button" role="option" class="{{ ($filters['status'] ?? '') === '' ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('status', '')"><span>All statuses</span>{!! $tick !!}</button></li>
                        @foreach($statuses as $key => $status)
                            <li><button type="button" role="option" class="{{ ($filters['status'] ?? '') === $key ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('status', '{{ $key }}')"><span>{{ $status['label'] }}</span>{!! $tick !!}</button></li>
                        @endforeach
                    </ul>
                </div>
                <div class="gcal-f" x-data="{ o: false }" @click.outside="o = false" @keydown.escape.stop="o = false"><span>Vertical</span>
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-vertical"><em>{{ $headBar['verticals'][$filters['vertical'] ?? ''] ?? 'All verticals' }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        <li><button type="button" role="option" class="{{ ($filters['vertical'] ?? '') === '' ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('vertical', '')"><span>All verticals</span>{!! $tick !!}</button></li>
                        @foreach($headBar['verticals'] as $key => $label)
                            <li><button type="button" role="option" class="{{ ($filters['vertical'] ?? '') === $key ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('vertical', '{{ $key }}')"><span>{{ $label }}</span>{!! $tick !!}</button></li>
                        @endforeach
                    </ul>
                </div>
                <div class="gcal-f" x-data="{ o: false }" @click.outside="o = false" @keydown.escape.stop="o = false"><span>Machine</span>
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-machine"><em>{{ $headBar['machines'][$filters['machine'] ?? ''] ?? 'All machines' }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        <li><button type="button" role="option" class="{{ ($filters['machine'] ?? '') === '' ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('machine', '')"><span>All machines</span>{!! $tick !!}</button></li>
                        @foreach($headBar['machines'] as $key => $label)
                            <li><button type="button" role="option" class="{{ ($filters['machine'] ?? '') === $key ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('machine', '{{ $key }}')"><span>{{ $label }}</span>{!! $tick !!}</button></li>
                        @endforeach
                    </ul>
                </div>
                <div class="gcal-f" x-data="{ o: false }" @click.outside="o = false" @keydown.escape.stop="o = false"><span>Printing Operator</span>
                    <button type="button" class="gcal-sel" :class="o && 'is-open'" @click="o = !o" aria-haspopup="listbox" :aria-expanded="o.toString()" data-testid="cal-f-operator"><em>{{ $headBar['operators'][$filters['operator'] ?? ''] ?? 'All Printing Operators' }}</em>{!! $chev !!}</button>
                    <ul class="gcal-opts" x-show="o" x-cloak x-transition.origin.top.duration.160ms role="listbox">
                        <li><button type="button" role="option" class="{{ ($filters['operator'] ?? '') === '' ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('operator', '')"><span>All Printing Operators</span>{!! $tick !!}</button></li>
                        @foreach($headBar['operators'] as $key => $label)
                            <li><button type="button" role="option" class="{{ ($filters['operator'] ?? '') === (string) $key ? 'is-sel' : '' }}" @click="o = false; chosen($el); setFilter('operator', '{{ $key }}')"><span>{{ $label }}</span>{!! $tick !!}</button></li>
                        @endforeach
                    </ul>
                </div>
            </form>
        </div>
        @endif
        <nav class="gcal-views" aria-label="Calendar view">
            @foreach($views as $key => $label)
                <a href="{{ $link($key, $date) }}" class="{{ $view === $key ? 'is-on' : '' }}" @if($view === $key) aria-current="page" @endif data-testid="cal-view-{{ $key }}"><svg class="gcal-view-ico" viewBox="0 0 24 24" aria-hidden="true">{!! $key === 'month' ? '<rect x="3" y="4" width="18" height="17" rx="3"/><path d="M3 10h18M8 2v4M16 2v4M9 10v11M15 10v11"/>' : '<rect x="3" y="4" width="5" height="16" rx="1.5"/><rect x="9.5" y="4" width="5" height="16" rx="1.5"/><rect x="16" y="4" width="5" height="16" rx="1.5"/>' !!}</svg>{{ $label }}</a>
            @endforeach
        </nav>
    </header>

    @if($headView ?? false)
        {{-- Operations Head: status cards (click one to show only that status) and the filter bar. --}}
        <section class="gcal-cards" style="--cards:{{ count($headBar['cards']) }}{{ $isFocus ? '; --tiles:'.(count($headBar['cards']) + 1) : '' }}" aria-label="Jobs by status" data-testid="cal-cards">
            @if($isFocus)
                @php $late = $actionJobs->where('late', true); @endphp
                <button type="button" class="gcal-late-tile {{ $late->isEmpty() ? 'is-clear' : '' }}" @click="openActs('late')" aria-haspopup="dialog" data-testid="cal-late">
                    <span class="gcal-ring" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 7v5.2l3.2 2"/></svg></span>
                    <strong>{{ $late->count() }}</strong>
                    <span class="gcal-card-top">{{ $late->count() === 1 ? 'Late job' : 'Late jobs' }}@if($late->isNotEmpty())<em>, {{ number_format($sqFt($late)) }} sq ft</em>@endif</span>
                </button>
            @endif
            @foreach($headBar['cards'] as $key => $card)
                <button type="button" style="--n:{{ $card['count'] }}" class="gcal-card gcal-t-{{ $card['tone'] }} {{ $card['active'] ? 'is-on' : '' }} {{ $card['count'] ? '' : 'is-zero' }}" data-testid="cal-status-{{ $key }}" @click="openList('{{ $key }}')" aria-haspopup="dialog" title="View {{ $card['label'] }} jobs">
                    <span class="gcal-card-top"><i class="gcal-dot" aria-hidden="true"></i>{{ $card['label'] }}@isset($card['detail'])<em class="pjm-card-split" data-testid="cal-collected-split">{{ $card['detail'] }}</em>@endisset</span>
                    <strong data-testid="cal-count-{{ $key }}">{{ $card['count'] }}</strong>
                    <span class="gcal-ring" style="--share:{{ round(100 * $card['count'] / max(1, array_sum(array_column($headBar['cards'], 'count')))) }}" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $statusIcons[$key] ?? '' !!}</svg></span>
                </button>
            @endforeach
            {{-- Share of each status. --}}
            <div class="gcal-share" aria-hidden="true">@foreach($headBar['cards'] as $card)@if($card['count'])<i class="gcal-t-{{ $card['tone'] }}" style="--n:{{ $card['count'] }}"></i>@endif @endforeach</div>
            @if($isCommand)<span class="gcal-total"><b>{{ $all->count() }}</b> {{ $all->count() === 1 ? 'job' : 'jobs' }} shown, <b>{{ number_format($sqFt($all)) }}</b> sq ft</span>@endif
            @if($look === 'press')<div class="gcal-press-key"><span><i></i>To print</span><span><i class="is-late"></i>Late</span><span>Taller means more sq ft</span></div>@endif
        </section>
    @else
    {{-- Colour legend of the print statuses (no filters). --}}
    <div class="gcal-legend" data-testid="cal-statuses">
        <ul aria-label="Status colours">
            @foreach($statuses as $key => $status)
                <li class="gcal-t-{{ $status['tone'] }}" data-testid="cal-status-{{ $key }}"><i class="gcal-dot" aria-hidden="true"></i>{{ $status['label'] }}</li>
            @endforeach
        </ul>
        <p class="gcal-help">Each job is on its planned date ({{ $deadlineWord }}) and stays there when its status changes.</p>
    </div>
    @endif
    @if($view === 'week')
        <section class="gcal-week" aria-label="{{ $title }}" data-testid="cal-grid">
            @foreach($days as $d)
                @php $list = $events->get($d->format('Y-m-d'), collect()); @endphp
                <div class="gcal-col {{ $d->isSameDay($today) ? 'is-today' : '' }}" data-date="{{ $d->format('Y-m-d') }}">
                    @if($headView ?? false)
                        {{-- Operations Head: click the day to list its jobs in the side panel. --}}
                        <h2 class="gcal-col-pick" role="button" tabindex="0" @click="pick('{{ $d->format('Y-m-d') }}', $event)" @keydown.enter="pick('{{ $d->format('Y-m-d') }}')" :class="day === '{{ $d->format('Y-m-d') }}' && (panel ? 'is-sel is-on' : 'is-on')" data-testid="cal-pick-day"><span>{{ $d->format('l') }}</span><b>{{ $d->format('j') }}<small>{{ $d->format('M') }}</small></b><em class="gcal-col-n">{{ $list->count() }}</em>@if($isFocus || $isAtelier)@php [$dueClass, $due] = $dayState($d, $list); @endphp<small class="gcal-load">@if($list->isNotEmpty())<span>{{ $list->count() }} {{ $list->count() === 1 ? 'job' : 'jobs' }}, {{ number_format($sqFt($list)) }} sq ft</span>@elseif($isAtelier)<span>No jobs</span>@endif<em class="{{ $dueClass }}">{{ $due }}</em></small>@endif</h2>
                    @else
                    <h2><span>{{ $d->format('l') }}</span><b>{{ $d->format('j') }}<small>{{ $d->format('M') }}</small></b><em class="gcal-col-n">{{ $list->count() }}</em></h2>
                    @endif
                    @if($isAtelier){!! $strip($list) !!}@endif
                    <div class="gcal-tags">
                        @forelse($list as $ev)
                            @include('operations.partials.calendar-event')
                        @empty
                            <p class="gcal-none">No jobs</p>
                        @endforelse
                    </div>
                    {!! $halftone($list) !!}
                </div>
            @endforeach
        </section>
    @else
        <div class="gcal-body">
            <section class="gcal-main" aria-label="{{ $title }}" data-testid="cal-grid">
                <div class="gcal-month" @if($isLong) data-long @endif style="--weeks: {{ intdiv(count($days), 7) }}; --wk: {{ $weekRows }}{{ $isFocus ? '; grid-template-rows: '.$weekTracks : '' }}" @if($isFocus) x-ref="month" :style="{ gridTemplateRows: tracks() }" @endif>
                    @foreach(['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $w)<div class="gcal-dow {{ $today->isSameMonth($date) && $today->format('D') === $w ? 'is-today' : '' }}">{{ $w }}</div>@endforeach
                    @foreach($days as $d)
                        @php $list = $events->get($d->format('Y-m-d'), collect()); $w = intdiv($loop->index, 7); @endphp
                        @if($isFocus && $loop->index % 7 === 0)
                            {{-- The card that lifts the open week out of the month. --}}
                            <i class="gcal-sheet {{ $w === $openWeek ? 'is-open' : '' }}" :class="{ 'is-open': wk === {{ $w }} }" style="grid-area: {{ $w + 2 }} / 1 / auto / -1" data-week="{{ $w }}" aria-hidden="true">@if($shownDays->slice($loop->index, 7)->every(fn ($k) => ! $events->has($k)))<span>No jobs this week</span>@endif</i>
                        @endif
                        <div @if($isFocus) style="grid-area: {{ $w + 2 }} / {{ $loop->index % 7 + 1 }}" data-week="{{ $w }}" @endif class="gcal-cell {{ $isFocus && $w === $openWeek ? 'is-open' : '' }} {{ $isFocus && $list->contains('late', true) ? 'has-late' : '' }} {{ ($range ?? null) ? (($d->lt($range[0]) || $d->gt($range[1])) ? 'is-out' : '') : ($d->month !== $date->month ? 'is-out' : '') }} {{ $d->isSameDay($today) ? 'is-today' : '' }}" :class="{ 'is-sel': day === '{{ $d->format('Y-m-d') }}'{{ $isFocus ? ", 'is-open': wk === ".$w : '' }}{{ $isAtelier ? " && tab === 'day'" : '' }} }" data-date="{{ $d->format('Y-m-d') }}" @click="pick('{{ $d->format('Y-m-d') }}', $event)">
                            <button type="button" class="gcal-daynum" aria-label="{{ $d->format('l, d F Y') }}, {{ $list->count() }} {{ $list->count() === 1 ? 'job' : 'jobs' }}" :aria-pressed="(day === '{{ $d->format('Y-m-d') }}').toString()">{{ $d->day === 1 ? $d->format('j M') : $d->day }}</button>
                            @if($isAtelier && $list->isNotEmpty())
                                @php $lateN = $list->where('late', true)->count(); @endphp
                                @if($lateN)<small class="at-n" aria-hidden="true">{{ $lateN }} late</small>@endif
                                {!! $strip($list) !!}
                            @endif
                            @if($isFocus)
                                @php [$dueClass, $due] = $dayState($d, $list); @endphp
                                <small class="gcal-load">@if($list->isNotEmpty())<span>{{ $list->count() }} {{ $list->count() === 1 ? 'job' : 'jobs' }}, {{ number_format($sqFt($list)) }} sq ft</span>@endif<em class="{{ $dueClass }}">{{ $due }}</em></small>
                            @endif
                            <div class="gcal-rows">
                                @php [$folded, $open] = $list->partition($folds); @endphp
                                @foreach($open->take(3) as $ev)
                                    @include('operations.partials.calendar-event', ['row' => true])
                                @endforeach
                                @foreach($folded->take(3) as $ev)
                                    @include('operations.partials.calendar-event', ['row' => true, 'fold' => true])
                                @endforeach
                            </div>
                            @if($isAtelier && $list->isNotEmpty())
                                <button type="button" class="gcal-more" data-open="{{ $open->count() }}" @if($open->count() <= 3 && $folded->isEmpty()) hidden @endif data-testid="cal-more"><span class="at-over" @if($open->count() <= 3) hidden @endif>+{{ $open->count() - 3 }} more</span>@foreach($folded->groupBy('key') as $key => $jobs)<span class="at-fin gcal-t-{{ $jobs->first()['tone'] }}">{{ $jobs->count() }} {{ $key === 'fully_collected' ? 'handed over' : $key }}</span>@endforeach</button>
                            @elseif($list->count() > 3)
                                <button type="button" class="gcal-more" aria-label="{{ $list->count() - 3 }} more jobs" data-testid="cal-more">+{{ $list->count() - 3 }} more</button>
                            @endif
                            @if(($headView ?? false) && ! $isFocus && ! $isAtelier && $list->isNotEmpty())
                                {{-- The day's total and its status mix. --}}
                                @if($isCommand)<small class="gcal-load" aria-hidden="true">{{ $list->count() }} {{ $list->count() === 1 ? 'job' : 'jobs' }}<i style="font-style:normal"><span class="gcal-comma">, </span>{{ number_format($sqFt($list)) }} sq ft</i></small>{!! $halftone($list) !!}<div class="gcal-loadbar" style="--load:{{ round(100 * $sqFt($list) / $busiest) }}" aria-hidden="true"></div>@endif
                                <small class="gcal-cell-n" aria-hidden="true">{{ $list->count() }}<span> {{ $list->count() === 1 ? 'job' : 'jobs' }}</span></small>
                                <div class="gcal-ink" aria-hidden="true">@foreach($list->countBy('tone') as $tone => $n)<i class="gcal-t-{{ $tone }}" style="--n:{{ $n }}"></i>@endforeach</div>
                            @endif
                        </div>
                    @endforeach
                    @if($isAtelier)<i class="at-mark" aria-hidden="true"><span class="at-swatch"></span></i>@endif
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
                    <button type="button" class="gcal-row gcal-row-lg" :class="'gcal-t-' + job.tone" @click="ev = job" :title="job.task_id + ' - ' + job.task_name + ' (' + job.status + ')'" data-testid="cal-day-job"><span class="gcal-row-ico" x-html="icon(job.vertical)" aria-hidden="true"></span><i class="gcal-dot" aria-hidden="true"></i><b x-text="job.task_id"></b><em class="gcal-row-st" x-text="job.status"></em><span x-text="job.task_name"></span></button>
                </template>
                <p class="gcal-none gcal-drawer-empty" x-show="dayJobs().length === 0">No jobs on this date.</p>
            </div>
        </aside>
    @endif
    @if($all->isEmpty() && auth()->user()->role === 'printer')
        <p class="gcal-help" data-testid="cal-empty">No printing jobs in this period.</p>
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
            <select x-show="list !== 'machine_not_assigned'" x-model="lf.machine"><option value="">All machines</option>@foreach($headBar['machines'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <select x-model="lf.operator"><option value="">All Printing Operators</option>@foreach($headBar['operators'] as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
            <button type="button" class="gcal-f-reset" @click="lf = {q:'',vertical:'',machine:'',operator:''}">Clear</button>
        </div>
        <div class="gcal-list-body">
            <table>
                <thead><tr><th>Task ID</th><th>Print ID</th><th>Task name</th><th>Client</th><th>Vertical</th><th x-show="list !== 'machine_not_assigned'">Machine</th><th>Date</th><th>Status</th></tr></thead>
                <tbody>
                    <template x-for="r in listRows()" :key="r.id">
                        <tr @click="ev = r" tabindex="0" @keydown.enter="ev = r">
                            <td x-text="r.task_id"></td><td x-text="r.print_id || '—'"></td><td class="is-name" x-text="plain(r.task_name)" :title="r.task_name"></td><td x-text="r.client || '—'"></td>
                            <td x-text="r.vertical_label"></td><td x-show="list !== 'machine_not_assigned'" x-text="r.machine || '—'"></td>
                            <td x-text="fmt(r.date)"></td><td><span class="gcal-list-pill" :class="'gcal-t-' + r.tone" x-text="r.status"></span></td>
                        </tr>
                    </template>
                    <tr x-show="listRows().length === 0"><td colspan="8" class="gcal-list-empty">No jobs match.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
    @endif

    @if($pmPopup)
    @include('printing.partials.pm-calendar-popup')
    @else
    {{-- Job overview. --}}
    <div class="gcal-pop-back" x-show="ev && !list" x-cloak @click="close()"></div>
    <div class="gcal-pop" :class="{ 'is-stacked': list, 'is-out': out, 'has-chat': chatDock }" x-show="ev" x-cloak :data-open="!! ev" role="dialog" aria-modal="true" aria-labelledby="gcalPopTitle" data-testid="cal-popup"
         x-data="{ chatDock: false, chatJob: null }" @job-chat-docked.window="if ($event.detail.dock === 'gcal') { chatDock = $event.detail.open; chatJob = $event.detail.open ? $event.detail.job : null; }"
         x-effect="const id = ev ? ev.task_id : null; if (chatDock && id !== chatJob) $dispatch('job-chat-close')">
        <template x-if="ev">
            <div>
                @if($isAtelier)<aside class="at-pop" :style="{ '--light': new Date(ev.date + 'T00:00').getDay() * 16 + '%' }" aria-hidden="true"
                    x-data="{ cloth: null }"
                    x-init="$nextTick(() => { cloth = window.calendarPopCloth ? window.calendarPopCloth($el, $refs.popNum) : null; })"
                    x-effect="if (ev && cloth) cloth.show(String(Number(ev.date.slice(8))), true, new Date(ev.date + 'T00:00').getDay() * .16, ev.late ? 1 : 0)"><p x-text="new Date(ev.date + 'T00:00').toLocaleDateString('en-GB', { weekday: 'long' })"></p><b x-ref="popNum" x-text="Number(ev.date.slice(8))"></b><span x-text="monthOf(ev.date)"></span><em x-text="ev.late ? dueText(ev) : ev.time"></em>
                    <div class="at-stage" data-glass :class="'gcal-t-' + ev.tone"><strong x-text="ev.status"></strong><small x-text="sizeOf(ev)"></small><i class="at-strip"><template x-for="n in 4" :key="n"><u :class="n <= stageOf(ev) && 'is-done'"></u></template></i></div></aside>@endif
                <header class="gcal-pop-head">
                    <button type="button" class="gcal-pop-x gcal-pop-bk" x-show="list" @click="back()" aria-label="Back to table"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 5l-7 7 7 7"/></svg></button>
                    <div style="flex:1"><h2 id="gcalPopTitle" x-text="plain(ev.task_name)" :title="ev.task_name"></h2><p x-text="ev.task_id"></p></div>
                    @if(in_array($routeName, ['ops-head.calendar', 'operations.calendar'], true)){{-- Job Chat of this job, opened on the right of this popup (partials.job-group-chat). --}}
                    <button type="button" class="jgc-open-btn gcal-pop-chat" x-data="{ n: 0 }" :class="{ 'is-on': chatDock }" :aria-pressed="chatDock ? 'true' : 'false'" x-effect="window.jobChatUnread && window.jobChatUnread(ev.task_id).then((v) => n = v)" @job-chat-read.window="if ($event.detail.job === ev.task_id) n = 0"
                            @click="chatDock ? $dispatch('job-chat-close') : $dispatch('job-chat-open', { job: ev.task_id, title: plain(ev.task_name), dock: 'gcal' })" title="Job Chat" data-testid="cal-popup-chat"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span x-text="chatDock ? 'Close Chat' : 'Chat'">Chat</span> <span class="jgc-count" x-show="n > 0" x-text="n > 99 ? '99+' : n" x-cloak></span></button>
                    @endif
                    <button type="button" class="gcal-pop-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                </header>
                <p class="gcal-pop-status"><span class="gcal-status" :class="'gcal-t-' + ev.tone" x-text="ev.status"></span><span class="gcal-late" x-show="ev.overdue">Overdue</span></p>
                <p class="gcal-hold" x-show="ev.hold_reason" data-testid="cal-hold-reason"><b>On Hold:</b> <span x-text="ev.hold_reason"></span></p>
                <dl class="gcal-pop-dl">
                    <template x-for="[label, value] in details()" :key="label"><div><dt x-text="label"></dt><dd x-text="value || '&mdash;'"></dd></div></template>
                </dl>
                <h3 class="gcal-pop-h" @if($headView ?? false) x-show="ev.timeline && ev.timeline.length" @endif>Timeline @if($isAtelier)<small x-text="journeyText()"></small>@endif</h3>
                @if($isAtelier)
                {{-- The way of the job: what is done (who, when), where it is now, and the stages still to come. --}}
                <ol class="at-flow" :class="journey().length > 6 && 'is-tight'" :style="{ '--n': journey().length, '--at': journey().findIndex((s) => s.state !== 'done') }" data-testid="cal-steps">
                    <template x-for="(s, i) in journey()" :key="s.key"><li :data-state="s.state" :data-to="journey()[i + 1]?.state" :style="{ '--i': i }" :aria-current="s.state === 'next' ? 'step' : null">
                        <i class="at-node" aria-hidden="true"></i><i class="at-seg" aria-hidden="true"></i>
                        <b x-text="s.label"></b><span class="sr-only" x-text="{ done: '(done)', next: '(now)', todo: '(pending)' }[s.state]"></span>
                        <time x-show="s.at" x-text="s.at"></time>
                        <em x-show="s.now" x-text="s.now"></em>
                        <span class="at-who" x-show="s.by"><i x-show="s.state !== 'todo' && s.state !== 'next'" x-text="(s.by || '').split(' ').filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase()" aria-hidden="true"></i><span x-text="s.by"></span></span>
                        <small x-show="s.note" x-text="s.note"></small>
                    </li></template>
                </ol>
                @else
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
                @endif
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
                        <p class="gcal-ctl-warn" x-show="ctl.mode === 'abort'">Aborting is permanent: the job never continues and cannot be undone. Its records are kept and the Printing Manager and Printing Operator are told.</p>
                        <p class="gcal-ctl-warn" x-show="ctl.mode === 'hold'">Printing pauses until you press Continue. The Printing Manager and Printing Operator are told.</p>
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
        <aside class="jgc-dock" data-jgc-dock="gcal" aria-label="Job Chat" data-testid="cal-chat-dock"></aside>
    </div>
    @endif
</div>

@if($isAtelier)<script src="{{ asset('js/calendar-slide.js') }}?v={{ @filemtime(public_path('js/calendar-slide.js')) }}"></script>
<script src="{{ asset('js/calendar-cloth.js') }}?v={{ @filemtime(public_path('js/calendar-cloth.js')) }}"></script>@endif
<script>
    // The big date of the "atelier" look rolls: the old number leaves upwards (downwards for an earlier day), the new one follows.
    function rollNumber(el) {
        return (text, up) => {
            const old = el.lastElementChild;
            if (old && old.textContent === text) return;
            [...el.children].forEach((b) => { b.className = 'is-out'; setTimeout(() => b.remove(), 600); });
            const now = el.appendChild(document.createElement('b'));
            now.className = 'is-in';
            [...text].forEach((c, i) => { const digit = now.appendChild(document.createElement('span')); digit.textContent = c; digit.style.setProperty('--i', i); });
            el.style.setProperty('--dir', up ? 1 : -1);
            el.style.setProperty('--fit', text.length < 3 ? 1.2 : text.length * .64); // three digits and more get smaller
        };
    }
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
                this.r = false;
                this.period('?from=' + this.a + '&to=' + this.b);
            },
        };
    }
    function opsCalendar(head = false) {
        const studio = head && @js($isStudio), command = head && @js($isCommand), focus = @js($isFocus), atelier = @js($isAtelier), todayKey = @js($today->format('Y-m-d'));
        let tile = null, asked = 0, sliding = null, way = 0, more = 0, ahead = null, month = @js($view === 'month'), days = @js($shownDays->values()), weeks = days.length / 7; // another period changes the last three
        const daysFrom = (d) => Math.round((new Date(d + 'T00:00') - new Date(todayKey + 'T00:00')) / 864e5); // from today: -2 = two days ago
        return {
            view: @js($view), waiting: false, ev: null, back2: null, found: new Set(), out: false, jobs: {}, actions: [], tab: atelier ? 'day' : 'late', open: {}, near: null, head, panel: false, acts: false, wk: @js($openWeek), dense: false, filters: false, ctl: { mode: '', reason: '', busy: false, error: '' }, sq: '', hits: 0, list: null, lf: {q:'',vertical:'',machine:'',operator:''}, day: studio || atelier ? @js($railDay) : head ? null : (window.opsCalendarDay || @js($selected)),
            init() {
                this.startLive();
                if (head) {
                    this.$watch('ev', () => { this.ctl = { mode: '', reason: '', busy: false, error: '' }; });
                    this.filters = sessionStorage.getItem('opsCalFilters') === '1';
                    this.$watch('filters', (v) => sessionStorage.setItem('opsCalFilters', v ? '1' : '0'));
                    if (sessionStorage.getItem('opsCalFocus') === 'q') { sessionStorage.removeItem('opsCalFocus'); this.$nextTick(() => { const q = this.$root.querySelector('[data-testid=cal-f-search]'); if (q) { q.focus(); q.setSelectionRange(q.value.length, q.value.length); } }); }
                }
                this.jobs = JSON.parse(this.$refs.data.textContent);
                this.actions = JSON.parse(this.$refs.actions.textContent);
                if (! atelier && ! this.actions.some((j) => j.late)) this.tab = 'next';
                if (atelier) {
                    const roll = rollNumber(this.$refs.num), cloth = window.calendarCloth && window.calendarCloth(this.$refs.act, this.$refs.cloth, this.$refs.num), draw = (up) => {
                        const late = this.tab === 'late', text = String(late ? this.tabJobs().length : Number(this.day.slice(8)));
                        roll(text, up); this.place();
                        if (cloth) cloth.show(text, up, new Date(this.day + 'T00:00').getDay() * .16, late ? 1 : 0); this.$refs.atList.scrollTop = 0;
                    };
                    draw(true);
                    if (cloth) this.$watch('ev', (job) => [cloth, tile].forEach((c) => c && c.rest(!! job))); // the job in front has its own
                    const box = this.$root.querySelector('.gcal-main'), cell = this.$root.querySelector('.gcal-cell[data-date="' + this.day + '"]');
                    if (box && cell) this.$nextTick(() => { box.scrollTop = cell.offsetTop - (box.clientHeight - cell.offsetHeight) / 2; }); // a long period opens at the chosen day
                    this.$watch('day', (now, was) => { if (this.tab === 'day') draw(now > was); });
                    this.$watch('tab', (now) => draw(now === 'late'));
                    new ResizeObserver(() => { this.names(); this.place(); }).observe(this.$root);
                    window.addEventListener('popstate', () => { if (sliding) sliding.drop(); way = 0; this.waiting = true; this.refreshData(); }); // Back / Forward after turning pages
                }
                if (focus) {
                    const week = sessionStorage.getItem('opsCalWeek'); // the week that was open before Hold / Continue / Abort reloaded the page
                    if (week !== null) { sessionStorage.removeItem('opsCalWeek'); if (week < weeks) this.wk = Number(week); }
                    if (month) {
                        let first = true;
                        new ResizeObserver(() => { this.fit(); if (first) { first = false; this.$nextTick(() => this.reach('auto', 120)); } }).observe(this.$root.querySelector('.gcal-main'));
                        this.$watch('wk', () => { this.fit(); setTimeout(() => this.reach('smooth'), 440); });
                    }
                    this.$watch('acts', (open) => { if (open) { this.back2 = document.activeElement; this.$nextTick(() => this.$refs.actClose.focus({ preventScroll: true })); } else if (this.back2) { this.back2.focus({ preventScroll: true }); this.back2 = null; } });
                }
                const reopen = sessionStorage.getItem('opsCalOpen'); // after Hold / Continue / Abort the page reloads: show the job again
                if (reopen) { sessionStorage.removeItem('opsCalOpen'); const job = this.find(reopen); if (job) this.$nextTick(() => { this.ev = job; }); }
                if (!head) this.$watch('day', (day) => { window.opsCalendarDay = day; }); // kept when the page refreshes itself
            },
            // Atelier: the tile of the chosen day opens from the centre of its own box; it does not travel between days.
            place() {
                const mark = this.$root.querySelector('.at-mark'), cell = this.$root.querySelector('.gcal-cell[data-date="' + this.day + '"]');
                const swatch = mark ? mark.querySelector('.at-swatch') : this.$root.querySelector('.gcal-col[data-date="' + this.day + '"]');
                if (swatch && window.calendarSwatch) tile = window.calendarSwatch(swatch, this.day, cell || swatch); // the chosen day is printed in halftone dots
                if (! mark) return;
                mark.classList.toggle('is-off', ! cell || this.tab === 'late');
                if (cell) Object.assign(mark.style, { transform: 'translate(' + cell.offsetLeft + 'px,' + cell.offsetTop + 'px)', width: cell.offsetWidth + 'px', height: cell.offsetHeight + 'px' });
                if (cell && mark.classList.contains('is-set') && mark.dataset.day !== this.day && ! window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    const open = [{ clipPath: 'inset(50% round 15px)' }, { clipPath: 'inset(-34px round 15px)' }], how = { duration: 480, easing: 'cubic-bezier(.45,.05,.25,1)' }; // beyond the edge: room for the shadow
                    if (mark.opening) mark.opening.forEach((a) => a.cancel());
                    mark.opening = [mark.animate(open, { ...how, pseudoElement: '::before' }), mark.animate(open, { ...how, pseudoElement: '::after' }), swatch.animate(open, how)];
                }
                if (cell) mark.dataset.day = this.day;
                requestAnimationFrame(() => mark.classList.add('is-set')); // nothing opens on the first placement
            },
            // Atelier month: if a day has no room for its lines, the whole month is set closer; "+N more" counts the names left out.
            names() {
                const el = month && this.$root.querySelector('.gcal-month');
                if (! el || window.innerWidth <= 900) return;
                const cells = [...el.querySelectorAll('.gcal-cell')].map((cell) => ({ box: cell.querySelector('.gcal-rows'), rows: [...cell.querySelectorAll('.gcal-row:not([data-fold])')], more: cell.querySelector('.gcal-more'), over: cell.querySelector('.at-over'), fin: !!cell.querySelector('.at-fin') })).filter((c) => c.more);
                cells.forEach((c) => { c.open = Number(c.more.dataset.open); c.want = Math.min(3, c.open) + (c.fin || c.open > 3 ? 1 : 0); });
                const measure = () => { const line = parseFloat(getComputedStyle(el).getPropertyValue('--nh')); cells.forEach((c) => { c.lines = Math.floor((c.box.getBoundingClientRect().height + .05) / line); }); };
                el.classList.remove('is-snug'); measure();
                if (cells.some((c) => c.want > c.lines)) { el.classList.add('is-snug'); measure(); }
                cells.forEach((c) => {
                    const n = c.want <= c.lines ? Math.min(3, c.open) : Math.max(0, Math.min(3, c.lines - 1)), left = c.open - n;
                    c.rows.forEach((r, i) => r.classList.toggle('is-cut', i >= n));
                    c.over.hidden = left <= 0; c.over.textContent = n ? '+' + left + ' more' : left + (left === 1 ? ' job' : ' jobs');
                    c.more.hidden = left <= 0 && ! c.fin; c.more.style.setProperty('--shown', n);
                });
            },
            comingWeek() { // today and the six days after it: their jobs, and their work against the busiest of them
                const week = Array.from({ length: 7 }, (_, i) => { const d = new Date(todayKey + 'T00:00'); d.setDate(d.getDate() + i); const date = d.toLocaleDateString('en-CA'); return { date, letter: 'SMTWTFS'[d.getDay()], jobs: this.jobsOn(date) }; });
                const size = (n) => n.jobs.reduce((t, j) => t + (j.key === 'aborted' ? 0 : Number(j.sq_ft) || 0), 0), most = Math.max(1, ...week.map(size));
                return week.map((n) => ({ ...n, share: size(n) / most }));
            },
            lateJobs() { return this.actions.filter((j) => j.late).sort((a, b) => a.date.localeCompare(b.date) || a.id - b.id); }, // the longest late first
            stageOf(j) { return (j.collect === 'partial' ? 3.5 : null) ?? { collected: 4, fully_collected: 4, printed: 3 }[j.key] ?? (j.timeline.some((s) => s.label === 'Printing Started') ? 2 : j.machine ? 1 : 0); }, // steps done: machine, printing, printed, collected
            strip() { // the panel's status line: a piece per job of the day, or per status of the late jobs
                const size = (j) => Math.max(1, Number(j.sq_ft) || 0), by = {};
                if (this.tab !== 'late') return this.dayJobs().map((j) => ({ key: j.id, tone: j.tone, size: size(j) }));
                this.tabGroups().forEach((g) => g.jobs.forEach((j) => { (by[j.tone] ||= { key: j.tone, tone: j.tone, size: 0 }).size += size(j); }));
                return Object.values(by);
            },
            plain(name) { return atelier ? String(name || '').replace(/^\[[^\]]{1,20}\]\s*(?=\S)/, '') : name; }, // atelier: without a leading tag such as [DEMO]
            monthOf(d) { return new Date(d + 'T00:00').toLocaleDateString('en-GB', d.slice(0, 4) === todayKey.slice(0, 4) ? { month: 'long' } : { month: 'short', year: 'numeric' }); }, // the year only when it is another one
            sizeOf(j) { return j.sq_ft ? Math.round(j.sq_ft).toLocaleString('en-IN') + ' sq ft' : ''; },
            awayText(d) { const n = daysFrom(d); return n === 0 ? 'Today' : n === 1 ? 'Tomorrow' : n === -1 ? 'Yesterday' : n > 0 ? 'In ' + n + ' days' : -n + ' days ago'; },
            jobsText(list) { return (list.length === 1 ? '1 job' : list.length + ' jobs') + this.sqFt(list); },
            // Focus month: one week is open in full, the others stay small.
            tracks() { return 'var(--dow) ' + Array.from({ length: weeks }, (_, i) => i === this.wk ? 'var(--oh)' : 'calc((100% - var(--dow) - var(--oh)) / ' + Math.max(1, weeks - 1) + ')').join(' '); },
            fit() { // small weeks list the job names when they fit, else one coloured mark per job
                const el = this.$root.querySelector('.gcal-month'), size = (name) => parseFloat(getComputedStyle(el).getPropertyValue(name));
                if (! el) return;
                const phone = window.innerWidth <= 900, h = el.clientHeight - size('--dow'), tall = Math.max(size('--oh-min'), el.clientHeight * .46);
                const most = Math.max(1, ...[...el.querySelectorAll('.gcal-rows')].map((x) => x.querySelectorAll('.gcal-row:not([data-extra])').length));
                this.dense = ! phone && weeks > 1 && (h - tall) / (weeks - 1) < 10 + 20 * most;
                this.$nextTick(() => this.fill(el, phone ? 0 : this.dense ? h - (weeks - 1) * size('--row') : tall));
            },
            // The open week shows as many whole jobs as its height holds (also beyond the three of a small week) and counts the rest.
            fill(el, open) {
                el.querySelectorAll('.gcal-cell').forEach((cell) => {
                    const rows = cell.querySelector('.gcal-rows');
                    [...rows.children].forEach((r) => { if (r.dataset.extra) r.remove(); else r.classList.remove('is-cut'); });
                    let more = cell.querySelector('.gcal-more');
                    if (more && more.dataset.extra) { more.remove(); more = null; }
                    if (more) { more.dataset.text ||= more.textContent; more.textContent = more.dataset.text; more.hidden = false; }
                    if (! open || Number(cell.dataset.week) !== this.wk) return;
                    const listed = new Set([...rows.children].map((r) => r.dataset.task));
                    this.jobsOn(cell.dataset.date).filter((j) => ! listed.has(j.task_id)).forEach((j) => rows.append(this.block(j)));
                    const all = [...rows.children], tall = all.map((r) => r.offsetHeight + 6), room = open - 52;
                    const limit = tall.reduce((a, b) => a + b, 0) <= room ? room : room - 26;
                    let used = 0, n = 0;
                    while (n < all.length && (used += tall[n]) <= limit) n++;
                    n = Math.max(n, Math.min(1, all.length));
                    all.forEach((r, i) => r.classList.toggle('is-cut', i >= n));
                    if (! more && n < all.length) { more = document.createElement('button'); more.type = 'button'; more.className = 'gcal-more'; more.dataset.extra = '1'; rows.after(more); }
                    if (more) { more.hidden = n === all.length; more.textContent = '+' + (all.length - n) + ' more'; }
                });
                this.match();
            },
            block(j) { // one more job of the open week, built like operations/partials/calendar-event
                const el = document.createElement('button'), add = (tag, cls, data, text) => { const c = document.createElement(tag); if (cls) { c.className = cls; c.setAttribute('aria-hidden', 'true'); } Object.assign(c.dataset, data); c.textContent = text; el.append(c); };
                el.type = 'button'; el.className = 'gcal-row gcal-t-' + j.tone; el.title = j.task_id + ' - ' + j.task_name + ' (' + j.status + ')';
                Object.assign(el.dataset, { extra: '1', task: j.task_id, note: j.note || '', state: j.late ? 'late' : j.waiting === 'done' ? 'done' : 'open' });
                add('b', '', {}, j.task_id); add('span', '', {}, j.task_name);
                add('small', 'gcal-facts', { client: j.client || '', size: j.sq_ft ? Math.round(j.sq_ft).toLocaleString('en-US') + ' sq ft' : '' }, '');
                if (['urgent', 'high'].includes(j.priority)) add('small', 'gcal-pri', { pri: j.priority === 'high' ? 'High' : 'Urgent' }, '');
                el.addEventListener('click', (e) => { e.stopPropagation(); this.ev = j; });
                return el;
            },
            reach(behavior, slack = 0) { const box = this.$root.parentElement, sheet = this.$root.querySelector('.gcal-sheet.is-open'); if (sheet && window.innerWidth > 900 && box.scrollHeight > box.clientHeight + 2 && (! slack || sheet.getBoundingClientRect().bottom - box.getBoundingClientRect().bottom > slack)) sheet.scrollIntoView({ block: 'nearest', behavior }); }, // low windows: bring the open week into view
            stepWeek(e, by) {
                if (! month || window.innerWidth <= 900 || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || this.ev || this.list || this.acts || this.filters || e.target.closest('input, textarea, select, [contenteditable], [role=dialog]')) return;
                const to = this.wk + by; if (to < 0 || to >= weeks) return;
                e.preventDefault(); this.wk = to;
            },
            openActs(tab, day = null) { if (day) this.day = day; this.tab = tab; if (window.innerWidth > 900) this.acts = true; else this.$nextTick(() => this.$refs.act.scrollIntoView({ block: 'start', behavior: 'smooth' })); },
            weekLine() { // under the title: the open week (phones: everything shown) in one line
                const span = month && window.innerWidth > 900 ? days.slice(this.wk * 7, this.wk * 7 + 7) : days;
                const jobs = Object.values(this.jobs).filter((j) => j.date >= span[0] && j.date <= span[span.length - 1]);
                const when = month ? this.shortDay(span[0]) + ' – ' + this.shortDay(span[span.length - 1]) + ': ' : '';
                if (! jobs.length) return when + (when ? 'no' : 'No') + ' jobs due';
                const parts = [['review', 'still in review'], ['machine', 'without a machine'], ['print', 'at the machine'], ['hold', 'on hold'], ['done', 'finished']]
                    .map(([key, label]) => [jobs.filter((j) => j.waiting === key).length, label]).filter(([n]) => n).map(([n, label]) => n + ' ' + label);
                return when + (jobs.length === 1 ? '1 job' : jobs.length + ' jobs') + this.sqFt(jobs) + '. ' + parts.join(', ') + '.';
            },
            find(id) { return this.jobs[id] || this.actions.find((j) => String(j.id) === String(id)) || null; },
            // Command action list. Late: grouped by what the job waits for, longest late first. Others: by day.
            tabJobs() { return this.tab === 'day' ? this.dayJobs() : this.actions.filter((j) => j.late === (this.tab === 'late')); },
            tabGroups() {
                const jobs = this.tabJobs(), by = (label, key, list) => ({ label, key, jobs: list });
                if (this.tab === 'next') return [...new Set(jobs.map((j) => j.date))].sort().map((d) => by(this.nearDay(d), d, jobs.filter((j) => j.date === d)));
                const rank = { urgent: 0, high: 1, medium: 2, low: 3 };
                const groups = [['machine', 'Waiting for a machine'], ['print', 'At the machine'], ['hold', 'On hold'], ['done', 'Finished or aborted']];
                return groups.map(([key, label]) => by(label, key, jobs.filter((j) => j.waiting === key).sort((a, b) => a.date.localeCompare(b.date) || (rank[a.priority] ?? 4) - (rank[b.priority] ?? 4)))).filter((g) => g.jobs.length);
            },
            shownJobs(g) { return this.tab === 'late' && g.jobs.length > 4 && ! this.open[g.key] ? g.jobs.slice(0, 3) : g.jobs; }, // a long group never hides the next one
            tabTitle() {
                const n = this.tabJobs().length, jobs = n === 1 ? '1 job' : n + ' jobs';
                if (this.tab === 'late') return n ? jobs + (n === 1 ? ' is' : ' are') + ' past the deadline' : 'Nothing is late';
                if (this.tab === 'next') return n ? jobs + ' due in the next 7 days' : 'Nothing due in the next 7 days';
                return this.dayWeekday() + ', ' + this.dayLabel();
            },
            tabHint() {
                const list = this.tabJobs(), work = this.sqFt(list).slice(2);
                if (! list.length) return '';
                if (this.tab === 'late') return (work ? work + ' not printed yet. ' : '') + 'Grouped by what each job is waiting for.';
                if (this.tab === 'next') { const n = list.filter((j) => j.waiting !== 'print').length; return [work + ' to print', n ? n + ' not ready for the machine yet' : 'all have a machine'].join(', ') + '.'; }
                return (list.length === 1 ? '1 job' : list.length + ' jobs') + this.sqFt(list) + '.';
            },
            sqFt(list) { const n = list.reduce((t, j) => t + (j.key === 'aborted' ? 0 : Number(j.sq_ft) || 0), 0); return n ? ', ' + Math.round(n).toLocaleString('en-IN') + ' sq ft' : ''; },
            shortDay(d) { return new Date(d + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }); },
            nearDay(d) { const n = daysFrom(d); return (n === 0 ? 'Today, ' : n === 1 ? 'Tomorrow, ' : '') + new Date(d + 'T00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }); },
            dueText(j) {
                if (! j.late) return j.waiting === 'done' ? j.status : j.time;
                const n = -daysFrom(j.date);
                return n < 1 ? 'Due ' + j.time : n === 1 ? '1 day late' : n + ' days late';
            },
            // Studio side panel: the next three days with jobs after the chosen one.
            nextDays() {
                const by = {};
                Object.values(this.jobs).filter((j) => j.date > this.day).forEach((j) => { (by[j.date] ||= { date: j.date, jobs: [] }).jobs.push(j); });
                return Object.values(by).sort((a, b) => a.date.localeCompare(b.date)).slice(0, 3);
            },
            icon(v) { return (this.$refs.icons.querySelector('[data-v="' + v + '"]') || this.$refs.icons.lastElementChild).innerHTML; },
            // Arrow keys: previous / next month (also up / down) or week (not while typing or with something open).
            step(e) {
                const upright = e.key === 'ArrowUp' || e.key === 'ArrowDown';
                if (upright && (! month || window.innerWidth <= 900 || this.$root.querySelector('[data-long]:not(.gcal-title)'))) return; // Up / Down: months only, and not where they scroll
                if (!this.head || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || this.ev || this.list || this.panel || this.acts || this.filters || e.target.closest('input, textarea, select, [contenteditable], [role=dialog]')) return;
                if (upright) e.preventDefault();
                this.$root.querySelector('[data-testid=cal-' + (e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? 'prev' : 'next') + ']').click();
            },
            show(id) { this.ev = this.jobs[id]; },
            // Atelier popup: the steps that happened, then the stages the job still has to pass. The first of those is where it stands now.
            journey() {
                const e = this.ev, seen = {}, out = [], year = String(new Date().getFullYear());
                const keys = { 'Awaiting Printing': 'machine', 'Machine Allocated': 'machine', 'Printing Started': 'start', 'Printing Completed': 'end', 'Collection Confirmed': 'collect', 'Put On Hold': 'hold', Aborted: 'stop' };
                const usual = ['Print file submitted by the Designer', 'All review stages passed'];
                e.timeline.forEach((s) => {
                    if (s.label === 'Awaiting Printing' && ! e.machine) return; // still a stage to come
                    const key = keys[s.label] || s.label, verified = s.label === 'Operations Verified' && ! s.by;
                    const step = { key, label: s.label === 'Awaiting Printing' ? 'Machine Allocated' : s.label, at: (s.at || '').replace(' ' + year, '').replace(', 0', ', '), when: s.at, by: verified ? s.note : s.by, note: verified || usual.includes(s.note) ? '' : s.note, state: key === 'hold' || key === 'stop' ? key : 'done' };
                    if (seen[key]) { step.label += ' (' + ++seen[key].n + ')'; Object.assign(seen[key].step, step); return; } // several partial collections are one step
                    seen[key] = { n: 1, step }; out.push(step);
                });
                if (e.aborted || e.key === 'collected' || e.key === 'fully_collected') return out;
                const last = out[out.length - 1], now = { machine: 'Waiting for a machine', start: 'Ready to print', end: e.progress === 'Paused' ? 'Paused' : 'Printing now', collect: seen['Partially Collected'] ? 'Rest to be collected' : 'Ready to collect' };
                [['machine', 'Machine Allocation', 'Printing Manager'], ['start', 'Printing Start', 'Printing Operator'], ['end', 'Printing Completion', 'Printing Operator'], ['collect', 'Collection', 'Collection person']]
                    .filter(([key]) => ! seen[key]).forEach(([key, label, by], i) => out.push(i === 0 && ! seen.hold ? { key, label, state: 'next', now: now[key], note: this.since(last?.when), by } : { key, label, state: 'todo', by }));
                return out;
            },
            journeyText() { const all = this.journey().filter((s) => s.state !== 'hold' && s.state !== 'stop'), n = all.filter((s) => s.state === 'done').length; return n === all.length ? (this.ev.aborted ? '' : 'All ' + n + ' steps done') : n + ' of ' + all.length + ' steps done'; },
            since(at) { // "for 3 days": how long the job has been standing at this stage
                const m = (Date.now() - Date.parse((at || '').replace(',', ''))) / 60000, say = (n, w) => 'for ' + n + ' ' + w + (n === 1 ? '' : 's');
                return ! (m >= 1) ? '' : m < 60 ? say(Math.floor(m), 'minute') : m < 1440 ? say(Math.floor(m / 60), 'hour') : say(Math.floor(m / 1440), 'day');
            },
            details() {
                const e = this.ev, done = (label) => e.timeline.find((s) => s.label === label)?.at;
                if (atelier) return [['Client Name', e.client], ['Zoho Project Number', e.project_number], [@js($deadlineWord), e.when], ['Media Type', e.media], ['Material', e.material], ['Planned Sq. Ft.', e.sq_ft],
                    ['Assigned Machine', e.machine], ['Printing Operator', e.operator], ['Production Progress', e.progress]]; // the times are in the timeline
                return [['Zoho Project Number', e.project_number], ['Client Name', e.client], ['Media Type', e.media], ['Material', e.material], ['Planned Sq. Ft.', e.sq_ft],
                    [@js($deadlineWord), e.when], ['Assigned Machine', e.machine], ['Production Progress', e.progress],
                    ...[['Printing Started', done('Printing Started')], ['Printing Completed', done('Printing Completed')], ['Collected', done('Collection Confirmed')]].filter((r) => r[1])];
            },
            dayJobs() { return this.jobsOn(this.day); },
            jobsOn(day) {
                const order = { urgent: 0, high: 1, medium: 2, low: 3 }, at = (j) => Date.parse('2000/01/01 ' + j.time) || 0;
                return Object.values(atelier ? { ...Object.fromEntries(this.actions.map((j) => [j.id, j])), ...this.jobs } : this.jobs).filter((j) => j.date === day).sort((a, b) => (order[a.priority] ?? 4) - (order[b.priority] ?? 4) || at(a) - at(b) || a.id - b.id);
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
            pick(day, e = null) {
                if (focus && window.innerWidth > 900) { // a small week opens; in the open week a date (or "+N more") lists its jobs
                    const w = Math.floor(days.indexOf(day) / 7), on = e ? e.target : document.body;
                    if (! month || on.closest('.gcal-more') || (w === this.wk && on.closest('.gcal-daynum'))) return this.openActs('day', day);
                    this.wk = w;
                    return;
                }
                this.day = day;
                if (command) { this.tab = 'day'; if (window.innerWidth <= 900) this.$nextTick(() => this.$refs.act.scrollIntoView({ block: 'start', behavior: 'smooth' })); return; }
                if (this.head) { this.panel = ! (studio && window.innerWidth > 900); return; } // the Head's panel opens on the click; Studio shows the day beside the calendar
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
                const mine = ++asked; // only the newest answer counts: a slower, older one may not bring back the previous filter
                const ready = this.waiting && ahead && ahead.url === location.href && Date.now() - ahead.at < 10000 ? ahead.page : null;
                ahead = null; // never older than a change on the server
                const text = (ready && await ready) || await this.load(location.href);
                if (mine !== asked) return;
                const doc = text ? new DOMParser().parseFromString(text, 'text/html') : null;
                const data = doc && doc.querySelector('script[x-ref="data"]');
                if (!data) { if (this.waiting) window.location.reload(); return; } // a chosen filter must not be lost
                const page = doc.querySelector('.gcal'), moved = page.dataset.days !== days.join(',') || page.dataset.view !== this.view;
                if (moved && ! atelier) { window.location.reload(); return; }
                const upright = page.dataset.view === 'month'; // months move up and down, weeks left and right
                if (sliding) sliding.drop();
                sliding = moved && way && ! more && window.calendarSlide ? window.calendarSlide(this.sheet(), tile) : null;
                if (moved) this.turnTo(page);
                if (head) this.bar(page);
                this.waiting = false; this.$root.classList.remove('is-waiting');
                const open = this.ev ? this.ev.id : null, before = this.ev ? JSON.stringify(this.ev) : null;
                this.$refs.data.textContent = data.textContent;
                this.jobs = JSON.parse(data.textContent);
                const actions = doc.querySelector('script[x-ref="actions"]');
                if (actions) { this.$refs.actions.textContent = actions.textContent; this.actions = JSON.parse(actions.textContent); }
                (moved ? ['.gcal-cards'] : ['.gcal-cards', '.gcal-main', '.gcal-week']).forEach((sel) => { // turnTo has already put the new grid in
                    const now = this.$root.querySelector(sel), next = doc.querySelector(sel);
                    if (now && next) now.innerHTML = next.innerHTML;
                });
                if (moved) { // the new period opens at its own day
                    this.day = page.dataset.day;
                    this.$nextTick(() => { const box = this.$root.querySelector('.gcal-main'), cell = this.$root.querySelector('.gcal-cell[data-date="' + this.day + '"]'); if (box && cell) box.scrollTop = cell.offsetTop - (box.clientHeight - cell.offsetHeight) / 2; });
                }
                if (open !== null) { const job = this.find(open); if (JSON.stringify(job) !== before) this.ev = job; } // an open popup follows the change
                if (focus && month) this.$nextTick(() => this.fit());
                if (atelier) this.$nextTick(() => { this.names(); this.place(); });
                if (this.sq) this.$nextTick(() => this.mark());
                const old = sliding, to = way, again = more;
                way = 0; more = 0;
                if (again) { this.$nextTick(() => this.arrow(again).click()); return; } // clicked again meanwhile: straight on to the next one
                if (old) this.$nextTick(() => requestAnimationFrame(() => setTimeout(() => old.go(this.sheet(), to, upright), 30)));
                if (to) setTimeout(() => this.fetchAhead(this.arrow(to).href), 700); // after the slide
            },
            async load(url) {
                try { const res = await fetch(url, { headers: { 'X-Requested-With': 'live' } }); return res.ok && ! res.redirected ? await res.text() : ''; } catch (e) { return ''; } // offline
            },
            fetchAhead(url) { if (! ahead || ahead.url !== url || Date.now() - ahead.at > 9000) ahead = { url, at: Date.now(), page: this.load(url) }; }, // the page the arrow leads to, so that it can come at once
            arrow(to) { return this.$root.querySelector('[data-testid=cal-' + (to > 0 ? 'next' : 'prev') + ']'); },
            sheet() { return this.$root.querySelector('.gcal-body, .gcal-week'); },
            // Atelier arrows: the other month or week slides in (calendar-slide.js).
            moveTo(e, to) {
                if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return; // a new tab as usual
                e.preventDefault();
                if (this.waiting) { more = to; return; }
                const url = this.arrow(to).href;
                way = to;
                history.pushState({}, '', url);
                this.waiting = true;
                this.refreshData();
            },
            // Filters: the address changes and the calendar follows in place, so the panel stays open.
            go(url) {
                history.replaceState(history.state, '', url);
                const page = Alpine.$data(document.querySelector('.gcal')); // called from inside a dropdown, 'this' would have the dropdown as its $root
                page.waiting = true; page.$root.classList.add('is-waiting');
                page.refreshData();
            },
            setFilter(name, value) { const u = new URL(location.href); if (value) u.searchParams.set(name, value); else u.searchParams.delete(name); this.go(u); },
            period(url) { // the period of this link, with the filters that are on now
                const u = new URL(location.href), to = new URL(url, location.href);
                ['view', 'date', 'from', 'to'].forEach((k) => { u.searchParams.delete(k); if (to.searchParams.has(k)) u.searchParams.set(k, to.searchParams.get(k)); });
                this.go(u);
            },
            chosen(option) { // shown at once, before the server has answered
                const box = option.closest('.gcal-f');
                box.querySelector('.gcal-sel em').textContent = option.querySelector('span').textContent;
                box.querySelectorAll('[role=option]').forEach((o) => o.classList.toggle('is-sel', o === option));
            },
            turnTo(page) { // another period: its grid (month or week) takes the place of the old one
                const now = this.$root.querySelector('.gcal-body, .gcal-week'), next = page.querySelector('.gcal-body, .gcal-week');
                this.view = this.$root.dataset.view = page.dataset.view; this.$root.dataset.days = page.dataset.days;
                month = this.view === 'month'; days = page.dataset.days.split(','); weeks = days.length / 7;
                now.replaceWith(document.importNode(next, true));
            },
            bar(page) { // title, arrows, Month / Week links and the filter panel; what is open in the panel stays open
                const pair = (sel, fn) => { const next = page.querySelectorAll(sel); this.$root.querySelectorAll(sel).forEach((el, i) => next[i] && fn(el, next[i])); };
                pair('.gcal-title', (a, b) => { a.textContent = b.textContent; a.toggleAttribute('data-long', b.hasAttribute('data-long')); });
                pair('.gcal-arrow', (a, b) => { ['href', 'title', 'aria-label'].forEach((k) => a.setAttribute(k, b.getAttribute(k))); a.innerHTML = b.innerHTML; });
                pair('.gcal-views a', (a, b) => { a.href = b.getAttribute('href'); a.className = b.className; if (b.hasAttribute('aria-current')) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
                pair('.gcal-fhead', (a, b) => { if (a.innerHTML !== b.innerHTML) a.innerHTML = b.innerHTML; });
                pair('.gcal-f .gcal-sel em', (a, b) => { a.textContent = b.textContent; });
                pair('.gcal-f [role=option]', (a, b) => { a.classList.toggle('is-sel', b.classList.contains('is-sel')); if (b.hasAttribute('href')) a.href = b.getAttribute('href'); });
                pair('.gcal-fbtn', (a, b) => { const old = a.querySelector('b'), n = b.querySelector('b'); if (old) old.remove(); if (n) a.append(document.importNode(n, true)); });
                const at = new URL(location.href).searchParams, range = this.$root.querySelector('.gcal-range'), pick = range && Alpine.$data(range.closest('.gcal-f'));
                if (pick && ! pick.r) { pick.a = at.get('from'); pick.b = at.get('to'); }
            },
            // Operations Head job controls (popup): Hold / Abort ask for a reason first; Continue goes straight through.
            ctlOpen(mode) { this.ctl = { mode, reason: '', busy: false, error: '' }; this.$nextTick(() => this.$refs.ctlReason && this.$refs.ctlReason.focus()); },
            async ctlSubmit(action) {
                if (!this.ev || !this.ev.ctl || this.ctl.busy) return;
                this.ctl.busy = true; this.ctl.error = '';
                try {
                    const res = await fetch(this.ev.ctl[action], { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ reason: this.ctl.reason }) });
                    if (res.ok) { sessionStorage.setItem('opsCalOpen', String(this.ev.id)); if (focus) sessionStorage.setItem('opsCalWeek', String(this.wk)); window.location.reload(); return; }
                    const data = await res.json().catch(() => ({}));
                    this.ctl.error = (data.errors && Object.values(data.errors)[0][0]) || data.message || 'Could not save. Please try again.';
                } catch (e) { this.ctl.error = 'Could not reach the server. Please try again.'; }
                this.ctl.busy = false;
            },
            // Header search: glow every date that has a matching job (month cells and week columns).
            mark() {
                const q = this.sq.trim().toLowerCase(), found = new Set(), tasks = new Set();
                if (q) Object.values(this.jobs).forEach((j) => { if ([j.task_id, j.print_id, j.task_name, j.client, j.project_number].join(' ').toLowerCase().includes(q)) { found.add(j.date); tasks.add(j.task_id); } });
                this.hits = found.size;
                this.$root.classList.toggle('is-searching', !!q);
                this.$root.querySelectorAll('[data-date]').forEach((el) => el.classList.toggle('is-hit', found.has(el.dataset.date)));
                this.found = tasks; this.match();
                const first = [...found].sort()[0];
                if (first && focus && month && ! days.slice(this.wk * 7, this.wk * 7 + 7).some((d) => found.has(d))) this.wk = Math.floor(days.indexOf(first) / 7); // open the week of the first match
                if (first) { const el = this.$root.querySelector('[data-date="' + first + '"]'); if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
            },
            match() { this.$root.querySelectorAll('[data-task], [data-job]').forEach((el) => el.classList.toggle('is-match', this.found.has(el.dataset.task || el.dataset.job))); }, // the jobs the search found
            openList(key) { const on = new URL(location.href).searchParams.get('status'); if (on && on !== key) { this.setFilter('status', key); return; } /* the page holds only the filtered status: show the other one instead */ this.lf = {q:'',vertical:'',machine:'',operator:''}; this.list = key; },
            listRows() {
                const q = this.lf.q.trim().toLowerCase(), f = this.lf;
                return Object.values(this.jobs).filter((j) => j.key === this.list
                    && (!f.vertical || j.vertical === f.vertical) && (!f.machine || j.machine_key === f.machine) && (!f.operator || j.operator_ids.includes(Number(f.operator)))
                    && (!q || [j.task_id, j.print_id, j.task_name, j.client, j.project_number].join(' ').toLowerCase().includes(q)))
                    .sort((a, b) => a.date.localeCompare(b.date));
            },
            listLabel() { const j = Object.values(this.jobs).find((x) => x.key === this.list); return j ? j.status : (@js(array_map(fn ($s) => $s['label'], $statuses)))[this.list] || ''; },
            listTone() { const j = Object.values(this.jobs).find((x) => x.key === this.list); return j ? j.tone : ''; },
            fmt(d) { return d ? new Date(d + 'T00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'; },
            back() { if (this.out) return; this.out = true; setTimeout(() => { this.ev = null; this.out = false; }, 280); },
            close() { if (this.ev) { if (this.list) this.back(); else this.ev = null; } else if (this.sq) { this.sq = ''; this.mark(); } else if (this.list) this.list = null; else if (this.acts) this.acts = false; else if (this.panel) this.panel = false; else this.filters = false; },
        };
    }
</script>
{{-- Job Chat of the job in the popup (partials.job-group-chat): opened by the popup's Job Chat button (Head, Printing Team). --}}
@if(in_array($routeName, ['ops-head.calendar', 'operations.calendar'], true) || $pmPopup)
@include('partials.job-group-chat')
@endif
@endsection
