@extends('layouts.app')

@section('title', $task->task_id.' · In-house Review')
@section('workspace-title', 'In-house Review')
@section('workspace-subtitle', 'Operational checklist: Approve Job or Return to Correction')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/inhouse-projects.css') }}?v={{ @filemtime(public_path('css/inhouse-projects.css')) }}">
    {{-- The checklist is the Operations Job Review checklist: same stepper, ✓ / ✕ marks, reasons and remarks. --}}
    <link rel="stylesheet" href="{{ asset('css/operations-review-page.css') }}?v={{ @filemtime(public_path('css/operations-review-page.css')) }}">
@endpush

@section('content')
@php
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $verticalLabel = \App\Models\User::OPERATION_VERTICALS[$task->vertical] ?? \Illuminate\Support\Str::headline((string) $task->vertical);
    $total = collect($rows)->sum(fn ($r) => (float) ($r['sq_ft'] ?? 0));
    $svg = fn ($d) => '<svg viewBox="0 0 24 24" aria-hidden="true">'.$d.'</svg>';
    $iconFile = '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/>';
    $iconDown = '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/>';
    $iconLink = '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>';
    $activeFiles = array_filter($files, fn ($f) => is_array($f) && empty($f['removed_at']));
    $minDeadline = now()->addMinutes(5)->format('Y-m-d\TH:i');
    $maxDeadline = now()->addDays(60)->format('Y-m-d\TH:i');
    $rounds = $remarks->groupBy('review_no');

    // Checklist state for the browser; restored from the last submit when the server returned an error.
    $oldResults = (array) old('results', []);
    $oldReasons = (array) old('reasons', []);
    $oldRemarks = (array) old('remarks', []);
    $init = ['results' => [], 'reasons' => [], 'remarks' => []];
    $jsStages = [];
    foreach ($stages as $key => $def) {
        foreach (array_keys($def['items']) as $item) {
            $v = $oldResults[$key][$item] ?? null;
            // Passed in the last review: kept as Passed and locked; BD checks only the items returned to correction.
            $init['results'][$key][$item] = in_array($item, $carried[$key] ?? [], true) ? 'passed' : (in_array($v, ['passed', 'failed'], true) ? $v : 'not_checked');
        }
        $init['reasons'][$key] = array_values(array_intersect(array_filter((array) ($oldReasons[$key] ?? []), 'is_string'), array_keys($def['reasons'])));
        $init['remarks'][$key] = is_string($oldRemarks[$key] ?? null) ? $oldRemarks[$key] : '';
        $jsStages[$key] = ['label' => $def['label'], 'items' => $def['items'], 'reasons' => $def['reasons'], 'itemReasons' => $def['item_reasons'] ?? []];
    }
    $openModal = $errors->has('deadline') ? 'approve' : null;
    $isRecheck = $carried !== [];
    $requirements = (array) ($task->requirements ?? []);
    $description = trim((string) ($requirements['description'] ?? ''));
    $initialTab = in_array(request('tab'), ['overview', 'review', 'history'], true) ? request('tab') : ($inReview ? 'review' : 'overview');
@endphp
<script>
    /*
     * BD In-house Review checklist: the Operations Job Review checklist. Six stages in a stepper; every item is
     * marked ✓ (passed) or ✕ (failed). A cross adds the item's correction reason, a tick removes it; other reasons
     * of the stage can be added. A stage with a ✕ needs a written remark. Next moves on once every item is marked.
     * On the last stage: Return to Correction (any ✕) or Approve Job (all ✓). The server checks the same rules.
     */
    window.bdInhouseReview = function (stages, init, modal) {
        const keys = Object.keys(stages);
        return {
            stages, keys,
            results: init.results, selected: init.reasons, remarks: init.remarks,
            idx: 0, open: false, touched: false, modal: modal,
            get cur() { return this.keys[this.idx]; },
            items(k) { return Object.keys(this.stages[k].items); },
            checked(k) { return this.items(k).filter((i) => this.results[k][i] !== 'not_checked').length; },
            failed(k) { return this.items(k).filter((i) => this.results[k][i] === 'failed'); },
            remarkMissing(k) { return this.failed(k).length > 0 && (this.remarks[k] || '').trim() === ''; },
            complete(k) { return this.checked(k) === this.items(k).length && !this.remarkMissing(k); },
            state(k) { return !this.complete(k) ? 'open' : (this.failed(k).length ? 'failed' : 'done'); },
            reachable(n) { for (let j = 0; j < n; j++) { if (!this.complete(this.keys[j])) return false; } return true; },
            go(n) { if (this.reachable(n)) { this.idx = n; this.open = false; this.touched = false; window.scrollTo({ top: Math.max(0, this.$root.getBoundingClientRect().top + window.scrollY - 12), behavior: 'smooth' }); } },
            next() { this.touched = true; if (this.complete(this.cur)) this.go(this.idx + 1); },
            set(item, status) {
                const k = this.cur, reason = this.stages[k].itemReasons[item];
                this.results[k] = { ...this.results[k], [item]: status };
                let sel = this.selected[k].filter((r) => !(status === 'passed' && r === reason));
                if (status === 'failed' && reason && !sel.includes(reason)) sel.push(reason);
                this.selected[k] = this.failed(k).length ? this.order(k, sel) : [];
            },
            order(k, sel) { return Object.keys(this.stages[k].reasons).filter((r) => sel.includes(r)); },
            toggle(r) { const k = this.cur; if (!this.failed(k).length) return; const s = this.selected[k]; this.selected[k] = this.order(k, s.includes(r) ? s.filter((x) => x !== r) : [...s, r]); },
            allDone() { return this.keys.every((k) => this.complete(k)); },
            anyFailed() { return this.keys.some((k) => this.failed(k).length > 0); },
            canApprove() { return this.allDone() && !this.anyFailed(); },
            canCorrect() { return this.allDone() && this.anyFailed(); },
            crossed() { return this.keys.flatMap((k) => this.failed(k).map((i) => ({ key: k + i, stage: this.stages[k].label, item: this.stages[k].items[i] }))); },
            blockers() { return this.keys.map((k, n) => ({ n, k, label: this.stages[k].label, failed: this.failed(k).map((i) => this.stages[k].items[i]) })).filter((b) => b.failed.length && b.k !== this.cur); },
        };
    };
</script>

<div class="ihp ihv ihr" x-data="{ tab: @js($initialTab) }">
    @if($errors->any())
        <div class="ihp-flash is-bad" role="alert" data-testid="ihr-error">{{ $errors->first() }}</div>
    @endif

    <a class="ihv-back-link" href="{{ route('bd.inhouse.index') }}">{!! $svg('<path d="m15 18-6-6 6-6"/>') !!}In-house Projects</a>

    <header class="ihv-head" data-testid="ihr-head" data-project="{{ $task->task_id }}">
        <div class="ihv-title">
            <span class="ihv-id">{{ $task->task_id }}</span>
            <h1>{{ $task->task_name }}</h1>
            <div class="ihv-meta">
                @if($inReview)<span class="ihp-st is-pending">Review</span>@else<span class="ihp-st is-approved">{{ $task->status === 'completed' ? 'Moved to Print File' : (\App\Models\DesignTask::INHOUSE_STATUS_LABELS[$task->status] ?? \Illuminate\Support\Str::headline($task->status)) }}</span>@endif
                <span>Designer: <b>{{ $task->designer?->name ?? '—' }}</b></span>
                <span>Vertical: <b>{{ $verticalLabel }}</b></span>
                <span>In-house Sq. Ft.: <b>{{ $task->inhouse_sq_ft !== null ? $num($task->inhouse_sq_ft) : '—' }}</b></span>
                <a href="{{ route('bd.tasks.show', $task) }}">Open task page</a>
            </div>
        </div>
    </header>

    <nav class="ihr-tabs" role="tablist" aria-label="In-house review">
        <button type="button" role="tab" :class="{ 'is-active': tab === 'overview' }" :aria-selected="(tab === 'overview').toString()" @click="tab = 'overview'" data-testid="ihr-tab-overview">Overview</button>
        <button type="button" role="tab" :class="{ 'is-active': tab === 'review' }" :aria-selected="(tab === 'review').toString()" @click="tab = 'review'" data-testid="ihr-tab-review">Review</button>
        <button type="button" role="tab" :class="{ 'is-active': tab === 'history' }" :aria-selected="(tab === 'history').toString()" @click="tab = 'history'" data-testid="ihr-tab-history">History <span class="ihv-count">{{ $history->count() }}</span></button>
    </nav>

    <div x-show="tab === 'review'" @if($initialTab !== 'review') style="display:none" @endif data-testid="ihr-pane-review">
    @unless($inReview)
        <p class="ihp-flash is-ok" role="status">This job is not waiting for your review now. Nothing to check here.</p>
    @endunless

    @if($inReview)
        @if($isRecheck)
            <p class="ihr-recheck" data-testid="ihr-recheck">Correction {{ $remarks->max('review_no') }} resubmitted. Items that passed last time are kept as Passed; check only the items marked &#10005; last time.</p>
        @endif
        <form method="POST" action="{{ route('bd.inhouse.print', $task) }}" class="rv rv-card ihr-review" data-testid="ihr-checklist"
              x-data="bdInhouseReview(@js($jsStages), @js($init), @js($openModal))">
            @csrf
            <div class="rv-card-head">
                <div>
                    <h2>Operational Checklist</h2>
                    <p>Check the Designer's printing files stage by stage. Mark every item &#10003; or &#10005;.</p>
                </div>
            </div>

            {{-- Stepper: current red, completed green, locked grey (as in the Operations Job Review) --}}
            <ol class="rv-stepper" data-testid="ihr-stepper" style="--rv-steps: {{ count($stages) }}">
                @foreach($stages as $key => $def)
                    <li class="rv-step" data-stage="{{ $key }}"
                        :class="{ 'is-active': idx === {{ $loop->index }}, 'is-done': idx !== {{ $loop->index }} && state('{{ $key }}') !== 'open', 'is-open': idx !== {{ $loop->index }} && state('{{ $key }}') === 'open' && reachable({{ $loop->index }}), 'is-locked': !reachable({{ $loop->index }}), 'has-cross': failed('{{ $key }}').length > 0 }">
                        <button type="button" :disabled="!reachable({{ $loop->index }})" @click="go({{ $loop->index }})" :aria-current="idx === {{ $loop->index }} ? 'step' : 'false'" aria-label="Stage {{ $loop->iteration }}: {{ $def['label'] }}">
                            <span class="rv-dot">{{ $loop->iteration }}</span>
                            <span class="rv-step-label">{{ $def['label'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ol>

            @foreach($stages as $key => $def)
                <div class="rv-stage" x-show="cur === '{{ $key }}'" @if(! $loop->first) style="display:none" @endif data-testid="ihr-stage" data-stage-key="{{ $key }}">
                    <div class="rv-stage-head">
                        <div>
                            <p class="rv-eyebrow">Stage {{ $loop->iteration }} of {{ count($stages) }}</p>
                            <h3 class="rv-stage-title">{{ $def['label'] }}</h3>
                        </div>
                        <span class="rv-pill" data-testid="ihr-counter" x-text="checked('{{ $key }}') + ' of {{ count($def['items']) }} checked'">0 of {{ count($def['items']) }} checked</span>
                    </div>

                    <ul class="rv-items" aria-label="Checklist">
                        @foreach($def['items'] as $itemKey => $itemLabel)
                            @php $isCarried = in_array($itemKey, $carried[$key] ?? [], true); @endphp
                            <li class="rv-item {{ $isCarried ? 'is-carried' : '' }}" data-item-row="{{ $itemKey }}" :class="{ 'is-ok': results['{{ $key }}']['{{ $itemKey }}'] === 'passed', 'is-bad': results['{{ $key }}']['{{ $itemKey }}'] === 'failed' }">
                                <span class="rv-item-no">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="rv-item-text" id="ihr-item-{{ $key }}-{{ $itemKey }}">{{ $itemLabel }}@if($isCarried)<small class="rv-carried-tag" data-testid="ihr-carried-item">Passed last round</small>@endif</span>
                                <span class="rv-marks" role="group" aria-labelledby="ihr-item-{{ $key }}-{{ $itemKey }}">
                                    <button type="button" class="rv-mark rv-mark-ok" :class="results['{{ $key }}']['{{ $itemKey }}'] === 'passed' && 'is-on'" :aria-pressed="(results['{{ $key }}']['{{ $itemKey }}'] === 'passed').toString()"
                                            @click="set('{{ $itemKey }}', 'passed')" @disabled($isCarried) data-pass="{{ $itemKey }}" aria-label="Passed" title="Passed"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg></button>
                                    <button type="button" class="rv-mark rv-mark-bad" :class="results['{{ $key }}']['{{ $itemKey }}'] === 'failed' && 'is-on'" :aria-pressed="(results['{{ $key }}']['{{ $itemKey }}'] === 'failed').toString()"
                                            @click="set('{{ $itemKey }}', 'failed')" @disabled($isCarried) data-fail="{{ $itemKey }}" aria-label="Correction required" title="Correction required"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                                </span>
                                <input type="hidden" name="results[{{ $key }}][{{ $itemKey }}]" :value="results['{{ $key }}']['{{ $itemKey }}']">
                            </li>
                        @endforeach
                    </ul>

                    <div class="rv-correction">
                        {{-- Correction reasons: a cross adds its reason; any reason of the stage can be added or removed --}}
                        <div class="rv-field rv-reasons" @click.outside="open = false" @keydown.escape="open = false">
                            <label id="ihrReasons-{{ $key }}">Correction reasons</label>
                            <div class="rv-ms" :class="!failed('{{ $key }}').length && 'is-disabled'" role="button" tabindex="0" @click="if (failed('{{ $key }}').length) open = !open" @keydown.enter.prevent="if (failed('{{ $key }}').length) open = !open"
                                 aria-haspopup="listbox" :aria-expanded="open.toString()" aria-labelledby="ihrReasons-{{ $key }}" data-testid="ihr-reasons">
                                <span class="rv-tags">
                                    <template x-for="r in selected['{{ $key }}']" :key="r">
                                        <span class="rv-tag" :data-reason="r"><span x-text="stages['{{ $key }}'].reasons[r]"></span>
                                            <button type="button" @click.stop="toggle(r)" :aria-label="'Remove ' + stages['{{ $key }}'].reasons[r]">&times;</button>
                                            <input type="hidden" name="reasons[{{ $key }}][]" :value="r"></span>
                                    </template>
                                    <span class="rv-ms-empty" x-show="!selected['{{ $key }}'].length">Select reasons</span>
                                </span>
                                <svg class="rv-caret" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </div>
                            <ul class="rv-ms-list" role="listbox" aria-multiselectable="true" aria-labelledby="ihrReasons-{{ $key }}" x-show="open" style="display:none" data-testid="ihr-reason-list">
                                @foreach($def['reasons'] as $reasonKey => $reasonLabel)
                                    <li role="option" :aria-selected="selected['{{ $key }}'].includes('{{ $reasonKey }}').toString()" :class="{ 'is-selected': selected['{{ $key }}'].includes('{{ $reasonKey }}') }"
                                        @click="toggle('{{ $reasonKey }}')" data-option="{{ $reasonKey }}"><span class="rv-ms-box" aria-hidden="true"></span>{{ $reasonLabel }}</li>
                                @endforeach
                            </ul>
                            <p class="rv-hint" x-show="!failed('{{ $key }}').length">Reasons are added when an item is marked &#10005;.</p>
                        </div>

                        <div class="rv-field rv-remark">
                            <label for="ihr-remark-{{ $key }}">Remarks <span class="ihr-req" x-show="failed('{{ $key }}').length > 0" style="display:none">*</span></label>
                            <textarea id="ihr-remark-{{ $key }}" class="rv-control" rows="3" maxlength="2000" name="remarks[{{ $key }}]" x-model="remarks['{{ $key }}']"
                                      placeholder="Written remark (required when an item is marked &#10005;)" data-testid="ihr-remark"></textarea>
                            <div class="ihr-err" role="alert" x-show="touched && remarkMissing('{{ $key }}')" style="display:none">A written remark is required because an item is marked &#10005;.</div>
                            @error('remarks.'.$key)<div class="ihr-err" role="alert">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <p class="rv-warn" x-show="touched && checked('{{ $key }}') < {{ count($def['items']) }}" style="display:none" data-testid="ihr-next-blocked"
                       x-text="'Mark every item with ✓ or ✕ before moving on (' + ({{ count($def['items']) }} - checked('{{ $key }}')) + ' left).'"></p>

                    @if($loop->last)
                        @foreach(['results', 'checklist', 'correction'] as $errKey)
                            @error($errKey)<div class="ihr-err" role="alert">{{ $message }}</div>@enderror
                        @endforeach
                        <div class="rv-blockers" x-show="blockers().length > 0 && checked('{{ $key }}') === {{ count($def['items']) }}" style="display:none" data-testid="ihr-blockers">
                            <p><b>Approve is not available.</b> These stages have items marked &#10005;:</p>
                            <ul>
                                <template x-for="b in blockers()" :key="b.k">
                                    <li><div><b x-text="'Stage ' + (b.n + 1) + ' · ' + b.label"></b>
                                        <ul><template x-for="f in b.failed" :key="f"><li x-text="'✕ ' + f"></li></template></ul></div>
                                        <button type="button" class="rv-btn rv-btn-ghost" @click="go(b.n)" x-text="'Go to stage ' + (b.n + 1)"></button></li>
                                </template>
                            </ul>
                        </div>
                    @endif

                    <div class="rv-stage-foot">
                        <div>
                            @unless($loop->first)
                                <button type="button" class="rv-btn rv-btn-ghost" @click="go({{ $loop->index - 1 }})" data-testid="ihr-prev">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Previous</button>
                            @endunless
                        </div>
                        <div class="rv-foot-right">
                            @if($loop->last)
                                <button type="button" class="rv-btn rv-btn-outline" :disabled="!canCorrect()" @click="touched = true; if (canCorrect()) modal = 'correction'" data-testid="ihr-return">Return to Correction</button>
                                <button type="button" class="rv-btn rv-btn-red" :disabled="!canApprove()" @click="touched = true; if (canApprove()) modal = 'approve'" data-testid="ihr-approve">
                                    Approve Job<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg></button>
                            @else
                                <button type="button" class="rv-btn rv-btn-red" :class="!complete('{{ $key }}') && 'is-blocked'" :aria-disabled="(!complete('{{ $key }}')).toString()" @click="next()" data-testid="ihr-next">
                                    Next<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach

            {{-- Approve Job: BD sets the Print File Ready deadline; the job goes straight to the Printing Manager. --}}
            <div class="ihp-back" x-show="modal === 'approve'" x-cloak @click.self="modal = null">
                <div class="ihp-modal" role="dialog" aria-modal="true" aria-labelledby="ihrTitle" data-testid="ihr-confirm-dialog">
                    <h2 id="ihrTitle">Approve {{ $task->task_id }} and move it to Print File?</h2>
                    <p>{{ $task->task_name }}</p>
                    <p class="ihp-note">All six stages passed. It goes straight to the Printing Manager's Incoming. The Operations Team does not review it.</p>
                    <label class="ihr-deadline">Print File Ready deadline
                        <input type="datetime-local" name="deadline" value="{{ old('deadline') }}" min="{{ $minDeadline }}" max="{{ $maxDeadline }}" :required="modal === 'approve'" data-testid="ihr-deadline">
                    </label>
                    @error('deadline')<div class="ihr-err" data-testid="ihr-deadline-error">{{ $message }}</div>@enderror
                    <div class="ihp-modal-foot">
                        <button type="button" class="ihp-btn is-ghost" @click="modal = null">Cancel</button>
                        <button type="submit" class="ihp-btn is-ok" data-testid="ihr-confirm">Approve Job</button>
                    </div>
                </div>
            </div>

            {{-- Return to Correction: the crossed items, their reasons and the stage remarks go to the Designer. --}}
            <div class="ihp-back" x-show="modal === 'correction'" x-cloak @click.self="modal = null">
                <div class="ihp-modal" role="dialog" aria-modal="true" aria-labelledby="ihrRwTitle" data-testid="ihr-return-dialog">
                    <h2 id="ihrRwTitle">Return {{ $task->task_id }} to correction?</h2>
                    <p>{{ $task->task_name }}</p>
                    <ul class="ihr-crossed">
                        <template x-for="c in crossed()" :key="c.key"><li><b x-text="c.stage"></b><span x-text="'✕ ' + c.item"></span></li></template>
                    </ul>
                    <p class="ihp-note">The Designer gets the reasons and remarks. The job moves to BD Rework until the Designer fixes the print files and moves it to BD again.</p>
                    <div class="ihp-modal-foot">
                        <button type="button" class="ihp-btn is-ghost" @click="modal = null">Cancel</button>
                        <button type="submit" class="ihp-btn is-bad" formaction="{{ route('bd.inhouse.rework', $task) }}" formnovalidate data-testid="ihr-return-confirm">Return to Correction</button>
                    </div>
                </div>
            </div>
        </form>
    @endif
    </div>

    <div x-show="tab === 'overview'" @if($initialTab !== 'overview') style="display:none" @endif data-testid="ihr-pane-overview">
    <section class="ihv-card ihr-info" data-testid="ihr-job-details">
        <h2>Job Details</h2>
        <dl class="ihr-dl">
            <div><dt>Task ID</dt><dd>{{ $task->task_id }}</dd></div>
            <div><dt>Category</dt><dd><span class="ihr-inhouse">In-house</span></dd></div>
            <div><dt>Vertical</dt><dd>{{ $verticalLabel }}</dd></div>
            <div><dt>Task Nature</dt><dd>{{ \Illuminate\Support\Str::headline((string) $task->task_nature) }}</dd></div>
            <div><dt>In-house Sq. Ft.</dt><dd>{{ $task->inhouse_sq_ft !== null ? $num($task->inhouse_sq_ft) : '—' }}</dd></div>
            <div><dt>Priority</dt><dd>{{ ucfirst((string) $task->priority) }}</dd></div>
            <div><dt>Due</dt><dd>{{ $task->due_at?->format('d M Y, h:i A') ?? '—' }}</dd></div>
            <div><dt>Creatives</dt><dd>{{ $task->total_creatives ?? '—' }}</dd></div>
            <div><dt>Designer</dt><dd>{{ $task->designer?->name ?? '—' }}</dd></div>
            <div><dt>Created by</dt><dd>{{ $task->assigner?->name ?? '—' }}</dd></div>
            <div><dt>Print Sq. Ft.</dt><dd>{{ $num($total) }}</dd></div>
            @if($task->flex_ready_deadline_at)<div><dt>Print File Ready</dt><dd>{{ $task->flex_ready_deadline_at->format('d M Y, h:i A') }}</dd></div>@endif
        </dl>
        @if($description !== '')<p class="ihr-desc"><b>Description</b>{{ $description }}</p>@endif
    </section>

    <div class="ihv-grid">
        <div class="ihv-main">
            <section class="ihv-card" data-testid="ihr-files">
                <h2>Printing Files <span class="ihv-count">{{ count($activeFiles) }}</span></h2>
                @forelse($activeFiles as $i => $file)
                    <div class="ihv-file" data-testid="ihr-file">
                        <span class="ihv-file-ico">{!! $svg($iconFile) !!}<i>{{ strtoupper(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION) ?: 'FILE') }}</i></span>
                        <span class="ihv-file-name" title="{{ $file['name'] ?? '' }}">{{ $file['name'] ?? basename((string) ($file['path'] ?? '')) }}</span>
                        <a class="ihp-btn is-ghost is-link" href="{{ route('bd.inhouse.file', [$task, $i]) }}">{!! $svg($iconDown) !!}Download</a>
                    </div>
                @empty
                    <p class="ihv-muted">No printing files.</p>
                @endforelse
                @if($links !== [])
                    <div class="ihr-links">
                        @foreach($links as $link)
                            @php $url = is_array($link) ? ($link['url'] ?? '') : (string) $link; @endphp
                            <a href="{{ $url }}" target="_blank" rel="noopener noreferrer">{!! $svg($iconLink) !!}{{ \Illuminate\Support\Str::limit($url, 70) }}</a>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="ihv-card" data-testid="ihr-details">
                <h2>Print Details <span class="ihv-count">{{ count($rows) }}</span></h2>
                @if($rows === [])
                    <p class="ihv-muted">No Print Details.</p>
                @else
                    <div class="ihp-table-wrap">
                        <table class="ihp-table ihr-table">
                            <thead><tr><th>S.No</th><th>File Name</th><th>Print Type</th><th class="is-num">Size (in)</th><th class="is-num">Sq. Ft.</th></tr></thead>
                            <tbody>
                                @foreach($rows as $row)
                                    <tr>
                                        <td data-label="S.No">{{ $row['sno'] ?? $loop->iteration }}</td>
                                        <td data-label="File Name">{{ $row['file_name'] ?? '—' }}</td>
                                        <td data-label="Print Type">{{ $row['print_type'] ?? '—' }}</td>
                                        <td data-label="Size (in)" class="is-num">{{ $num($row['width'] ?? 0) }} &times; {{ $num($row['height'] ?? 0) }}</td>
                                        <td data-label="Sq. Ft." class="is-num">{{ $num($row['sq_ft'] ?? 0) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr><th colspan="4">Total</th><th class="is-num" data-testid="ihr-total">{{ $num($total) }}</th></tr></tfoot>
                        </table>
                    </div>
                @endif
            </section>
        </div>

        <aside class="ihv-side">
            <section class="ihv-card" data-testid="ihr-corrections">
                <h2>Correction History <span class="ihv-count">{{ $rounds->count() }}</span></h2>
                @forelse($rounds as $no => $items)
                    <div class="ihr-round" data-testid="ihr-round">
                        <div class="ihr-round-head">
                            <b>Correction {{ $no }}</b>
                            <span>{{ $items->first()->creator?->name ?? 'BD' }} · {{ $items->first()->created_at?->format('d M Y, h:i A') }}</span>
                            @if($items->every(fn ($i) => $i->resolved_at))<span class="ihp-st is-approved">Resubmitted</span>@else<span class="ihp-st is-pending">With Designer</span>@endif
                        </div>
                        @foreach($items->groupBy('stage_key') as $stageKey => $stageItems)
                            <div class="ihr-remark">
                                <div class="ihr-remark-item">{{ \App\Support\Operations\ReviewChecklist::stageLabel($stageKey) }}</div>
                                @foreach($stageItems as $item)
                                    <div class="ihr-remark-line">&#10005; {{ $item->item_label }} <small class="ihr-reason">{{ $item->issue }}</small></div>
                                @endforeach
                                <div class="ihr-remark-line"><span>Remarks</span>{{ $stageItems->first()->instruction }}</div>
                            </div>
                        @endforeach
                    </div>
                @empty
                    <p class="ihv-muted">No corrections yet.</p>
                @endforelse
            </section>
        </aside>
    </div>
    </div>

    <div x-show="tab === 'history'" @if($initialTab !== 'history') style="display:none" @endif data-testid="ihr-pane-history">
        <section class="ihv-card" data-testid="ihr-history">
            <h2>History</h2>
            @include('partials.inhouse-history', ['history' => $history, 'rounds' => $remarks->sortBy('id')->groupBy('review_no')])
        </section>
    </div>
</div>
@endsection
