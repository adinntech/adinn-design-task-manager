@php
    $campaignAt = $task->requested_delivery_at?->format('Y-m-d\TH:i'); // Campaign Date, for the Printing File Deadline note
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
    $clientFields = $group(['Client Name' => 'Client Name', 'Vertical' => 'Vertical', 'Project Number' => 'Zoho Project Number', 'Designer Name' => 'Designer Name', 'Dealer Name' => 'Dealer Name', 'Contact Person' => 'Contact Person', 'Contact Number' => 'Contact Number', 'Assigned Date' => 'Assigned Date', 'Submission Date' => 'Submission Date', 'Design Deadline' => 'Due Date']);
    $mediaFields = $group(['Media Type' => 'Media Type', 'Material Details' => 'Material Details', 'Colour Details' => 'Colour Details', 'Width' => 'Width', 'Height' => 'Height', 'Total Square Feet' => 'Square Feet', 'Quantity' => 'Quantity', 'Design Specifications' => 'Design Specifications']);
    if ($specItems !== []) { // each board size as its own fields, shown below
        unset($mediaFields['Design Specifications']);
    }
    $campaignFields = $group(['Campaign Date' => 'Campaign Date', 'Design Description' => 'Creative', 'Delivery Location' => 'Delivery Location', 'Delivery Address' => 'Delivery Address', 'Operations Team' => 'Operations Team', 'Special Instructions' => 'Special Instructions', 'Reference Information' => 'Reference Information']);
    $fileType = fn (array $f) => ! empty($f['link']) ? 'LINK' : (strtoupper(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION)) ?: 'FILE');
@endphp
<div class="opsr-root jr rv ops-glass"
     x-data="opsReview(@js($tab), @js($initialModal), @js($showWorkspace ? 'review' : 'details'))"
     @ops-open-tab.window="showTab($event.detail.tab)"
     @ops-open-modal.window="modal = $event.detail.modal"
     @ops-close-modal.window="modal = null"
     @review-clean.window="dirty = false"
     @review-saved.window="saved($event.detail.stage, $event.detail.ok)">

    <a class="rv-back" href="{{ route('operations.submissions.index') }}" data-testid="opsr-back">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Back to Submission Jobs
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
                    <div class="rv-wide"><dt>Printing File Deadline</dt><dd data-testid="opsr-deadline">{{ $deadlineText ?? $dash }}</dd></div>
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
        <div class="opsr-readonly" data-testid="opsr-readonly">Read-only view. This job is reviewed by the Operational Team of its vertical.</div>
    @endunless

    {{-- Outcome / state banners --}}
    @if($onHold)
        <div class="rv-banner is-hold" data-testid="opsr-hold-banner">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M9 6v12M15 6v12"/></svg></span>
            <div class="rv-banner-text"><b>Job on Hold</b>
                <p>Paused{{ $task->operations_held_at ? ' on '.$task->operations_held_at->format('d M Y, g:i a') : '' }}{{ $heldBy ? ' by '.$heldBy->name : '' }}. The reason is shown in History. Click Resume to continue the review.</p>
                @error('review')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror</div>
            @if($canReview)
                <button type="button" class="rv-btn rv-btn-red" wire:click="resumeJob" wire:loading.attr="disabled" wire:target="resumeJob" data-testid="opsr-resume">Resume</button>
            @endif
        </div>
    @endif
    @if($opsStage === 'approved')
        {{-- Approved: no "Job approved" box (removed on request). The branch stays so no other message shows for an approved job. --}}
    @elseif($opsStage === 'outsource_details_pending')
        <div class="rv-banner is-info" data-testid="opsr-outsource-pending-details">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 8v5M12 16h.01"/><circle cx="12" cy="12" r="9"/></svg></span>
            <div class="rv-banner-text"><b>Operational verification completed</b>
                <p>This job passed all review stages. Fill in the Outsource Details to create the outsource task.</p></div>
            <a class="rv-link" href="{{ route('operations.outsource.edit', $task->task_id) }}" data-testid="opsr-outsource-link">{{ $canReview ? 'Continue to Outsource Details' : 'View Outsource Details' }} <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        </div>
    @elseif($opsStage === 'outsource_pending')
        <div class="rv-banner is-ok" data-testid="opsr-outsource-done">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></svg></span>
            <div class="rv-banner-text"><b>Job approved</b>
                <p>Listed under Outsource Printing. The outsource details are confirmed and the outsource task has been sent to the Printing Head.</p></div>
            <a class="rv-link" href="{{ route('operations.submissions.index') }}">Back to Submission Jobs <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        </div>
    @elseif($correctionRequested)
        <div class="rv-banner is-bad" data-testid="opsr-correction-sent">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 3-6.2M4 4v5h5"/></svg></span>
            <div class="rv-banner-text"><b>Sent for Rework &middot; Rework {{ (int) $cycle->rework_no + 1 }}</b>
                <p>Sent to {{ $task->designer?->name ?? 'the Designer' }} on {{ $cycle->correction_requested_at?->format('d M Y, g:i a') }}. The review continues when the Designer resubmits the job.</p></div>
            <button type="button" class="rv-link" @click="showTab('progress'); $nextTick(() => { const el = document.getElementById('rpTitle'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' }); })" data-testid="opsr-view-rework-details">View Rework Details <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
        </div>
    @elseif($cycle && $cycleStatus === \App\Models\OperationsReviewCycle::STATUS_PENDING && $cycle->rework_no > 0)
        <div class="rv-banner is-info" data-testid="opsr-resubmitted">
            <span class="rv-banner-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 12a8 8 0 1 1-3-6.2M20 4v5h-5"/></svg></span>
            <div class="rv-banner-text"><b>Resubmitted &middot; {{ $cycle->label() }}</b>
                <p>The Designer resubmitted the corrected files. Items that passed last time are kept; only the items marked ✗ last time are checked again. Earlier corrections are in Rework Progress.</p></div>
            <button type="button" class="rv-link" @click="showTab('progress'); $nextTick(() => { const el = document.getElementById('rpTitle'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' }); })" data-testid="opsr-view-rework-details">View Rework Details <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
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
            <button type="button" role="tab" id="opsr-tab-review" :aria-selected="(tab === 'overview' && pane === 'review').toString()" :class="{ 'is-active': tab === 'overview' && pane === 'review' }" @click="showTab('overview'); pane = 'review'" data-testid="opsr-tab-review"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><rect width="8" height="4" x="8" y="2" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/></svg>Review</button>
            <button type="button" role="tab" id="opsr-tab-progress" :aria-selected="tab === 'progress'" :class="{ 'is-active': tab === 'progress' }" @click="showTab('progress')" data-testid="opsr-tab-progress"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="m7 14 4-4 3 3 5-6"/></svg>{{ $reworkProgress['rounds'] !== [] ? 'Rework Progress' : 'Progress' }}</button>
            <button type="button" role="tab" id="opsr-tab-history" :aria-selected="tab === 'history'" :class="{ 'is-active': tab === 'history' }" @click="showTab('history')" data-testid="opsr-tab-history"><svg class="og-tab-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5M12 7v5l3 2"/></svg>History</button>
        </div>
    </div>

    {{-- ============================================================ OVERVIEW (+ operational checklist) --}}
    <section class="opsr-tabpanel" role="tabpanel" aria-labelledby="opsr-tab-overview" x-show="tab === 'overview'" @if($tab !== 'overview') style="display:none" @endif data-testid="opsr-overview">
        @error('review')@unless($onHold)<div class="opsr-error" role="alert">{{ $message }}</div>@endunless @enderror

        @if($showWorkspace)
            @php
                $reasonMap = collect($itemReasons)->mapWithKeys(fn ($r, $rk) => [$r['item'] => $rk])->all();
                $failedNow = collect($results)->filter(fn ($s) => $s === 'failed')->count();
                $isLast = $nextStage === null;
            @endphp
            <div class="rv-review" x-show="pane === 'review'" data-testid="opsr-review">
            {{-- One panel: the checklist and the latest printing file side by side --}}
            <div class="rv-card rv-combo">
            <div class="rv-split" data-testid="opsr-review-split">
            <div class="rv-split-main">
            <section class="rv-card rv-checklist" aria-label="Operational checklist">
                <header class="rv-card-head">
                    <h2>Operational checklist</h2>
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
                     x-data="opsStage(@js($results), @js($reasonMap), @js($stageReasons), @js($reasons), @js($remark), @js($editable), @js($othersVerified), @js($othersFailed), @js((object) $itemRemarks))">
                    <div class="rv-stage-head">
                        <div>
                            <p class="rv-eyebrow">Stage {{ $stageIndex + 1 }} of {{ $stageTotal }}</p>
                            <h3 class="rv-stage-title">{{ $definition['label'] }}</h3>
                        </div>
                        <span class="rv-pill" data-testid="opsr-counter" x-text="checkedCount() + ' of ' + total() + ' checked'">{{ collect($results)->reject(fn ($s) => $s === 'not_checked')->count() }} of {{ count($results) }} checked</span>
                    </div>
                    @php $checkedNow = collect($results)->reject(fn ($s) => $s === 'not_checked')->count(); @endphp
                    {{-- Progress of this stage: share of items marked, and how many passed / failed --}}
                    <div class="rv-progress" data-testid="opsr-progress">
                        <span class="rv-progress-bar" aria-hidden="true"><i :style="'width:' + Math.round(checkedCount() / Math.max(total(), 1) * 100) + '%'" style="width: {{ count($results) ? round($checkedNow / count($results) * 100) : 0 }}%"></i></span>
                        <span class="rv-progress-legend">
                            <span class="is-ok"><b x-text="checkedCount() - failedCount()">{{ collect($results)->filter(fn ($s) => $s === 'passed')->count() }}</b> passed</span>
                            <span class="is-bad"><b x-text="failedCount()">{{ $failedNow }}</b> failed</span>
                            <span class="is-left"><b x-text="total() - checkedCount()">{{ count($results) - $checkedNow }}</b> left to check</span>
                        </span>
                    </div>

                    <ul class="rv-items" aria-label="Checklist">
                        @php $carriedHere = $carried[$stage] ?? []; @endphp
                        @if($carriedHere !== [] && count($carriedHere) < count($definition['items']))
                            <li class="rv-carried-note" data-testid="opsr-carried-note">Rework: {{ count($carriedHere) }} of {{ count($definition['items']) }} items passed last round and are kept. Check only the items marked ✕ last time.</li>
                        @endif
                        @foreach($definition['items'] as $itemKey => $itemLabel)
                            @php
                                $isCarried = in_array($itemKey, $carriedHere, true);
                                $itemVoiceId = $legacyVoices[$itemKey] ?? null;
                            @endphp
                            <li class="rv-item {{ $isCarried ? 'is-carried' : '' }}" data-item-row="{{ $itemKey }}" data-status="{{ $results[$itemKey] }}" :data-status="results['{{ $itemKey }}']"
                                :class="{ 'is-ok': results['{{ $itemKey }}'] === 'passed', 'is-bad': results['{{ $itemKey }}'] === 'failed' }">
                                <span class="rv-item-no">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                                <span class="rv-item-text" id="item-{{ $stage }}-{{ $itemKey }}">{{ $itemLabel }}@if($isCarried)<small class="rv-carried-tag" data-testid="opsr-carried-item">Passed last round</small>@endif</span>
                                <span class="rv-marks" role="group" aria-labelledby="item-{{ $stage }}-{{ $itemKey }}">
                                    <button type="button" class="rv-mark rv-mark-ok" :class="results['{{ $itemKey }}'] === 'passed' && 'is-on'" :aria-pressed="(results['{{ $itemKey }}'] === 'passed').toString()" aria-pressed="{{ $results[$itemKey] === 'passed' ? 'true' : 'false' }}"
                                            @click="set('{{ $itemKey }}', 'passed')" @disabled(! $editable || $isCarried) data-pass="{{ $itemKey }}" aria-label="Pass" title="Pass"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg></button>
                                    <button type="button" class="rv-mark rv-mark-bad" :class="results['{{ $itemKey }}'] === 'failed' && 'is-on'" :aria-pressed="(results['{{ $itemKey }}'] === 'failed').toString()" aria-pressed="{{ $results[$itemKey] === 'failed' ? 'true' : 'false' }}"
                                            @click="set('{{ $itemKey }}', 'failed')" @disabled(! $editable || $isCarried) data-fail="{{ $itemKey }}" aria-label="Fail" title="Fail"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                                </span>
                                {{-- A failed item: its written remark (required) and an optional voice note, right below it --}}
                                <div class="rv-item-fail" x-show="results['{{ $itemKey }}'] === 'failed'" @if($results[$itemKey] !== 'failed') style="display:none" @endif data-item-remark="{{ $itemKey }}">
                                    <label class="rv-item-fail-label" for="remark-{{ $stage }}-{{ $itemKey }}">Remark <span class="opsr-req-mark">*</span></label>
                                    <div class="rv-item-fail-row">
                                        <textarea id="remark-{{ $stage }}-{{ $itemKey }}" class="rv-control" rows="2" maxlength="2000" @disabled(! $editable)
                                                  @input="remarks['{{ $itemKey }}'] = $event.target.value; saveRemark('{{ $itemKey }}')"
                                                  placeholder="What must the Designer correct?" data-testid="opsr-item-remark">{{ $itemRemarks[$itemKey] ?? '' }}</textarea>
                                        <div class="rv-voice rv-item-voice" x-data="opsVoice(@js($itemVoiceId ? route('operations.submissions.voice', [$task->task_id, $itemVoiceId]) : null), @js($editable), @js($itemKey))" data-testid="opsr-item-voice">
                                            <template x-if="recording">
                                                <div class="wa-row">
                                                    <span class="wa-rec-dot" aria-hidden="true"></span>
                                                    <span class="wa-time" x-text="fmt(secs)" aria-live="polite"></span>
                                                    <button type="button" class="wa-btn wa-stop" @click="stop()" aria-label="Stop recording"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="7" width="10" height="10" rx="1.5"/></svg></button>
                                                </div>
                                            </template>
                                            <template x-if="!recording && src">
                                                <div class="wa-row">
                                                    <button type="button" class="wa-btn wa-play" @click="toggle()" :aria-label="playing ? 'Pause' : 'Play'">
                                                        <svg x-show="!playing" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
                                                        <svg x-show="playing" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 5h4v14H7zM13 5h4v14h-4z"/></svg>
                                                    </button>
                                                    <span class="wa-time" x-text="fmt(pos) + ' / ' + fmt(dur)"></span>
                                                    <template x-if="editable">
                                                        <button type="button" class="wa-btn wa-del" @click="remove()" aria-label="Delete voice note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h14M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg></button>
                                                    </template>
                                                </div>
                                            </template>
                                            <template x-if="!recording && !src && editable">
                                                <button type="button" class="rv-item-mic" @click="start()" :disabled="uploading" :aria-label="uploading ? 'Saving voice note' : 'Record voice note (optional)'" :title="uploading ? 'Saving voice note' : 'Voice note (optional)'" data-testid="opsr-item-mic">
                                                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/></svg>
                                                </button>
                                            </template>
                                            <p class="opsr-error rv-item-voice-err" x-show="error" x-text="error" style="display:none"></p>
                                            @if($editable)
                                                <input type="file" accept="audio/*,.webm,.weba,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav" capture x-ref="voiceFile" @change="attach($event)" hidden>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="opsr-error" role="alert" x-show="touched && remarkMissing('{{ $itemKey }}')" style="display:none">Add a remark for this failed item.</div>
                                    @error('itemRemarks.'.$itemKey)<div class="opsr-error" role="alert" data-testid="opsr-item-remark-error">{{ $message }}</div>@enderror
                                    @error('itemVoice.'.$itemKey)<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @error('results')<div class="opsr-error" role="alert" data-testid="opsr-results-error">{{ $message }}</div>@enderror
                    @error('item')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    @error('remark')<div class="opsr-error" role="alert" data-testid="opsr-remark-error">{{ $message }}</div>@enderror

                    @if(trim($remark) !== '' || $savedVoice)
                        {{-- A stage remark / voice note saved by the earlier review screen (read-only; it still goes with the corrections). --}}
                        <div class="rv-stage-note" data-testid="opsr-stage-note">
                            <p class="rv-hint">Stage remark recorded earlier</p>
                            @if(trim($remark) !== '')<p class="rv-stage-note-text">{{ $remark }}</p>@endif
                            @if($savedVoice)<audio controls preload="none" src="{{ route('operations.submissions.stage-voice', [$task->task_id, $savedVoice]) }}"></audio>@endif
                        </div>
                    @endif

                    <p class="rv-warn" x-show="touched && checkedCount() < total()" style="display:none" data-testid="opsr-next-blocked"
                       x-text="'Mark every item with Pass or Fail before moving on (' + (total() - checkedCount()) + ' left).'"></p>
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
                            @php
                                $blockRemarks = $failedSummary->mapWithKeys(fn ($s) => [$s['key'] => collect($s['issues'])->mapWithKeys(fn ($i) => [rtrim($i['item'], '.') => $i['instruction']])]);
                            @endphp
                            {{-- Approval waits for these crossed items: stage, failed checklist, reason and remark --}}
                            <section class="rv-blockers-v2" data-testid="opsr-blockers">
                                <h3 class="rv-ret-h">Corrections pending before approval</h3>
                                @foreach($crossed as $blocker)
                                    <div class="rv-ret-group" data-blocker="{{ $blocker['key'] }}">
                                        <div class="rv-ret-group-head">
                                            <span class="rv-ret-stage-no">Stage {{ $blocker['number'] }}</span>
                                            <span class="rv-ret-stage-name"><small>Failed Stage</small>{{ $blocker['label'] }}</span>
                                            <button type="button" class="rv-btn rv-btn-ghost rv-btn-sm" @click="guard(() => $wire.openStage('{{ $blocker['key'] }}'))" data-goto="{{ $blocker['key'] }}">Go to stage {{ $blocker['number'] }}</button>
                                        </div>
                                        @foreach($blocker['failed'] as $f)
                                            @php $fRemark = $blockRemarks->get($blocker['key'])?->get($f['label']); @endphp
                                            <dl class="rv-ret-item">
                                                <div><dt>Failed Checklist</dt><dd><span class="rv-record-x" aria-hidden="true">&#10005;</span> {{ $f['label'] }}</dd></div>
                                                <div><dt>Correction Reason</dt><dd>{{ filled($f['reason']) ? $f['reason'] : $dash }}</dd></div>
                                                <div><dt>Remarks</dt><dd>{{ filled($fRemark) ? $fRemark : $dash }}</dd></div>
                                            </dl>
                                        @endforeach
                                    </div>
                                @endforeach
                            </section>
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
                                <button type="button" class="rv-btn rv-btn-outline" :disabled="!canCorrect()" @click="touched = true; if (canNext()) flush().then(() => $wire.finalAction('correction'))" wire:loading.attr="disabled" wire:target="finalAction" data-testid="opsr-mark-correction">Return to Correction</button>
                                <button type="button" class="rv-btn rv-btn-red" :disabled="!canApprove()" @click="touched = true; if (canNext()) flush().then(() => $wire.finalAction('approve'))" wire:loading.attr="disabled" wire:target="finalAction" data-testid="opsr-approve">
                                    <span class="rv-spin" wire:loading wire:target="finalAction" aria-hidden="true"></span>Approve Job<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5 9-10"/></svg></button>
                            @elseif($editable)
                                <button type="button" class="rv-btn rv-btn-red" :class="!canNext() && 'is-blocked'" :aria-disabled="(!canNext()).toString()" @click="touched = true; if (canNext()) flush().then(() => $wire.saveAndNext())" wire:loading.attr="disabled" wire:target="saveAndNext" data-testid="opsr-next">
                                    <span class="rv-spin" wire:loading wire:target="saveAndNext" aria-hidden="true"></span><span wire:loading.remove wire:target="saveAndNext">Next</span><span wire:loading wire:target="saveAndNext">Saving&hellip;</span><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                            @elseif($nextStage && ($progress[$nextStage]['reachable'] ?? false))
                                <button type="button" class="rv-btn rv-btn-red" wire:click="openStage('{{ $nextStage }}')" data-testid="opsr-next">
                                    Next<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                            @endif
                        </div>
                    </div>
                </div>
            </section>
            </div>

            {{-- Right: the latest printing file, kept in view on every stage --}}
            @php $latestFiles = $printing['versions'][$printing['latest']] ?? []; @endphp
            <aside class="rv-side" aria-label="Latest printing file" data-testid="opsr-review-side">
                <section class="rv-card rv-pv" x-data="{ at: 0 }">
                    <header class="rv-card-head">
                        <div><h2>Printing file</h2><p>Latest version, for comparison with the checklist.</p></div>
                        @if($latestFiles !== [])<span class="rv-chip rv-chip-new" data-testid="opsr-pv-version">V{{ $printing['latest'] }} &middot; Latest</span>@endif
                    </header>
                    @if($latestFiles === [])
                        <p class="rv-hint rv-pad">No printing file was uploaded with this submission.</p>
                    @else
                        @if(count($latestFiles) > 1)
                            <div class="rv-pv-tabs" role="tablist" aria-label="Latest printing files">
                                @foreach($latestFiles as $i => $f)
                                    <button type="button" role="tab" :aria-selected="(at === {{ $i }}).toString()" :class="at === {{ $i }} && 'is-on'" @click="at = {{ $i }}" title="{{ $f['name'] }}">{{ $f['name'] }}</button>
                                @endforeach
                            </div>
                        @endif
                        @foreach($latestFiles as $i => $f)
                            <div class="rv-pv-file" x-show="at === {{ $i }}" @if($i > 0) style="display:none" @endif data-testid="opsr-pv-file" data-file="{{ $f['name'] }}">
                                <div class="rv-pv-zoom" wire:ignore @if(in_array($f['view_kind'], ['image', 'pdf'], true)) x-data="opsZoom(@js($f['view_kind']), @js($f['view_url']))" :class="full && 'is-full'" @endif data-testid="opsr-pv-zoom">
                                @if(in_array($f['view_kind'], ['image', 'pdf'], true))
                                    <div class="rv-pv-tools" role="toolbar" aria-label="Preview zoom" data-testid="opsr-pv-tools">
                                        <button type="button" @click="zoomOut()" :disabled="scale <= min" aria-label="Zoom out" title="Zoom out" data-testid="opsr-zoom-out"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M8 11h6"/></svg></button>
                                        <span class="rv-pv-pct" x-text="pct()" aria-live="polite" data-testid="opsr-zoom-level">100%</span>
                                        <button type="button" @click="zoomIn()" :disabled="scale >= max" aria-label="Zoom in" title="Zoom in" data-testid="opsr-zoom-in"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M8 11h6M11 8v6"/></svg></button>
                                        <span class="rv-pv-sep" aria-hidden="true"></span>
                                        <button type="button" @click="fit()" title="Fit to screen" data-testid="opsr-zoom-fit">Fit</button>
                                        @if($f['view_kind'] === 'image')<button type="button" @click="actual()" title="Actual size" data-testid="opsr-zoom-actual">100%</button>@endif
                                        <button type="button" @click="reset()" title="Reset zoom" data-testid="opsr-zoom-reset">Reset</button>
                                        <span class="rv-pv-sep" aria-hidden="true"></span>
                                        <button type="button" @click="toggleFull()" :aria-label="full ? 'Exit full screen' : 'Full screen'" :title="full ? 'Exit full screen (Esc)' : 'Full screen'" data-testid="opsr-zoom-full"><svg viewBox="0 0 24 24" aria-hidden="true" x-show="!full"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg><svg viewBox="0 0 24 24" aria-hidden="true" x-show="full" style="display:none"><path d="M9 4v5H4M15 4v5h5M9 20v-5H4M15 20v-5h5"/></svg><span x-text="full ? 'Exit' : 'Full screen'">Full screen</span></button>
                                        @if($f['view_kind'] === 'image')<small class="rv-pv-tip">Ctrl + scroll to zoom &middot; drag to move</small>@endif
                                    </div>
                                @endif
                                <div class="rv-pv-frame" x-ref="box" @if($f['view_kind'] === 'image') @wheel="wheel($event)" @pointerdown="start($event)" @pointermove="move($event)" @pointerup="stop()" @pointercancel="stop()" :class="{ 'is-zoomed': scale > 1, 'is-drag': drag }" @endif>
                                    @if($f['view_kind'] === 'pdf')
                                        <iframe src="{{ $f['view_url'] }}#view=FitH" x-ref="pdf" title="Preview of {{ $f['name'] }}" data-testid="opsr-pv-pdf"></iframe>
                                    @elseif($f['view_kind'] === 'image')
                                        <img src="{{ $f['view_url'] }}" x-ref="img" alt="Preview of {{ $f['name'] }}" decoding="async" draggable="false" @load="clamp()" :style="'transform: translate(' + x + 'px,' + y + 'px) scale(' + scale + ')'" data-testid="opsr-pv-image">
                                    @else
                                        <div class="rv-pv-none" data-testid="opsr-pv-none">
                                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg>
                                            <p>{{ $f['error'] ?: 'There is no in-page preview for '.$f['format'].' files. Download the file to open it.' }}</p>
                                        </div>
                                    @endif
                                </div>
                                </div>
                                <div class="rv-pv-meta">
                                    <span class="rv-pv-name" title="{{ $f['name'] }}">{{ $f['name'] }}<small>{{ collect([$f['format'], $f['size'], $f['uploaded_at']])->filter()->join(' · ') }}</small></span>
                                    @if($f['view_kind'])
                                        <a class="rv-btn rv-btn-ghost rv-btn-sm" href="{{ $f['view_url'] }}" target="_blank" rel="noopener" data-testid="opsr-pv-open">Open</a>
                                    @endif
                                    @if(empty($f['error']))
                                        <a class="rv-btn rv-btn-ghost rv-btn-sm" href="{{ $f['download_url'] }}" data-review-safe data-testid="opsr-pv-download"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>Download</a>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    @endif
                </section>

            </aside>
            </div>
            </div>

            {{-- Below the panel, for both: the Preview check comparison --}}
            @php
                $pc = $previewCheck['counts'];
                $pcLabels = ['matched' => 'Matched', 'mismatch' => 'Mismatch', 'missing' => 'Missing Preview', 'review' => 'Needs Review', 'pending' => 'Not compared'];
                $pcOrder = ['mismatch' => 0, 'missing' => 1, 'review' => 2, 'pending' => 3, 'matched' => 4];
                $pcItems = collect($previewCheck['items'])->sortBy(fn ($i) => ($i['resolved'] ? 10 : 0) + ($pcOrder[$i['status']] ?? 5))->values();
            @endphp
            <section class="rv-card rv-pvc" data-testid="opsr-preview-check">
                <header class="rv-card-head">
                    <div><h2>Preview check</h2><p>Each artwork in the printing files against the Progress Update previews, as checked by the Designer.</p></div>
                    <span class="rv-chip">{{ $pc['total'] }} {{ $pc['total'] === 1 ? 'artwork' : 'artworks' }}</span>
                </header>
                <div class="rv-pad">
                    @if($pc['total'] === 0)
                        <p class="rv-hint">There are no artworks to compare for this job.</p>
                    @else
                        <dl class="rv-pvc-sum" data-testid="opsr-preview-summary">
                            <div><dt>Total artworks</dt><dd>{{ $pc['total'] }}</dd></div>
                            <div class="is-matched"><dt>Matched</dt><dd>{{ $pc['matched'] }}</dd></div>
                            <div class="is-mismatch"><dt>Mismatched</dt><dd>{{ $pc['mismatch'] }}</dd></div>
                            <div class="is-missing"><dt>Missing previews</dt><dd>{{ $pc['missing'] }}</dd></div>
                            <div class="is-review"><dt>Needs review</dt><dd>{{ $pc['review'] }}</dd></div>
                        </dl>
                        <ul class="rv-pvc-list">
                            @foreach($pcItems as $item)
                                <li class="rv-pvc-row is-{{ $item['status'] }}" data-testid="opsr-preview-item" data-status="{{ $item['status'] }}">
                                    <span class="rv-pvc-pic">
                                        @if($item['picture'])<a href="{{ $item['picture'] }}" target="_blank" rel="noopener" title="Open the artwork picture"><img src="{{ $item['picture'] }}" alt="Artwork in the printing file" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('i'),{textContent:'No picture'}))"></a>@else<i>No picture</i>@endif
                                    </span>
                                    <span class="rv-pvc-text">
                                        <b>{{ $item['label'] }}</b>
                                        <small>Print file: {{ $item['file_name'] }}</small>
                                        @if($item['candidate'])<small>{{ $item['status'] === 'missing' ? 'Closest preview' : 'Preview' }}: {{ $item['candidate']['name'] }} · {{ $item['candidate']['reference'] }}@if($item['likeness'] !== null) · {{ $item['likeness'] }}% alike @endif</small>@endif
                                        <span>{{ $item['reason'] }}</span>
                                        @if($item['decision'] === 'confirmed')<span class="rv-pvc-decided">Confirmed as the same artwork by {{ $item['decided_by'] }}</span>@endif
                                        @if($item['decision'] === 'acknowledged')<span class="rv-pvc-decided">Acknowledged by {{ $item['decided_by'] }}: {{ $item['decision_reason'] }}</span>@endif
                                    </span>
                                    <span class="rv-pvc-badge is-{{ $item['status'] }}">{{ $pcLabels[$item['status']] ?? $item['status'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
            </div>
        @else
            {{-- Review tab before the review is started: what happens next (the checklist opens with Start Review). --}}
            <section class="rv-card rv-review-wait" x-show="pane === 'review'" style="display:none" data-testid="opsr-review-wait">
                <header class="rv-card-head"><h2>Operational checklist</h2></header>
                <div class="rv-pad">
                    <p class="rv-help">{{ $cycle ? 'This review round is closed. The checklist opens again when the Designer resubmits the job.' : 'The review has not started yet. Start the review to open the six-stage checklist.' }}</p>
                    @if($canStart)
                        <button type="button" class="rv-btn rv-btn-red" wire:click="startReview" wire:loading.attr="disabled" wire:target="startReview" data-testid="opsr-start-review-tab">Start Review<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                    @elseif(! $canReview)
                        <p class="rv-hint">The Operational Team of this vertical reviews this job.</p>
                    @endif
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
                    @if($mediaFields === [] && $specItems === [])
                        <p class="rv-hint">No media or dimension details were submitted.</p>
                    @else
                        @if($mediaFields !== [])<dl class="rv-kv">@foreach($mediaFields as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>@endif
                        @foreach($specItems as $spec)
                            <div class="rv-spec" data-testid="opsr-spec-item">
                                <h4 class="rv-spec-title">Design Specification{{ count($specItems) > 1 ? ' '.$loop->iteration : '' }}</h4>
                                <dl class="rv-kv">@foreach($spec as $label => $value)<div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>@endforeach</dl>
                            </div>
                        @endforeach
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
                    {{-- A. Print File: the latest version only (after a rework, the corrected files). Earlier versions stay in Previous Submission Files. --}}
                    @php $latestPrint = $printing['versions'][$printing['latest']] ?? []; @endphp
                    <h4 class="bda-sub">A. Print File @if($latestPrint !== [])&ndash; V{{ $printing['latest'] }}@endif</h4>
                    <ul class="rv-files" data-testid="opsr-printing-versions">
                        @forelse($latestPrint as $file)
                            <li class="rv-file {{ $file['error'] ? 'is-error' : '' }}" data-file="{{ $file['name'] }}" data-version="{{ $file['version'] }}" data-testid="opsr-print-file">
                                <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg></span>
                                <span class="rv-file-main">
                                    <span class="rv-file-name" title="{{ $file['name'] }}">{{ $file['name'] }}<span class="rv-ver is-latest">V{{ $file['version'] }} · Latest</span></span>
                                    <small>{{ $file['error'] ?? collect([$file['format'], $file['size'], $file['uploaded_at'] ? 'Uploaded '.$file['uploaded_at'] : null, $file['uploaded_by'] ? 'by '.$file['uploaded_by'] : null])->filter()->join(' · ') }}</small>
                                </span>
                                @if(! $file['error'])
                                    <span class="rv-link-acts">
                                        @if($file['view_kind'])
                                            <a class="rv-btn rv-btn-ghost rv-btn-sm" href="{{ $file['view_url'] }}" target="_blank" rel="noopener" data-testid="opsr-print-preview"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>Preview</a>
                                        @endif
                                        <a class="rv-btn rv-btn-ghost rv-btn-sm" href="{{ $file['download_url'] }}" data-review-safe data-testid="opsr-print-download"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg>Download</a>
                                    </span>
                                @else
                                    <span class="rv-file-act is-off" aria-hidden="true"></span>
                                @endif
                            </li>
                        @empty
                            <li class="rv-hint">No print file was uploaded.</li>
                        @endforelse
                        {{-- Earlier versions: named with their version only, so the latest stays the one to preview and download --}}
                        @foreach(collect($printing['versions'])->except($printing['latest'])->sortKeysDesc() as $ver => $oldFiles)
                            @foreach($oldFiles as $file)
                                <li class="rv-file is-old" data-file="{{ $file['name'] }}" data-version="{{ $ver }}" data-testid="opsr-print-file-old">
                                    <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg></span>
                                    <span class="rv-file-main">
                                        <span class="rv-file-name" title="{{ $file['name'] }}">{{ $file['name'] }}<span class="rv-ver">V{{ $ver }} · Earlier version</span></span>
                                        <small>{{ collect([$file['format'] ?? null, $file['size'] ?? null, ($file['uploaded_at'] ?? null) ? 'Uploaded '.$file['uploaded_at'] : null, ($file['uploaded_by'] ?? null) ? 'by '.$file['uploaded_by'] : null])->filter()->join(' · ') }}</small>
                                    </span>
                                    <span class="rv-file-act is-off" aria-hidden="true"></span>
                                </li>
                            @endforeach
                        @endforeach
                    </ul>
                    {{-- B. WeTransfer Link --}}
                    <h4 class="bda-sub bda-sub-gap">B. WeTransfer Link</h4>
                    <ul class="rv-files" data-testid="opsr-links">
                        @forelse($links as $url)
                            <li class="rv-file is-link" data-testid="opsr-link">
                                <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                                <span class="rv-file-main"><span class="rv-file-name" title="{{ $url }}">{{ $url }}</span><small>WeTransfer link</small></span>
                                @include('livewire.operations.partials.link-actions', ['url' => $url])
                            </li>
                        @empty
                            <li class="rv-hint">No WeTransfer link was submitted.</li>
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
            {{-- Print file comparison: every artwork cut from the printing file, beside the details extracted for it --}}
            @php $latestByName = collect($printing['versions'][$printing['latest']] ?? [])->keyBy('name'); @endphp
            <section class="rv-sub-record rv-pv-details" data-testid="opsr-pv-details">
                <h3>Print file comparison</h3>
                @forelse($printComparison as $source => $group)
                    @php
                        $rows = $group['rows'];
                        $sheet = $latestByName->get($source);
                        $older = $sheet ? null : collect($printing['versions'])->flatten(1)->firstWhere('name', $source);
                        // No cut-out for a row (its place on the sheet is unknown): the whole latest file is shown instead.
                        $sheetPicture = $sheet && $sheet['view_kind'] === 'image' ? $sheet['view_url'] : null;
                    @endphp
                    <div class="rv-cmp-file" data-testid="opsr-cmp-file" data-file="{{ $source }}">
                        <div class="rv-cmp-file-head">
                            <span class="rv-cmp-file-name" title="{{ $source }}">{{ $source }}@if($sheet)<span class="rv-ver is-latest">V{{ $sheet['version'] }} · Latest</span>@elseif($older)<span class="rv-ver">V{{ $older['version'] }} · Earlier version</span>@endif<small>{{ $rows === [] ? 'No extracted details' : count($rows).' '.(count($rows) === 1 ? 'artwork' : 'artworks') }}</small></span>
                            @if($sheet && $sheet['view_kind'])
                                <a class="rv-btn rv-btn-ghost rv-btn-sm" href="{{ $sheet['view_url'] }}" target="_blank" rel="noopener" data-testid="opsr-cmp-open">View file</a>
                            @endif
                        </div>
                        @if($rows === [])
                            <div class="rv-cmp-row" data-testid="opsr-cmp-whole">
                                <span class="rv-cmp-art">
                                    @if($group['picture'])<a href="{{ $group['picture'] }}" target="_blank" rel="noopener"><img src="{{ $group['picture'] }}" alt="{{ $source }}" loading="lazy"></a>@else<i title="{{ $group['why'] }}">No picture</i>@endif
                                </span>
                                <p class="rv-hint">The Designer did not extract print details from this file.</p>
                            </div>
                        @endif
                        <ul class="rv-cmp-rows">
                            @foreach($rows as $row)
                                <li class="rv-cmp-row" data-testid="opsr-cmp-row">
                                    <span class="rv-cmp-art">
                                        @if($row['artwork'])
                                            <a href="{{ $row['artwork'] }}" target="_blank" rel="noopener" title="Open the artwork picture"><img src="{{ $row['artwork'] }}" alt="Artwork {{ $row['sno'] }}: {{ $row['file_name'] }}" loading="lazy" data-testid="opsr-cmp-art"></a>
                                        @elseif($sheetPicture)
                                            <a href="{{ $sheetPicture }}" target="_blank" rel="noopener" title="Whole file: the place of this artwork on the sheet is not known"><img src="{{ $sheetPicture }}" alt="Printing file {{ $source }}" loading="lazy" data-testid="opsr-cmp-sheet"></a>
                                        @else
                                            <i title="{{ $row['why'] }}">No picture</i>
                                        @endif
                                    </span>
                                    <dl class="rv-cmp-data">
                                        <div class="is-wide"><dt>{{ $row['sno'] }}</dt><dd>{{ $row['file_name'] }}@if($row['note'] !== '')<small>{{ $row['note'] }}</small>@endif</dd></div>
                                        <div><dt>Print Type</dt><dd>{{ $row['print_type'] }}</dd></div>
                                        <div><dt>Width (in)</dt><dd>{{ $row['width'] }}</dd></div>
                                        <div><dt>Height (in)</dt><dd>{{ $row['height'] }}</dd></div>
                                        <div><dt>Sq.Ft</dt><dd>{{ $row['sq_ft'] }}</dd></div>
                                    </dl>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @empty
                    <p class="rv-hint">No print details were extracted for this job.</p>
                @endforelse
                @if($printComparison !== [] && $designerRecord['total'])
                    <p class="rv-cmp-total">Total <b>{{ $designerRecord['total'] }} sq.ft</b></p>
                @endif
            </section>
            @if(($canStart && ! ($cycle && $cycle->rework_no > 0)) || (! $canReview && ! $cycle))
                <footer class="rv-sub-foot">
                    @if($canStart)
                        <button type="button" class="rv-btn rv-btn-red" wire:click="startReview" @click="pane = 'review'" wire:loading.attr="disabled" wire:target="startReview" data-testid="opsr-start">Start Review<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></button>
                    @else
                        <p class="rv-hint">The Operational Team of this vertical reviews this job.</p>
                    @endif
                </footer>
            @endif
        </section>
    </section>

    {{-- ============================================================ PROGRESS: the job's stages, from what was recorded --}}
    <section class="opsr-tabpanel" role="tabpanel" aria-labelledby="opsr-tab-progress" x-show="tab === 'progress'" @if($tab !== 'progress') style="display:none" @endif data-testid="opsr-progress-tab">
        {{-- Rework Progress: corrections Operations raised, round by round, with the Designer's resubmissions --}}
        @php $rpSum = $reworkProgress['summary']; @endphp
        <section class="rp" aria-labelledby="rpTitle" data-testid="opsr-rework-details">
            <header class="rp-head"><h2 id="rpTitle">Rework Progress</h2><p>Corrections raised by the Operational Team and the Designer's resubmissions, latest round first.</p></header>
            <div class="rp-cards" data-testid="opsr-rework-summary">
                <div class="rp-card"><span>Total Corrections</span><b data-testid="rp-total-corrections">{{ $rpSum['corrections'] }}</b><small>Failed checklist items</small></div>
                <div class="rp-card"><span>Total Rework Rounds</span><b data-testid="rp-total-rounds">{{ $rpSum['rounds'] }}</b><small>Times sent back to the Designer</small></div>
                <div class="rp-card"><span>Total Resubmitted</span><b data-testid="rp-total-resubmitted">{{ $rpSum['resubmitted'] }}</b><small>Designer submission events</small></div>
                <div class="rp-card is-good"><span>Corrections Resolved</span><b data-testid="rp-total-resolved">{{ $rpSum['resolved'] }}</b><small>{{ $rpSum['corrections'] - $rpSum['resolved'] }} pending</small></div>
            </div>

            @if($reworkProgress['rounds'] === [])
                <p class="rp-empty" data-testid="rp-no-rework">This job has not been sent for rework.</p>
            @else
                <ol class="rp-timeline">
                    @foreach($reworkProgress['rounds'] as $r)
                        <li class="rp-node" data-round="{{ $r['round'] }}" data-testid="rp-round">
                            <span class="rp-dot rp-tone-{{ $r['status']['tone'] }}" aria-hidden="true"></span>
                            <details class="rp-round" @if($loop->first) open @endif>
                                <summary class="rp-round-head">
                                    <div class="rp-round-title">
                                        <h3>Rework {{ $r['round'] }}</h3>
                                        <p>Sent for rework on {{ $r['sent_at']?->format('d M Y, g:i a') }}@if($r['sent_by']) by {{ $r['sent_by'] }}@endif @if($r['deadline'])&middot; <b data-testid="opsr-rework-due">Rework Deadline: {{ $r['deadline']->format('d M Y, g:i a') }}</b>@endif</p>
                                    </div>
                                    <span class="rp-status rp-tone-{{ $r['status']['tone'] }}" data-testid="rp-round-status">{{ $r['status']['label'] }}</span>
                                    <dl class="rp-stats">
                                        <div><dt>Corrections</dt><dd>{{ $r['total'] }}</dd></div>
                                        <div><dt>Resubmissions</dt><dd>{{ $r['resubmissions'] }}</dd></div>
                                        <div class="is-good"><dt>Resolved</dt><dd>{{ $r['resolved'] }}</dd></div>
                                        <div class="{{ $r['pending'] > 0 ? 'is-pending' : '' }}"><dt>Pending</dt><dd>{{ $r['pending'] }}</dd></div>
                                    </dl>
                                    <span class="rp-chev" aria-hidden="true"></span>
                                </summary>

                                <div class="rp-round-body">
                                    <h4 class="rp-sub">Corrections required</h4>
                                    <ul class="rp-corrections">
                                        @foreach($r['corrections'] as $c)
                                            <li class="rp-corr" data-testid="rp-correction">
                                                <div class="rp-corr-head">
                                                    <span class="rp-x" aria-hidden="true">&#10005;</span>
                                                    <b>{{ $c['item'] }}</b>
                                                    <span class="rv-code">{{ $c['code'] }}</span>
                                                    <span class="rp-res rp-res-{{ $c['resolution'] }}">{{ $c['resolution_label'] }}</span>
                                                </div>
                                                <dl class="rp-corr-kv">
                                                    <div><dt>Failed Review Stage</dt><dd>{{ $c['stage'] }}</dd></div>
                                                    <div><dt>Failed Checklist Item</dt><dd>{{ $c['item'] }}</dd></div>
                                                    <div><dt>Correction Reason</dt><dd>{{ $c['reason'] ?: $dash }}</dd></div>
                                                    <div><dt>Remarks</dt><dd>{{ $c['remark'] ?: $dash }}</dd></div>
                                                    @if($c['voice'])
                                                        <div class="rp-voice"><dt>Voice Remarks</dt><dd><audio controls preload="none" src="{{ $c['voice'] }}" aria-label="Voice remark for {{ $c['code'] }}"></audio></dd></div>
                                                    @endif
                                                </dl>
                                            </li>
                                        @endforeach
                                    </ul>

                                    <h4 class="rp-sub">Designer resubmissions</h4>
                                    @forelse($r['events'] as $e)
                                        <div class="rp-sub-card" data-testid="rp-submission">
                                            <div class="rp-sub-head">
                                                <b>Submission {{ $e['number'] }}</b>
                                                <span class="rp-status rp-tone-{{ $e['state']['tone'] }}">{{ $e['state']['label'] }}</span>
                                                <small>{{ $e['at']?->format('d M Y, g:i a') }}@if($e['by']) &middot; by {{ $e['by'] }}@endif</small>
                                            </div>
                                            @if($e['state']['note'])<p class="rp-note">{{ $e['state']['note'] }}</p>@endif
                                            @if(filled($e['note']))<p class="rp-note">Designer note: {{ $e['note'] }}</p>@endif
                                            @if($e['creatives'] !== [])
                                                <p class="rp-note">New creatives: {{ collect($e['creatives'])->map(fn ($f) => $f['name'].($f['size'] ? ' ('.$f['size'].')' : ''))->join(', ') }}</p>
                                            @endif
                                            @if($e['handed_back'])
                                                <h5 class="rp-files-title">Printing File &middot; Version V{{ $r['version'] }}@unless($r['files_current']) <small>(earlier version, reference only)</small>@endunless</h5>
                                                <ul class="rv-files">
                                                    @forelse($r['files'] as $file)
                                                        @include('livewire.operations.partials.version-file', ['file' => $file, 'readonly' => ! $r['files_current'], 'preview' => $r['files_current']])
                                                    @empty
                                                        <li class="rv-hint">No printing file was recorded with this resubmission.</li>
                                                    @endforelse
                                                    @foreach($r['links'] as $link)
                                                        @if($link['active'])
                                                            <li class="rv-file is-link" data-testid="opsr-new-link">
                                                                <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg></span>
                                                                <span class="rv-file-main">
                                                                    <a class="rv-file-name rv-file-link" href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" title="{{ $link['url'] }}">{{ $link['url'] }}</a>
                                                                    <small>WeTransfer link &middot; {{ $link['new'] ? 'New in this resubmission' : 'Same link as before' }}</small>
                                                                </span>
                                                                @include('livewire.operations.partials.link-actions', ['url' => $link['url']])
                                                            </li>
                                                        @else
                                                            <li class="rv-file is-old" data-testid="opsr-previous-link">
                                                                <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                                                                <span class="rv-file-main"><span class="rv-file-name rv-old-text" title="{{ $link['url'] }}">{{ $link['url'] }}</span><small>WeTransfer link &middot; earlier link, shown as text only</small></span>
                                                                <span class="rv-file-type">LINK</span>
                                                                <span class="rv-file-act is-off" aria-hidden="true"></span>
                                                            </li>
                                                        @endif
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </div>
                                    @empty
                                        <p class="rp-empty rp-empty-sm">The Designer has not resubmitted this round yet.</p>
                                    @endforelse
                                </div>
                            </details>
                        </li>
                    @endforeach
                    @if($reworkProgress['original'] !== [] || $reworkProgress['original_links'] !== [])
                        <li class="rp-node" data-testid="rp-original">
                            <span class="rp-dot rp-tone-grey" aria-hidden="true"></span>
                            <details class="rp-round">
                                <summary class="rp-round-head"><div class="rp-round-title"><h3>Original Submission</h3><p>Version V1 &middot; reference only</p></div><span class="rp-chev" aria-hidden="true"></span></summary>
                                <div class="rp-round-body"><ul class="rv-files">
                                    @foreach($reworkProgress['original'] as $file)
                                        @include('livewire.operations.partials.version-file', ['file' => $file, 'readonly' => true])
                                    @endforeach
                                    @foreach($reworkProgress['original_links'] as $url)
                                        <li class="rv-file is-old" data-testid="opsr-previous-link">
                                            <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                                            <span class="rv-file-main"><span class="rv-file-name rv-old-text" title="{{ $url }}">{{ $url }}</span><small>WeTransfer link &middot; earlier link, shown as text only</small></span>
                                            <span class="rv-file-type">LINK</span>
                                            <span class="rv-file-act is-off" aria-hidden="true"></span>
                                        </li>
                                    @endforeach
                                </ul></div>
                            </details>
                        </li>
                    @endif
                </ol>
            @endif
        </section>
    </section>

    {{-- ============================================================ HISTORY --}}
    <section class="opsr-tabpanel" role="tabpanel" aria-labelledby="opsr-tab-history" x-show="tab === 'history'" @if($tab !== 'history') style="display:none" @endif x-data="{ historyView: 'pipeline' }" data-testid="opsr-history">
        <div class="jh-switcher" role="tablist" aria-label="History" data-testid="opsr-history-switch">
            <button type="button" role="tab" class="jh-switch-btn" :class="{ 'is-active': historyView === 'pipeline' }" :aria-selected="(historyView === 'pipeline').toString()" @click="historyView = 'pipeline'" data-testid="opsr-history-pipeline-tab">Pipeline History</button>
            <button type="button" role="tab" class="jh-switch-btn" :class="{ 'is-active': historyView === 'edits' }" :aria-selected="(historyView === 'edits').toString()" @click="historyView = 'edits'" data-testid="opsr-history-edit-tab">Edit History</button>
        </div>

        @if(! $historyLoaded)
            <p class="rv-hint rv-pad rv-loading" data-testid="opsr-history-loading"><span class="rv-spin" aria-hidden="true"></span>Loading history&hellip;</p>
        @else
            {{-- Pipeline History: grouped activities (shared with the Printing job popup) --}}
            @include('partials.pipeline-history', ['cards' => $pipelineEvents, 'shown' => $pipelineShown, 'more' => "loadMoreHistory('pipeline')", 'xshow' => "historyView === 'pipeline'"])

            {{-- Edit History: recorded changes of a value, with the previous and updated value --}}
            <section class="jh-card" x-show="historyView === 'edits'" style="display:none" data-testid="opsr-edit-history">
                <header class="jh-head">
                    <div><h2 class="jh-title">Edit History</h2><p class="jh-sub">Every recorded change to this job's details.</p></div>
                    <span class="jh-count" data-testid="opsr-edit-count">{{ $editEvents->count() }} {{ $editEvents->count() === 1 ? 'Update' : 'Updates' }}</span>
                </header>
                <div class="jh-body">
                    @forelse($editEvents->take($editsShown) as $edit)
                        <article class="jh-edit jh-role-{{ $edit['role'] }}" data-testid="opsr-edit-row">
                            <div class="jh-edit-top">
                                <div><b class="jh-edit-field">{{ $edit['field'] }}</b>
                                    <p class="jh-event-meta">{{ $edit['at']->format('d M Y') }} &middot; {{ $edit['at']->format('h:i A') }} &middot; By {{ $edit['user'] }}</p></div>
                                <span class="jh-badge jh-role-{{ $edit['role'] }}">{{ $edit['role_label'] }}</span>
                            </div>
                            <div class="jh-values">
                                <div class="jh-old"><small>Previous value</small><del>{{ $edit['old'] !== null && $edit['old'] !== '' ? $edit['old'] : $dash }}</del></div>
                                <span class="jh-arrow" aria-hidden="true">&rarr;</span>
                                <div class="jh-new"><small>Updated value</small>{{ $edit['new'] !== null && $edit['new'] !== '' ? $edit['new'] : $dash }}</div>
                            </div>
                            @if($edit['note'])<p class="jh-event-desc">Reason: {{ $edit['note'] }}</p>@endif
                        </article>
                    @empty
                        <p class="jh-none">No changes have been recorded for this job.</p>
                    @endforelse
                    @if($editEvents->count() > $editsShown)
                        <button type="button" class="jh-more" wire:click="loadMoreHistory('edits')" wire:loading.attr="disabled" wire:target="loadMoreHistory" data-testid="opsr-edit-more">Load more <span>({{ $editEvents->count() - $editsShown }} more)</span></button>
                    @endif
                </div>
            </section>
        @endif
        <p class="rv-hint">History is recorded automatically and cannot be edited or deleted. Times are shown in {{ config('app.timezone') }}.</p>
    </section>

    {{-- Hold: pause the job with a reason --}}
    @if($canHold)
        <div class="opsr-backdrop" x-show="modal === 'hold'" @keydown.escape.window="modal = null" @if($initialModal !== 'hold') style="display:none" @endif>
            <div class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-labelledby="opsrHoldTitle" data-testid="opsr-hold-dialog">
                <header class="rv-modal-head"><h2 id="opsrHoldTitle">Put this job on Hold?</h2>
                    <button type="button" class="rv-x" @click="modal = null" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body">
                    <p class="rv-help">The review stays paused until someone clicks <b>Resume</b>. The job then goes back to <b>{{ $badge['label'] }}</b>.</p>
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
                <div class="rv-modal-body">
                    {{-- Who: designer and job ids --}}
                    <dl class="rv-ret-info rv-ret-info-3" data-testid="opsr-return-info">
                        <div><dt>Assigned Designer</dt><dd>{{ $task->designer?->name ?? $dash }}</dd></div>
                        <div><dt>Task ID</dt><dd>{{ $task->task_id }}</dd></div>
                        <div><dt>Print ID</dt><dd>{{ $printId }}</dd></div>
                    </dl>

                    {{-- Corrections, stage-wise: each failed checklist item with its reason and the Operational remark --}}
                    <section class="rv-ret-sec" data-testid="opsr-return-corrections">
                        <h3 class="rv-ret-h">Corrections Required</h3>
                        @foreach($failedSummary as $k => $s)
                            <div class="rv-ret-group" data-testid="opsr-return-stage">
                                <div class="rv-ret-group-head">
                                    <span class="rv-ret-stage-no">Stage {{ $k + 1 }}</span>
                                    <span class="rv-ret-stage-name"><small>Failed Stage</small>{{ $s['label'] }}</span>
                                    <span class="rv-ret-count">{{ count($s['issues']) }} {{ count($s['issues']) === 1 ? 'item' : 'items' }}</span>
                                </div>
                                @foreach($s['issues'] as $issue)
                                    <dl class="rv-ret-item" data-testid="opsr-return-item">
                                        <div><dt>Failed Checklist</dt><dd><span class="rv-record-x" aria-hidden="true">&#10005;</span> {{ rtrim($issue['item'], '.') }}</dd></div>
                                        <div><dt>Correction Reason</dt><dd>{{ filled($issue['reason']) ? $issue['reason'] : $dash }}</dd></div>
                                        <div><dt>Remarks</dt><dd>{{ filled($issue['instruction']) ? $issue['instruction'] : $dash }}@if($issue['has_voice'])<span class="rv-voice-tag">Voice note attached</span>@endif</dd></div>
                                    </dl>
                                @endforeach
                            </div>
                        @endforeach
                    </section>

                    {{-- Only the Rework Deadline is asked here. In-house or Outsource is chosen when the job is approved. --}}
                    <div class="rv-final rv-ret-sec" data-testid="opsr-return-setup">
                        <div class="rv-final-edit">
                            <p class="rv-field-title"><label for="opsrReworkAt">Rework Deadline</label> <span class="opsr-req-mark">*</span></p>
                            <input id="opsrReworkAt" class="rv-control" type="datetime-local" wire:model="reworkDeadline" min="{{ now()->format('Y-m-d\TH:i') }}" aria-label="Rework Deadline date and time" data-testid="opsr-rework-deadline" required>
                            @error('reworkDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                            <p class="rv-help">Deadline for the Designer to submit the corrected files. The Designer can view this deadline along with the required corrections.</p>
                        </div>
                    </div>
                </div>
                <footer class="rv-modal-foot">
                    <button type="button" class="rv-btn rv-btn-ghost" @click="modal = null">Cancel</button>
                    <button type="button" class="rv-btn rv-btn-red" wire:click="sendCorrectionRequest" wire:loading.attr="disabled" data-testid="opsr-send-correction">Send for Rework<svg class="og-btn-ico rv-ret-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg></button>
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
                    <p class="rv-help">All six review stages are complete. Check the production details below, then confirm the approval.</p>
                    <dl class="rv-kv rv-kv-2">
                        <div><dt>Print ID</dt><dd>{{ $printId }}</dd></div>
                        <div><dt>Client Name</dt><dd>{{ $task->party_name ?: $dash }}</dd></div>
                    </dl>
                    @if(! $task->printing_method)
                        {{-- In-house or Outsource is decided here, at the end of the review. --}}
                        <div class="rv-final" x-data="{ m: $wire.entangle('printingMethod') }">
                            @include('livewire.operations.partials.method-choice', ['tid' => 'opsr-method'])
                            {{-- Printing File Deadline: asked for In-house and for Outsource. --}}
                            <div class="rv-final-edit" x-show="m === 'in_house' || m === 'outsource'" @if(! in_array($printingMethod, ['in_house', 'outsource'], true)) style="display:none" @endif data-testid="opsr-approve-inhouse">
                                <p class="rv-field-title">Printing File Deadline <span class="opsr-req-mark">*</span></p>
                                <div class="rv-deadline-pick" x-data="{ v: $wire.entangle('confirmAt'), camp: @js($campaignAt) }"><input class="rv-control" type="datetime-local" wire:model="confirmAt" min="{{ now()->format('Y-m-d\TH:i') }}" aria-label="Printing File Deadline date and time" data-testid="opsr-confirm-at" x-on:input="v = $event.target.value" x-on:change="v = $event.target.value">{{-- Allowed, but noted: a deadline after the Campaign Date (shown live while the date changes) --}}<div class="rv-deadline-warn" role="alert" x-show="camp && v && v > camp" @if(! ($campaignAt && $confirmAt && $confirmAt > $campaignAt)) style="display:none" @endif data-testid="opsr-deadline-after-campaign"><p class="rv-deadline-note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg><span>Warning: The selected printing deadline extends beyond the campaign date. Please review the deadline before proceeding.</span></p><p class="rv-field-title">Remarks <small>(optional)</small></p><textarea class="rv-control rv-camp-remark" wire:model="campaignRemark" rows="2" maxlength="1000" placeholder="Why the printing deadline is after the Campaign Date" data-testid="opsr-campaign-remark"></textarea>@error('campaignRemark')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror</div></div>
                                @error('flexDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                @error('outsource_deadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                <p class="rv-help">The date by which the printed materials must be ready for collection by the Operational Team. This is separate from the Campaign Date.</p>
                            </div>
                            <div class="rv-final-edit" x-show="m === 'outsource'" @if($printingMethod !== 'outsource') style="display:none" @endif data-testid="opsr-approve-outsource">
                                @include('livewire.operations.partials.outsource-fields', ['job' => $outsourceJob, 'ctx' => 'approve'])
                            </div>
                        </div>
                    @else
                    <div class="rv-final">
                        <dl class="rv-kv rv-kv-2">
                            <div><dt>Production Method</dt><dd data-testid="opsr-approve-method">{{ $isOutsource ? 'Outsource' : 'In-house' }}</dd></div>
                            <div><dt>Printing File Deadline</dt><dd>{{ $deadlineText ?? $dash }}</dd></div>
                            @if(! $inHouse && $outsourceJob)
                                <div><dt>Outsourcing Reason</dt><dd>{{ $outsourceJob->reasonLabel() }}</dd></div>
                            @endif
                        </dl>
                        <button type="button" class="rv-link" x-show="!edit" @click="edit = true" data-testid="opsr-approve-edit">{{ $inHouse ? 'Edit deadline' : 'Edit deadline and outsource details' }}</button>
                        <div x-show="edit" @if(! ($hasOutsourceError || $errors->has('flexDeadline') || ($isOutsource && ! $outsourceJob) || ($task->printing_method && ! $task->flex_ready_deadline_at))) style="display:none" @endif class="rv-final-edit">
                            <p class="rv-field-title">Printing File Deadline <span class="opsr-req-mark">*</span></p>
                            <div class="rv-deadline-pick" x-data="{ v: $wire.entangle('confirmAt'), camp: @js($campaignAt) }"><input class="rv-control" type="datetime-local" wire:model="confirmAt" min="{{ now()->format('Y-m-d\TH:i') }}" aria-label="Printing File Deadline date and time" data-testid="opsr-confirm-at" x-on:input="v = $event.target.value" x-on:change="v = $event.target.value">{{-- Allowed, but noted: a deadline after the Campaign Date (shown live while the date changes) --}}<div class="rv-deadline-warn" role="alert" x-show="camp && v && v > camp" @if(! ($campaignAt && $confirmAt && $confirmAt > $campaignAt)) style="display:none" @endif data-testid="opsr-deadline-after-campaign"><p class="rv-deadline-note"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg><span>Warning: The selected printing deadline extends beyond the campaign date. Please review the deadline before proceeding.</span></p><p class="rv-field-title">Remarks <small>(optional)</small></p><textarea class="rv-control rv-camp-remark" wire:model="campaignRemark" rows="2" maxlength="1000" placeholder="Why the printing deadline is after the Campaign Date" data-testid="opsr-campaign-remark"></textarea>@error('campaignRemark')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror</div></div>
                            @error('flexDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                                @error('outsource_deadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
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
            <div class="rv-modal-body"><p class="rv-help" id="opsrDialogText">The remark for this stage is still being saved. Leave this page anyway?</p></div>
            <footer class="rv-modal-foot">
                <button type="button" class="rv-btn rv-btn-ghost" x-ref="stayBtn" @click="stay()">Stay on Page</button>
                <button type="button" class="rv-btn rv-btn-red" @click="leave()">Leave</button>
            </footer>
        </div>
    </div>

    <div class="opsr-toast" :class="toastBad && 'is-bad'" x-show="toast" x-transition role="status" x-text="toast" style="display:none"></div>
</div>
