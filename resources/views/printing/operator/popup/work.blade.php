{{--
    Printing Operator: the last section of the Job Overview inside the job popup (in place of Allocate Machine).
    The job's recorded production figures and, by status, the next action; each action opens its step in this popup.
    Same rules as before: on a job held by the Operations Head only Pause stays open; Complete needs the job printing.
--}}
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $number = fn ($v) => \App\Support\Printing\Duration::number($v);
    $st = $allocation?->status;
    $head = $task->headControlBlock();
    $step = fn (string $s) => route('printing.op.step', [$task->task_id, $s]);
    $canCollect = $st === 'completed' && \App\Support\Printing\PrintingSetup::collections() && ! $head && ($collection['state'] ?? 'none') !== 'full';
    $figures = $allocation ? [
        'Machine' => $allocation->machineName(),
        'Passes' => $allocation->passesLabel(),
        'Current Status' => $allocation->statusLabel(),
        'Started' => $allocation->started_at?->format('d M Y, h:i A'),
        'Printing Time' => $durations['active'] ?? null,
        'Paused Time' => $durations ? $durations['stopped'].($durations['stops'] ? ' ('.$durations['stops'].($durations['stops'] === 1 ? ' pause)' : ' pauses)') : '') : null,
        'Completed' => $allocation->completed_at?->format('d M Y, h:i A'),
    ] + ($st === 'completed' ? [
        'Actual Printed Quantity' => $allocation->printed_quantity !== null ? $number($allocation->printed_quantity) : null,
        'Actual Printed Sq. Ft.' => $allocation->printed_sq_ft !== null ? $number($allocation->printed_sq_ft) : null,
        'Completed By' => $allocation->completer?->name,
        'Remarks' => $allocation->completion_remarks,
    ] : []) : [];
@endphp
<section class="pjo-sec pjo-work" data-testid="pjo-work">
    <h3 class="pjo-h">Printing</h3>
    @if(! $allocation)
        <p class="pjm-empty" data-testid="pjo-wait">Waiting for the Printing Manager to allocate a machine.</p>
    @else
        @if($head)<p class="pjf-problem" role="alert" data-testid="pjo-head-block">{{ $head }}</p>@endif
        <dl class="pjo-grid pjw-figures">
            @foreach($figures as $label => $value)<div class="pjo-kv {{ $label === 'Remarks' ? 'is-wide' : '' }}" data-testid="pjw-figure"><dt>{{ $label }}</dt><dd>{{ filled($value) ? $value : $dash }}</dd></div>@endforeach
        </dl>

        @if($pauses !== [])
            <div class="pjw-list" data-testid="pjw-pauses">
                <h4>Pause reasons</h4>
                <ol>
                    @foreach($pauses as $p)
                        <li><b>{{ $p['reason'] ?: 'No reason' }}</b><span>{{ $p['duration'] }}{{ $p['resumed_at'] ? '' : ' so far' }}</span>
                            <small>Paused {{ $p['at']->format('d M Y, h:i A') }} by {{ $p['by'] }}{{ $p['handed_to'] ? ' · handed over to '.$p['handed_to'] : '' }} · {{ $p['resumed_at'] ? 'resumed '.$p['resumed_at']->format('d M Y, h:i A').' by '.$p['resumed_by'] : 'not resumed yet' }}</small>
                            @if($p['voice'] ?? false)<audio class="pjv-audio" controls preload="none" src="{{ route('printing.voice.pause', [$task->task_id, $p['event_id']]) }}" data-testid="pjw-pause-voice"></audio>@endif</li>
                    @endforeach
                </ol>
            </div>
        @endif

        @if($collection && $collection['entries']->isNotEmpty())
            <div class="pjw-list" data-testid="pjw-collections">
                <h4>Handovers</h4>
                <ol>
                    @foreach($collection['entries'] as $e)
                        <li><b>{{ \App\Services\Printing\JobStatus::handover($e->statusLabel()) }}</b>
                            <span class="pjw-emp" data-testid="pjw-handover-emp"><em>Employee ID</em> {{ $e->employee_id }} <em>Employee Name</em> {{ $e->employee_name }}</span>
                            <small>{{ $e->collected_at?->format('d M Y, h:i A') }} · submitted by {{ $e->recorded_by_name }}{{ $e->collected_items ? ' · '.count($e->collected_items).' artwork(s)' : '' }}</small>
                            @if(filled($e->remarks))<small data-testid="pjw-handover-remark">Remark: {{ $e->remarks }}</small>@endif
                            @if($e->voice_path)<audio class="pjv-audio" controls preload="none" src="{{ route('printing.voice.handover', [$task->task_id, $e->id]) }}" data-testid="pjw-handover-voice"></audio>@endif</li>
                    @endforeach
                </ol>
            </div>
        @endif

        <div class="pjw-act" data-testid="pjw-actions">
            @if($st && $st !== 'completed' && (! $head || $st === 'printing'))
                @if($st === 'ready')
                    <a class="pjo-alloc-btn" href="{{ $step('start') }}" data-pop data-testid="pjw-start">Start Printing</a>
                @elseif($st === 'printing')
                    <a class="pjm-btn" href="{{ $step('pause') }}" data-pop data-testid="pjw-pause">Pause Printing</a>
                    @if($head)
                        <span class="pjo-alloc-btn is-off" aria-disabled="true">Printing Complete</span>
                    @else
                        <a class="pjo-alloc-btn pjw-green" href="{{ $step('complete') }}" data-pop data-testid="pjw-complete">Printing Complete</a>
                    @endif
                @elseif($st === 'stopped')
                    <form method="POST" action="{{ route('printing.op.operate', [$task->task_id, 'resume']) }}" data-pop>@csrf
                        <button type="submit" class="pjo-alloc-btn" data-testid="pjw-resume">Resume Printing</button>
                    </form>
                    <span class="pjo-alloc-btn is-off" aria-disabled="true" title="Resume printing first">Printing Complete</span>
                @endif
            @elseif($canCollect)
                <a class="pjo-alloc-btn" href="{{ $step('collect') }}" data-pop data-testid="pjw-collect">Handover</a>
            @elseif($st === 'completed')
                <p class="pjo-note">{{ ($collection['state'] ?? '') === 'full' ? 'Fully Handed Over.' : 'Printing complete.' }}</p>
            @endif
        </div>
    @endif
</section>
