@extends('layouts.app')
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $inHouse = $row['method'] === 'In-house';
    $status = $allocation->status ?? null;
    $all = $job + $design + $delivery;
    $file = fn (string $kind, int $i) => route('printing.job.file', [$row['task_id'], $kind, $i]);
    $details = [
        'Client Name' => $row['client'], 'Task Name' => $row['task_name'], 'Media Type' => $row['media_type_label'], 'Material' => $row['material'],
        'Height' => $all['Height'] ?? null, 'Width' => $all['Width'] ?? null,
        ($allocation ? 'Planned Sq. Ft.' : 'Total Sq. Ft.') => $row['sq_ft'],
    ]
        + (! isset($all['Width']) && $row['dimensions'] ? ['Dimensions' => $row['dimensions']] : [])
        + collect(['Print Type', 'Quantity', 'Colour Details', 'Dealer Name', 'Vertical', 'Designer Name', 'Delivery Location', 'Delivery Address', 'Contact Person', 'Contact Number'])->mapWithKeys(fn ($l) => [$l => $all[$l] ?? null])->filter()->all();

    // The approved design files only (older versions are never listed). BD attachments have their own card.
    $downloads = collect($row['files'])->map(fn ($f) => ['Approved design file', $f['name'], $file('creative', $f['index'])]);
    if ($manager && ! $inHouse && $row['job']) {
        if ($row['design_file'] && ! $moved) { $downloads->push(['Design file for the vendor', $row['design_file'], $file('design', 0)]); }
        if ($moved && $row['zoho_po']) { $downloads->push(['Zoho document', $row['job']->zoho_po_document['name'] ?? 'Zoho document', $file('po', 0)]); }
    }
    [$listRoute, $listName] = match (true) {
        ! $inHouse => ['printing.outsource.index', 'Outsource Jobs'],
        ! $manager && $status === 'completed' => ['printing.history', 'Printing History'],
        $allocation !== null => ['printing.jobs.index', 'Printing Jobs'],
        default => ['printing.incoming.index', 'Incoming Jobs'],
    };
    $listQuery = $moved ? ['tab' => 'printing'] : [];
    // Operations Head Hold / Reject: no allocation, no machine change, no route change, no start / resume / completion.
    $headBlock = $row['head_control'] ?? null;
    $choose = $manager && $inHouse && ! $allocation && ! $headBlock;
    $change = $manager && $inHouse && in_array($status, ['ready', 'stopped'], true) && ! $headBlock;
    $dialog = $errors->any() ? old('_dialog', '') : '';
    $levels = ['ok' => ['Suitable', 'ok'], 'check' => ['Check', 'review'], 'bad' => ['Not suitable', 'rework']];
    $number = fn ($v) => \App\Support\Printing\Duration::number($v);
@endphp
@section('title', 'Printing Team - '.$row['print_id'])
@section('workspace-title', 'Job Details')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <a href="{{ route($listRoute, $listQuery) }}">{{ $listName }}</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <span aria-current="page">{{ $row['print_id'] }}</span>
@endsection
@include('printing.partials.head')
@include('printing.partials.live')

@section('content')
<div class="rv pt-job" data-testid="pt-job">
    <a class="rv-back" href="{{ route($listRoute, $listQuery) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Back to {{ $listName }}</a>
    @include('printing.partials.flash')
    @if($headBlock)
        <div class="pt-head-banner {{ $headBlock === 'rejected' ? 'is-rejected' : '' }}" role="alert" data-testid="pt-head-banner">
            <b>{{ $headBlock === 'rejected' ? 'Rejected by the Operations Head' : 'On Hold by the Operations Head' }}</b>
            <span>Reason: {{ $row['head_reason'] }}</span>
            <small>{{ $headBlock === 'rejected' ? 'This job will not be printed. Machine allocation and printing are closed.' : 'Machine allocation and printing are blocked until the Operations Head releases this job.'.($status === 'printing' ? ' The operator can still pause it.' : '') }}</small>
        </div>
    @endif
    <div data-live="{{ $row['method'].'-'.$allocation?->stage().'-'.($allocation->machine ?? '').'-'.($timeline->first()->id ?? 0) }}"
        x-data="{ dialog: @js($dialog), machine: @js(old('machine', '')), passes: @js((string) old('passes', $allocation?->print_passes ?? '')), sending: false, plan: @js($plan), qty: @js(old('printed_quantity', $plan['quantity'] ?? '')),
            prows: @js(collect($plan['rows'])->map(fn ($r, $k) => ['k' => $k, 'sq_ft' => $r['sq_ft']])->values()), picked: @js(array_map('strval', (array) old('printed_rows', array_keys($plan['rows'])))),
            pickedSq() { return this.prows.filter(r => this.picked.includes(String(r.k))).reduce((s, r) => s + r.sq_ft, 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
            sqft() { const n = parseInt(this.qty, 10); return n > 0 ? (this.plan.sq_ft / (this.plan.quantity || n) * n).toLocaleString('en-US', { maximumFractionDigits: 2 }) : '\u2014'; }, names: @js(array_map(fn ($m) => $m['name'], $machines)), levels: @js(array_map(fn ($m) => $m['level'], $machines)) }" @keydown.escape.window="dialog = ''">
    <header class="rv-head pt-head">
        <div>
            <h1 class="rv-title">{{ $row['print_id'] }}</h1>
            <p class="rv-sub">{{ $row['client'] }} &middot; {{ $row['task_name'] }}</p>
        </div>
        @if(! $manager && $status && $status !== 'completed' && (! $headBlock || $status === 'printing'))
            <div class="pt-operate" data-testid="pt-operate">
                @php $complete = $status === 'printing' && ! $headBlock; @endphp
                @if($status === 'ready')
                    <button type="button" class="rv-btn rv-btn-red" @click="dialog = 'start'" data-testid="pt-start">Start Printing</button>
                @elseif($status === 'printing')
                    <button type="button" class="rv-btn rv-btn-ghost" @click="dialog = 'stop'" data-testid="pt-stop">Pause Printing</button>
                @elseif($status === 'stopped')
                    <form method="POST" action="{{ route('printing.job.operate', [$row['task_id'], 'resume']) }}" @submit="sending = true">@csrf<button type="submit" class="rv-btn rv-btn-red" :disabled="sending" data-testid="pt-resume">Resume Printing</button></form>
                @endif
                <button type="button" class="rv-btn rv-btn-green" @click="dialog = 'complete'" data-testid="pt-complete" @disabled(! $complete) @if(! $complete) title="{{ $headBlock ? 'On Hold by the Operations Head' : ($status === 'ready' ? 'Start printing first' : 'Resume printing first') }}" @endif>Printing Complete</button>
            </div>
        @endif
    </header>

    <section class="rv-card rv-info" aria-label="Job summary">
        <dl class="rv-info-row">
            <div><dt>Print Job ID</dt><dd>{{ $row['print_id'] }}</dd></div>
            <div><dt>Design Task ID</dt><dd>{{ $row['task_id'] }}</dd></div>
            <div><dt>Zoho Project Number</dt><dd>{{ $row['project_number'] ?: $dash }}</dd></div>
            <div><dt>Flex Ready Deadline</dt><dd>{{ $row['deadline_date'] ? $row['deadline_date'].', '.$row['deadline_time'] : $dash }}</dd></div>
            @if($allocation)
                <div><dt>Assigned Machine</dt><dd data-testid="pt-machine">{{ $allocation->machineName() }}</dd></div>
                <div><dt>Passes</dt><dd data-testid="pt-passes-value">{{ $allocation->passesLabel() ?? 'Not set' }}</dd></div>
            @else
                <div><dt>Production Method</dt><dd>{{ $row['method'] }}</dd></div>
            @endif
        </dl>
        @if($allocation)
            <dl class="rv-info-row">
                <div><dt>Current Status</dt><dd><span class="sj-status sj-st-{{ $allocation->tone() }}" data-testid="pt-status">{{ $allocation->statusLabel() }}</span></dd></div>
                <div><dt>Started</dt><dd>{{ $allocation->started_at?->format('d M Y, h:i A') ?? $dash }}</dd></div>
                <div><dt>Printing Time</dt><dd>{{ $durations['active'] ?? $dash }}</dd></div>
                <div><dt>Paused Time</dt><dd class="pt-paused">{{ $durations ? $durations['stopped'].($durations['stops'] ? ' ('.$durations['stops'].($durations['stops'] === 1 ? ' pause)' : ' pauses)') : '') : $dash }}
                    @if($pauses !== [])<button type="button" class="pt-info" @click="dialog = 'pauses'" aria-label="Pause reasons" title="Pause reasons" data-testid="pt-pause-info"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.01"/></svg></button>@endif
                </dd></div>
                <div><dt>Completed</dt><dd>{{ $allocation->completed_at?->format('d M Y, h:i A') ?? $dash }}</dd></div>
            </dl>
        @endif
        @if($status === 'completed')
            <dl class="rv-info-row" data-testid="pt-actual">
                <div><dt>Actual Printed Quantity</dt><dd>{{ $number($allocation->printed_quantity) }}</dd></div>
                <div><dt>Actual Printed Sq. Ft.</dt><dd>{{ $number($allocation->printed_sq_ft) }}</dd></div>
                <div><dt>Completed By</dt><dd>{{ $allocation->completer?->name ?? $dash }}</dd></div>
                <div class="rv-wide"><dt>Remarks</dt><dd>{{ $allocation->completion_remarks ?: $dash }}</dd></div>
            </dl>
        @endif
        @if($allocation && \App\Support\Printing\PrintingSetup::collections())
            @foreach($allocation->collections as $entry)
                <dl class="rv-info-row" data-testid="pt-collected">
                    <div><dt>Collection Status</dt><dd>{{ $entry->statusLabel() }}</dd></div>
                    <div><dt>Collected By</dt><dd>{{ $entry->employee_name }}</dd></div>
                    <div><dt>Employee ID</dt><dd>{{ $entry->employee_id }}</dd></div>
                    <div><dt>Collected At</dt><dd>{{ $entry->collected_at->format('d M Y, h:i A') }}</dd></div>
                    <div><dt>Submitted By</dt><dd>{{ $entry->recorded_by_name }}</dd></div>
                </dl>
            @endforeach
        @endif
    </section>

    @if($manager)
        <section class="rv-card" data-testid="pt-route">
            <header class="rv-card-head"><div><h2>Production Route</h2><p>Approved by Operations: <b>{{ $moved ? 'In-house' : $row['method'] }}</b>@if($row['approved_by'] && ! $moved) &middot; {{ $row['approved_by'] }}, {{ $row['approved_at'] }}@endif</p></div>
                @if($inHouse && ! $headBlock && in_array($status, [null, 'ready'], true))<a class="rv-btn rv-btn-ghost" href="{{ route('printing.job.outsource', $row['task_id']) }}" data-testid="pt-to-outsource">Move to Outsource</a>@endif
            </header>
            @if($moved)
                <p class="pt-note" data-testid="pt-moved">Changed from <b>In-house</b> to <b>Outsource</b> by {{ $moved->user_name }} on {{ $moved->created_at->format('d M Y, h:i A') }}. Reason: {{ $moved->reason }}.</p>
            @elseif($headBlock && ! $routeConfirmed && ! $allocation)
                <p class="pt-note" data-testid="pt-head-blocked">{{ $headBlock === 'rejected' ? 'Rejected: no machine can be allocated and the route cannot be confirmed.' : 'On Hold: machine allocation is disabled until the Operations Head releases this job.' }}</p>
            @elseif(! $inHouse && ! $routeConfirmed)
                <form class="pt-confirm-route" method="POST" action="{{ route('printing.job.confirm-route', $row['task_id']) }}" @submit="sending = true">@csrf
                    <p>The vendor details were entered by Operations. Confirm the route to clear this job from Incoming Jobs.</p>
                    <button type="submit" class="rv-btn rv-btn-red" :disabled="sending" data-testid="pt-confirm-route">Confirm Outsource Route</button>
                </form>
            @elseif(! $inHouse)
                <p class="pt-note">The Outsource route is confirmed.</p>
            @elseif($choose || $change)
                <form method="POST" action="{{ route($choose ? 'printing.job.allocate' : 'printing.job.reallocate', $row['task_id']) }}" @submit="sending = true" x-ref="machineForm" @change="$el.dataset.dirty = 1">@csrf
                    <input type="hidden" name="_dialog" value="machine">
                    @if($change)<p class="pt-note">Now on <b>{{ $allocation->machineName() }}</b>. Select another machine only if it has to change.</p>@endif
                    <div class="pt-machines" role="radiogroup" aria-label="Printing machine" data-testid="pt-machines">
                        @foreach($machines as $key => $m)
                            @php [$levelLabel, $levelTone] = $levels[$m['level']]; $current = $change && $allocation->machine === $key; @endphp
                            <label class="pt-machine {{ $m['active'] && ! $current ? '' : 'is-disabled' }}" :class="machine === '{{ $key }}' && 'is-on'">
                                <input type="radio" name="machine" value="{{ $key }}" x-model="machine" @disabled(! $m['active'] || $current)>
                                {{-- The machine's specification and its job count; a red reason only when it cannot take this job. --}}
                                <span class="pt-machine-head"><b>{{ $m['name'] }}</b>@if($current)<em>Current</em>@elseif($m['level'] === 'bad')<span class="sj-status sj-st-{{ $levelTone }}">{{ $levelLabel }}</span>@endif</span>
                                <span class="pt-machine-line">Up to {{ $m['max_width'] }} wide &middot; {{ $m['rip'] }}</span>
                                <span class="pt-machine-count" data-testid="pt-machine-jobs">{{ $m['load']['jobs'] }} {{ $m['load']['jobs'] === 1 ? 'job' : 'jobs' }}</span>
                                @foreach($m['problems'] ?? [] as $problem)<span class="pt-machine-bad">{{ $problem }}</span>@endforeach
                            </label>
                        @endforeach
                    </div>
                    {{-- Number of passes the operators print with (required with the machine). --}}
                    <fieldset class="pt-passes pt-pad" data-testid="pt-passes">
                        <legend>Passes <i>*</i></legend>
                        <div class="pt-pass-options" role="radiogroup" aria-label="Number of passes">
                            @foreach(\App\Models\PrintingAllocation::PASSES as $p)
                                <label class="pt-pass" :class="passes === '{{ $p }}' && 'is-on'">
                                    <input type="radio" name="passes" value="{{ $p }}" x-model="passes" required data-testid="pt-pass-{{ $p }}">
                                    <b>{{ $p }} Pass</b>
                                </label>
                            @endforeach
                        </div>
                        @error('passes')<small class="pt-err" role="alert">{{ $message }}</small>@enderror
                    </fieldset>
                    <label class="pt-field pt-pad"><span>{{ $change ? 'Reason for the change' : 'Note' }} <i x-show="{{ $change ? 'true' : "levels[machine] === 'bad'" }}">*</i></span>
                        <input type="text" name="note" value="{{ old('note') }}" maxlength="1000" @if($change) required @else :required="levels[machine] === 'bad'" @endif placeholder="{{ $change ? 'For example: machine under maintenance' : 'Needed only when the machine is not suitable' }}">
                    </label>
                    <footer class="pt-actions"><button type="button" class="rv-btn rv-btn-red" :disabled="! machine || ! passes" @click="$refs.machineForm.reportValidity() && (dialog = 'machine')" data-testid="pt-allocate">{{ $change ? 'Change Machine' : 'Confirm In-house and Allocate' }}</button></footer>
                    <div class="pt-back" x-show="dialog === 'machine'" x-cloak :data-open="dialog === 'machine'" @click.self="dialog = ''">
                        <div class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-labelledby="ptMachineTitle">
                            <header class="rv-modal-head"><h2 id="ptMachineTitle">{{ $change ? 'Change the machine?' : 'Allocate this machine?' }}</h2></header>
                            <div class="rv-modal-body"><p class="rv-help"><b>{{ $row['print_id'] }}</b> will be on <b x-text="names[machine]"></b> with <b x-text="passes + ' Pass'"></b>. Both operators will see it as Ready to Print. Printing starts only when an operator starts it.</p></div>
                            <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="dialog = ''">Cancel</button><button type="submit" class="rv-btn rv-btn-red" :disabled="sending" data-testid="pt-allocate-confirm">Confirm</button></footer>
                        </div>
                    </div>
                </form>
            @elseif($status === 'printing')
                <p class="pt-note">Printing on <b>{{ $allocation->machineName() }}</b>@if($allocation->passesLabel()) with <b>{{ $allocation->passesLabel() }}</b>@endif. The machine can be changed only while the job is paused.</p>
            @else
                <p class="pt-note">Printed on <b>{{ $allocation->machineName() }}</b>.</p>
            @endif
        </section>
    @endif

    <section class="rv-card">
        <header class="rv-card-head"><h2>Overview</h2></header>
        <dl class="rv-kv pt-kv">@foreach($details as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value ?: $dash }}</dd></div>@endforeach</dl>
        @if($plan['rows'] !== [])<div class="rv-pad pt-kv-line">@include('printing.partials.print-rows', ['rows' => $plan['rows']])</div>@endif
        @if($manager && ! $inHouse)
            <dl class="rv-kv pt-kv pt-kv-line" data-testid="pt-job-outsource">
                @foreach(['Outsource Reason' => $row['reason'], 'Vendor' => $row['vendor'], 'Vendor Address' => $row['job']?->vendor_address, 'Vendor Details' => $row['job']?->vendor_info, 'Outsource Status' => $row['outsource_status']] as $label => $value)@if($value || ! in_array($label, ['Vendor Details', 'Vendor Address'], true))<div><dt>{{ $label }}</dt><dd>{{ $value ?: $dash }}</dd></div>@endif @endforeach
                @if($row['zoho_url'] && preg_match('~^https?://~i', $row['zoho_url']))<div><dt>Zoho PO URL</dt><dd><a class="rv-file-link" href="{{ $row['zoho_url'] }}" target="_blank" rel="noopener noreferrer">Open in Zoho</a></dd></div>@endif
            </dl>
        @endif
        @push('styles')<link rel="stylesheet" href="{{ asset('css/bd-attachments.css') }}?v={{ @filemtime(public_path('css/bd-attachments.css')) }}">@endpush
        <div class="rv-pad pt-bd" data-testid="pt-bd-card">
            <h3 class="bda-head">Attachments <span class="bda-count">{{ collect($bdGroups)->flatten(1)->count() }}</span></h3>
            @include('operations.partials.bd-attachments', ['groups' => $bdGroups, 'testid' => 'pt-bd-attachments'])
        </div>
    </section>

    <section class="rv-card">
        <header class="rv-card-head"><div><h2>Printing File</h2><p>The latest file approved by the Operational Team.</p></div></header>
        <ul class="rv-files rv-pad" data-testid="pt-job-files">
            @forelse($downloads as [$kind, $name, $url])
                <li class="rv-file">
                    <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg></span>
                    <span class="rv-file-main"><span class="rv-file-name" title="{{ $name }}">{{ $name }}</span><small>{{ $kind }} &middot; <a class="rv-file-link" href="{{ $url }}">{{ $url }}</a></small></span>
                    <span class="rv-file-type">{{ strtoupper(pathinfo($name, PATHINFO_EXTENSION)) ?: 'FILE' }}</span>
                    <a class="rv-file-act" href="{{ $url }}" aria-label="Download {{ $name }}" title="Download"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg></a>
                </li>
            @empty
                <li class="rv-hint">No files.</li>
            @endforelse
            @foreach($links as $url)
                <li class="rv-file is-link">
                    <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg></span>
                    <span class="rv-file-main"><a class="rv-file-name rv-file-link" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $url }}</a><small>Designer link</small></span>
                    <span class="rv-file-type">LINK</span><span class="rv-file-act" aria-hidden="true"></span>
                </li>
            @endforeach
        </ul>
    </section>

    @if($jobSteps ?? null)
        @push('styles')<link rel="stylesheet" href="{{ asset('css/operations-head.css') }}?v={{ @filemtime(public_path('css/operations-head.css')) }}">@endpush
        @include('operations-head.partials.steps', ['timeline' => $jobSteps])
    @endif

    @if($allocation)
        <section class="rv-card" data-testid="pt-timeline">
            <header class="rv-card-head"><h2>Production History</h2></header>
            <ol class="pt-timeline">
                @foreach($timeline as $event)
                    <li>
                        <b>{{ $event->label() }}</b>
                        @if(in_array($event->action, ['machine_allocated', 'machine_reallocated', 'started', 'resumed'], true))<span>{{ $event->action === 'machine_reallocated' ? $event->previous_value.' to '.$event->new_value : \App\Services\Printing\MachineCatalog::name($event->machine) }}</span>
                        @elseif(in_array($event->action, ['completed', 'collected'], true))<span>{{ $event->new_value }}</span>@endif
                        @if($event->reason)<span>{{ $event->action === 'completed' ? 'Remarks' : ($event->action === 'machine_allocated' ? 'Note' : 'Reason') }}: {{ $event->reason }}</span>@endif
                        <small>{{ $event->created_at->format('d M Y, h:i:s A') }} &middot; {{ $event->user_name }}</small>
                    </li>
                @endforeach
            </ol>
        </section>
    @endif

    @if(! $manager && in_array($status, ['ready', 'printing'], true))
        @php
            $popups = $status === 'ready'
                ? ['start' => ['Start printing?', 'Start Printing', 'rv-btn-red']]
                : ['stop' => ['Pause printing', 'Pause Printing', 'rv-btn-red'], 'complete' => ['Printing complete', 'Confirm Complete', 'rv-btn-green']];
        @endphp
        @foreach($popups as $key => [$heading, $button, $class])
            <div class="pt-back" x-show="dialog === '{{ $key }}'" x-cloak :data-open="dialog === '{{ $key }}'" @click.self="dialog = ''">
                <form class="rv-modal {{ $key === 'complete' && $plan['rows'] !== [] ? 'pt-modal-rows' : 'rv-modal-sm' }}" role="dialog" aria-modal="true" aria-label="{{ $heading }}" method="POST" action="{{ route('printing.job.operate', [$row['task_id'], $key]) }}" @submit="sending = true" data-testid="pt-dialog-{{ $key }}">@csrf
                    <input type="hidden" name="_dialog" value="{{ $key }}">
                    <header class="rv-modal-head"><h2>{{ $heading }}</h2></header>
                    <div class="rv-modal-body pt-stack">
                        @if($key === 'start')
                            <p class="rv-help"><b>{{ $row['print_id'] }}</b> on <b>{{ $allocation->machineName() }}</b>@if($allocation->passesLabel()) with <b>{{ $allocation->passesLabel() }}</b>@endif. The start time is recorded with your name.</p>
                        @elseif($key === 'stop')
                            @php $so = $shiftOver ?? ['available' => true, 'from' => null, 'shift' => null]; @endphp
                            {{-- "Shift time over" opens at the minute after the shift ends, by the server's clock, without a reload. --}}
                            <div class="pt-stack" x-data="{ why: @js(old('reason_key', '')), soAt: @js($so['available'] ? 0 : $so['from']->getTimestampMs()), soOk: @js($so['available']), t0: @js(now()->getTimestampMs()), p0: performance.now(),
                                    init() { if (! this.soOk) { const tick = () => { this.soOk = this.t0 + performance.now() - this.p0 >= this.soAt; if (! this.soOk) setTimeout(tick, 5000); }; tick(); } } }">
                                <label class="pt-field"><span>Reason <i>*</i></span>
                                    <select name="reason_key" x-model="why" required data-testid="pt-pause-reason"><option value="">Select the reason</option>@foreach($pauseReasons as $rk => $rl)<option value="{{ $rk }}" @if($rk === 'shift_over') data-testid="pt-reason-shift-over" @disabled(! $so['available']) :disabled="! soOk" @endif>{{ $rl }}</option>@endforeach</select>
                                    @if($so['shift'])<small x-show="! soOk" data-testid="pt-shift-note">Shift time over is available from {{ $so['from']->format('g:i A') }} (your shift: {{ $so['shift'] }}).</small>@endif
                                    @error('reason_key')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
                                <template x-if="why === 'shift_over'">
                                    <label class="pt-field"><span>Hand over to <i>*</i></span>
                                        <select name="hand_over_to" required data-testid="pt-hand-over"><option value="">Select the Printing Operator who continues</option>@foreach($printers as $pid => $pname)<option value="{{ $pid }}" @selected((string) old('hand_over_to') === (string) $pid)>{{ $pname }}</option>@endforeach</select>
                                        <small>The job goes first in this Printing Operator's Printing Jobs. The job still counts for the Printing Operator who started it.</small>
                                        @if($printers === [])<small class="pt-err">No other active Printing Operator. Ask the Printing Manager.</small>@endif
                                    </label>
                                </template>
                                @error('hand_over_to')<small class="pt-err" role="alert">{{ $message }}</small>@enderror
                                <label class="pt-field" x-show="why !== ''"><span x-text="why === 'other' ? 'Details' : 'Details (optional)'">Details</span><i x-show="why === 'other'" style="display:none">*</i>
                                    <textarea name="reason" rows="2" maxlength="2000" :required="why === 'other'" placeholder="Add any detail for the next Printing Operator" data-testid="pt-pause-details">{{ old('reason') }}</textarea>
                                    @error('reason')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
                            </div>
                        @else
                            @if($plan['rows'] !== [])
                                <p class="rv-help">Untick any artwork that was not printed. The quantity and Sq. Ft. are worked out from the ticked rows.</p>
                                @include('printing.partials.print-rows', ['rows' => $plan['rows'], 'pick' => true])
                                <small class="pt-err" role="alert" x-show="! picked.length" x-cloak>Tick at least one printed artwork.</small>
                                @error('printed_rows')<small class="pt-err" role="alert">{{ $message }}</small>@enderror
                                @error('printed_rows.*')<small class="pt-err" role="alert">{{ $message }}</small>@enderror
                            @else
                            <label class="pt-field"><span>Actual Printed Quantity <i>*</i></span><input type="number" name="printed_quantity" min="1" max="1000000" step="1" x-model="qty" required inputmode="numeric">@if($plan['quantity'])<small>Job quantity: {{ $plan['quantity'] }}. Change it only if a different quantity was printed.</small>@endif</label>
                            @if($plan['sq_ft'] !== null)
                                <div class="pt-field"><span>Printed Sq. Ft.</span><output class="pt-auto" data-testid="pt-sqft" x-text="sqft()">{{ $row['sq_ft'] }}</output><small>Calculated from the Overview: {{ $row['sq_ft'] }} sq. ft.{{ $plan['quantity'] ? ' for quantity '.$plan['quantity'] : '' }}.</small></div>
                            @else
                            <label class="pt-field"><span>Actual Printed Sq. Ft. <i>*</i></span><input type="number" name="printed_sq_ft" min="0.01" max="9999999" step="0.01" value="{{ old('printed_sq_ft') }}" required inputmode="decimal"><small>The Overview has no Sq. Ft., so enter what was printed.</small></label>
                            @endif
                            @endif
                            <label class="pt-field"><span>Completion Remarks (optional)</span><textarea name="completion_remarks" rows="2" maxlength="2000">{{ old('completion_remarks') }}</textarea></label>
                        @endif
                    </div>
                    <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="dialog = ''">Cancel</button><button type="submit" class="rv-btn {{ $class }}" :disabled="sending{{ $key === 'complete' && $plan['rows'] !== [] ? ' || ! picked.length' : '' }}" data-testid="pt-{{ $key }}-confirm">{{ $button }}</button></footer>
                </form>
            </div>
        @endforeach
    @endif

    {{-- Pause reasons (info button beside Paused Time). --}}
    @if($pauses !== [])
        <div class="pt-back" x-show="dialog === 'pauses'" x-cloak :data-open="dialog === 'pauses'" @click.self="dialog = ''">
            <div class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-labelledby="ptPausesTitle" data-testid="pt-pauses">
                <header class="rv-modal-head"><h2 id="ptPausesTitle">Pause reasons</h2><button type="button" class="rv-x" @click="dialog = ''" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body">
                    <p class="rv-help">{{ count($pauses) }} {{ count($pauses) === 1 ? 'pause' : 'pauses' }} &middot; {{ $durations['stopped'] ?? '' }} paused in total. Started by <b>{{ $allocation->starter?->name ?? $dash }}</b>{{ $allocation->completer && $allocation->completer->id !== $allocation->starter?->id ? ', completed by '.$allocation->completer->name : '' }}.</p>
                    <ol class="pt-pauses">
                        @foreach($pauses as $p)
                            <li data-testid="pt-pause-row">
                                <div class="pt-pause-top"><b>{{ $p['reason'] ?: 'No reason' }}</b><span class="pt-pause-dur">{{ $p['duration'] }}{{ $p['resumed_at'] ? '' : ' so far' }}</span></div>
                                <small>Paused {{ $p['at']->format('d M Y, h:i A') }} by {{ $p['by'] }}</small>
                                @if($p['handed_to'])<small class="pt-pause-hand">Handed over to <b>{{ $p['handed_to'] }}</b></small>@endif
                                <small>{{ $p['resumed_at'] ? 'Resumed '.$p['resumed_at']->format('d M Y, h:i A').' by '.$p['resumed_by'] : 'Not resumed yet' }}</small>
                            </li>
                        @endforeach
                    </ol>
                </div>
                <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="dialog = ''">Close</button></footer>
            </div>
        </div>
    @endif
    </div>
</div>
@endsection
