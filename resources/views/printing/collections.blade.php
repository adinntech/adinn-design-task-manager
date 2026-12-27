@extends('layouts.app')
@php
    $page = $canAdd ? 'Collection' : 'Collection Monitoring';
    $intro = match (true) {
        $canAdd => 'Add an entry when a printed job is collected.',
        auth()->user()->role === 'operations' => 'Collected jobs of your verticals. The list is read only. You can edit the Collection Person of each vertical.',
        default => 'Collected jobs of both Printing Operators. This page is read only.',
    };
    $filtered = array_filter($filters, fn ($f) => $f !== '') !== [];
    $when = fn ($at) => $at?->format('d M Y, h:i A');
@endphp
@section('title', $team.' - '.$page)
@section('workspace-title', $page)
@section('workspace-subtitle', $team)
@section('ops-crumbs')
    <span aria-current="page">{{ $page }}</span>
@endsection
@include('printing.partials.head')
@include('printing.partials.live')
@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations-pages.css') }}?v={{ @filemtime(public_path('css/operations-pages.css')) }}">
@endpush

@section('content')
@php
    // What the entry popup opens with: the submitted entry waiting for Confirm, or the form again after an error.
    $formError = $canAdd && $errors->hasAny(['task_id', 'employee_name', 'employee_id', 'status', 'items', 'items.*']) && old('_form');
    $editing = $formError ? old('_form') === 'edit' : false;
    $state = ! $canAdd ? [] : [
        'step' => $formError ? 'form' : ($draft ? 'confirm' : null),
        'mode' => $editing ? 'edit' : 'create',
        'taskId' => $formError ? (string) old('task_id') : (string) $draft?->task?->task_id,
        'employeeName' => $formError ? (string) old('employee_name') : (string) $draft?->employee_name,
        'employeeId' => $formError ? (string) old('employee_id') : (string) $draft?->employee_id,
        'status' => $formError ? (string) old('status') : (string) $draft?->status,
        // Checklist rows ticked in the form (after an error) or in the submitted entry.
        'items' => array_map('intval', $formError ? (array) old('items', []) : array_column((array) $draft?->collected_items, 'row')),
        'task' => $draft && ! $formError ? ['task_id' => $draft->task->task_id, 'task_name' => $draft->task->task_name, 'vertical' => $draft->verticalLabel()] : null,
    ];
@endphp
<div class="ops sj aj pt pcx" @if($canAdd) x-data="collectionEntry(@js($state))" @keydown.escape.window="close()" @endif>
    <header class="sj-head pt-head">
        <div>
            <div class="sj-title"><h1>{{ $page }}</h1></div>
            <p>{{ $intro }}</p>
        </div>
        @if($canAdd)
            @if($draft)
                <button type="button" class="rv-btn rv-btn-red" @click="step = 'confirm'" data-testid="pc-continue">Continue Entry</button>
            @endif
        @endif
    </header>
    @include('printing.partials.flash')
    @if(! empty($collectors))
        {{-- Operational Team: who collects the printed jobs of each vertical by default (one person per vertical). --}}
        @php $editing = $errors->collector->any() ? old('_vertical') : null; @endphp
        <section class="sj-card pc-collectors" aria-labelledby="pcCollectorsTitle" data-testid="pc-collectors">
            <header class="sj-jobs-head"><div><h2 id="pcCollectorsTitle">Collection Person</h2><p class="pc-collectors-sub">The person who collects printed jobs for each vertical. The Printing Operators see this name and ID filled in when they add a collection entry.</p></div></header>
            <ul class="pc-collector-list">
                @foreach($collectors as $key => $c)
                    <li class="pc-collector" x-data="{ edit: @js($editing === $key) }" data-vertical="{{ $key }}">
                        <div class="pc-collector-view" x-show="! edit">
                            <span class="pc-collector-vertical">{{ $c['label'] }}</span>
                            @if($c['collector'])
                                <span class="pc-collector-person"><b data-testid="pc-collector-name">{{ $c['collector']->employee_name }}</b><small>Employee ID: <span data-testid="pc-collector-id">{{ $c['collector']->employee_id }}</span></small></span>
                                <small class="pc-collector-meta">Updated {{ $c['collector']->updated_at?->format('d M Y, h:i A') }}{{ $c['collector']->updater ? ' by '.$c['collector']->updater->name : '' }}</small>
                            @else
                                <span class="pc-collector-person is-empty">Not set yet</span>
                                <small class="pc-collector-meta"></small>
                            @endif
                            <button type="button" class="sj-view" @click="edit = true; $nextTick(() => $refs.id.focus())" data-testid="pc-collector-edit">{{ $c['collector'] ? 'Edit' : 'Set Person' }}</button>
                        </div>
                        <form class="pc-collector-form" x-show="edit" x-cloak method="POST" action="{{ route('operations.collection.collector', $key) }}">@csrf @method('PUT')
                            <input type="hidden" name="_vertical" value="{{ $key }}">
                            <span class="pc-collector-vertical">{{ $c['label'] }}</span>
                            <label><span>Employee ID</span><input type="text" name="employee_id" x-ref="id" maxlength="40" required autocomplete="off" value="{{ $editing === $key ? old('employee_id') : $c['collector']?->employee_id }}" data-testid="pc-collector-id-input"></label>
                            <label><span>Employee Name</span><input type="text" name="employee_name" maxlength="120" required autocomplete="off" value="{{ $editing === $key ? old('employee_name') : $c['collector']?->employee_name }}" data-testid="pc-collector-name-input"></label>
                            <div class="pc-collector-actions">
                                <button type="button" class="rv-btn rv-btn-ghost" @click="edit = false">Cancel</button>
                                <button type="submit" class="rv-btn rv-btn-red" data-testid="pc-collector-save">Save</button>
                            </div>
                            @if($editing === $key)
                                @foreach($errors->collector->all() as $message)<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@endforeach
                            @endif
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
    @if($canAdd && $draft)
        <p class="pc-pending" role="status" data-testid="pc-pending">The entry for <b>{{ $draft->task->task_id }}</b> is submitted but not confirmed yet. <button type="button" class="sj-view" @click="step = 'confirm'">Review and confirm</button></p>
    @endif

    @if($canAdd)
        {{-- Printed jobs to collect, by stage. Printed lists every printed job not Fully Collected yet (partially collected ones too). --}}
        @php
            $cardIcons = [
                'printed' => '<path d="M6 9V2h12v7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect width="12" height="8" x="6" y="14"/>',
                'partial' => '<path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/><path d="M7.5 5.5 16.5 10.5"/>',
                'full' => '<path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="M3 8l9 5 9-5"/><path d="m9 16 2 2 4-4"/>',
            ];
            $cardHelp = ['printed' => 'Printed, still to collect', 'partial' => 'Some items collected', 'full' => 'Every item collected'];
        @endphp
        <div class="pcx-cards" role="group" aria-label="Collection stages" data-testid="pc-cards">
            @foreach($jobViews as $key => $label)
                <a href="{{ route('printing.collection.index', ['view' => $key]) }}" class="pcx-card is-{{ $key }} {{ $jobView === $key ? 'is-active' : '' }}" @if($jobView === $key) aria-current="page" @endif data-testid="pc-card-{{ $key }}">
                    <span class="pcx-card-ico" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $cardIcons[$key] !!}</svg></span>
                    <span class="pcx-card-body"><span>{{ $label }}</span><b data-count="{{ $jobCounts[$key] }}" data-testid="pc-count-{{ $key }}">{{ $jobCounts[$key] }}</b><small>{{ $cardHelp[$key] }}</small></span>
                </a>
            @endforeach
        </div>

        <section class="sj-card sj-jobs pcx-jobs" data-testid="pc-jobs">
            <form class="pt-filters" method="GET" action="{{ route('printing.collection.index') }}" role="search">
                <input type="hidden" name="view" value="{{ $jobView }}">
                <strong>{{ $jobViews[$jobView] }} &middot; {{ $jobs->total() }} {{ $jobs->total() === 1 ? 'job' : 'jobs' }}</strong>
                <input type="search" name="job" value="{{ $jobSearch }}" placeholder="Search Task ID or Task Name" aria-label="Search jobs by Task ID or Task Name" maxlength="100" autocomplete="off">
                @if($jobSearch !== '')<a href="{{ route('printing.collection.index', ['view' => $jobView]) }}">Clear</a>@endif
            </form>
            <div class="sj-table-wrap">
                <table class="sj-table aj-table pt-table" data-testid="pc-job-table">
                    <thead><tr><th>Task Name</th><th>Task ID</th><th>Vertical</th><th>Printed On</th><th>Items Collected</th><th>Stage</th><th><span class="sr-only">Action</span></th></tr></thead>
                    <tbody>
                        @forelse($jobs as $job)
                            @php
                                $printedAt = $job->printingAllocations->first()?->completed_at;
                                $entries = $job->printingCollections;
                                $total = count(\App\Services\Printing\CollectionService::rowsOf($job));
                                $done = $entries->flatMap(fn ($e) => array_column((array) $e->collected_items, 'row'))->unique()->count();
                                $stage = $entries->contains('status', 'full') ? 'full' : ($entries->isNotEmpty() ? 'partial' : 'printed');
                                $last = $entries->last();
                            @endphp
                            <tr data-job="{{ $job->task_id }}">
                                <td data-label="Task Name">{{ $job->task_name }}</td>
                                <td class="sj-strong" data-label="Task ID">{{ $job->task_id }}</td>
                                <td data-label="Vertical">{{ \App\Services\Operations\IncomingSubmissionService::verticalLabel($job->vertical) }}</td>
                                <td data-label="Printed On">{{ $when($printedAt) ?? '—' }}</td>
                                <td data-label="Items Collected">{{ $total ? $done.' of '.$total : '—' }}</td>
                                <td data-label="Stage"><span class="pc-st pc-st-{{ $stage }}">{{ $stage === 'printed' ? 'Not collected yet' : $statuses[$stage] }}</span>@if($last)<small class="pcx-last">Last: {{ $when($last->collected_at) }}</small>@endif</td>
                                <td class="pcx-act">
                                    @if($stage !== 'full')
                                        <button type="button" class="sj-view" @click="start(@js($job->task_id))" @disabled($draft) title="{{ $draft ? 'Confirm or discard your submitted entry first' : '' }}" data-testid="pc-collect">{{ $stage === 'partial' ? 'Collect Remaining' : 'Collect' }}</button>
                                    @else
                                        <button type="button" class="sj-view" @click="view(@js($job->task_id))" data-testid="pc-view-items">View Items</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr class="sj-empty-row"><td colspan="7"><div class="sj-empty">
                                <strong>{{ $jobSearch !== '' ? 'No jobs match this search.' : match ($jobView) { 'partial' => 'No partially collected jobs.', 'full' => 'No fully collected jobs yet.', default => 'No printed jobs are waiting for collection.' } }}</strong>
                                <span>{{ $jobView === 'printed' ? 'Jobs appear here as soon as printing is completed.' : 'Collect a printed job to see it here.' }}</span>
                            </div></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($jobs->hasPages())
                <nav class="sj-pager" aria-label="Job pages"><span class="sj-showing">Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span><span class="sj-pager-right">
                    @if($jobs->previousPageUrl())<a class="sj-view" href="{{ $jobs->previousPageUrl() }}">Previous</a>@endif
                    @if($jobs->nextPageUrl())<a class="sj-view" href="{{ $jobs->nextPageUrl() }}">Next</a>@endif
                </span></nav>
            @endif
        </section>
    @endif

    {{-- Collection entries: Printing Manager only (the Printing Operator works from the job list above). --}}
    @unless($canAdd)
    @if($statusCounts !== [])
        {{-- Printing Manager: Partially Collected and Fully Collected; a card filters the entries below (click again to clear). --}}
        <div class="pcx-cards pcx-cards-2" role="group" aria-label="Collection status" data-testid="pc-status-cards">
            @foreach(['partial' => ['<path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/><path d="M7.5 5.5 16.5 10.5"/>', 'Some items collected'], 'full' => ['<path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="M3 8l9 5 9-5"/><path d="m9 16 2 2 4-4"/>', 'Every item collected']] as $key => [$icon, $help])
                <a href="{{ url()->current().'?'.http_build_query(array_filter(['status' => $filters['status'] === $key ? null : $key] + $filters, fn ($v) => $v !== '' && $v !== null)) }}" class="pcx-card is-{{ $key }} {{ $filters['status'] === $key ? 'is-active' : '' }}" @if($filters['status'] === $key) aria-current="true" @endif data-testid="pc-status-card-{{ $key }}">
                    <span class="pcx-card-ico" aria-hidden="true"><svg viewBox="0 0 24 24">{!! $icon !!}</svg></span>
                    <span class="pcx-card-body"><span>{{ $statuses[$key] }}</span><b data-testid="pc-status-count-{{ $key }}">{{ $statusCounts[$key] }}</b><small>{{ $help }}</small></span>
                </a>
            @endforeach
        </div>
    @endif
    <section class="sj-card sj-jobs" data-live="{{ $records->total().'-'.($records->first()->id ?? 0) }}">
        <form class="pt-filters" method="GET" action="{{ url()->current() }}" role="search">
            <strong>{{ $records->total() }} {{ $records->total() === 1 ? 'entry' : 'entries' }}</strong>
            <label>Collected on <input type="date" name="date" value="{{ $filters['date'] }}" onchange="this.form.submit()"></label>
            <select name="status" aria-label="Collection Status" onchange="this.form.submit()"><option value="">All statuses</option>@foreach($statuses as $key => $label)<option value="{{ $key }}" @selected($filters['status'] === $key)>{{ $label }}</option>@endforeach</select>
            @if(count($verticals) > 1)
                <select name="vertical" aria-label="Vertical" onchange="this.form.submit()"><option value="">All verticals</option>@foreach($verticals as $key => $label)<option value="{{ $key }}" @selected($filters['vertical'] === $key)>{{ $label }}</option>@endforeach</select>
            @endif
            @if(! $canAdd && $printers->count() > 1)
                <select name="printer" aria-label="Submitted By" onchange="this.form.submit()"><option value="">All Printing Operators</option>@foreach($printers as $id => $name)<option value="{{ $id }}" @selected($filters['printer'] === (string) $id)>{{ $name }}</option>@endforeach</select>
            @endif
            <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="Search task or employee" aria-label="Search by Task ID, Task Name, Employee Name or Employee ID" maxlength="100" autocomplete="off">
            @if($filtered)<a href="{{ url()->current() }}">Clear</a>@endif
        </form>
        <div class="sj-table-wrap">
            <table class="sj-table aj-table pt-table" data-testid="pc-table">
                <thead><tr><th>Task Name</th><th>Task ID</th><th>Employee Name</th><th>Employee ID</th><th>Vertical</th><th>Collection Date &amp; Time</th><th>Collection Status</th>@unless($canAdd)<th>Submitted By</th>@endunless</tr></thead>
                <tbody>
                    @forelse($records as $r)
                        <tr data-row="{{ $r->task->task_id }}" data-entry="{{ $r->id }}">
                            <td data-label="Task Name">{{ $r->task->task_name }}</td>
                            <td class="sj-strong" data-label="Task ID">{{ $r->task->task_id }}</td>
                            <td data-label="Employee Name">{{ $r->employee_name }}</td>
                            <td class="sj-mono" data-label="Employee ID">{{ $r->employee_id }}</td>
                            <td data-label="Vertical">{{ $r->verticalLabel() }}</td>
                            <td data-label="Collection Date &amp; Time">{{ $when($r->collected_at) }}</td>
                            <td data-label="Collection Status"><span class="pc-st pc-st-{{ $r->status }}">{{ $r->statusLabel() }}</span></td>
                            @unless($canAdd)<td data-label="Submitted By">{{ $r->recorded_by_name }}</td>@endunless
                        </tr>
                    @empty
                        <tr class="sj-empty-row"><td colspan="{{ $canAdd ? 7 : 8 }}"><div class="sj-empty">
                            <strong>{{ $filtered ? 'No entries match these filters.' : 'No collection entries yet.' }}</strong>
                            <span>{{ $filtered ? 'Clear the filters to see every entry.' : ($canAdd ? 'Use Add Entry when a printed job is collected.' : 'Entries appear here once a Printing Operator confirms them.') }}</span>
                        </div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($records->hasPages())
            <nav class="sj-pager" aria-label="Pages"><span class="sj-showing">Page {{ $records->currentPage() }} of {{ $records->lastPage() }}</span><span class="sj-pager-right">
                @if($records->previousPageUrl())<a class="sj-view" href="{{ $records->previousPageUrl() }}">Previous</a>@endif
                @if($records->nextPageUrl())<a class="sj-view" href="{{ $records->nextPageUrl() }}">Next</a>@endif
            </span></nav>
        @endif
    </section>
    @endunless

    @if($canAdd)
        {{-- Step 1: the entry form (new, or the one allowed edit). --}}
        <div class="pt-back" x-show="step === 'form'" x-cloak :data-open="step === 'form'" @click.self="close()">
            <form class="rv-modal rv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="pcTitle" method="POST"
                  :action="mode === 'edit' ? @js($draft ? route('printing.collection.update', $draft) : '') : @js(route('printing.collection.store'))"
                  @submit="if (! ready()) { $event.preventDefault(); } else { sending = true; }" data-testid="pc-dialog">
                @csrf
                <input type="hidden" name="_method" :value="mode === 'edit' ? 'PUT' : 'POST'">
                <input type="hidden" name="_form" :value="mode">
                <header class="rv-modal-head"><h2 id="pcTitle" x-text="mode === 'edit' ? 'Edit collection entry' : 'Add collection entry'"></h2><button type="button" class="rv-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body pc-form">
                    <p class="pc-msg" x-show="mode === 'edit'">This is the only edit allowed for this entry.</p>
                    <label class="pt-field pc-wide"><span>Task ID or Task Name <i>*</i></span>
                        <input type="text" name="task_id" x-ref="task" x-model="taskId" @input.debounce.500ms="findTask()" maxlength="60" autocomplete="off" placeholder="For example: DT-2026-00112 or the task name" :aria-invalid="!! taskError" required data-testid="pc-task-id">
                    </label>
                    <p class="pc-msg pc-wide" x-show="taskBusy">Finding the job…</p>
                    <div class="pcx-matches pc-wide" x-show="matches.length" x-cloak data-testid="pc-matches">
                        <span>Several jobs have this name. Select one:</span>
                        <template x-for="m in matches" :key="m.task_id">
                            <button type="button" @click="taskId = m.task_id; findTask()" data-testid="pc-match"><b x-text="m.task_name"></b><small x-text="m.task_id + ' · ' + m.vertical"></small></button>
                        </template>
                    </div>
                    <p class="pc-msg is-bad pc-wide" role="alert" x-show="taskError" x-text="taskError" data-testid="pc-task-error"></p>
                    @error('task_id')<p class="pc-msg is-bad pc-wide" role="alert" x-show="! taskError">{{ $message }}</p>@enderror
                    <label class="pt-field"><span>Task Name</span><input type="text" :value="task?.task_name || ''" readonly placeholder="Filled in from the Task ID" data-testid="pc-task-name"></label>
                    <label class="pt-field"><span>Vertical</span><input type="text" :value="task?.vertical || ''" readonly placeholder="Filled in from the Task ID" data-testid="pc-vertical"></label>
                    <label class="pt-field"><span>Employee Name <i>*</i></span>
                        <input type="text" name="employee_name" x-model="employeeName" maxlength="120" autocomplete="off" required :readonly="!! task?.collector" data-testid="pc-employee-name">
                        @error('employee_name')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                    </label>
                    <label class="pt-field"><span>Employee ID <i>*</i></span>
                        <input type="text" name="employee_id" x-model="employeeId" maxlength="40" autocomplete="off" required :readonly="!! task?.collector" data-testid="pc-employee-id">
                        @error('employee_id')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                    </label>
                    <p class="pc-msg pc-wide" x-show="task?.collector" x-cloak data-testid="pc-collector-note">Collection Person of this vertical, set by the Operational Team.</p>
                    <label class="pt-field"><span>Collection Date &amp; Time</span><input type="text" :value="clock" readonly data-testid="pc-clock">
                        <small class="pc-msg">Set automatically when you confirm the entry.</small>
                    </label>
                    <fieldset class="pt-field pc-wide pcx-check" x-show="items().length" x-cloak data-testid="pc-checklist">
                        <legend>Printed items <i>*</i> <small x-text="task?.checklist ? task.checklist.collected + ' of ' + task.checklist.total + ' collected before' : ''"></small></legend>
                        <label class="pcx-check-all" x-show="remaining().length > 1"><input type="checkbox" :checked="picked.length === remaining().length" @change="picked = $event.target.checked ? remaining().map(i => i.row) : []" data-testid="pc-check-all"><span>Select all remaining items</span></label>
                        <ul>
                            <template x-for="it in items()" :key="it.row">
                                <li :class="it.collected ? 'is-done' : ''">
                                    <label>
                                        <input type="checkbox" name="items[]" :value="it.row" :disabled="it.collected" :checked="it.collected || picked.includes(it.row)" @change="toggle(it.row, $event.target.checked)" data-testid="pc-item">
                                        <span class="pcx-item"><b x-text="it.file_name"></b><small x-text="[it.print_type, it.sq_ft !== null ? it.sq_ft + ' Sq. Ft.' : ''].filter(Boolean).join(' · ')"></small>
                                            <em x-show="it.collected" x-text="'Collected ' + it.collected_at + (it.collected_by ? ' · ' + it.collected_by : '')"></em></span>
                                    </label>
                                </li>
                            </template>
                        </ul>
                        @error('items')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                        @error('items.*')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                        <p class="pcx-auto" data-testid="pc-auto-status">Collection Status: <span class="pc-st" :class="'pc-st-' + autoStatus()" x-text="autoStatus() === 'full' ? 'Fully Collected' : (picked.length ? 'Partially Collected' : 'Tick the collected items')"></span></p>
                    </fieldset>
                    <fieldset class="pt-field pc-status" x-show="! items().length">
                        <legend>Collection Status <i>*</i></legend>
                        <div>
                            @foreach($statuses as $key => $label)
                                <label class="pc-choice pc-choice-{{ $key }}"><input type="radio" name="status" value="{{ $key }}" x-model="status" :required="! items().length" :disabled="items().length > 0" data-testid="pc-status-{{ $key }}"><span>{{ $label }}</span></label>
                            @endforeach
                        </div>
                        @error('status')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                    </fieldset>
                </div>
                <footer class="rv-modal-foot">
                    <button type="button" class="rv-btn rv-btn-ghost" @click="mode === 'edit' ? step = 'confirm' : close()" x-text="mode === 'edit' ? 'Back' : 'Cancel'"></button>
                    <button type="submit" class="rv-btn rv-btn-red" :disabled="! ready() || sending" data-testid="pc-submit" x-text="mode === 'edit' ? 'Save Changes' : 'Submit Entry'"></button>
                </footer>
            </form>
        </div>

        {{-- Items of a fully collected job (read only). --}}
        <div class="pt-back" x-show="step === 'view'" x-cloak :data-open="step === 'view'" @click.self="close()">
            <div class="rv-modal rv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="pcViewTitle" data-testid="pc-view-dialog">
                <header class="rv-modal-head"><h2 id="pcViewTitle" x-text="task ? task.task_name + ' · ' + task.task_id : 'Collected items'"></h2><button type="button" class="rv-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body pcx-check">
                    <p class="pc-msg" x-show="taskBusy">Loading…</p>
                    <p class="pc-msg is-bad" x-show="taskError" x-text="taskError"></p>
                    <ul>
                        <template x-for="it in items()" :key="it.row">
                            <li class="is-done"><span class="pcx-item"><b x-text="it.file_name"></b><small x-text="[it.print_type, it.sq_ft !== null ? it.sq_ft + ' Sq. Ft.' : ''].filter(Boolean).join(' · ')"></small><em x-text="it.collected ? 'Collected ' + it.collected_at + (it.collected_by ? ' · ' + it.collected_by : '') : 'Not collected'"></em></span></li>
                        </template>
                    </ul>
                    <p class="pc-msg" x-show="task && ! items().length">This job has no extracted items.</p>
                </div>
                <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="close()">Close</button></footer>
            </div>
        </div>

        {{-- Step 2: the submitted entry, to Confirm (locks it) or Edit (once). --}}
        @if($draft)
            <div class="pt-back" x-show="step === 'confirm'" x-cloak :data-open="step === 'confirm'" @click.self="close()">
                <div class="rv-modal rv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="pcConfirmTitle" data-testid="pc-confirm-dialog">
                    <header class="rv-modal-head"><h2 id="pcConfirmTitle">Confirm collection entry</h2><button type="button" class="rv-x" @click="close()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                    <div class="rv-modal-body">
                        <dl class="pt-summary" data-testid="pc-summary">
                            <div><dt>Task Name</dt><dd>{{ $draft->task->task_name }}</dd></div>
                            <div><dt>Task ID</dt><dd>{{ $draft->task->task_id }}</dd></div>
                            <div><dt>Employee Name</dt><dd>{{ $draft->employee_name }}</dd></div>
                            <div><dt>Employee ID</dt><dd>{{ $draft->employee_id }}</dd></div>
                            <div><dt>Vertical</dt><dd>{{ $draft->verticalLabel() }}</dd></div>
                            <div><dt>Collection Date &amp; Time</dt><dd x-text="clock"></dd></div>
                            <div><dt>Collection Status</dt><dd><span class="pc-st pc-st-{{ $draft->status }}">{{ $draft->statusLabel() }}</span></dd></div>
                            <div><dt>Submitted By</dt><dd>{{ $draft->recorded_by_name }}</dd></div>
                        </dl>
                        @if($draft->collected_items)
                            <div class="pcx-confirm-items" data-testid="pc-confirm-items">
                                <h3>Items in this entry ({{ count($draft->collected_items) }} of {{ $draftChecklist['total'] }})</h3>
                                <ul>@foreach($draft->collected_items as $it)<li>{{ $it['file_name'] }}@if($it['print_type'])<small>{{ $it['print_type'] }}</small>@endif</li>@endforeach</ul>
                                @php $left = $draftChecklist['total'] - $draftChecklist['collected'] - count($draft->collected_items); @endphp
                                <p class="pc-msg">{{ $left > 0 ? $left.' item'.($left === 1 ? '' : 's').' will still be left to collect.' : 'Every item of this job is collected with this entry.' }}</p>
                            </div>
                        @endif
                        @if($draftCollector)<p class="pc-msg">The Collection Person of this vertical is saved with the entry when you confirm.</p>@endif
                        @error('entry')<p class="pc-msg is-bad" role="alert">{{ $message }}</p>@enderror
                        <p class="pc-msg">{{ $draft->edit_count === 0 ? 'Check the details. You can edit them once before confirming.' : 'This entry was edited once and cannot be edited again.' }} Once confirmed, the entry is saved with the date and time of confirmation and cannot be changed or deleted.</p>
                    </div>
                    <footer class="rv-modal-foot pc-foot">
                        <form method="POST" action="{{ route('printing.collection.destroy', $draft) }}" onsubmit="return confirm('Discard this entry? Nothing will be saved.')">@csrf @method('DELETE')<button type="submit" class="rv-btn rv-btn-ghost" data-testid="pc-discard">Discard</button></form>
                        @if($draft->edit_count === 0)
                            <button type="button" class="rv-btn rv-btn-ghost" @click="edit()" data-testid="pc-edit">Edit</button>
                        @endif
                        <form method="POST" action="{{ route('printing.collection.confirm', $draft) }}" @submit="sending = true">@csrf<button type="submit" class="rv-btn rv-btn-green" :disabled="sending" data-testid="pc-confirm">Confirm</button></form>
                    </footer>
                </div>
            </div>
        @endif
    @endif
</div>

@if($canAdd)
<script>
    function collectionEntry(state) {
        // The clock follows the server's time, not the computer's. The saved time is set by the server on Confirm.
        const serverNow = @js(now()->getTimestampMs()), loaded = performance.now(), zone = @js(config('app.timezone'));
        const saved = { taskId: state.taskId, employeeName: state.employeeName, employeeId: state.employeeId, status: state.status, task: state.task, picked: state.items };
        return {
            step: state.step, mode: state.mode, sending: false, clock: '',
            taskId: state.taskId, task: state.task, taskError: '', taskBusy: false, taskRun: 0, matches: [],
            employeeName: state.employeeName, employeeId: state.employeeId, status: state.status, picked: state.items,
            items() { return this.task?.checklist?.items || []; },
            remaining() { return this.items().filter(i => ! i.collected); },
            toggle(row, on) { this.picked = on ? [...new Set([...this.picked, row])] : this.picked.filter(r => r !== row); },
            // Every remaining item ticked: Fully Collected; otherwise Partially Collected (the server works it out again).
            autoStatus() { return this.picked.length && this.picked.length >= this.remaining().length ? 'full' : 'partial'; },
            init() {
                this.tick();
                setInterval(() => this.tick(), 1000);
                if (this.step === 'form' && this.taskId) this.findTask(); // after a server error the form is shown again
            },
            tick() {
                const at = new Date(serverNow + performance.now() - loaded), opts = { timeZone: zone };
                this.clock = at.toLocaleDateString('en-GB', { ...opts, day: '2-digit', month: 'short', year: 'numeric' }) + ', '
                    + at.toLocaleTimeString('en-US', { ...opts, hour: '2-digit', minute: '2-digit' });
            },
            start(taskId = '') {
                Object.assign(this, { step: 'form', mode: 'create', taskId, task: null, taskError: '', matches: [], employeeName: '', employeeId: '', status: '', picked: [] });
                this.$nextTick(() => this.$refs.task.focus());
                if (taskId) this.findTask();
            },
            view(taskId) {
                Object.assign(this, { step: 'view', taskId, task: null, taskError: '', matches: [], picked: [] });
                this.findTask(true);
            },
            edit() {
                Object.assign(this, { step: 'form', mode: 'edit', taskError: '', matches: [] }, saved, { picked: [...saved.picked] });
                this.$nextTick(() => this.$refs.task.focus());
                if (this.taskId) this.findTask(); // loads the checklist again (the ticked items are kept)
            },
            close() { if (! this.sending) this.step = null; },
            ready() {
                const done = this.items().length ? this.picked.length > 0 : !! this.status;
                return !! (this.task && this.employeeName.trim() && this.employeeId.trim() && done) && ! this.taskBusy;
            },
            async findTask(viewOnly = false) {
                const run = ++this.taskRun, id = this.taskId.trim();
                this.task = null; this.taskError = ''; this.matches = [];
                if (id.length < 3) { this.taskBusy = false; return; }
                this.taskBusy = true;
                try {
                    const res = await fetch(@js(route('printing.collection.task', absolute: false)) + '?task_id=' + encodeURIComponent(id) + (viewOnly ? '&view=1' : ''), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const body = await res.json().catch(() => ({}));
                    if (run !== this.taskRun) return;
                    if (res.ok && body.matches) this.matches = body.matches; // several jobs with this name: pick one
                    else if (res.ok) {
                        this.task = body;
                        if (viewOnly) return;
                        this.taskId = body.task_id;
                        // The vertical's Collection Person (set by the Operational Team) is always used.
                        if (body.collector) { this.employeeName = body.collector.employee_name; this.employeeId = body.collector.employee_id; }
                        const open = this.remaining().map(i => i.row);
                        this.picked = this.picked.filter(r => open.includes(r));
                    }
                    else this.taskError = res.status === 429 ? 'Too many checks. Wait a minute and try again.' : (body.errors ? Object.values(body.errors)[0][0] : 'The Task ID could not be checked. Please try again.');
                } catch (e) {
                    if (run === this.taskRun) this.taskError = 'The Task ID could not be checked. Please try again.';
                } finally {
                    if (run === this.taskRun) this.taskBusy = false;
                }
            },
        };
    }
</script>
@endif
@endsection
