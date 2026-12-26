@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $stageKeys = array_keys($stageDefinitions);
    $stageIndex = array_search($stage, $stageKeys, true);
    $prevStage = $stageKeys[$stageIndex - 1] ?? null;
    $nextStage = $stageKeys[$stageIndex + 1] ?? null;
    $savedStage = $stages->get($stage);
    $definition = $stageDefinitions[$stage];
    $stageTotal = count($stageKeys);
    $opsStage = $task->operationsStage();
    $inHouse = $task->printing_method === 'in_house';
    $isOutsource = $task->printing_method === 'outsource';
    $failedSummary = collect($summary)->filter(fn ($s) => $s['issues'] !== []);
    $outsourceKeys = ['outsource_reason', 'media_type', 'square_feet', 'zoho_url', 'vendor_name', 'vendor_contact', 'vendor_address', 'zoho_po_document', 'vendor_attachments', 'printing_file', 'outPoDocument', 'outVendorFiles', 'outPrintingFile'];
    $hasOutsourceError = collect($outsourceKeys)->contains(fn ($k) => $errors->has($k) || $errors->has($k.'.*'));
    $initialModal = match (true) {
        $errors->has('holdReason') => 'hold',
        $errors->has('reworkDeadline') => $editable ? 'return' : null,
        $hasOutsourceError, $errors->has('flexDeadline'), $errors->has('printingMethod') => $isOpen ? 'approve' : null,
        default => null,
    };
    $showWorkspace = $cycle && $cycleStatus !== \App\Models\OperationsReviewCycle::STATUS_PENDING;
    $hasCorrections = $previousCorrections->isNotEmpty();
    $deadlineText = $task->flex_ready_deadline_at?->format('d M Y, g:i a');
    $sqFt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ','), '0'), '.');

    // Designer submission: the overview fields, grouped as on the review screen.
    $all = $job + $design + $delivery;
    $group = fn (array $labels) => collect($labels)->mapWithKeys(fn ($label, $key) => [$label => $all[$key] ?? null])->filter(fn ($v) => $v !== null && $v !== '')->all();
    $clientFields = $group(['Client Name' => 'Client Name', 'Vertical' => 'Vertical', 'Project Number' => 'Zoho Project Number', 'Designer Name' => 'Designer Name', 'Dealer Name' => 'Dealer Name', 'Contact Person' => 'Contact Person', 'Contact Number' => 'Contact Number', 'Job Date' => 'Job Date', 'Submission Date' => 'Submission Date', 'Design Deadline' => 'Design Deadline']);
    $mediaFields = $group(['Media Type' => 'Media Type', 'Print Type' => 'Print Type', 'Material Details' => 'Material Details', 'Colour Details' => 'Colour Details', 'Width' => 'Width', 'Height' => 'Height', 'Total Square Feet' => 'Square Feet', 'Quantity' => 'Quantity', 'Design Specifications' => 'Design Specifications']);
    $campaignFields = $group(['Campaign Date' => 'Campaign Date', 'Design Description' => 'Creative', 'Delivery Location' => 'Delivery Location', 'Delivery Address' => 'Delivery Address', 'Operations Team' => 'Operations Team', 'Special Instructions' => 'Special Instructions', 'Reference Information' => 'Reference Information']);
    $fileType = fn (array $f) => ! empty($f['link']) ? 'LINK' : (strtoupper(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION)) ?: 'FILE');
    // History tab: milestones only (each single mark and "stage started" stays in the log and the API).
    $timeline = collect($history)->flatMap(fn ($g) => $g['entries'])->reject(fn ($e) => in_array($e['event'] ?? null, ['item_marked', 'stage_started'], true))->values();
    // History grouping: each entry's activity group and who did it, for the filter chips (filtered in the browser).
    $whoOf = fn ($e) => match (true) { ($e['role'] ?? null) === 'designer' => 'designer', in_array($e['role'] ?? null, ['operations', 'operations_head'], true) => 'operations', default => 'other' };
    $historyRounds = $timeline->groupBy('cycle_no')->map(fn ($entries, $cycle) => ['cycle' => (int) $cycle, 'label' => \App\Models\OperationsReviewCycle::labelFor(max(0, (int) $cycle - 1)), 'entries' => $entries])->values();
    $historyItems = $timeline->map(fn ($e) => [$e['group'] ?? 'review', $whoOf($e), (int) $e['cycle_no']])->values();
    $historyGroups = collect(\App\Models\OperationsActivityLog::GROUPS)->filter(fn ($label, $key) => $historyItems->contains(fn ($i) => $i[0] === $key));
@endphp
<div class="opsr-root jr rv ops-glass"
     x-data="opsReview(@js($tab), @js($initialModal), @js($showWorkspace ? 'review' : 'details'))"
     @ops-open-tab.window="showTab($event.detail.tab)"
     @ops-open-modal.window="modal = $event.detail.modal"
     @ops-close-modal.window="modal = null"
     @review-clean.window="dirty = false"
     @review-saved.window="saved($event.detail.stage, $event.detail.ok)">

    <a class="rv-back" href="{{ route('operations.submissions.index') }}" data-testid="opsr-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Back to Submission Job
    </a>
    <header class="rv-head">
        <h1 class="rv-title">Operational Job Review</h1>
        <p class="rv-sub">Verify the submitted printing file against the BD requirements.</p>
    </header>

    {{-- Job information: identification, then the production setup once the review has started --}}
    <section class="rv-card rv-info" aria-label="Job information">
        <div class="rv-info-top">
        <dl class="rv-info-row" aria-label="Job identification">
            <div><dt>Task ID</dt><dd data-testid="opsr-job-id">{{ $task->task_id }}</dd></div>
            <div><dt>Print ID</dt><dd data-testid="opsr-print-id">{{ $printId }}</dd></div>
            <div><dt>Zoho Project Number</dt><dd data-testid="opsr-zoho">{{ $task->zoho_project_number ?: $dash }}</dd></div>
            <div><dt>Client Name</dt><dd>{{ $task->party_name ?: $dash }}</dd></div>
            <div><dt>Current Job Status</dt><dd><span class="rv-status rv-status-{{ $badge['tone'] }}" data-testid="opsr-status">{{ $badge['label'] }}</span></dd></div>
        </dl>
        @if($canHold && ! $onHold && ! $task->head_control)
            <button type="button" class="rv-btn rv-btn-red rv-hold-btn" @click="modal = 'hold'" data-testid="opsr-hold"><svg class="og-btn-ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/></svg>Put on Hold</button>
        @endif
        </div>
        @if($task->printing_method)
            <dl class="rv-info-row rv-info-setup" aria-label="Production details">
                <div><dt>Production Method</dt><dd data-testid="opsr-method">{{ $task->printingMethodLabel() }}</dd></div>
                @if($inHouse)
                    <div class="rv-wide"><dt>Flex Ready Deadline</dt><dd data-testid="opsr-deadline">{{ $deadlineText ?? $dash }}</dd></div>
                @elseif($outsourceJob)
                    <div><dt>Outsourcing Reason</dt><dd>{{ $outsourceJob->reasonLabel() }}</dd></div>
                    <div><dt>Media Type</dt><dd>{{ $outsourceJob->mediaTypeLabel() ?: $dash }}</dd></div>
                    <div><dt>Square Feet</dt><dd>{{ $sqFt($outsourceJob->square_feet) }} sq ft</dd></div>
                    @if($outsourceJob->vendor_name)<div><dt>Vendor</dt><dd data-testid="opsr-vendor">{{ $outsourceJob->vendor_name }}@if($outsourceJob->vendor_contact) &middot; {{ $outsourceJob->vendor_contact }}@endif</dd></div>@endif
                    <div><dt>Zoho PO</dt><dd>@if($outsourceJob->zoho_url)<a href="{{ $outsourceJob->zoho_url }}" target="_blank" rel="noopener noreferrer">Open PO</a>@else{{ $dash }}@endif</dd></div>
                @endif
            </dl>
        @endif
        @if($deadlineHistory->count() > 1)
            <details class="rv-deadline-log"><summary>Deadline history</summary>
                <ul>@foreach($deadlineHistory as $h)<li>{{ $h->deadline_at->format('d M Y, g:i a') }} &middot; {{ $h->changer?->name }} &middot; {{ $h->created_at->format('d M Y, g:i a') }}@if($h->reason) &middot; {{ $h->reason }}@endif</li>@endforeach</ul>
            </details>
        @endif
    </section>

    @unless($canReview)
        <div class="opsr-readonly" data-testid="opsr-readonly">Read-only view. Reviews are carried out by the Operations team of this vertical.</div>
    @endunless

    {{-- Outcome / state banners --}}
    @if($onHold)
        <div class="rv-banner is-hold" data-testid="opsr-hold-banner">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 6v12M15 6v12"/></svg></span>
            <div class="rv-banner-text"><b>Job on Hold</b>
                <p>Paused{{ $task->operations_held_at ? ' on '.$task->operations_held_at->format('d M Y, g:i a') : '' }}{{ $heldBy ? ' by '.$heldBy->name : '' }}. The reason is in History. The review continues after Resume.</p>
                @error('review')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror</div>
            @if($canReview)
                <button type="button" class="rv-btn rv-btn-red" wire:click="resumeJob" wire:loading.attr="disabled" wire:target="resumeJob" data-testid="opsr-resume">Resume</button>
            @endif
        </div>
    @endif
    @if($opsStage === 'approved')
        @php $approvedBy = $cycle?->verifier?->name; @endphp
        <div class="rv-banner is-ok" data-testid="opsr-approved">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></svg></span>
            <div class="rv-banner-text"><b>Job approved</b>
                <p>Moved to Approved Job &rarr; {{ $isOutsource ? 'Outsource Printing' : 'In-house Printing' }}. Approved by {{ $approvedBy ?? $dash }} on {{ $cycle?->verified_at?->format('d M Y, g:i a') ?? $dash }}.@if($cycle?->approved_version) Approved file: Version {{ $cycle->approved_version }}.@endif</p></div>
            <a class="rv-link" href="{{ route('operations.submissions.index') }}">Return to Submission Job <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        </div>
    @elseif($opsStage === 'outsource_details_pending')
        <div class="rv-banner is-info" data-testid="opsr-outsource-pending-details">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 8v5M12 16h.01"/><circle cx="12" cy="12" r="9"/></svg></span>
            <div class="rv-banner-text"><b>Operational verification completed</b>
                <p>This job was verified before outsource details moved to Start Review. Complete the outsource details to create the outsource task.</p></div>
            <a class="rv-link" href="{{ route('operations.outsource.edit', $task->task_id) }}" data-testid="opsr-outsource-link">{{ $canReview ? 'Continue to Outsource Details' : 'View Outsource Details' }} <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        </div>
    @elseif($opsStage === 'outsource_pending')
        <div class="rv-banner is-ok" data-testid="opsr-outsource-done">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></svg></span>
            <div class="rv-banner-text"><b>Job approved</b>
                <p>Moved to Approved Job &rarr; Outsource Printing. The outsource details were confirmed and the task was sent to the Printing Head.</p></div>
            <a class="rv-link" href="{{ route('operations.submissions.index') }}">Return to Submission Job <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        </div>
    @elseif($correctionRequested)
        <div class="rv-banner is-bad" data-testid="opsr-correction-sent">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 3-6.2M4 4v5h5"/></svg></span>
            <div class="rv-banner-text"><b>Marked for correction &middot; Rework {{ (int) $cycle->rework_no + 1 }}</b>
                <p>Sent to {{ $task->designer?->name ?? 'the Designer' }} on {{ $cycle->correction_requested_at?->format('d M Y, g:i a') }}. The review continues when the Designer resubmits.</p></div>
            <a class="rv-link" href="{{ route('operations.rework.index') }}">Open Rework <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        </div>
    @elseif($cycle && $cycleStatus === \App\Models\OperationsReviewCycle::STATUS_PENDING && $cycle->rework_no > 0)
        <div class="rv-banner is-info" data-testid="opsr-resubmitted">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 12a8 8 0 1 1-3-6.2M20 4v5h-5"/></svg></span>
            <div class="rv-banner-text"><b>Resubmitted &middot; {{ $cycle->label() }}</b>
                <p>The Designer resubmitted the corrected files. Items that passed last time are kept; only the items marked ✗ last time are checked again. Earlier corrections are in Rework Details.</p></div>
            @if($canStart)<button type="button" class="rv-btn rv-btn-red" wire:click="startReview" @click="pane = 'review'" wire:loading.attr="disabled" wire:target="startReview" data-testid="opsr-start-rework">Start Review &middot; {{ $cycle->label() }}</button>@endif
        </div>
    @endif

    @if($task->head_control)
        {{-- Operations Head Hold / Reject: every review action is refused until the Head releases it (a rejected job never continues). --}}
        <div class="rv-banner is-hold" role="status" data-testid="opsr-head-control">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M10 9v6M14 9v6"/></svg></span>
            <div class="rv-banner-text"><b>{{ $task->isRejectedByHead() ? 'Rejected by the Operations Head' : 'On Hold by the Operations Head' }}</b>
                <p>Reason: {{ $task->head_control_reason }}. {{ $task->isRejectedByHead() ? 'This job will not continue.' : 'Review actions are paused until the Operations Head releases this job.' }}</p></div>
        </div>
    @endif

    <div class="rv-tabbar">
        <div class="rv-tabs" role="tablist" aria-label="Job review sections">
            <button type="button" role="tab" id="opsr-tab-overview" :aria-selected="(tab === 'overview' && pane === 'details').toString()" :class="{ 'is-active': tab === 'overview' && pane === 'details' }" @click="showTab('overview'); pane = 'details'" data-testid="opsr-tab-overview"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/></svg>Overview</button>
            @if($showWorkspace)
                <button type="button" role="tab" id="opsr-tab-review" :aria-selected="(tab === 'overview' && pane === 'review').toString()" :class="{ 'is-active': tab === 'overview' && pane === 'review' }" @click="showTab('overview'); pane = 'review'" data-testid="opsr-tab-review"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><rect width="8" height="4" x="8" y="2" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/></svg>Review</button>
            @endif
            <button type="button" role="tab" id="opsr-tab-history" :aria-selected="tab === 'history'" :class="{ 'is-active': tab === 'history' }" @click="showTab('history')" data-testid="opsr-tab-history"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg>History</button>
            @if($hasCorrections)
                <button type="button" role="tab" id="opsr-tab-rework" :aria-selected="tab === 'rework'" :class="{ 'is-active': tab === 'rework' }" @click="showTab('rework')" data-testid="opsr-tab-rework"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 0 0-14.7-4.3L3 9"/><path d="M3 4v5h5"/><path d="M4 13a8 8 0 0 0 14.7 4.3L21 15"/><path d="M21 20v-5h-5"/></svg>Rework Details</button>
            @endif
        </div>
    </div>

    {{-- ============================================================ OVERVIEW (+ operational checklist) --}}
    <section class="opsr-tabpanel" role="tabpanel" aria-labelledby="opsr-tab-overview" x-show="tab === 'overview'" @if($tab !== 'overview') style="display:none" @endif data-testid="opsr-overview">
        @error('review')@unless($onHold)<div class="opsr-error" role="alert">{{ $message }}</div>@endunless @enderror

        @if($resubmission)
            @include('livewire.operations.partials.resubmitted-files')
        @endif

        @if($showWorkspace)
            @php
                $reasonMap = collect($itemReasons)->mapWithKeys(fn ($r, $rk) => [$r['item'] => $rk])->all();
                $failedNow = collect($results)->filter(fn ($s) => $s === 'failed')->count();
                $isLast = $nextStage === null;
            @endphp
            <section class="rv-card rv-checklist" aria-label="Operational checklist" x-show="pane === 'review'">
                <header class="rv-card-head">
                    <h2>Operational checklist</h2>
                    <button type="button" class="rv-link" @click="pane = 'details'; window.scrollTo({ top: 0, behavior: 'smooth' })" data-testid="opsr-view-overview">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h6"/></svg>
                        <span>View submitted overview</span>
                    </button>
                </header>

                {{-- Stepper: current red, completed green, locked grey --}}
                <ol class="rv-stepper" data-testid="opsr-stepper" style="--rv-steps: {{ $stageTotal }}">
                    @foreach($stageDefinitions as $key => $def)
                        @php
                            $p = $progress[$key];
                            $completed = in_array($p['state'], ['done', 'failed'], true);
                            $state = $key === $stage ? 'active' : ($completed ? 'done' : ($p['reachable'] ? 'open' : 'locked'));
                        @endphp
                        <li class="rv-step is-{{ $state }} {{ $p['state'] === 'failed' ? 'has-cross' : '' }}" data-stage="{{ $key }}" data-state="{{ $p['state'] }}">
                            <button type="button" @disabled(! $p['reachable']) @if($key !== $stage && $p['reachable']) @click="guard(() => $wire.openStage('{{ $key }}'))" @endif
                                    aria-current="{{ $key === $stage ? 'step' : 'false' }}" aria-label="Stage {{ $loop->iteration }}: {{ $def['label'] }}{{ $p['reachable'] ? ($completed ? ' (completed)' : '') : ' (locked)' }}">
                                <span class="rv-dot">{{ $loop->iteration }}</span>
                                <span class="rv-step-label">{{ $def['label'] }}</span>
                            </button>
                        </li>
                    @endforeach
                </ol>

                <div class="rv-stage" wire:loading.class="is-switching" wire:target="saveAndNext,openStage,finalAction" wire:key="stage-{{ $stage }}-{{ $cycle->id }}" data-testid="opsr-stage" data-stage-key="{{ $stage }}"
                     x-data="opsStage(@js($results), @js($reasonMap), @js($stageReasons), @js($reasons), @js($remark), @js($editable), @js($othersVerified), @js($othersFailed))">
                    <div class="rv-stage-head">
                        <div>
                            <p class="rv-eyebrow">Stage {{ $stageIndex + 1 }} of {{ $stageTotal }}</p>
                            <h3 class="rv-stage-title">{{ $definition['label'] }}</h3>
                        </div>
                        <span class="rv-pill" data-testid="opsr-counter" x-text="checkedCount() + ' of ' + total() + ' checked'">{{ collect($results)->reject(fn ($s) => $s === 'not_checked')->count() }} of {{ count($results) }} checked</span>
                    </div>
                    @php $checkedNow = collect($results)->reject(fn ($s) => $s === 'not_checked')->count(); @endphp
                    {{-- Progress of this stage: share of items marked, and how many passed / need correction --}}
                    <div class="rv-progress" data-testid="opsr-progress">
                        <span class="rv-progress-bar" aria-hidden="true"><i :style="'width:' + Math.round(checkedCount() / Math.max(total(), 1) * 100) + '%'" style="width: {{ count($results) ? round($checkedNow / count($results) * 100) : 0 }}%"></i></span>
                        <span class="rv-progress-legend">
                            <span class="is-ok"><b x-text="checkedCount() - failedCount()">{{ collect($results)->filter(fn ($s) => $s === 'passed')->count() }}</b> passed</span>
                            <span class="is-bad"><b x-text="failedCount()">{{ $failedNow }}</b> need correction</span>
                            <span class="is-left"><b x-text="total() - checkedCount()">{{ count($results) - $checkedNow }}</b> left to check</span>
                        </span>
                    </div>

                    <ul class="rv-items" aria-label="Checklist">
                        @php $carriedHere = $carried[$stage] ?? []; @endphp
                        @if($carriedHere !== [] && count($carriedHere) < count($definition['items']))
                            <li class="rv-carried-note" data-testid="opsr-carried-note">Rework: {{ count($carriedHere) }} of {{ count($definition['items']) }} items passed last round and are kept. Check only the items marked ✗ last time.</li>
                        @endif
                        @foreach($definition['items'] as $itemKey => $itemLabel)
                            @php $isCarried = in_array($itemKey, $carriedHere, true); @endphp
                            <li class="rv-item {{ $isCarried ? 'is-carried' : '' }}" data-item-row="{{ $itemKey }}" data-status="{{ $results[$itemKey] }}" :data-status="results['{{ $itemKey }}']"
                                :class="{ 'is-ok': results['{{ $itemKey }}'] === 'passed', 'is-bad': results['{{ $itemKey }}'] === 'failed' }">
                                <span class="rv-item-no">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="rv-item-text" id="item-{{ $stage }}-{{ $itemKey }}">{{ $itemLabel }}@if($isCarried)<small class="rv-carried-tag" data-testid="opsr-carried-item">Passed last round</small>@endif</span>
                                <span class="rv-marks" role="group" aria-labelledby="item-{{ $stage }}-{{ $itemKey }}">
                                    <button type="button" class="rv-mark rv-mark-ok" :class="results['{{ $itemKey }}'] === 'passed' && 'is-on'" :aria-pressed="(results['{{ $itemKey }}'] === 'passed').toString()" aria-pressed="{{ $results[$itemKey] === 'passed' ? 'true' : 'false' }}"
                                            @click="set('{{ $itemKey }}', 'passed')" @disabled(! $editable || $isCarried) data-pass="{{ $itemKey }}" aria-label="Passed" title="Passed"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg></button>
                                    <button type="button" class="rv-mark rv-mark-bad" :class="results['{{ $itemKey }}'] === 'failed' && 'is-on'" :aria-pressed="(results['{{ $itemKey }}'] === 'failed').toString()" aria-pressed="{{ $results[$itemKey] === 'failed' ? 'true' : 'false' }}"
                                            @click="set('{{ $itemKey }}', 'failed')" @disabled(! $editable || $isCarried) data-fail="{{ $itemKey }}" aria-label="Correction required" title="Correction required"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    @error('results')<div class="opsr-error" role="alert" data-testid="opsr-results-error">{{ $message }}</div>@enderror
                    @error('item')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror

                    <div class="rv-correction" :class="failedCount() > 0 && 'is-needed'">
                        <p class="rv-correction-title"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg><span x-text="failedCount() > 0 ? 'Correction details: required because ' + failedCount() + (failedCount() === 1 ? ' item is' : ' items are') + ' marked ✕' : 'Correction details: needed only when an item is marked ✕'">Correction details: needed only when an item is marked &#10005;</span></p>
                        {{-- Correction reasons: a cross adds its reason; any reason can be added or removed --}}
                        <div class="rv-field rv-reasons" @click.outside="open = false" @keydown.escape="open = false">
                            <label id="reasonsLabel-{{ $stage }}">Correction reasons</label>
                            <div class="rv-ms" :class="!failedCount() && 'is-disabled'" role="button" tabindex="0" @click="if (failedCount() && editable) open = !open" @keydown.enter.prevent="if (failedCount() && editable) open = !open"
                                 aria-haspopup="listbox" :aria-expanded="open.toString()" aria-labelledby="reasonsLabel-{{ $stage }}" data-testid="opsr-reasons">
                                <span class="rv-tags">
                                    <template x-for="key in selected" :key="key">
                                        <span class="rv-tag" :data-reason="key"><span x-text="reasonLabels[key]"></span>
                                            <button type="button" x-show="editable" @click.stop="toggle(key)" :aria-label="'Remove ' + reasonLabels[key]">&times;</button></span>
                                    </template>
                                    <span class="rv-ms-empty" x-show="!selected.length">Select reasons</span>
                                </span>
                                <svg class="rv-caret" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </div>
                            <ul class="rv-ms-list" role="listbox" aria-multiselectable="true" aria-labelledby="reasonsLabel-{{ $stage }}" x-show="open" style="display:none" data-testid="opsr-reason-list">
                                @foreach($stageReasons as $reasonKey => $reasonLabel)
                                    <li role="option" :aria-selected="selected.includes('{{ $reasonKey }}').toString()" :class="{ 'is-selected': selected.includes('{{ $reasonKey }}') }"
                                        @click="toggle('{{ $reasonKey }}')" data-option="{{ $reasonKey }}"><span class="rv-ms-box" aria-hidden="true"></span>{{ $reasonLabel }}</li>
                                @endforeach
                            </ul>
                            <p class="rv-hint" x-show="!failedCount()">Reasons are added when an item is marked &#10005;.</p>
                            @error('reasons')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                        </div>

                        <div class="rv-field rv-remark">
                            <label for="remark-{{ $stage }}">Remarks <span class="opsr-req-mark" x-show="failedCount() > 0" @if($failedNow === 0) style="display:none" @endif>*</span></label>
                            <textarea id="remark-{{ $stage }}" class="rv-control" rows="3" maxlength="2000" wire:model.live.debounce.700ms="remark"
                                      @input="remark = $event.target.value" placeholder="Written remark (required when an item is marked &#10005;)" @disabled(! $editable) data-testid="opsr-remark"></textarea>
                            <div class="opsr-error" role="alert" x-show="touched && remarkMissing()" style="display:none">A written remark is required because an item is marked &#10005;. A voice note cannot replace it.</div>
                            @error('remark')<div class="opsr-error" role="alert" data-testid="opsr-remark-error">{{ $message }}</div>@enderror

                            {{-- Voice note (optional): record, stop, play / pause, duration, delete, re-record --}}
                            <div class="rv-voice" x-data="opsVoice(@js($savedVoice ? route('operations.submissions.stage-voice', [$task->task_id, $savedVoice]) : null), @js($editable))" data-testid="opsr-voice">
                                <div class="wa-voice" :class="{ 'is-rec': recording }">
                                    <template x-if="recording">
                                        <div class="wa-row">
                                            <span class="wa-rec-dot" aria-hidden="true"></span>
                                            <span class="wa-time" x-text="fmt(secs)" aria-live="polite"></span>
                                            <span class="wa-hint">Recording&hellip;</span>
                                            <button type="button" class="wa-btn wa-stop" @click="stop()" aria-label="Stop recording" data-testid="opsr-voice-stop"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="1.5"/></svg></button>
                                        </div>
                                    </template>
                                    <template x-if="!recording && src">
                                        <div class="wa-row">
                                            <button type="button" class="wa-btn wa-play" @click="toggle()" :aria-label="playing ? 'Pause' : 'Play'" data-testid="opsr-voice-play">
                                                <svg x-show="!playing" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
                                                <svg x-show="playing" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5h4v14H7zM13 5h4v14h-4z"/></svg>
                                            </button>
                                            <span class="wa-track" @click="seek($event)"><i :style="'width:' + pct() + '%'"></i></span>
                                            <span class="wa-time" x-text="fmt(pos) + ' / ' + fmt(dur)"></span>
                                            <template x-if="editable">
                                                <span class="wa-actions">
                                                    <button type="button" class="wa-btn wa-del" @click="remove()" aria-label="Delete voice note" data-testid="opsr-voice-delete"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg></button>
                                                    <button type="button" class="wa-btn wa-mic-sm" @click="start()" :disabled="uploading" aria-label="Record again" data-testid="opsr-voice-rerecord"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg></button>
                                                </span>
                                            </template>
                                        </div>
                                    </template>
                                    <template x-if="!recording && !src">
                                        <div class="wa-row rv-voice-idle">
                                            @if($editable)
                                                <button type="button" class="rv-voice-btn" @click="start()" :disabled="uploading || !failedCount()" aria-label="Record voice note (optional)" data-testid="opsr-mic">
                                                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>
                                                    <span x-text="uploading ? 'Saving voice note…' : (!failedCount() ? 'Voice note: mark an item ✕ first' : (canRecord() ? 'Record voice note (optional)' : 'Add voice note (optional)'))">Record voice note (optional)</span>
                                                </button>
                                            @else
                                                <span class="wa-hint">No voice note</span>
                                            @endif
                                        </div>
                                    </template>
                                </div>
                                @if($editable)
                                    <input type="file" accept="audio/*,.webm,.weba,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav" capture x-ref="voiceFile" @change="attach($event)" hidden data-testid="opsr-voice-file">
                                @endif
                                <p class="opsr-error" x-show="error" x-text="error" style="display:none"></p>
                                @error('voice')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                @error('stageVoice')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                @if($legacyVoices !== [])
                                    <div class="rv-legacy-voices">
                                        <p class="rv-hint">Voice remarks recorded per item earlier:</p>
                                        @foreach($legacyVoices as $legacyItem => $legacyId)
                                            <div><small>{{ rtrim($definition['items'][$legacyItem] ?? $legacyItem, '.') }}</small>
                                                <audio controls preload="metadata" src="{{ route('operations.submissions.voice', [$task->task_id, $legacyId]) }}"></audio></div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>

                    <p class="rv-warn" x-show="touched && checkedCount() < total()" style="display:none" data-testid="opsr-next-blocked"
                       x-text="'Mark every item with ✓ or ✕ before moving on (' + (total() - checkedCount()) + ' left).'"></p>
                    @error('stage')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    @error('correction')<div class="opsr-error" role="alert" data-testid="opsr-correction-error">{{ $message }}</div>@enderror
                    @if($errors->has('verification'))
                        <div class="opsr-error" role="alert" data-testid="opsr-verification-error">@foreach($errors->get('verification') as $line)<div>{{ $line }}</div>@endforeach</div>
                    @endif

                    @if($savedStage && in_array($savedStatus, ['verified', 'correction_required'], true))
                        <p class="rv-saved">Saved by {{ $savedStage->reviewer?->name ?? $dash }} on {{ $savedStage->saved_at?->format('d M Y, g:i a') }}</p>
                    @endif

                    @if($isLast && $editable && ! $approval['ok'])
                        @php $crossed = collect($approval['stages'])->filter(fn ($b) => $b['failed'] !== [] && $b['key'] !== $stage); @endphp
                        @if($crossed->isNotEmpty())
                            <div class="rv-blockers" data-testid="opsr-blockers">
                                <p><b>Approve is not available.</b> These stages have items marked &#10005;:</p>
                                <ul>
                                    @foreach($crossed as $blocker)
                                        <li data-blocker="{{ $blocker['key'] }}"><div><b>Stage {{ $blocker['number'] }} &middot; {{ $blocker['label'] }}</b>
                                            <ul>@foreach($blocker['failed'] as $f)<li>&#10005; {{ $f['label'] }} &mdash; <span>{{ $f['reason'] }}</span></li>@endforeach</ul></div>
                                            <button type="button" class="rv-btn rv-btn-ghost" @click="guard(() => $wire.openStage('{{ $blocker['key'] }}'))" data-goto="{{ $blocker['key'] }}">Go to stage {{ $blocker['number'] }}</button></li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @endif

                    <div class="rv-stage-foot">
                        <div>
                            @if($prevStage)
                                <button type="button" class="rv-btn rv-btn-ghost" @click="guard(() => $wire.openStage('{{ $prevStage }}'))" data-testid="opsr-prev">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Previous</button>
                            @endif
                        </div>
                        <div class="rv-foot-right">
                            @if($editable && $isLast)
                                <button type="button" class="rv-btn rv-btn-outline" :disabled="!canCorrect()" @click="touched = true; if (canNext()) $wire.finalAction('correction')" wire:loading.attr="disabled" wire:target="finalAction" data-testid="opsr-mark-correction">Return to Correction</button>
                                <button type="button" class="rv-btn rv-btn-red" :disabled="!canApprove()" @click="touched = true; if (canNext()) $wire.finalAction('approve')" wire:loading.attr="disabled" wire:target="finalAction" data-testid="opsr-approve">
                                    <span class="rv-spin" wire:loading wire:target="finalAction" aria-hidden="true"></span>Approve Job<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg></button>
                            @elseif($editable)
                                <button type="button" class="rv-btn rv-btn-red" :class="!canNext() && 'is-blocked'" :aria-disabled="(!canNext()).toString()" @click="touched = true; if (canNext()) $wire.saveAndNext()" wire:loading.attr="disabled" wire:target="saveAndNext" data-testid="opsr-next">
                                    <span class="rv-spin" wire:loading wire:target="saveAndNext" aria-hidden="true"></span><span wire:loading.remove wire:target="saveAndNext">Next</span><span wire:loading wire:target="saveAndNext">Saving&hellip;</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                            @elseif($nextStage && ($progress[$nextStage]['reachable'] ?? false))
                                <button type="button" class="rv-btn rv-btn-red" wire:click="openStage('{{ $nextStage }}')" data-testid="opsr-next">
                                    Next<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                            @endif
                        </div>
                    </div>
                </div>
            </section>
        @endif

        {{-- Designer submission (as submitted by the Designer Module) --}}
        <section class="rv-card rv-submission" x-ref="submission" x-show="pane === 'details'" @if($showWorkspace) style="display:none" @endif data-testid="opsr-job-details">
            <header class="rv-card-head">
                <div><h2>Designer submission</h2><p>Overview and files from the Designer Module.</p></div>
                <span class="rv-chip">{{ $cycle?->label() ?? 'Original Submission' }}</span>
            </header>
            <div class="rv-sub-grid">
                <section class="rv-sub-sec" data-testid="opsr-job-info">
                    <h3>Client &amp; project</h3>
                    <dl class="rv-kv">@foreach($clientFields as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>
                </section>
                <section class="rv-sub-sec" data-testid="opsr-design-details">
                    <h3>Media, material &amp; dimensions</h3>
                    @if($mediaFields === [])
                        <p class="rv-hint">No media or dimension details were submitted.</p>
                    @else
                        <dl class="rv-kv">@foreach($mediaFields as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>
                    @endif
                </section>
                <section class="rv-sub-sec" data-testid="opsr-delivery">
                    <h3>Campaign &amp; creative</h3>
                    @if($campaignFields === [])
                        <p class="rv-hint">No campaign or creative details were submitted.</p>
                    @else
                        <dl class="rv-kv">@foreach($campaignFields as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>
                    @endif
                </section>
                <section class="rv-sub-sec" data-testid="opsr-attachments">
                    <h3>Attachments &amp; printing files</h3>
                    {{-- BD Attachments grouped by field, as on the BD task page. --}}
                    <h4 class="bda-sub">BD Attachments</h4>
                    @include('operations.partials.bd-attachments', ['groups' => $bdGroups, 'testid' => 'opsr-bd-attachments'])
                    <h4 class="bda-sub bda-sub-gap">Designer files &amp; links</h4>
                    <ul class="rv-files">
                        {{-- BD files are listed above. After a resubmission the Designer's files are shown per version at the top of Overview. --}}
                        @php $submittedFiles = collect($files)->filter(fn ($f) => ($f['source'] ?? '') === 'Designer creative' || ! empty($f['link']))->reject(fn ($f) => $resubmission); @endphp
                        @forelse($submittedFiles as $file)
                            <li class="rv-file {{ ! empty($file['error']) ? 'is-error' : '' }} {{ ! empty($file['link']) ? 'is-link' : '' }}" data-file="{{ $file['name'] }}">
                                <span class="rv-file-ico" aria-hidden="true">
                                    @if(! empty($file['link']))<svg viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>
                                    @else<svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>@endif
                                </span>
                                <span class="rv-file-main">
                                    @if(! empty($file['link']))
                                        <a class="rv-file-name rv-file-link" href="{{ $file['link'] }}" target="_blank" rel="noopener noreferrer" title="{{ $file['name'] }}">{{ $file['name'] }}</a>
                                    @else
                                        <span class="rv-file-name" title="{{ $file['name'] }}">{{ $file['name'] }}@if(isset($file['version']) && ($file['source'] ?? '') === 'Designer creative')<span class="rv-ver">V{{ $file['version'] }}</span>@endif</span>
                                    @endif
                                    <small>@if(! empty($file['error'])){{ $file['error'] }}@else{{ $file['group'] }}@if(! empty($file['size'])) &middot; {{ $file['size'] }}@endif @endif</small>
                                </span>
                                <span class="rv-file-type">{{ $fileType($file) }}</span>
                                @if(! empty($file['link']))
                                    <a class="rv-file-act" href="{{ $file['link'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open {{ $file['name'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg></a>
                                @elseif(empty($file['error']))
                                    <a class="rv-file-act" href="{{ $file['download_url'] }}" data-review-safe aria-label="Download {{ $file['name'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg></a>
                                @else
                                    <span class="rv-file-act" aria-hidden="true"></span>
                                @endif
                            </li>
                        @empty
                            <li class="rv-hint">{{ $resubmission ? 'The Designer files and links are listed at the top of this page.' : 'No Designer files were uploaded.' }}</li>
                        @endforelse
                    </ul>
                    @foreach($voiceMessages as $voice)
                        <div class="rv-audio">
                            <span>{{ $voice['name'] }}</span>
                            <audio controls preload="metadata" src="{{ $voice['preview_url'] }}" data-testid="opsr-audio">Your browser cannot play this audio. Download it instead.</audio>
                        </div>
                    @endforeach
                </section>
            </div>
            @if(($canStart && ! ($cycle && $cycle->rework_no > 0)) || (! $canReview && ! $cycle))
                <footer class="rv-sub-foot">
                    @if($canStart)
                        <button type="button" class="rv-btn rv-btn-red" wire:click="startReview" @click="pane = 'review'" wire:loading.attr="disabled" wire:target="startReview" data-testid="opsr-start">Start Review<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                    @else
                        <p class="rv-hint">The Operations team of this vertical reviews this job.</p>
                    @endif
                </footer>
            @endif
        </section>
    </section>

    {{-- ============================================================ HISTORY --}}
    <section class="opsr-tabpanel" role="tabpanel" aria-labelledby="opsr-tab-history" x-show="tab === 'history'" @if($tab !== 'history') style="display:none" @endif data-testid="opsr-history">
        <section class="rv-card rv-history">
            <header class="rv-card-head"><h2>Activity history</h2></header>
            @if(! $historyLoaded)
                <p class="rv-hint rv-pad rv-loading" data-testid="opsr-history-loading"><span class="rv-spin" aria-hidden="true"></span>Loading history&hellip;</p>
            @elseif($timeline->isEmpty())
                <p class="rv-hint rv-pad">No activity has been recorded for this job yet.</p>
            @else
                <div x-data="{ g: 'all', who: 'all', items: @js($historyItems),
                        n(group, cycle = null) { return this.items.filter(i => (group === 'all' || i[0] === group) && (this.who === 'all' || i[1] === this.who) && (cycle === null || i[2] === cycle)).length; },
                        shows(group, who) { return (this.g === 'all' || this.g === group) && (this.who === 'all' || this.who === who); } }"
                    data-testid="opsr-history-list">
                    <div class="rv-hfilter" role="toolbar" aria-label="Filter activities">
                        <div class="rv-hchips" role="group" aria-label="Activity group">
                            <button type="button" class="rv-hchip" :class="g === 'all' && 'is-on'" :aria-pressed="(g === 'all').toString()" @click="g = 'all'" data-testid="opsr-hgroup-all">All <span x-text="n('all')">{{ $historyItems->count() }}</span></button>
                            @foreach($historyGroups as $key => $label)
                                <button type="button" class="rv-hchip rv-hchip-{{ $key }}" :class="g === '{{ $key }}' && 'is-on'" :aria-pressed="(g === '{{ $key }}').toString()" @click="g = '{{ $key }}'" data-testid="opsr-hgroup-{{ $key }}"><i aria-hidden="true"></i>{{ $label }} <span x-text="n('{{ $key }}')">{{ $historyItems->where(0, $key)->count() }}</span></button>
                            @endforeach
                        </div>
                        <label class="rv-hwho"><span>Done by</span>
                            <select x-model="who" data-testid="opsr-hwho">
                                <option value="all">Everyone</option>
                                <option value="operations">Operations</option>
                                <option value="designer">Designer</option>
                            </select>
                        </label>
                    </div>
                    <p class="rv-hint rv-pad" x-show="n(g) === 0" style="display:none" data-testid="opsr-history-none">No activities match this filter.</p>
                    @foreach($historyRounds as $round)
                        <div class="rv-hround" x-show="n(g, {{ $round['cycle'] }}) > 0" data-cycle="{{ $round['cycle'] }}">
                            @if($historyRounds->count() > 1)
                                <h3 class="rv-hround-title">{{ $round['label'] }} <span x-text="n(g, {{ $round['cycle'] }}) + ' ' + (n(g, {{ $round['cycle'] }}) === 1 ? 'activity' : 'activities')"></span></h3>
                            @endif
                            <ol class="rv-timeline">
                                @foreach($round['entries'] as $entry)
                                    @php $group = $entry['group'] ?? 'review'; @endphp
                                    <li class="rv-event rv-eg-{{ $group }} opsr-event-{{ $entry['category'] }} {{ $loop->parent->first && $loop->first ? 'is-latest' : '' }}" x-show="shows('{{ $group }}', '{{ $whoOf($entry) }}')" data-group="{{ $group }}" data-who="{{ $whoOf($entry) }}">
                                        <span class="rv-event-dot" aria-hidden="true"></span>
                                        <div class="rv-event-body">
                                            <span class="rv-event-group">{{ \App\Models\OperationsActivityLog::GROUPS[$group] ?? 'Review' }}</span>
                                            <b class="rv-event-title">{{ $entry['title'] ?? $entry['description'] }}</b>
                                            <p>{{ $entry['description'] }}@if($entry['remark_code']) <span class="rv-code">{{ $entry['remark_code'] }}</span>@endif</p>
                                            @if($entry['previous_status'] || $entry['new_status'])
                                                <p class="rv-event-status">Status: {{ $entry['previous_status'] ?? $dash }} &rarr; {{ $entry['new_status'] ?? $dash }}</p>
                                            @endif
                                            @if($entry['remarks'])<p class="rv-event-remarks">Remarks: {{ $entry['remarks'] }}</p>@endif
                                            <small>{{ $entry['at']?->format('d M Y') }} &middot; {{ $entry['at']?->format('g:i a') }} &middot; {{ $entry['user'] ?? 'System' }}@if($entry['role_label']) &middot; {{ $entry['role_label'] }}@endif</small>
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
        <p class="rv-hint">History is recorded automatically and cannot be edited or deleted. Times are shown in {{ config('app.timezone') }}.</p>
    </section>

    {{-- ============================================================ REWORK DETAILS (only once a correction was sent) --}}
    @if($hasCorrections)
        <section class="opsr-tabpanel" role="tabpanel" aria-labelledby="opsr-tab-rework" x-show="tab === 'rework'" @if($tab !== 'rework') style="display:none" @endif data-testid="opsr-rework-details">
            @foreach($previousCorrections as $cycleId => $remarks)
                @php $first = $remarks->first(); $round = (int) ($first->cycle?->rework_no ?? 0) + 1; @endphp
                <section class="rv-card rv-round" data-round="{{ $round }}">
                    <header class="rv-card-head">
                        <div><h2>Rework {{ $round }}</h2>
                            <p>Sent for rework on {{ $first->cycle?->correction_requested_at?->format('d M Y, g:i a') ?? $first->created_at?->format('d M Y, g:i a') }}{{ $first->creator ? ' by '.$first->creator->name : '' }} &middot; {{ $remarks->count() }} {{ $remarks->count() === 1 ? 'correction' : 'corrections' }}@if($first->cycle?->rework_deadline_at) &middot; <b data-testid="opsr-rework-due">Rework Deadline: {{ $first->cycle->rework_deadline_at->format('d M Y, g:i a') }}</b>@endif</p></div>
                        <span class="rv-chip">Read-only</span>
                    </header>
                    @foreach($remarks->groupBy('stage_key') as $stageKey => $stageRemarks)
                        <div class="rv-round-stage">
                            <h3>Stage {{ \App\Support\Operations\ReviewChecklist::hasStage($stageKey) ? \App\Support\Operations\ReviewChecklist::stageNumber($stageKey) : '' }} &middot; {{ \App\Support\Operations\ReviewChecklist::stageLabel($stageKey) }}</h3>
                            <ul>
                                @foreach($stageRemarks as $r)
                                    <li class="rv-record">
                                        <div class="rv-record-head">
                                            <span class="rv-record-x" aria-hidden="true">&#10005;</span>
                                            <b>{{ rtrim($r->item_label, '.') }}</b>
                                            <span class="rv-code">{{ $r->remark_code }}</span>
                                            <span class="rv-res rv-res-{{ $r->resolution_status }}">{{ \App\Models\OperationsCorrectionRemark::RESOLUTION_LABELS[$r->resolution_status] ?? $r->resolution_status }}</span>
                                        </div>
                                        <dl class="rv-kv rv-kv-row">
                                            <div><dt>Correction reason</dt><dd>{{ \Illuminate\Support\Str::after($r->issue, 'Reason: ') }}</dd></div>
                                            <div><dt>Remark</dt><dd>{{ $r->instruction }}</dd></div>
                                        </dl>
                                        @if(isset($correctionVoices[$r->id]))
                                            <audio controls preload="none" src="{{ $correctionVoices[$r->id] }}" aria-label="Voice note for {{ $r->remark_code }}"></audio>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </section>
            @endforeach
            @php $creative = collect($files)->filter(fn ($f) => isset($f['version']) && ($f['source'] ?? '') === 'Designer creative'); $currentVersion = (int) $creative->max('version'); @endphp
            @if($creative->isNotEmpty())
                <section class="rv-card rv-round">
                    <header class="rv-card-head"><div><h2>Submitted files</h2><p>Compare the revised files with the corrections above. Only the latest version can be downloaded; earlier versions are listed for reference.</p></div></header>
                    <ul class="rv-files rv-pad">
                        @foreach($creative->sortByDesc('version') as $file)
                            @php $isOld = (int) $file['version'] < $currentVersion; @endphp
                            <li class="rv-file {{ $isOld ? 'is-old' : '' }}">
                                <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg></span>
                                <span class="rv-file-main"><span class="rv-file-name {{ $isOld ? 'rv-old-text' : '' }}">{{ $file['name'] }}<span class="rv-ver">V{{ $file['version'] }}</span></span><small>{{ $isOld ? 'Previous file · text only' : 'New file · '.$file['group'] }}</small></span>
                                <span class="rv-file-type">{{ $fileType($file) }}</span>
                                @if($isOld)
                                    <span class="rv-file-act is-off" aria-hidden="true"></span>
                                @elseif(empty($file['error']) && ! empty($file['download_url']))
                                    <a class="rv-file-act" href="{{ $file['download_url'] }}" data-review-safe aria-label="Download {{ $file['name'] }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg></a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </section>
    @endif

    {{-- Hold: pause the job with a reason --}}
    @if($canHold)
        <div class="opsr-backdrop" x-show="modal === 'hold'" @keydown.escape.window="modal = null" @if($initialModal !== 'hold') style="display:none" @endif>
            <div class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-labelledby="opsrHoldTitle" data-testid="opsr-hold-dialog">
                <header class="rv-modal-head"><h2 id="opsrHoldTitle">Put this job on Hold?</h2>
                    <button type="button" class="rv-x" @click="modal = null" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body">
                    <p class="rv-help">The review is paused until someone clicks <b>Resume</b>. The job then returns to <b>{{ $badge['label'] }}</b>.</p>
                    <label class="rv-field"><span>Reason <span class="opsr-req-mark">*</span></span>
                        <textarea class="rv-control" rows="3" maxlength="500" wire:model="holdReason" data-testid="opsr-hold-reason" placeholder="Why is this job paused?"></textarea></label>
                    @error('holdReason')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                </div>
                <footer class="rv-modal-foot">
                    <button type="button" class="rv-btn rv-btn-ghost" @click="modal = null">Cancel</button>
                    <button type="button" class="rv-btn rv-btn-red" wire:click="holdJob" wire:loading.attr="disabled" wire:target="holdJob" data-testid="opsr-hold-confirm">Put on Hold</button>
                </footer>
            </div>
        </div>
    @endif

    {{-- Return to Correction: every crossed item of this review, grouped by stage, sent as one rework round --}}
    @if($editable)
        <div class="opsr-backdrop" x-show="modal === 'return'" @keydown.escape.window="modal = null" style="display:none">
            <div class="rv-modal rv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="opsrReturnTitle" data-testid="opsr-return-dialog">
                <header class="rv-modal-head"><h2 id="opsrReturnTitle">Return to Correction &middot; Rework {{ (int) $task->operations_rework_count + 1 }}</h2>
                    <button type="button" class="rv-x" @click="modal = null" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                @php
                    $retReasons = $failedSummary->flatMap(fn ($s) => collect($s['issues'])->flatMap(fn ($i) => preg_split('/\s*[;,]\s*/', (string) $i['reason'])))->filter()->unique()->values();
                    $retRemarks = $failedSummary->flatMap(fn ($s) => collect($s['issues'])->pluck('instruction'))->filter()->unique()->values();
                @endphp
                <div class="rv-modal-body">
                    {{-- Who and what: designer, job ids and the stages with crossed items --}}
                    <dl class="rv-ret-info" data-testid="opsr-return-info">
                        <div><dt>Assigned Designer</dt><dd>{{ $task->designer?->name ?? $dash }}</dd></div>
                        <div><dt>Task ID</dt><dd>{{ $task->task_id }}</dd></div>
                        <div><dt>Print ID</dt><dd>{{ $printId }}</dd></div>
                        <div><dt>Failed Stage</dt><dd>{{ $failedSummary->keys()->map(fn ($k) => 'Stage '.($k + 1))->implode(', ') ?: $dash }}</dd></div>
                    </dl>

                    <section class="rv-ret-sec">
                        <h3 class="rv-ret-h">Failed Items</h3>
                        @foreach($failedSummary as $s)
                            <div class="rv-sum rv-ret-stage">
                                <h4><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>{{ $s['label'] }}</h4>
                                <ul>
                                    @foreach($s['issues'] as $issue)
                                        <li><b><span class="rv-record-x" aria-hidden="true">&#10005;</span> {{ rtrim($issue['item'], '.') }}</b>
                                            <span><em>Reason:</em> {{ $issue['reason'] }}</span>
                                            @if($issue['has_voice'])<span class="rv-voice-tag">Voice note attached</span>@endif</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </section>

                    @if($retReasons->isNotEmpty())
                        <section class="rv-ret-sec">
                            <h3 class="rv-ret-h">Correction Reasons</h3>
                            <div class="rv-ret-chips">@foreach($retReasons as $r)<span class="rv-ret-chip">{{ $r }}</span>@endforeach</div>
                        </section>
                    @endif

                    @if($retRemarks->isNotEmpty())
                        <section class="rv-ret-sec">
                            <h3 class="rv-ret-h">Operational Remarks</h3>
                            <div class="rv-ret-remark">@foreach($retRemarks as $r)<p>{{ $r }}</p>@endforeach</div>
                        </section>
                    @endif

                    {{-- Only the Rework Deadline is asked here. In-house or Outsource is chosen when the job is approved. --}}
                    <div class="rv-final rv-ret-sec" data-testid="opsr-return-setup">
                        <div class="rv-final-edit">
                            <p class="rv-field-title"><label for="opsrReworkAt">Rework Deadline</label> <span class="opsr-req-mark">*</span></p>
                            <input id="opsrReworkAt" class="rv-control" type="datetime-local" wire:model="reworkDeadline" min="{{ now()->format('Y-m-d\TH:i') }}" aria-label="Rework Deadline date and time" data-testid="opsr-rework-deadline" required>
                            @error('reworkDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                            <p class="rv-help">By when the Designer must send back the corrected files. The Designer sees this deadline with the corrections.</p>
                        </div>
                    </div>
                    <p class="rv-help rv-ret-note">These corrections are sent together to <b>{{ $task->designer?->name ?? 'the Designer' }}</b> in one notification. Earlier files and correction records are kept.</p>
                </div>
                <footer class="rv-modal-foot">
                    <button type="button" class="rv-btn rv-btn-ghost" @click="modal = null">Cancel</button>
                    <button type="button" class="rv-btn rv-btn-red" wire:click="sendCorrectionRequest" wire:loading.attr="disabled" data-testid="opsr-send-correction">Send for rework<svg class="og-btn-ico rv-ret-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg></button>
                </footer>
            </div>
        </div>
    @endif

    {{-- Final approval: confirm (and, if needed, edit) the deadline or the outsource details --}}
    @if($editable)
        <div class="opsr-backdrop" x-show="modal === 'approve'" @keydown.escape.window="modal = null" @if($initialModal !== 'approve') style="display:none" @endif>
            <div class="rv-modal {{ $isOutsource || ! $task->printing_method ? 'rv-modal-lg' : 'rv-modal-sm' }}" role="dialog" aria-modal="true" aria-labelledby="opsrApproveTitle" data-testid="opsr-approve-dialog"
                 x-data="{ edit: @js($hasOutsourceError || $errors->has('flexDeadline') || ($isOutsource && ! $outsourceJob) || ($task->printing_method && ! $task->flex_ready_deadline_at)) }">
                <header class="rv-modal-head"><h2 id="opsrApproveTitle">Confirm Operational Approval</h2>
                    <button type="button" class="rv-x" @click="modal = null" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body">
                    <p class="rv-help">All six stages are complete. Confirm the job and check the final production details before approving.</p>
                    <dl class="rv-kv rv-kv-2">
                        <div><dt>Print ID</dt><dd>{{ $printId }}</dd></div>
                        <div><dt>Client Name</dt><dd>{{ $task->party_name ?: $dash }}</dd></div>
                    </dl>
                    @if(! $task->printing_method)
                        {{-- In-house or Outsource is decided here, at the end of the review. --}}
                        <div class="rv-final" x-data="{ m: $wire.entangle('printingMethod') }">
                            @include('livewire.operations.partials.method-choice', ['tid' => 'opsr-method'])
                            {{-- Flex Ready Deadline: asked for In-house and for Outsource. --}}
                            <div class="rv-final-edit" x-show="m === 'in_house' || m === 'outsource'" @if(! in_array($printingMethod, ['in_house', 'outsource'], true)) style="display:none" @endif data-testid="opsr-approve-inhouse">
                                <p class="rv-field-title">Flex Ready Deadline <span class="opsr-req-mark">*</span></p>
                                <input class="rv-control" type="datetime-local" wire:model="confirmAt" min="{{ now()->format('Y-m-d\TH:i') }}" aria-label="Flex Ready Deadline date and time" data-testid="opsr-confirm-at">
                                @error('flexDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                <p class="rv-help">When the print should be ready for collection by the Operational Team. This is not the campaign date.</p>
                            </div>
                            <div class="rv-final-edit" x-show="m === 'outsource'" @if($printingMethod !== 'outsource') style="display:none" @endif data-testid="opsr-approve-outsource">
                                @include('livewire.operations.partials.outsource-fields', ['job' => $outsourceJob, 'ctx' => 'approve'])
                            </div>
                        </div>
                    @else
                    <div class="rv-final">
                        <dl class="rv-kv rv-kv-2">
                            <div><dt>Production Method</dt><dd data-testid="opsr-approve-method">{{ $isOutsource ? 'Outsource' : 'In-house' }}</dd></div>
                            <div><dt>Flex Ready Deadline</dt><dd>{{ $deadlineText ?? $dash }}</dd></div>
                            @if(! $inHouse && $outsourceJob)
                                <div><dt>Outsourcing Reason</dt><dd>{{ $outsourceJob->reasonLabel() }}</dd></div>
                            @endif
                        </dl>
                        <button type="button" class="rv-link" x-show="!edit" @click="edit = true" data-testid="opsr-approve-edit">{{ $inHouse ? 'Edit deadline' : 'Edit deadline and outsource details' }}</button>
                        <div x-show="edit" @if(! ($hasOutsourceError || $errors->has('flexDeadline') || ($isOutsource && ! $outsourceJob) || ($task->printing_method && ! $task->flex_ready_deadline_at))) style="display:none" @endif class="rv-final-edit">
                            @if($isOutsource)<p class="rv-field-title">Flex Ready Deadline <span class="opsr-req-mark">*</span></p>@endif
                            <input class="rv-control" type="datetime-local" wire:model="confirmAt" min="{{ now()->format('Y-m-d\TH:i') }}" aria-label="Flex Ready Deadline date and time" data-testid="opsr-confirm-at">
                            @error('flexDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                            @if($isOutsource)
                                @include('livewire.operations.partials.outsource-fields', ['job' => $outsourceJob, 'ctx' => 'approve'])
                            @endif
                        </div>
                    </div>
                    @endif
                    @if($errors->has('verification'))<div class="opsr-error" role="alert">{{ $errors->first('verification') }}</div>@endif
                </div>
                <footer class="rv-modal-foot">
                    <button type="button" class="rv-btn rv-btn-ghost" @click="modal = null">Cancel</button>
                    <button type="button" class="rv-btn rv-btn-red" wire:click="completeVerification" @if(! $task->printing_method) :disabled="! $wire.printingMethod" @endif wire:loading.attr="disabled" wire:target="completeVerification,outPoDocument,outVendorFiles,outPrintingFile" data-testid="opsr-do-approve"><svg class="og-btn-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg>Confirm Approval</button>
                </footer>
            </div>
        </div>
    @endif

    {{-- Unsaved changes --}}
    <div class="opsr-backdrop" x-show="dialog" x-transition.opacity @keydown.escape.window="if (dialog) stay()" style="display:none">
        <div class="rv-modal rv-modal-sm" role="alertdialog" aria-modal="true" aria-labelledby="opsrDialogTitle" aria-describedby="opsrDialogText" data-testid="opsr-unsaved-dialog">
            <header class="rv-modal-head"><h2 id="opsrDialogTitle">Unsaved remark</h2></header>
            <div class="rv-modal-body"><p class="rv-help" id="opsrDialogText">The remark of this stage is still being saved. Leave anyway?</p></div>
            <footer class="rv-modal-foot">
                <button type="button" class="rv-btn rv-btn-ghost" x-ref="stayBtn" @click="stay()">Stay on Page</button>
                <button type="button" class="rv-btn rv-btn-red" @click="leave()">Leave</button>
            </footer>
        </div>
    </div>

    <div class="opsr-toast" :class="toastBad && 'is-bad'" x-show="toast" x-transition role="status" x-text="toast" style="display:none"></div>
</div>
