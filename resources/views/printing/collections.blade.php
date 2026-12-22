@extends('layouts.app')
@php
    $page = $canAdd ? 'Collection' : 'Collection Monitoring';
    $intro = match (true) {
        $canAdd => 'Add an entry when a printed job is collected.',
        auth()->user()->role === 'operations' => 'Collected jobs of your verticals. This page is read only.',
        default => 'Collected jobs of both printers. This page is read only.',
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

@section('content')
@php
    // What the entry popup opens with: the submitted entry waiting for Confirm, or the form again after an error.
    $formError = $canAdd && $errors->hasAny(['task_id', 'employee_name', 'employee_id', 'status']) && old('_form');
    $editing = $formError ? old('_form') === 'edit' : false;
    $state = ! $canAdd ? [] : [
        'step' => $formError ? 'form' : ($draft ? 'confirm' : null),
        'mode' => $editing ? 'edit' : 'create',
        'taskId' => $formError ? (string) old('task_id') : (string) $draft?->task?->task_id,
        'employeeName' => $formError ? (string) old('employee_name') : (string) $draft?->employee_name,
        'employeeId' => $formError ? (string) old('employee_id') : (string) $draft?->employee_id,
        'status' => $formError ? (string) old('status') : (string) $draft?->status,
        'task' => $draft && ! $formError ? ['task_id' => $draft->task->task_id, 'task_name' => $draft->task->task_name, 'vertical' => $draft->verticalLabel()] : null,
    ];
@endphp
<div class="ops sj aj pt" @if($canAdd) x-data="collectionEntry(@js($state))" @keydown.escape.window="close()" @endif>
    <header class="sj-head pt-head">
        <div>
            <div class="sj-title"><h1>{{ $page }}</h1></div>
            <p>{{ $intro }}</p>
        </div>
        @if($canAdd)
            @if($draft)
                <button type="button" class="rv-btn rv-btn-red" @click="step = 'confirm'" data-testid="pc-continue">Continue Entry</button>
            @else
                <button type="button" class="rv-btn rv-btn-red" @click="start()" data-testid="pc-add">Add Entry</button>
            @endif
        @endif
    </header>
    @include('printing.partials.flash')
    @if($canAdd && $draft)
        <p class="pc-pending" role="status" data-testid="pc-pending">The entry for <b>{{ $draft->task->task_id }}</b> is submitted but not confirmed yet. <button type="button" class="sj-view" @click="step = 'confirm'">Review and confirm</button></p>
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
                <select name="printer" aria-label="Submitted By" onchange="this.form.submit()"><option value="">All printers</option>@foreach($printers as $id => $name)<option value="{{ $id }}" @selected($filters['printer'] === (string) $id)>{{ $name }}</option>@endforeach</select>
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
                            <span>{{ $filtered ? 'Clear the filters to see every entry.' : ($canAdd ? 'Use Add Entry when a printed job is collected.' : 'Entries appear here once a Printer Operator confirms them.') }}</span>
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
                    <label class="pt-field pc-wide"><span>Task ID <i>*</i></span>
                        <input type="text" name="task_id" x-ref="task" x-model="taskId" @input.debounce.500ms="findTask()" maxlength="60" autocomplete="off" placeholder="For example: DT-2026-00112" :aria-invalid="!! taskError" required data-testid="pc-task-id">
                    </label>
                    <p class="pc-msg pc-wide" x-show="taskBusy">Checking the Task ID…</p>
                    <p class="pc-msg is-bad pc-wide" role="alert" x-show="taskError" x-text="taskError" data-testid="pc-task-error"></p>
                    @error('task_id')<p class="pc-msg is-bad pc-wide" role="alert" x-show="! taskError">{{ $message }}</p>@enderror
                    <label class="pt-field"><span>Task Name</span><input type="text" :value="task?.task_name || ''" readonly placeholder="Filled in from the Task ID" data-testid="pc-task-name"></label>
                    <label class="pt-field"><span>Vertical</span><input type="text" :value="task?.vertical || ''" readonly placeholder="Filled in from the Task ID" data-testid="pc-vertical"></label>
                    <label class="pt-field"><span>Employee Name <i>*</i></span>
                        <input type="text" name="employee_name" x-model="employeeName" maxlength="120" autocomplete="off" required data-testid="pc-employee-name">
                        @error('employee_name')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                    </label>
                    <label class="pt-field"><span>Employee ID <i>*</i></span>
                        <input type="text" name="employee_id" x-model="employeeId" maxlength="40" autocomplete="off" required data-testid="pc-employee-id">
                        @error('employee_id')<small class="pc-msg is-bad" role="alert">{{ $message }}</small>@enderror
                    </label>
                    <label class="pt-field"><span>Collection Date &amp; Time</span><input type="text" :value="clock" readonly data-testid="pc-clock">
                        <small class="pc-msg">Set automatically when you confirm the entry.</small>
                    </label>
                    <fieldset class="pt-field pc-status">
                        <legend>Collection Status <i>*</i></legend>
                        <div>
                            @foreach($statuses as $key => $label)
                                <label class="pc-choice pc-choice-{{ $key }}"><input type="radio" name="status" value="{{ $key }}" x-model="status" required data-testid="pc-status-{{ $key }}"><span>{{ $label }}</span></label>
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
        const saved = { taskId: state.taskId, employeeName: state.employeeName, employeeId: state.employeeId, status: state.status, task: state.task };
        return {
            step: state.step, mode: state.mode, sending: false, clock: '',
            taskId: state.taskId, task: state.task, taskError: '', taskBusy: false, taskRun: 0,
            employeeName: state.employeeName, employeeId: state.employeeId, status: state.status,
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
            start() {
                Object.assign(this, { step: 'form', mode: 'create', taskId: '', task: null, taskError: '', employeeName: '', employeeId: '', status: '' });
                this.$nextTick(() => this.$refs.task.focus());
            },
            edit() {
                Object.assign(this, { step: 'form', mode: 'edit', taskError: '' }, saved);
                this.$nextTick(() => this.$refs.task.focus());
            },
            close() { if (! this.sending) this.step = null; },
            ready() { return !! (this.task && this.employeeName.trim() && this.employeeId.trim() && this.status) && ! this.taskBusy; },
            async findTask() {
                const run = ++this.taskRun, id = this.taskId.trim();
                this.task = null; this.taskError = '';
                if (id.length < 3) { this.taskBusy = false; return; }
                this.taskBusy = true;
                try {
                    const res = await fetch(@js(route('printing.collection.task', absolute: false)) + '?task_id=' + encodeURIComponent(id), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const body = await res.json().catch(() => ({}));
                    if (run !== this.taskRun) return;
                    if (res.ok) this.task = body;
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
