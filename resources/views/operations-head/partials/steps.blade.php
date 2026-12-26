{{--
    Job timeline: Designer Submitted -> Operational Team Verified -> Rework -> Resubmitted -> Approved ->
    Machine Allocation -> Printed -> Collected. Select a step to list what was done in it.
    $timeline: OperationsHeadMonitor::steps().
--}}
@php $stateText = ['done' => 'Done', 'current' => 'Current', 'skipped' => 'Not needed', 'pending' => 'Pending']; @endphp
<section class="rv-card oh-flow" x-data="{ step: @js($timeline['current']) }" data-testid="oh-flow">
    <header class="oh-flow-head"><h2>Job Timeline</h2><span>Select a step to see what was done.</span></header>
    <ol class="oh-flow-steps" role="tablist" aria-label="Job steps">
        @foreach($timeline['steps'] as $i => $s)
            <li class="is-{{ $s['state'] }}" :class="step === @js($s['key']) && 'is-sel'">
                <button type="button" role="tab" :aria-selected="(step === @js($s['key'])).toString()" @click="step = @js($s['key'])" data-testid="oh-step-{{ $s['key'] }}" data-state="{{ $s['state'] }}">
                    <span class="oh-flow-dot" aria-hidden="true">@if($s['state'] === 'done')<svg viewBox="0 0 24 24"><path d="m5 12 5 5 9-10"/></svg>@else{{ $i + 1 }}@endif</span>
                    <b>{{ $s['label'] }}</b>
                    <small>{{ $s['at'] ?? $stateText[$s['state']] }}</small>
                </button>
            </li>
        @endforeach
    </ol>
    @foreach($timeline['steps'] as $s)
        <div class="oh-flow-panel" x-show="step === @js($s['key'])" @if($s['key'] !== $timeline['current']) x-cloak @endif data-testid="oh-panel-{{ $s['key'] }}">
            <h3>{{ $s['label'] }} <span class="oh-flow-state is-{{ $s['state'] }}">{{ $stateText[$s['state']] }}</span>@if($s['count'])<small>{{ $s['count'] }} {{ $s['count'] === 1 ? 'activity' : 'activities' }}</small>@endif</h3>
            @if($s['entries'] === [])
                <p class="oh-none">{{ $s['state'] === 'skipped' ? 'Not needed for this job.' : 'Nothing recorded for this step yet.' }}</p>
            @else
                <ul class="oh-acts">
                    @foreach($s['entries'] as $e)
                        <li class="{{ $e['tone'] ? 'is-'.$e['tone'] : '' }}" data-testid="oh-activity">
                            <time>{{ $e['at'] }}</time>
                            <div><b>{{ $e['title'] }}</b>@if($e['text'])<span>{{ $e['text'] }}</span>@endif
                                @if($e['remarks'])<span class="oh-acts-remark">{{ $e['tone'] ? 'Reason: ' : '' }}{{ $e['remarks'] }}</span>@endif
                                @if($e['by'])<small>{{ $e['by'] }}</small>@endif</div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endforeach
</section>
