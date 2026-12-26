@extends('layouts.app')
@section('title', 'Operations Head - '.$task->task_id)
@section('workspace-title', 'Job Monitoring')
@section('workspace-subtitle', 'Operations Head')
@section('ops-crumbs')
    <a href="{{ route('ops-head.jobs.index') }}">All Jobs</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <span aria-current="page">{{ $task->task_id }}</span>
@endsection
@include('operations-head.partials.head')

@section('content')
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $held = $task->isHeldByHead();
    $rejected = $task->isRejectedByHead();
    $dialog = $errors->has('reason') ? 'hold' : ($errors->hasAny(['reject_reason', 'reject_confirm']) ? 'reject' : '');
@endphp
<div class="rv oh oh-job" x-data="{ dialog: @js($dialog), sending: false }" @keydown.escape.window="dialog = ''" data-testid="oh-job">
    <a class="rv-back" href="{{ route('ops-head.jobs.index') }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Back to All Jobs</a>

    @if(session('head_status'))<p class="pt-flash is-ok" role="status" data-testid="oh-ok">{{ session('head_status') }}</p>@endif
    @if($errors->hasAny(['release', 'review']))
        <div class="pt-flash is-bad" role="alert">@foreach(array_unique($errors->all()) as $m)<p>{{ $m }}</p>@endforeach</div>
    @endif

    <header class="rv-head oh-head">
        <div>
            <h1 class="rv-title">{{ $task->task_id }} @include('operations-head.partials.status', ['status' => $status])</h1>
            <p class="rv-sub">{{ $task->task_name }} &middot; {{ $task->party_name ?: $dash }} &middot; {{ $printId }}</p>
        </div>
        @unless($rejected)
            <div class="oh-actions" data-testid="oh-actions">
                @if($held)
                    <button type="button" class="rv-btn oh-btn-release" @click="dialog = 'release'" data-testid="oh-release">Release</button>
                @elseif($canControl)
                    <button type="button" class="rv-btn oh-btn-hold" @click="dialog = 'hold'" data-testid="oh-hold">Hold</button>
                @endif
                @if($canControl)
                    <button type="button" class="rv-btn oh-btn-reject" @click="dialog = 'reject'" data-testid="oh-reject">Reject</button>
                @endif
            </div>
        @endunless
    </header>

    @if($held || $rejected)
        <div class="oh-banner {{ $rejected ? 'is-rejected' : 'is-hold' }}" role="status" data-testid="oh-banner">
            <b>{{ $rejected ? 'Rejected permanently' : 'On Hold' }}</b>
            <span>Reason: {{ $task->head_control_reason }}</span>
            <small>By {{ $task->headController?->name ?? $dash }} on {{ $task->head_control_at?->format('d M Y, h:i A') }}.
                {{ $rejected ? 'The job will not continue to any further stage.' : 'The job cannot continue (no review action, machine allocation or printing) until it is released.' }}</small>
        </div>
    @endif

    <section class="rv-card rv-info" aria-label="Job summary">
        <dl class="rv-info-row oh-info">
            <div><dt>Current Stage</dt><dd data-testid="oh-stage">{{ $stage['label'] }}</dd></div>
            <div><dt>Operational Review</dt><dd>{{ $task->operationsStageBadge()['label'] }}</dd></div>
            <div><dt>Vertical</dt><dd>{{ $verticalLabel }}</dd></div>
            <div><dt>Designer</dt><dd>{{ $task->designer?->name ?? $dash }}</dd></div>
            <div><dt>BD</dt><dd>{{ $task->assigner?->name ?? $dash }}</dd></div>
            <div><dt>Production Method</dt><dd>{{ \App\Models\DesignTask::PRINTING_METHODS[$task->printing_method] ?? $dash }}</dd></div>
            <div><dt>Flex Ready Deadline</dt><dd>{{ $task->flex_ready_deadline_at?->format('d M Y, h:i A') ?? $dash }}</dd></div>
            <div><dt>Machine</dt><dd>{{ $allocation?->machineName() ?? $dash }}@if($allocation?->passesLabel()) &middot; {{ $allocation->passesLabel() }}@endif</dd></div>
            <div><dt>Zoho Project Number</dt><dd>{{ $task->zoho_project_number ?: $dash }}</dd></div>
            <div><dt>Last Updated</dt><dd>{{ $task->updated_at?->format('d M Y, h:i A') }}</dd></div>
        </dl>
    </section>

    @include('operations-head.partials.steps')

    {{-- Review checklists: view only. Newest cycle open, earlier cycles folded. --}}
    <h2 class="oh-sec-title">Review Checklists <small>View only</small></h2>
    <section class="oh-checklists" data-testid="oh-checklists">
        @forelse($checklists as $i => $cycle)
            <details class="rv-card oh-cycle" data-testid="oh-cycle">
                <summary><b>{{ $cycle['label'] }}</b><span>{{ $cycle['status'] }}{{ $cycle['started_at'] ? ' · started '.$cycle['started_at']->format('d M Y, h:i A') : '' }}{{ $cycle['done_at'] ? ' · closed '.$cycle['done_at']->format('d M Y, h:i A') : '' }}</span></summary>
                @foreach($cycle['stages'] as $stageRow)
                    <div class="oh-stage" data-testid="oh-stage-card">
                        <header><h4>{{ $stageRow['number'] }}. {{ $stageRow['label'] }}</h4><span class="oh-res oh-res-{{ $stageRow['result'][1] }}">{{ $stageRow['result'][0] }}</span></header>
                        <ul class="oh-items">
                            @foreach($stageRow['items'] as $item)
                                <li>
                                    <span class="oh-res oh-res-{{ $item['result'][1] }}">{{ $item['result'][0] }}</span>
                                    <span class="oh-item-text">{{ $item['label'] }}
                                        @if($item['reason'])<small class="oh-reason">Reason: {{ $item['reason'] }}</small>@endif
                                        @if($item['issue'])<small>{{ $item['issue'] }}</small>@endif
                                        @if($item['voice'])<audio controls preload="none" src="{{ $item['voice'] }}" aria-label="Voice note"></audio>@endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                        @if($stageRow['reasons'] !== [])<p class="oh-stage-line"><b>Failure reasons:</b> {{ implode(', ', $stageRow['reasons']) }}</p>@endif
                        @if($stageRow['remark'])<p class="oh-stage-line"><b>Remarks:</b> {{ $stageRow['remark'] }}</p>@endif
                        @if($stageRow['voice'])<div class="oh-stage-line"><b>Voice note:</b> <audio controls preload="none" src="{{ $stageRow['voice'] }}" data-testid="oh-stage-voice"></audio></div>@endif
                        <small class="oh-stage-by">{{ $stageRow['by'] ? 'Reviewed by '.$stageRow['by'] : 'Not reviewed yet' }}{{ $stageRow['at'] ? ' · '.$stageRow['at']->format('d M Y, h:i A') : '' }}</small>
                    </div>
                @endforeach
            </details>
        @empty
            <p class="rv-card oh-none">The Operational Team has not started the review of this job yet.</p>
        @endforelse
    </section>

    {{-- Hold --}}
    @if($canControl && ! $held)
        <div class="pt-back" x-show="dialog === 'hold'" x-cloak :data-open="dialog === 'hold'" @click.self="dialog = ''">
            <form class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-label="Put job on hold" method="POST" action="{{ route('ops-head.jobs.hold', $task->task_id) }}" @submit="sending = true" data-testid="oh-hold-dialog">@csrf
                <header class="rv-modal-head"><h2>Put job On Hold</h2></header>
                <div class="rv-modal-body pt-stack">
                    <p class="rv-help">The job stops where it is: no review action, machine allocation or printing until you release it. Its status and history are kept.</p>
                    <label class="pt-field"><span>Hold Reason <i>*</i></span>
                        <textarea name="reason" rows="3" maxlength="500" required data-testid="oh-hold-reason">{{ old('reason') }}</textarea>
                        @error('reason')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
                </div>
                <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="dialog = ''">Cancel</button><button type="submit" class="rv-btn oh-btn-hold" :disabled="sending" data-testid="oh-hold-confirm">Put On Hold</button></footer>
            </form>
        </div>
    @endif

    {{-- Release --}}
    @if($held)
        <div class="pt-back" x-show="dialog === 'release'" x-cloak :data-open="dialog === 'release'" @click.self="dialog = ''">
            <form class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-label="Release job" method="POST" action="{{ route('ops-head.jobs.release', $task->task_id) }}" @submit="sending = true" data-testid="oh-release-dialog">@csrf
                <header class="rv-modal-head"><h2>Release this job?</h2></header>
                <div class="rv-modal-body"><p class="rv-help">The job continues from <b>{{ $stage['label'] }}</b>. Your name and the time are recorded.</p></div>
                <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="dialog = ''">Cancel</button><button type="submit" class="rv-btn oh-btn-release" :disabled="sending" data-testid="oh-release-confirm">Release</button></footer>
            </form>
        </div>
    @endif

    {{-- Reject (permanent) --}}
    @if($canControl)
        <div class="pt-back" x-show="dialog === 'reject'" x-cloak :data-open="dialog === 'reject'" @click.self="dialog = ''">
            <form class="rv-modal rv-modal-sm" role="dialog" aria-modal="true" aria-label="Reject job" method="POST" action="{{ route('ops-head.jobs.reject', $task->task_id) }}" @submit="sending = true" x-data="{ sure: @js((bool) old('reject_confirm')) }" data-testid="oh-reject-dialog">@csrf
                <header class="rv-modal-head"><h2>Reject this job permanently?</h2></header>
                <div class="rv-modal-body pt-stack">
                    <p class="oh-warn">Rejecting cannot be undone. The job will not go to any further stage and will never be printed. Its history is kept.</p>
                    <label class="pt-field"><span>Rejection Reason <i>*</i></span>
                        <textarea name="reject_reason" rows="3" maxlength="500" required data-testid="oh-reject-reason">{{ old('reject_reason') }}</textarea>
                        @error('reject_reason')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
                    <label class="oh-confirm"><input type="checkbox" name="reject_confirm" value="1" x-model="sure" data-testid="oh-reject-sure"> I understand this job is rejected permanently.</label>
                    @error('reject_confirm')<small class="pt-err" role="alert">{{ $message }}</small>@enderror
                </div>
                <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="dialog = ''">Cancel</button><button type="submit" class="rv-btn oh-btn-reject" :disabled="sending || ! sure" data-testid="oh-reject-confirm">Reject Permanently</button></footer>
            </form>
        </div>
    @endif
</div>
@endsection
